<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Unit\Generator;

use Netresearch\NrLlm\Domain\DTO\BudgetCheckResult;
use Netresearch\NrLlm\Exception\GuardrailViolationException;
use Netresearch\NrLlm\Provider\Exception\ProviderConnectionException;
use Netresearch\NrLlm\Service\Decision\DecisionRequest;
use Netresearch\NrLlm\Service\Decision\DecisionResult;
use Netresearch\NrLlm\Service\Decision\DecisionServiceInterface;
use Netresearch\NrLlm\Service\Option\ChatOptions;
use Netresearch\NrLlm\Testing\FakeBudgetService;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactStatus;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactType;
use Netresearch\NrRepurpose\Domain\ValueObject\AiLabelSettings;
use Netresearch\NrRepurpose\Domain\ValueObject\CapabilityGrants;
use Netresearch\NrRepurpose\Domain\ValueObject\ContentBrief;
use Netresearch\NrRepurpose\Domain\ValueObject\Persona;
use Netresearch\NrRepurpose\Domain\ValueObject\ResolvedPromptSnippets;
use Netresearch\NrRepurpose\Domain\ValueObject\SourceDocument;
use Netresearch\NrRepurpose\Exception\RunOwnershipLostException;
use Netresearch\NrRepurpose\Generator\PodcastGenerator;
use Netresearch\NrRepurpose\Generator\Speech\SpeechSynthesizerInterface;
use Netresearch\NrRepurpose\Generator\Support\WebVttBuilder;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Pipeline\GenerationContext;
use Netresearch\NrRepurpose\Pipeline\JobProgress;
use Netresearch\NrRepurpose\Provenance\AiProvenance;
use Netresearch\NrRepurpose\Provenance\DigitalSourceType;
use Netresearch\NrRepurpose\Rendering\AudioStitcherInterface;
use Netresearch\NrRepurpose\Rendering\RenderingException;
use Netresearch\NrRepurpose\Resource\JobFileStorage;
use Netresearch\NrRepurpose\Service\CallerSource;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\FakeTextCompletion;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\JobSnapshots;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\PassageQuotingRefusal;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\PromptBoundaryAssertions;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\RecordingLogger;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\SourceReviewFixture;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\StatusRecordingJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;

final class PodcastGeneratorTest extends TestCase
{
    use PromptBoundaryAssertions;

    use PromptBoundaryAssertions;

    /** @param list<Persona> $personas */
    private function context(int $wantPodcast = 1, array $personas = [], ?CapabilityGrants $grants = null, string $summary = 'Revenue up, costs down.'): GenerationContext
    {
        $document = new SourceDocument('Quarterly Report', 'Revenue grew. Costs fell.', 'https://example.com/report', 0, 'en');
        $brief    = new ContentBrief(
            'Quarterly Report',
            $summary,
            ['Revenue +12%', 'Costs -5%'],
            [['heading' => 'Financials', 'body' => 'Details.']],
            'Investors',
            'en',
        );

        return new GenerationContext(
            JobSnapshots::of(['uid' => 7, 'theme' => 'lufox', 'be_user' => 3, 'want_podcast' => $wantPodcast, 'source_type' => 'page', 'site' => 'main']),
            $document,
            $brief,
            'lufox',
            3,
            new ResolvedPromptSnippets(personas: $personas),
            grants: $grants ?? CapabilityGrants::all(),
        );
    }

    /** @param list<array{speaker: string, text: string}>|null $turns */
    private function completion(?array $turns = null): FakeTextCompletion
    {
        $turns ??= [
            ['speaker' => 'Host A', 'text' => 'Welcome to the show.'],
            ['speaker' => 'Host B', 'text' => 'Glad to be here.'],
            ['speaker' => 'Host A', 'text' => 'Lets dig in.'],
        ];

        $completion             = new FakeTextCompletion();
        $completion->jsonResult = ['turns' => $turns];

        return $completion;
    }

    /** @return SpeechSynthesizerInterface */
    private function speech(): SpeechSynthesizerInterface
    {
        return new class implements SpeechSynthesizerInterface {
            /** @var list<array{voice: string, path: string}> */
            public array $calls = [];

            public bool $available = true;

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function getModel(): string
            {
                return 'stub-tts-model';
            }

            public function synthesizeToFile(string $text, string $voice, string $outputPath): void
            {
                file_put_contents($outputPath, 'AUDIO:' . $text);
                $this->calls[] = ['voice' => $voice, 'path' => $outputPath];
            }
        };
    }

    private function stitcher(): AudioStitcherInterface
    {
        return new class implements AudioStitcherInterface {
            /** @var list<string> */
            public array $concatInput = [];

            public function concat(array $mp3Paths, string $outPath): string
            {
                $this->concatInput = $mp3Paths;
                file_put_contents($outPath, 'STITCHED');

                return $outPath;
            }

            public function probeDurationSeconds(string $path): float
            {
                return match (true) {
                    str_contains($path, 'turn-0.') => 3.0,
                    str_contains($path, 'turn-1.') => 2.0,
                    default                        => 1.0,
                };
            }
        };
    }

    private function storage(): JobFileStorage
    {
        return new class ($this->createStub(ResourceStorage::class)) extends JobFileStorage {
            /** @var array<string, string> */
            public array $contentByName = [];

            /** @var list<string> */
            public array $order = [];

            private int $uid = 0;

            public function __construct(private readonly ResourceStorage $falStorage) {}

            /** @var array<string, ?AiProvenance> file name => provenance passed to store() */
            public array $provenanceByName = [];

            public function store(string $content, string $fileName, ?AiProvenance $provenance = null, ?string $alternative = null): File
            {
                $this->provenanceByName[$fileName] = $provenance;
                $this->contentByName[$fileName]    = $content;
                $this->order[]                     = $fileName;
                ++$this->uid;

                return new File(['uid' => $this->uid], $this->falStorage);
            }
        };
    }

    private function jobs(): JobProcessingRepository
    {
        return new class extends JobProcessingRepository {
            public int $nextUid = 100;

            /** @var array<int, array<string, mixed>> */
            public array $updates = [];

            public ?string $insertedType = null;

            public function __construct()
            {
                // Skips the parent constructor: this test double needs none of its dependencies.
            }

            public function insertArtifact(int $jobUid, ArtifactType $type, string $variant, int $fileUid, ArtifactStatus $status, ?string $error = null): int
            {
                $this->insertedType = $type->value;

                return $this->nextUid;
            }

            public function updateArtifact(int $artifactUid, array $fields): bool
            {
                $this->updates[$artifactUid] = array_merge($this->updates[$artifactUid] ?? [], $fields);

                return true;
            }
        };
    }

    private function allowingBudget(): FakeBudgetService
    {
        return new FakeBudgetService();
    }

    private function denyingBudget(): FakeBudgetService
    {
        $budget              = new FakeBudgetService();
        $budget->checkResult = BudgetCheckResult::denied('LIMIT_DAILY', 10.0, 10.0, 'exhausted');

        return $budget;
    }

    public function testRejectedFinalScriptStopsBeforeAnySpeechOrStorage(): void
    {
        $jobs      = $this->jobs();
        $speech    = $this->speech();
        $stitcher  = $this->stitcher();
        $storage   = $this->storage();
        $decisions = $this->createMock(DecisionServiceInterface::class);
        $decisions->expects(self::once())->method('evaluate')->willReturnCallback(
            static function (DecisionRequest $request) use ($speech): DecisionResult {
                self::assertSame([], $speech->calls);
                self::assertStringStartsWith('Host A: ', $request->subject->candidate);
                self::assertSame(["Source title: Quarterly Report\nSource attribution: https://example.com/report\n\nOriginal text:\nRevenue grew. Costs fell."], $request->subject->evidence);

                return SourceReviewFixture::result(false);
            },
        );
        $ctx       = SourceReviewFixture::attach($this->context(), $jobs, $decisions);
        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new NullLogger(), $this->completion(), $speech, $stitcher, $storage, new WebVttBuilder());

        self::assertFalse($generator->generate($ctx));
        self::assertSame([], $speech->calls);
        self::assertSame([], $stitcher->concatInput);
        self::assertSame([], $storage->order);
        self::assertSame('flagged', json_decode($jobs->updates[100]['source_review'], true)['status']);
        self::assertSame('source_review', $jobs->updates[100]['failure_reason']);
    }

    /** @return array<string, array{bool}> */
    public static function remainingScriptVerdicts(): array
    {
        return ['supported remainder' => [true], 'lost qualification' => [false]];
    }

    #[DataProvider('remainingScriptVerdicts')]
    public function testFailedSpeechTurnRequiresANewReviewOfTheExactRemainingScript(bool $remainderPasses): void
    {
        $jobs     = $this->jobs();
        $stitcher = $this->stitcher();
        $storage  = $this->storage();
        $speech   = $this->createMock(SpeechSynthesizerInterface::class);
        $speech->method('isAvailable')->willReturn(true);
        $speech->method('getModel')->willReturn('test-tts');
        $speech->expects(self::exactly(3))->method('synthesizeToFile')->willReturnCallback(
            static function (string $text, string $voice, string $path): void {
                if ($text === 'Only in the trial.') {
                    throw RenderingException::because('temporary synthesis failure', 1790001001);
                }

                file_put_contents($path, 'audio');
            },
        );
        $seen      = [];
        $decisions = $this->createMock(DecisionServiceInterface::class);
        $decisions->expects(self::exactly(2))->method('evaluate')->willReturnCallback(
            static function (DecisionRequest $request) use (&$seen, $stitcher, $storage, $remainderPasses): DecisionResult {
                self::assertSame([], $stitcher->concatInput);
                self::assertSame([], $storage->order);
                $seen[] = $request->subject->candidate;

                return SourceReviewFixture::result(count($seen) === 1 || $remainderPasses);
            },
        );
        $ctx        = SourceReviewFixture::attach($this->context(), $jobs, $decisions);
        $completion = $this->completion([
            ['speaker' => 'Host A', 'text' => 'Revenue grew.'],
            ['speaker' => 'Host B', 'text' => 'Only in the trial.'],
        ]);
        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new NullLogger(), $completion, $speech, $stitcher, $storage, new WebVttBuilder());

        try {
            self::assertSame($remainderPasses, $generator->generate($ctx));
            self::assertSame(["Host A: Revenue grew.\nHost B: Only in the trial.", 'Host A: Revenue grew.'], $seen);
            $update = $jobs->updates[100];
            $review = json_decode($update['source_review'], true);
            self::assertSame('Host A: Revenue grew.', $update['script_text']);
            self::assertSame(hash('sha256', $update['script_text']), $review['candidateHash']);
            self::assertSame($remainderPasses ? 'passed' : 'flagged', $review['status']);
            self::assertCount($remainderPasses ? 1 : 0, $stitcher->concatInput);
            self::assertCount($remainderPasses ? 2 : 0, $storage->order);
        } finally {
            $generator->removeTempDirs();
        }
    }

    public function testHappyPathSynthesizesAlternatingVoicesStitchesAndRecordsArtifact(): void
    {
        $completion = $this->completion();
        $speech     = $this->speech();
        $stitcher   = $this->stitcher();
        $storage    = $this->storage();
        $jobs       = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $speech,
            $stitcher,
            $storage,
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context()));
        self::assertSame('podcast', $jobs->insertedType);
        self::assertSame(['nova', 'onyx', 'nova'], array_column($speech->calls, 'voice'));
        self::assertSame(array_column($speech->calls, 'path'), $stitcher->concatInput);
        self::assertSame(['podcast.mp3', 'podcast.vtt'], $storage->order);

        $update = $jobs->updates[100];
        self::assertSame(1, (int) $update['file_uid']);
        self::assertSame(2, (int) $update['subtitle_file_uid']);
        self::assertStringContainsString('Host A: Welcome to the show.', $update['script_text']);
        self::assertStringContainsString('Host B: Glad to be here.', $update['script_text']);
        self::assertSame('done', $update['status']);
        self::assertSame('json', $completion->completeJsonCalls[0]['options']?->getResponseFormat());
        self::assertSame(3, $completion->completeJsonCalls[0]['options']?->getBeUserUid());
        // The job's site, so nr-llm runs the script on the site's configuration (ADR-012).
        self::assertSame('main', $completion->completeJsonCalls[0]['options']?->getSite());
    }

    public function testWebVttCuesUseProbedDurations(): void
    {
        $storage   = $this->storage();
        $generator = new PodcastGenerator(
            $this->jobs(),
            $this->allowingBudget(),
            new NullLogger(),
            $this->completion(),
            $this->speech(),
            $this->stitcher(),
            $storage,
            new WebVttBuilder(),
        );

        $generator->generate($this->context());

        $vtt = $storage->contentByName['podcast.vtt'];
        self::assertStringContainsString('00:00:00.000 --> 00:00:03.000', $vtt);
        self::assertStringContainsString('00:00:03.000 --> 00:00:05.000', $vtt);
        self::assertStringContainsString('00:00:05.000 --> 00:00:06.000', $vtt);
    }

    public function testOverBudgetMarksArtifactFailedWithoutTtsCalls(): void
    {
        $speech = $this->speech();
        $jobs   = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->denyingBudget(),
            new NullLogger(),
            $this->completion(),
            $speech,
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertFalse($generator->generate($this->context()));
        self::assertSame([], $speech->calls);
        self::assertSame('failed', $jobs->updates[100]['status']);
    }

    public function testWithoutTheAudioGrantTheArtifactFailsBeforeAnyCall(): void
    {
        $completion = $this->completion();
        $speech     = $this->speech();
        $jobs       = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $speech,
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertFalse($generator->generate($this->context(1, [], new CapabilityGrants(audio: false, vision: true))));
        self::assertSame([], $speech->calls);
        self::assertSame([], $completion->completeJsonCalls);
        self::assertSame('failed', $jobs->updates[100]['status']);
        self::assertStringContainsString('nrrepurpose:generate_audio', (string) $jobs->updates[100]['error_message']);
    }

    public function testTtsUnavailableMarksArtifactFailed(): void
    {
        $speech            = $this->speech();
        $speech->available = false;

        $jobs = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $this->completion(),
            $speech,
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertFalse($generator->generate($this->context()));
        self::assertSame([], $speech->calls);
        self::assertSame('failed', $jobs->updates[100]['status']);
    }

    /**
     * The row's error_message is shown to every module user; the text model's own message
     * (provider detail, request data) goes to the server log only.
     */
    public function testAFailedScriptCallStoresAFixedReasonAndLogsTheCause(): void
    {
        $completion            = $this->completion();
        $cause                 = new RuntimeException('Provider answered 401 for https://api.example.test/v1 with key sk-secret');
        $completion->throwable = $cause;
        $logger                = new RecordingLogger();
        $jobs                  = $this->jobs();

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), $logger, $completion, $this->speech(), $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertFalse($generator->generate($this->context()));
        self::assertSame('failed', $jobs->updates[100]['status']);
        self::assertSame('Podcast generation failed', $jobs->updates[100]['error_message']);
        self::assertContains($cause, array_map(static fn (array $record): mixed => $record['context']['exception'] ?? null, $logger->records));
    }

    /** The last failure of a voice decides what the editor reads, not a fixed "unavailable". */
    public function testWhenNoTurnGetsAVoiceTheFailureNamesWhy(): void
    {
        $speech = new class implements SpeechSynthesizerInterface {
            public function isAvailable(): bool
            {
                return true;
            }

            public function getModel(): string
            {
                return 'stub-tts-model';
            }

            public function synthesizeToFile(string $text, string $voice, string $outputPath): void
            {
                throw RenderingException::because('TTS synthesis failed', 1749410000, new ProviderConnectionException('timed out'));
            }
        };
        $jobs      = $this->jobs();
        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new NullLogger(), $this->completion(), $speech, $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertFalse($generator->generate($this->context()));
        self::assertSame('failed', $jobs->updates[100]['status']);
        self::assertSame('provider_timeout', $jobs->updates[100]['failure_reason']);
        self::assertSame('Podcast audio error: TTS synthesis failed', $jobs->updates[100]['error_message']);
    }

    /**
     * A guardrail's message is written for the person who started the job.
     */
    public function testAGuardrailStopStoresItsReason(): void
    {
        $completion            = $this->completion();
        $completion->throwable = new GuardrailViolationException('Guardrail', 'Es enthält Rabatt.');

        $jobs = $this->jobs();

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new RecordingLogger(), $completion, $this->speech(), $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertFalse($generator->generate($this->context()));
        self::assertSame('failed', $jobs->updates[100]['status']);
        self::assertSame('Es enthält Rabatt.', $jobs->updates[100]['error_message']);
    }

    public function testAGuardrailStopStoresItsReasonWithoutThePassage(): void
    {
        $completion            = $this->completion();
        $completion->throwable = new PassageQuotingRefusal();

        $jobs = $this->jobs();

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new RecordingLogger(), $completion, $this->speech(), $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertFalse($generator->generate($this->context()));
        self::assertSame(PassageQuotingRefusal::STORABLE, $jobs->updates[100]['error_message']);
    }

    public function testTheEpisodeCarriesTheGuardrailHintsOnItsScript(): void
    {
        $hints                      = [['kind' => 'violation', 'message' => 'Breaks "No discounts"']];
        $completion                 = $this->completion();
        $completion->guardrailHints = $hints;

        $jobs = $this->jobs();

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new RecordingLogger(), $completion, $this->speech(), $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame($hints, json_decode((string) $jobs->updates[100]['metadata'], true)['guardrailHints'] ?? null);
    }

    public function testPersonaDialogueUsesPersonaNamesMetadataVoicesAndRoundRobinFallback(): void
    {
        $personas = [
            new Persona('Anna', 'Curious analyst who asks sharp questions.', 'fable'),
            new Persona('Ben', 'Skeptic who challenges every claim.', 'definitely-not-a-voice'),
            new Persona('Cara', 'Moderator keeping the pace.'),
        ];
        $completion = $this->completion([
            ['speaker' => 'Anna', 'text' => 'Welcome everyone.'],
            ['speaker' => 'Ben', 'text' => 'I have my doubts.'],
            ['speaker' => 'Cara', 'text' => 'Let us structure this.'],
            ['speaker' => 'Dave', 'text' => 'Not on the guest list.'],
        ]);
        $speech = $this->speech();
        $jobs   = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $speech,
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context(1, $personas)));

        // The system prompt describes each persona (editor configuration, not source data);
        // the JSON shape pins the persona names as speakers.
        $systemPrompt = (string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt();
        self::assertStringContainsString('- Anna: Curious analyst who asks sharp questions.', $systemPrompt);
        self::assertStringContainsString('- Cara: Moderator keeping the pace.', $systemPrompt);
        self::assertStringContainsString('"Anna"|"Ben"|"Cara"', $systemPrompt);
        self::assertStringNotContainsString('Curious analyst', $completion->completeJsonCalls[0]['prompt']);

        // Voice mapping: valid metadata voice wins (Anna); invalid/missing fall back to the host
        // voices round-robin (Ben = index 1 -> onyx, Cara = index 2 -> nova). The unknown speaker
        // "Dave" is attributed to the first persona and synthesized with its voice.
        self::assertSame(['fable', 'onyx', 'nova', 'fable'], array_column($speech->calls, 'voice'));

        $update = $jobs->updates[100];
        self::assertStringContainsString('Anna: Welcome everyone.', $update['script_text']);
        self::assertStringContainsString('Anna: Not on the guest list.', $update['script_text']);
        $metadata = json_decode((string) $update['metadata'], true);
        self::assertSame(['fable', 'onyx', 'nova'], $metadata['voices']);
        self::assertSame(['Anna', 'Ben', 'Cara'], $metadata['personas']);
        // The prompts object carries the resolved per-speaker voice map.
        self::assertSame(['Anna' => 'fable', 'Ben' => 'onyx', 'Cara' => 'nova'], $metadata['prompts']['voices']);
        self::assertSame($completion->completeJsonCalls[0]['prompt'], $metadata['prompts']['user']);
    }

    /**
     * PHP stores a numeric persona name ("123") as an int array key; the fallback for an
     * unknown speaker must still hand DialogueTurn a string, not fail the podcast.
     */
    public function testUnknownSpeakerFallsBackToANumericPersonaName(): void
    {
        $completion = $this->completion([
            ['speaker' => 'Dave', 'text' => 'Not on the guest list.'],
        ]);
        $jobs      = $this->jobs();
        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context(1, [new Persona('123', 'Numbers person.')])));
        self::assertStringContainsString('123: Not on the guest list.', $jobs->updates[100]['script_text']);
    }

    /**
     * The decoded LLM JSON is untrusted in shape: a turn whose text is a nested array must
     * be dropped, not voiced as "Array", and a non-scalar speaker falls back to the default.
     *
     * @param list<Persona> $personas
     */
    #[DataProvider('dialogueShapes')]
    public function testTurnsWithNonScalarFieldsAreSkippedOrFallBack(array $personas): void
    {
        $completion             = new FakeTextCompletion();
        $completion->jsonResult = ['turns' => [
            ['speaker' => 'Host B', 'text' => ['nested' => 'Should never be spoken.']],
            ['speaker' => ['Host B'], 'text' => 'Spoken by the default speaker.'],
            'a bare string instead of a turn object',
            ['speaker' => 'Host B', 'text' => 'A regular turn.'],
        ]];
        $speech = $this->speech();
        $jobs   = $this->jobs();

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new NullLogger(), $completion, $speech, $this->stitcher(), $this->storage(), new WebVttBuilder());

        self::assertTrue($generator->generate($this->context(1, $personas)));
        self::assertCount(2, $speech->calls);

        $script        = (string) $jobs->updates[100]['script_text'];
        $firstSpeaker  = $personas === [] ? 'Host A' : $personas[0]->name;
        $secondSpeaker = $personas === [] ? 'Host B' : $personas[0]->name;
        self::assertSame(
            $firstSpeaker . ": Spoken by the default speaker.\n" . $secondSpeaker . ': A regular turn.',
            $script,
        );
        self::assertStringNotContainsString('Array', $script);
    }

    /**
     * Both dialogue shapes name this extension and the podcast step, so nr-llm
     * Analytics can attribute the cost instead of listing it as "Unattributed".
     *
     * @param list<Persona> $personas
     */
    #[DataProvider('dialogueShapes')]
    public function testScriptCallNamesThisExtensionAndThePodcastOperation(array $personas): void
    {
        $completion = $this->completion();
        $generator  = new PodcastGenerator(
            $this->jobs(),
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context(1, $personas)));

        $options = $completion->completeJsonCalls[0]['options'];
        self::assertInstanceOf(ChatOptions::class, $options);
        self::assertSame('nr_repurpose', $options->getCallerSourceExtension());
        self::assertSame(CallerSource::GENERATE_PODCAST, $options->getCallerSourceOperation());
        // The wither returns a copy — the budget guard must survive it.
        self::assertSame(3, $options->getBeUserUid());
        self::assertSame('main', $options->getSite());
    }

    /**
     * @return array<string, array{list<Persona>}>
     */
    public static function dialogueShapes(): array
    {
        return [
            'two-host' => [[]],
            'persona'  => [[new Persona('Anna', 'Curious analyst.', 'fable')]],
        ];
    }

    public function testPersonaNamesWithQuotesAreJsonEscapedInTheSpeakerConstraint(): void
    {
        $personas = [
            new Persona('Jo "The Quant" Lee', 'Numbers person.', 'fable'),
            new Persona('Back\\slash', 'Edge-case fan.'),
        ];
        $completion = $this->completion([
            ['speaker' => 'Jo "The Quant" Lee', 'text' => 'Numbers first.'],
        ]);

        $generator = new PodcastGenerator(
            $this->jobs(),
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context(1, $personas)));

        // Each name is JSON-encoded, so quotes/backslashes cannot malform the shape constraint.
        self::assertStringContainsString(
            '{"turns":[{"speaker":"Jo \"The Quant\" Lee"|"Back\\\\slash","text":"..."}]}',
            (string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt(),
        );
    }

    public function testWithoutPersonasDialogueKeepsTheTwoHostShape(): void
    {
        $completion = $this->completion();
        $jobs       = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context()));
        self::assertStringNotContainsString('Hosts:', $completion->completeJsonCalls[0]['prompt']);
        self::assertStringContainsString('"speaker":"Host A"|"Host B"', (string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt());

        $metadata = json_decode((string) $jobs->updates[100]['metadata'], true);
        self::assertSame(['nova', 'onyx'], $metadata['voices']);
        self::assertArrayNotHasKey('personas', $metadata);
    }

    public function testRecordsDialoguePromptsTtsModelAndVoiceMapInMetadata(): void
    {
        $completion = $this->completion();
        $jobs       = $this->jobs();

        $generator = new PodcastGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $completion,
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->generate($this->context()));

        $metadata = json_decode((string) $jobs->updates[100]['metadata'], true);
        $prompts  = $metadata['prompts'];
        // The exact LLM call, verbatim and complete.
        self::assertSame($completion->completeJsonCalls[0]['prompt'], $prompts['user']);
        self::assertSame((string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt(), $prompts['system']);
        // Both surfaces carry whatever model the synthesizer resolves (here: the stub's),
        // so a registry-switched model shows up in the artifact metadata, not a hardcoded id.
        self::assertSame('stub-tts-model', $metadata['ttsModel']);
        self::assertSame('stub-tts-model', $prompts['ttsModel']);
        self::assertSame(['Host A' => 'nova', 'Host B' => 'onyx'], $prompts['voices']);
    }

    public function testTheMp3AndTheSubtitlesAreStoredAiLabelledAndTheMetadataSaysSo(): void
    {
        $jobs    = $this->jobs();
        $storage = $this->storage();
        $base    = $this->context();
        $ctx     = new GenerationContext($base->job, $base->document, $base->brief, $base->theme, $base->beUser, $base->snippets, grants: $base->grants, aiLabel: new AiLabelSettings('nr_repurpose 9.9.9'));

        $generator = new PodcastGenerator($jobs, $this->allowingBudget(), new NullLogger(), $this->completion(), $this->speech(), $this->stitcher(), $storage, new WebVttBuilder());

        self::assertTrue($generator->generate($ctx));

        $expected = new AiProvenance('nr_repurpose 9.9.9', DigitalSourceType::TrainedAlgorithmicMedia, ['tts' => 'stub-tts-model']);
        self::assertEquals(['podcast.mp3' => $expected, 'podcast.vtt' => $expected], $storage->provenanceByName);

        $metadata = json_decode((string) $jobs->updates[100]['metadata'], true);
        self::assertSame($expected->toArray(), $metadata['aiLabel']);
    }

    public function testReportsScriptVoicingAndStitchingProgressSteps(): void
    {
        $progressJobs = new StatusRecordingJobRepository();
        $generator    = new PodcastGenerator(
            $this->jobs(),
            $this->allowingBudget(),
            new NullLogger(),
            $this->completion(),
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );
        $ctx = $this->context()->withProgress(new JobProgress($progressJobs, 7, 30.0, 100.0));

        self::assertTrue($generator->generate($ctx));
        self::assertSame([
            'Podcast: writing script',
            'Podcast: voicing segment 1/3',
            'Podcast: voicing segment 2/3',
            'Podcast: voicing segment 3/3',
            'Podcast: stitching audio',
        ], $progressJobs->steps());

        // Progress only ever moves forward within the generator's band.
        $progresses = $progressJobs->progresses();
        $sorted     = $progresses;
        sort($sorted);
        self::assertSame($sorted, $progresses);
        self::assertGreaterThanOrEqual(30, min($progresses));
        self::assertLessThanOrEqual(100, max($progresses));
    }

    public function testSupportsReadsWantPodcastFlag(): void
    {
        $generator = new PodcastGenerator(
            $this->jobs(),
            $this->allowingBudget(),
            new NullLogger(),
            $this->completion(),
            $this->speech(),
            $this->stitcher(),
            $this->storage(),
            new WebVttBuilder(),
        );

        self::assertTrue($generator->supports($this->context(1)));
        self::assertFalse($generator->supports($this->context(0)));
    }

    private function podcastGenerator(FakeTextCompletion $completion): PodcastGenerator
    {
        return new PodcastGenerator($this->jobs(), $this->allowingBudget(), new NullLogger(), $completion, $this->speech(), $this->stitcher(), $this->storage(), new WebVttBuilder());
    }

    public function testAnInstructionPayloadStaysInsideTheSourceBlock(): void
    {
        $completion = $this->completion();
        $this->podcastGenerator($completion)->generate($this->context(summary: self::INSTRUCTION_PAYLOAD));

        $call = $completion->completeJsonCalls[0];
        self::assertInstructionPayloadContained((string) $call['options']?->getSystemPrompt(), $call['prompt']);
    }

    public function testAnInstructionPayloadStaysInsideTheSourceBlockInPersonaMode(): void
    {
        $completion = $this->completion([['speaker' => 'Anna', 'text' => 'Hello.']]);
        $this->podcastGenerator($completion)->generate($this->context(1, [new Persona('Anna', 'Curious analyst.')], summary: self::INSTRUCTION_PAYLOAD));

        $call = $completion->completeJsonCalls[0];
        self::assertInstructionPayloadContained((string) $call['options']?->getSystemPrompt(), $call['prompt']);
    }

    public function testASpoofedSourceTagIsNeutralised(): void
    {
        $completion = $this->completion();
        $this->podcastGenerator($completion)->generate($this->context(summary: self::SPOOF_PAYLOAD));

        $call = $completion->completeJsonCalls[0];
        self::assertSpoofNeutralised((string) $call['options']?->getSystemPrompt(), $call['prompt']);
    }

    /**
     * A takeover in a TTS turn is no TTS failure (#238): the turn is not tried again, the run
     * stops with the lost claim, and nothing is logged as a failure.
     */
    public function testALostClaimInATtsTurnStopsThePodcastWithoutAFailureLog(): void
    {
        $speech = new class implements SpeechSynthesizerInterface {
            public int $calls = 0;

            public function isAvailable(): bool
            {
                return true;
            }

            public function getModel(): string
            {
                return 'stub-tts-model';
            }

            public function synthesizeToFile(string $text, string $voice, string $outputPath): void
            {
                ++$this->calls;

                throw new RunOwnershipLostException('Another run holds job 7 now', 1795000001);
            }
        };
        $logger    = new RecordingLogger();
        $generator = new PodcastGenerator($this->jobs(), $this->allowingBudget(), $logger, $this->completion(), $speech, $this->stitcher(), $this->storage(), new WebVttBuilder());

        try {
            $generator->generate($this->context());
            self::fail('The lost claim must stop the podcast');
        } catch (RunOwnershipLostException) {
            // Expected.
        }

        self::assertSame(1, $speech->calls, 'no second attempt for a lost run');
        self::assertSame([], array_values(array_filter($logger->records, static fn (array $r): bool => in_array($r['level'], ['warning', 'error', 'critical'], true))));
    }
}
