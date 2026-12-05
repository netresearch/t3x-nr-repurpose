<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Unit\Generator;

use Netresearch\NrLlm\Domain\DTO\BudgetCheckResult;
use Netresearch\NrLlm\Service\BudgetServiceInterface;
use Netresearch\NrLlm\Service\Decision\DecisionRequest;
use Netresearch\NrLlm\Service\Decision\DecisionResult;
use Netresearch\NrLlm\Service\Decision\DecisionServiceInterface;
use Netresearch\NrLlm\Service\Option\ChatOptions;
use Netresearch\NrLlm\Testing\FakeBudgetService;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactStatus;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactType;
use Netresearch\NrRepurpose\Domain\Enum\StorySlideRole;
use Netresearch\NrRepurpose\Domain\ValueObject\AiLabelSettings;
use Netresearch\NrRepurpose\Domain\ValueObject\CapabilityGrants;
use Netresearch\NrRepurpose\Domain\ValueObject\ContentBrief;
use Netresearch\NrRepurpose\Domain\ValueObject\ResolvedPromptSnippets;
use Netresearch\NrRepurpose\Domain\ValueObject\SourceDocument;
use Netresearch\NrRepurpose\Exception\ArtifactWriteFailedException;
use Netresearch\NrRepurpose\Exception\RunOwnershipLostException;
use Netresearch\NrRepurpose\Generator\Image\ImageGeneratorInterface;
use Netresearch\NrRepurpose\Generator\StoryGenerator;
use Netresearch\NrRepurpose\Generator\Support\StorySlide;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Pipeline\GenerationContext;
use Netresearch\NrRepurpose\Pipeline\JobProgress;
use Netresearch\NrRepurpose\Provenance\AiProvenance;
use Netresearch\NrRepurpose\Provenance\DigitalSourceType;
use Netresearch\NrRepurpose\Rendering\HtmlToImageRendererInterface;
use Netresearch\NrRepurpose\Rendering\ImageCompositorInterface;
use Netresearch\NrRepurpose\Rendering\RenderingException;
use Netresearch\NrRepurpose\Rendering\SlideshowRendererInterface;
use Netresearch\NrRepurpose\Resource\JobFileStorage;
use Netresearch\NrRepurpose\Service\CallerSource;
use Netresearch\NrRepurpose\Service\TextCompletionInterface;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\FakeTextCompletion;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\JobSnapshots;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\PromptBoundaryAssertions;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\RecordingLogger;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\SourceReviewFixture;
use Netresearch\NrRepurpose\Tests\Unit\Fixture\StatusRecordingJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Core\View\ViewInterface;

final class StoryGeneratorTest extends TestCase
{
    use PromptBoundaryAssertions;

    private const array THREE_SLIDES = ['slides' => [
        ['role' => 'cover', 'headline' => 'Big News', 'subline' => 'Details inside'],
        ['role' => 'point', 'headline' => 'Point one', 'subline' => 'It matters'],
        ['role' => 'outro', 'headline' => 'Takeaway', 'subline' => 'Source: example.com'],
    ]];

    /** @param list<string> $keyPoints */
    private function context(bool $wantStory = true, array $keyPoints = ['Point'], ResolvedPromptSnippets $snippets = new ResolvedPromptSnippets(), ?CapabilityGrants $grants = null, string $summary = 'A crisp summary.', AiLabelSettings $aiLabel = new AiLabelSettings(), bool $wantVideo = false, string $theme = 'lufox'): GenerationContext
    {
        $document = new SourceDocument('Report', 'text', 'https://example.com/', 0, 'en');
        $brief    = new ContentBrief('Report', $summary, $keyPoints, [], 'All', 'en');

        return new GenerationContext(JobSnapshots::of(['uid' => 21, 'theme' => $theme, 'be_user' => 5, 'want_story' => $wantStory ? 1 : 0, 'want_video' => $wantVideo ? 1 : 0, 'source_type' => 'page', 'site' => 'main']), $document, $brief, $theme, 5, $snippets, grants: $grants ?? CapabilityGrants::all(), aiLabel: $aiLabel);
    }

    /** @param array<mixed>|Throwable $completionResult */
    private function generator(
        array|Throwable $completionResult,
        HtmlToImageRendererInterface $renderer,
        ImageGeneratorInterface $imageGenerator,
        JobProcessingRepository $jobs,
        BudgetServiceInterface $budget,
        ImageCompositorInterface $compositor,
        ?TextCompletionInterface $completion = null,
        ?SlideshowRendererInterface $slideshow = null,
        ?JobFileStorage $storage = null,
        ?LoggerInterface $logger = null,
    ): StoryGenerator {
        $completion ??= $this->completion($completionResult);

        return new class ($jobs, $budget, $completion, $renderer, $compositor, $imageGenerator, $storage ?? $this->storage(), $this->createStub(ViewFactoryInterface::class), $slideshow, $logger ?? new NullLogger()) extends StoryGenerator {
            public function __construct(
                JobProcessingRepository $jobs,
                BudgetServiceInterface $budget,
                TextCompletionInterface $completion,
                HtmlToImageRendererInterface $renderer,
                ImageCompositorInterface $compositor,
                ImageGeneratorInterface $imageGenerator,
                JobFileStorage $storage,
                ViewFactoryInterface $viewFactory,
                ?SlideshowRendererInterface $slideshow,
                LoggerInterface $logger,
            ) {
                parent::__construct(
                    $jobs,
                    $budget,
                    $logger,
                    $completion,
                    $renderer,
                    $compositor,
                    $imageGenerator,
                    $storage,
                    $viewFactory,
                    $slideshow,
                );
            }

            protected function renderSlideHtml(GenerationContext $ctx, StorySlide $slide, int $index, int $total, bool $transparent): string
            {
                return sprintf('<html><body>SLIDE %d/%d %s | %s | %s</body></html>', $index, $total, $slide->role->value, $slide->headline, $slide->subline);
            }
        };
    }

    /** The storage double the last generator() call was built with. */
    private ?JobFileStorage $lastStorage = null;

    private function storage(): JobFileStorage
    {
        return $this->lastStorage = new class ($this->createStub(ResourceStorage::class)) extends JobFileStorage {
            private int $uid = 0;

            public function __construct(private readonly ResourceStorage $falStorage) {}

            /** @var array<string, ?AiProvenance> file name => provenance passed to store() */
            public array $provenanceByName = [];

            /** @var array<string, ?string> file name => alt text passed to store() */
            public array $alternativeByName = [];

            public function store(string $content, string $fileName, ?AiProvenance $provenance = null, ?string $alternative = null): File
            {
                $this->provenanceByName[$fileName]  = $provenance;
                $this->alternativeByName[$fileName] = $alternative;
                ++$this->uid;

                return new File(['uid' => $this->uid], $this->falStorage);
            }
        };
    }

    /**
     * The alt text keeps an alt-text generator such as EXT:ai_filemetadata from sending
     * the slide to a vision model (JobFileStorage, ApplyPendingFileMetadata).
     */
    public function testEverySlideIsStoredWithItsCopyAsAltText(): void
    {
        $response = ['slides' => [
            ['role' => 'cover', 'headline' => 'Big News', 'subline' => 'Details inside'],
            ['role' => 'outro', 'headline' => 'Takeaway', 'subline' => ''],
        ]];

        $generator = $this->generator($response, $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor());
        $storage   = $this->lastStorage;
        self::assertTrue($generator->generate($this->context()));

        self::assertSame(
            ['story-slide-1.png' => 'Big News – Details inside', 'story-slide-2.png' => 'Takeaway'],
            $storage?->alternativeByName,
        );
    }

    /** All slides come from one carousel answer, so each slide carries the hints on it. */
    public function testEverySlideCarriesTheGuardrailHintsOnTheCopy(): void
    {
        $jobs                       = $this->jobs();
        $hints                      = [['kind' => 'violation', 'message' => 'Breaks "No discounts"']];
        $completion                 = $this->completion(self::THREE_SLIDES);
        $completion->guardrailHints = $hints;

        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));
        foreach (['slide-1', 'slide-2', 'slide-3'] as $variant) {
            self::assertSame($hints, json_decode((string) $jobs->updates[$jobs->uidForVariant($variant)]['metadata'], true)['guardrailHints'] ?? null);
        }
    }

    public function testTheTruncatedSlideIsReviewedBeforeAnyBackgroundOrRendering(): void
    {
        $jobs      = $this->jobs();
        $renderer  = $this->renderer();
        $images    = $this->imageGenerator(true);
        $decisions = $this->createMock(DecisionServiceInterface::class);
        $decisions->expects(self::once())->method('evaluate')->willReturnCallback(
            static function (DecisionRequest $request) use ($renderer, $images): DecisionResult {
                self::assertSame(str_repeat('A', 60) . "\nOnly in the trial.", $request->subject->candidate);
                self::assertSame([], $renderer->outputs);
                self::assertSame(0, $images->calls);

                return SourceReviewFixture::result(false);
            },
        );
        $ctx       = SourceReviewFixture::attach($this->context(), $jobs, $decisions);
        $generator = $this->generator(
            ['slides' => [['role' => 'cover', 'headline' => str_repeat('A', 80), 'subline' => 'Only in the trial.']]],
            $renderer,
            $images,
            $jobs,
            $this->allowingBudget(),
            $this->compositor(),
        );

        self::assertFalse($generator->generate($ctx));
        self::assertSame([], $renderer->outputs);
        self::assertSame(0, $images->calls);
        $update = $jobs->updates[$jobs->uidForVariant('slide-1')];
        self::assertSame('source_review', $update['failure_reason']);
        self::assertSame('flagged', json_decode($update['source_review'], true)['status']);
        self::assertSame(['role' => 'cover', 'slideIndex' => 1, 'slideTotal' => 1], json_decode($update['metadata'], true));
    }

    /** @return array<string, array{bool}> */
    public static function videoSubsetVerdicts(): array
    {
        return ['supported subset' => [true], 'lost qualification' => [false]];
    }

    #[DataProvider('videoSubsetVerdicts')]
    public function testVideoReviewsOnlyTheSlidesThatActuallyRenderedBeforeEncoding(bool $subsetPasses): void
    {
        $jobs      = $this->jobs();
        $slideshow = $this->slideshow();
        $renderer  = $this->createMock(HtmlToImageRendererInterface::class);
        $renderer->expects(self::exactly(3))->method('render')->willReturnCallback(
            static function (string $html): string {
                if (str_contains($html, 'Point one')) {
                    throw new RenderingException('middle slide could not render');
                }

                $path = sys_get_temp_dir() . '/story_review_' . bin2hex(random_bytes(4)) . '.png';
                file_put_contents($path, 'PNG');

                return $path;
            },
        );
        $candidates = [];
        $decisions  = $this->createMock(DecisionServiceInterface::class);
        $decisions->expects(self::exactly(4))->method('evaluate')->willReturnCallback(
            static function (DecisionRequest $request) use (&$candidates, $slideshow, $subsetPasses): DecisionResult {
                self::assertSame([], $slideshow->calls);
                $candidates[] = $request->subject->candidate;

                return SourceReviewFixture::result(count($candidates) <= 3 || $subsetPasses);
            },
        );
        $ctx       = SourceReviewFixture::attach($this->context(wantVideo: true), $jobs, $decisions);
        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($ctx));
        self::assertCount(4, $candidates);
        self::assertSame("Big News\nDetails inside\n\nTakeaway\nSource: example.com", $candidates[3]);
        self::assertStringNotContainsString('Point one', $candidates[3]);
        $update = $jobs->updates[$jobs->uidForVariant('default')];
        $review = json_decode($update['source_review'], true);
        self::assertSame($candidates[3], $update['script_text']);
        self::assertSame(hash('sha256', $candidates[3]), $review['candidateHash']);
        self::assertSame($subsetPasses ? 'passed' : 'flagged', $review['status']);
        self::assertCount($subsetPasses ? 1 : 0, $slideshow->calls);
        if ($subsetPasses) {
            self::assertCount(2, $slideshow->calls[0]['images']);
        }
    }

    public function testCreatesOneArtifactPerSlideWithRoleIndexAndTotalMetadata(): void
    {
        $renderer = $this->renderer();
        $jobs     = $this->jobs();

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame(
            [['story', 'slide-1'], ['story', 'slide-2'], ['story', 'slide-3']],
            $jobs->inserted,
        );
        self::assertSame([1080, 1080, 1080], $renderer->widths);
        self::assertSame([1920, 1920, 1920], $renderer->heights);
        self::assertSame([false, false, false], $renderer->transparents);

        $roles = ['cover', 'point', 'outro'];
        foreach (['slide-1', 'slide-2', 'slide-3'] as $i => $variant) {
            $update = $jobs->updates[$jobs->uidForVariant($variant)];
            self::assertSame('done', $update['status']);
            self::assertGreaterThan(0, (int) $update['file_uid']);
            $metadata = json_decode((string) $update['metadata'], true);
            self::assertSame($roles[$i], $metadata['role']);
            self::assertSame($i + 1, $metadata['slideIndex']);
            self::assertSame(3, $metadata['slideTotal']);
            self::assertSame('flat', $metadata['background']);
        }
    }

    public function testWithTheVideoOptionTheSlidesBecomeOneLabelledMp4(): void
    {
        $renderer  = $this->renderer();
        $jobs      = $this->jobs();
        $slideshow = $this->slideshow();

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($this->context(wantVideo: true)));

        self::assertSame(['story', 'story', 'story', 'video'], array_column($jobs->inserted, 0));
        self::assertCount(1, $slideshow->calls);
        self::assertCount(3, $slideshow->calls[0]['images']);
        self::assertSame([1080, 1920, StoryGenerator::VIDEO_SECONDS_PER_SLIDE], [$slideshow->calls[0]['width'], $slideshow->calls[0]['height'], $slideshow->calls[0]['seconds']]);
        self::assertSame('true', $slideshow->calls[0]['metadata']['AIGenerated']);
        self::assertSame(DigitalSourceType::CompositeWithTrainedAlgorithmicMedia->value, $slideshow->calls[0]['metadata']['DigitalSourceType']);
        self::assertStringStartsWith('AI-generated with', $slideshow->calls[0]['metadata']['comment']);

        $update = $jobs->updates[$jobs->uidForVariant('default')];
        self::assertSame('done', $update['status']);
        self::assertGreaterThan(0, (int) $update['file_uid']);
        self::assertSame(3, json_decode((string) $update['metadata'], true)['slides']);
        self::assertSame(
            DigitalSourceType::CompositeWithTrainedAlgorithmicMedia,
            $this->lastStorage?->provenanceByName['story-video.mp4']?->sourceType,
        );
    }

    public function testWithoutTheVideoOptionNoVideoIsRendered(): void
    {
        $jobs      = $this->jobs();
        $slideshow = $this->slideshow();

        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($this->context()));
        self::assertSame([], $slideshow->calls);
        self::assertNotContains('video', array_column($jobs->inserted, 0));
    }

    public function testAFailedVideoFailsOnlyTheVideoRow(): void
    {
        $jobs      = $this->jobs();
        $slideshow = $this->slideshow(fail: true);

        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($this->context(wantVideo: true)));
        $update = $jobs->updates[$jobs->uidForVariant('default')];
        self::assertSame('failed', $update['status']);
        self::assertSame('Story video error: ffmpeg slideshow failed (exit 1): boom', $update['error_message']);
        self::assertSame('done', $jobs->updates[$jobs->uidForVariant('slide-1')]['status']);
    }

    /**
     * A slideshow renderer that records its calls and writes a placeholder, or fails.
     */
    private function slideshow(bool $fail = false): SlideshowRendererInterface
    {
        return new class ($fail) implements SlideshowRendererInterface {
            /** @var list<array{images: list<string>, width: int, height: int, seconds: float, metadata: array<string, string>}> */
            public array $calls = [];

            public function __construct(private readonly bool $fail) {}

            /** @var list<string> slide images that did not exist when render() was called */
            public array $missingImages = [];

            public function render(array $imagePaths, int $width, int $height, float $secondsPerImage, array $metadata): string
            {
                $this->calls[]       = ['images' => $imagePaths, 'width' => $width, 'height' => $height, 'seconds' => $secondsPerImage, 'metadata' => $metadata];
                $this->missingImages = [...$this->missingImages, ...array_values(array_filter($imagePaths, static fn (string $path): bool => !is_file($path)))];
                if ($this->fail) {
                    throw RenderingException::because('ffmpeg slideshow failed (exit 1): boom', 1749400402);
                }

                $out = sys_get_temp_dir() . '/nrrepurpose_video_' . bin2hex(random_bytes(4)) . '.mp4';
                file_put_contents($out, 'mp4');

                return $out;
            }
        };
    }

    public function testGeneratesSharedKiBackgroundOnceAndCompositesEverySlide(): void
    {
        $renderer       = $this->renderer();
        $compositor     = $this->compositor();
        $imageGenerator = $this->imageGenerator(true);
        $jobs           = $this->jobs();
        $budget         = $this->allowingBudget();

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $imageGenerator, $jobs, $budget, $compositor);

        self::assertTrue($generator->generate($this->context()));
        self::assertSame(1, $imageGenerator->calls);
        self::assertSame(3, $compositor->overlayCalls);
        self::assertSame([true, true, true], $renderer->transparents);
        self::assertSame([0.05], array_column($budget->checkCalls, 'plannedCost'));
        foreach ($jobs->updates as $update) {
            $metadata = json_decode((string) $update['metadata'], true);
            self::assertSame('ki', $metadata['background']);
        }
    }

    public function testEverySlideIsStoredAiLabelledAsAComposite(): void
    {
        foreach ([true => ['image' => 'stub-image-model'], false => []] as $withBackground => $models) {
            $jobs   = $this->jobs();
            $budget = $withBackground ? $this->allowingBudget() : $this->denyingBudget();

            $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(true), $jobs, $budget, $this->compositor());
            $storage   = $this->lastStorage;
            self::assertTrue($generator->generate($this->context(aiLabel: new AiLabelSettings('nr_repurpose 9.9.9'))));

            $expected = new AiProvenance('nr_repurpose 9.9.9', DigitalSourceType::CompositeWithTrainedAlgorithmicMedia, $models);
            self::assertEquals(
                ['story-slide-1.png' => $expected, 'story-slide-2.png' => $expected, 'story-slide-3.png' => $expected],
                $storage->provenanceByName,
            );
            foreach ($jobs->updates as $update) {
                self::assertSame($expected->toArray(), json_decode((string) $update['metadata'], true)['aiLabel']);
            }
        }
    }

    public function testTheVisibleLabelSettingReachesTheSlideTemplate(): void
    {
        $subject = new class extends StoryGenerator {
            /** @var list<array<string, mixed>> */
            public array $renderedVariables = [];

            public function __construct()
            {
                // No dependencies: only renderSlideHtml() and the template seam run.
            }

            public function exposeRenderSlideHtml(GenerationContext $ctx): string
            {
                return $this->renderSlideHtml($ctx, new StorySlide(StorySlideRole::Cover, 'Headline', 'Subline'), 1, 3, false);
            }

            protected function renderTemplate(string $area, string $theme, array $variables): string
            {
                $this->renderedVariables[] = $variables;

                return '';
            }
        };

        $subject->exposeRenderSlideHtml($this->context(aiLabel: new AiLabelSettings(imageLabel: 'KI-generiert')));
        $subject->exposeRenderSlideHtml($this->context());

        self::assertSame(['KI-generiert', null], array_column($subject->renderedVariables, 'aiLabel'));
        // The template compares {role} with the string 'cover', so it must get the value, not the enum.
        self::assertSame(['cover', 'cover'], array_column($subject->renderedVariables, 'role'));
    }

    public function testSlidesAreRenderedThroughTheInjectedViewFactory(): void
    {
        $view = $this->createStub(ViewInterface::class);
        $view->method('assignMultiple')->willReturnSelf();
        $view->method('render')->willReturn('<html>rendered slide</html>');
        $viewFactory = $this->createMock(ViewFactoryInterface::class);
        $viewFactory->expects(self::exactly(3))->method('create')->willReturn($view);
        $jobs = $this->jobs();

        $generator = new StoryGenerator(
            $jobs,
            $this->allowingBudget(),
            new NullLogger(),
            $this->completion(self::THREE_SLIDES),
            $this->renderer(),
            $this->compositor(),
            $this->imageGenerator(false),
            $this->storage(),
            $viewFactory,
        );

        self::assertTrue($generator->generate($this->context()));
        self::assertSame('<html>rendered slide</html>', $jobs->updates[$jobs->uidForVariant('slide-1')]['source_html']);
    }

    public function testOverBudgetFallsBackToFlatSlides(): void
    {
        $renderer       = $this->renderer();
        $imageGenerator = $this->imageGenerator(true);
        $jobs           = $this->jobs();

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $imageGenerator, $jobs, $this->denyingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame(0, $imageGenerator->calls);
        self::assertSame([false, false, false], $renderer->transparents);
        foreach ($jobs->updates as $update) {
            self::assertSame('done', $update['status']);
        }
    }

    public function testWithoutTheVisionGrantSlidesAreFlatAndNoImageIsGenerated(): void
    {
        $renderer       = $this->renderer();
        $imageGenerator = $this->imageGenerator(true);
        $jobs           = $this->jobs();

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $imageGenerator, $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context(grants: new CapabilityGrants(audio: true, vision: false))));
        self::assertSame(0, $imageGenerator->calls);
        self::assertSame([false, false, false], $renderer->transparents);
        foreach ($jobs->updates as $update) {
            self::assertSame('done', $update['status']);
        }
    }

    public function testBackgroundGenerationErrorFallsBackToFlatSlides(): void
    {
        $renderer       = $this->renderer();
        $jobs           = $this->jobs();
        $imageGenerator = new class implements ImageGeneratorInterface {
            public function isAvailable(): bool
            {
                return true;
            }

            public function getModel(): string
            {
                return 'stub-image-model';
            }

            public string $promptPreamble = '';

            public function getPromptPreamble(): string
            {
                return $this->promptPreamble;
            }

            public function generateToFile(string $prompt, string $size, string $outputPath): void
            {
                throw new RenderingException('image service exploded');
            }
        };

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $imageGenerator, $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame([false, false, false], $renderer->transparents);
        foreach ($jobs->updates as $update) {
            self::assertSame('done', $update['status']);
        }
    }

    /** @return iterable<string, array{bool}> whether a RenderingException wraps the lost claim */
    public static function lostClaimShapes(): iterable
    {
        yield 'thrown as it is' => [false];
        yield 'below a RenderingException' => [true];
    }

    /**
     * A lost claim in the background call, also below a wrapper, is no failed background: the
     * run stops, renders no flat slide and logs no fallback (#238).
     */
    #[DataProvider('lostClaimShapes')]
    public function testALostClaimInTheBackgroundCallStopsTheRun(bool $wrap): void
    {
        $lost           = new RunOwnershipLostException('Another run holds job 7 now', 1795000001);
        $renderer       = $this->renderer();
        $logger         = new RecordingLogger();
        $imageGenerator = new readonly class ($wrap ? RenderingException::because('Image generation failed', 1749400520, $lost) : $lost) implements ImageGeneratorInterface {
            public function __construct(private Throwable $failure) {}

            public function isAvailable(): bool
            {
                return true;
            }

            public function getModel(): string
            {
                return 'stub-image-model';
            }

            public function getPromptPreamble(): string
            {
                return '';
            }

            public function generateToFile(string $prompt, string $size, string $outputPath): void
            {
                throw $this->failure;
            }
        };

        try {
            $this->generator(self::THREE_SLIDES, $renderer, $imageGenerator, $this->jobs(), $this->allowingBudget(), $this->compositor(), logger: $logger)->generate($this->context());
            self::fail('A lost claim must stop the run');
        } catch (RunOwnershipLostException $e) {
            self::assertSame($lost, $e);
        }

        self::assertSame([], $renderer->outputs);
        self::assertNotContains('Story background generation failed, falling back to flat slides', array_column($logger->records, 'message'));
    }

    public function testSkipsMalformedAndEmptySlideEntriesAndNormalizesUnknownRoles(): void
    {
        $jobs     = $this->jobs();
        $response = ['slides' => [
            ['role' => 'cover', 'headline' => 'Valid one', 'subline' => 'Sub'],
            ['role' => 'point', 'headline' => '   ', 'subline' => 'Headline empty -> skipped'],
            'not-an-object',
            ['role' => 'epilogue', 'headline' => 'Valid two'],
        ]];

        $generator = $this->generator($response, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame([['story', 'slide-1'], ['story', 'slide-2']], $jobs->inserted);
        $metadata = json_decode((string) $jobs->updates[$jobs->uidForVariant('slide-2')]['metadata'], true);
        self::assertSame('point', $metadata['role']);   // unknown role degrades to "point"
        self::assertSame(2, $metadata['slideTotal']);
    }

    public function testCapsCarouselAtSixSlides(): void
    {
        $jobs   = $this->jobs();
        $slides = [];
        for ($i = 1; $i <= 8; ++$i) {
            $slides[] = ['role' => 'point', 'headline' => 'Slide ' . $i, 'subline' => ''];
        }

        $generator = $this->generator(['slides' => $slides], $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertCount(6, $jobs->inserted);
        self::assertSame(['story', 'slide-6'], $jobs->inserted[5]);
        $metadata = json_decode((string) $jobs->updates[$jobs->uidForVariant('slide-6')]['metadata'], true);
        self::assertSame(6, $metadata['slideTotal']);
    }

    public function testZeroUsableSlidesFailsSingleStoryArtifact(): void
    {
        $jobs = $this->jobs();

        $generator = $this->generator(['slides' => [['headline' => '']]], $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor());

        self::assertFalse($generator->generate($this->context()));
        self::assertSame([['story', 'default']], $jobs->inserted);
        $update = $jobs->updates[$jobs->uidForVariant('default')];
        self::assertSame('failed', $update['status']);
        self::assertStringContainsString('no usable slides', (string) $update['error_message']);
    }

    /**
     * The row's error_message is shown to every module user; the text model's own message
     * (provider detail, request data) goes to the server log only.
     */
    public function testCompletionFailureFailsSingleStoryArtifact(): void
    {
        $jobs   = $this->jobs();
        $logger = new RecordingLogger();
        $cause  = new RuntimeException('LLM down: https://api.example.test/v1 key sk-secret');

        $generator = $this->generator($cause, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), logger: $logger);

        self::assertFalse($generator->generate($this->context()));
        self::assertSame([['story', 'default']], $jobs->inserted);
        $update = $jobs->updates[$jobs->uidForVariant('default')];
        self::assertSame('failed', $update['status']);
        self::assertSame('Story generation failed', $update['error_message']);
        self::assertContains($cause, array_map(static fn (array $record): mixed => $record['context']['exception'] ?? null, $logger->records));
    }

    /**
     * A failed step whose exception is not this extension's own (a FAL or database error)
     * gets a fixed text too; its message can carry paths and SQL.
     */
    public function testAForeignExceptionOnAFailedVideoStaysInTheLog(): void
    {
        $jobs    = $this->jobs();
        $logger  = new RecordingLogger();
        $storage = new class ($this->createStub(ResourceStorage::class)) extends JobFileStorage {
            public function __construct(private readonly ResourceStorage $falStorage) {}

            public function store(string $content, string $fileName, ?AiProvenance $provenance = null, ?string $alternative = null): File
            {
                if ($fileName === 'story-video.mp4') {
                    throw new ArtifactWriteFailedException('Could not write /var/www/html/fileadmin/_temp_/x.mp4');
                }

                return new File(['uid' => 1], $this->falStorage);
            }
        };

        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), slideshow: $this->slideshow(), storage: $storage, logger: $logger);

        self::assertTrue($generator->generate($this->context(wantVideo: true)));
        self::assertSame('Story video failed', $jobs->updates[$jobs->uidForVariant('default')]['error_message']);
        self::assertStringContainsString('/var/www/html', implode("\n", array_map(
            static fn (array $record): string => ($record['context']['exception'] ?? null) instanceof Throwable ? $record['context']['exception']->getMessage() : '',
            $logger->records,
        )));
    }

    /** The same for one slide: a FAL error with its path fails the slide with a fixed text. */
    public function testAForeignExceptionOnAFailedSlideStaysInTheLog(): void
    {
        $jobs    = $this->jobs();
        $logger  = new RecordingLogger();
        $cause   = new RuntimeException('Could not write /var/www/html/fileadmin/_temp_/story-slide-2.png');
        $storage = new class ($this->createStub(ResourceStorage::class), $cause) extends JobFileStorage {
            public function __construct(private readonly ResourceStorage $falStorage, private readonly RuntimeException $cause) {}

            public function store(string $content, string $fileName, ?AiProvenance $provenance = null, ?string $alternative = null): File
            {
                if ($fileName === 'story-slide-2.png') {
                    throw $this->cause;
                }

                return new File(['uid' => 1], $this->falStorage);
            }
        };

        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), storage: $storage, logger: $logger);

        self::assertTrue($generator->generate($this->context()));
        self::assertSame('Story slide 2/3 failed', $jobs->updates[$jobs->uidForVariant('slide-2')]['error_message']);
        self::assertContains($cause, array_map(static fn (array $record): mixed => $record['context']['exception'] ?? null, $logger->records));
    }

    /**
     * A slide whose row is gone by its final write is not produced (#238): its sibling still is,
     * and a story whose every slide row is gone counts as failed.
     */
    public function testASlideWhoseRowIsGoneIsNotCountedAsProduced(): void
    {
        $response = ['slides' => [
            ['role' => 'cover', 'headline' => 'Big News', 'subline' => 'Details inside'],
            ['role' => 'outro', 'headline' => 'Takeaway', 'subline' => ''],
        ]];

        $jobs                   = $this->jobs();
        $jobs->goneAtFinalWrite = ['slide-1'];
        self::assertTrue($this->generator($response, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor())->generate($this->context()));
        self::assertNotSame('done', $jobs->updates[$jobs->uidForVariant('slide-1')]['status'] ?? null);
        self::assertSame('done', $jobs->updates[$jobs->uidForVariant('slide-2')]['status'] ?? null);

        $jobs                   = $this->jobs();
        $jobs->goneAtFinalWrite = ['slide-1', 'slide-2'];
        self::assertFalse($this->generator($response, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor())->generate($this->context()));
    }

    /** A slide whose final write finds the job lost removes its PNG before the run stops (#238). */
    public function testASlideLostAtItsFinalWriteLeavesNoRenderedFile(): void
    {
        $response = ['slides' => [
            ['role' => 'cover', 'headline' => 'Big News', 'subline' => 'Details inside'],
            ['role' => 'outro', 'headline' => 'Takeaway', 'subline' => ''],
        ]];
        $jobs                   = $this->jobs();
        $jobs->lostAtFinalWrite = ['slide-1'];

        $renderer = $this->renderer();

        try {
            $this->generator($response, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor())->generate($this->context());
            self::fail('A lost claim must stop the run');
        } catch (RunOwnershipLostException) {
            self::assertCount(1, $renderer->outputs);
            $this->assertAllGone($renderer->outputs);
        }
    }

    /** A slide row gone before its review is skipped with a line that names the slide (#238). */
    public function testASlideRowGoneBeforeItsReviewIsLoggedAsASkippedSlide(): void
    {
        $response = ['slides' => [
            ['role' => 'cover', 'headline' => 'Big News', 'subline' => 'Details inside'],
            ['role' => 'outro', 'headline' => 'Takeaway', 'subline' => ''],
        ]];
        $jobs       = $this->jobs();
        $jobs->gone = ['slide-1'];

        $logger = new RecordingLogger();

        self::assertTrue($this->generator($response, $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), logger: $logger)->generate($this->context()));

        $messages = array_column($logger->records, 'message');
        self::assertContains('A story slide row is gone before its review; the slide is skipped', $messages);
        self::assertNotContains('The artifact row is gone; the format counts as failed', $messages);
    }

    public function testFailedSlideRenderDoesNotAbortSiblingSlides(): void
    {
        $jobs     = $this->jobs();
        $renderer = new class implements HtmlToImageRendererInterface {
            private int $call = 0;

            public function render(string $html, int $width, ?int $height, float $deviceScaleFactor = 1.0, bool $transparent = false): string
            {
                ++$this->call;
                if ($this->call === 2) {
                    throw new RenderingException('chromium crashed');
                }

                $path = sys_get_temp_dir() . '/story_' . bin2hex(random_bytes(4)) . '.png';
                file_put_contents($path, 'PNG');

                return $path;
            }
        };

        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor());

        self::assertTrue($generator->generate($this->context()));
        self::assertSame('done', $jobs->updates[$jobs->uidForVariant('slide-1')]['status']);
        self::assertSame('done', $jobs->updates[$jobs->uidForVariant('slide-3')]['status']);

        $failed = $jobs->updates[$jobs->uidForVariant('slide-2')];
        self::assertSame('failed', $failed['status']);
        self::assertStringContainsString('Story slide 2/3', (string) $failed['error_message']);
        // The failed row still carries its slide identity for the result view.
        $metadata = json_decode((string) $failed['metadata'], true);
        self::assertSame(2, $metadata['slideIndex']);
        self::assertSame(3, $metadata['slideTotal']);
    }

    public function testPromptAsksForTheCopyLimitsTheParserEnforces(): void
    {
        $completion = $this->completion(['slides' => [[
            'role'     => 'cover',
            'headline' => str_repeat('H', 80),
            'subline'  => str_repeat('s', 150),
        ]]]);
        $jobs      = $this->jobs();
        $generator = $this->generator([], $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));
        // The prompt asks the LLM for the same limits the parser enforces below.
        self::assertStringContainsString('Headline <=60 chars and subline <=110 chars', (string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt());

        $html = (string) $jobs->updates[$jobs->uidForVariant('slide-1')]['source_html'];
        self::assertStringContainsString(str_repeat('H', 60), $html);
        self::assertStringNotContainsString(str_repeat('H', 61), $html);
        self::assertStringContainsString(str_repeat('s', 110), $html);
        self::assertStringNotContainsString(str_repeat('s', 111), $html);
    }

    public function testPlannedCostScalesWithExpectedSlideCount(): void
    {
        // 1 key point -> cover + 1 point + outro = 3 slides planned.
        $completion = $this->completion(self::THREE_SLIDES);
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion);
        $generator->generate($this->context(true, ['Point']));
        self::assertEqualsWithDelta(0.03, $completion->completeJsonCalls[0]['options']?->getPlannedCost(), 1e-9);

        // 6 key points -> capped at 4 point slides -> 6 slides planned.
        $completion = $this->completion(self::THREE_SLIDES);
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion);
        $generator->generate($this->context(true, ['A', 'B', 'C', 'D', 'E', 'F']));
        self::assertEqualsWithDelta(0.06, $completion->completeJsonCalls[0]['options']?->getPlannedCost(), 1e-9);
    }

    /**
     * The copy call names this extension and its pipeline step, so nr-llm Analytics
     * can attribute the cost instead of listing it as "Unattributed".
     */
    public function testCopyCallNamesThisExtensionAndTheStoryOperation(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));

        $options = $completion->completeJsonCalls[0]['options'];
        self::assertInstanceOf(ChatOptions::class, $options);
        self::assertSame('nr_repurpose', $options->getCallerSourceExtension());
        self::assertSame(CallerSource::GENERATE_STORY, $options->getCallerSourceOperation());
        // The wither returns a copy — the budget guard must survive it.
        self::assertSame(5, $options->getBeUserUid());
        // The job's site, so nr-llm runs the copy on the site's configuration (ADR-012).
        self::assertSame('main', $options->getSite());
    }

    public function testSlidesPromptCarriesTheComposedSnippetSections(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion);
        $snippets   = new ResolvedPromptSnippets(storySections: "TONE OF VOICE:\nUpbeat and concise\n\nLAYOUT:\nFull-bleed imagery");

        self::assertTrue($generator->generate($this->context(true, ['Point'], $snippets)));
        // Snippets are editor configuration: system prompt, not the source-material block.
        $systemPrompt = (string) $completion->completeJsonCalls[0]['options']?->getSystemPrompt();
        self::assertStringContainsString("TONE OF VOICE:\nUpbeat and concise", $systemPrompt);
        self::assertStringContainsString("LAYOUT:\nFull-bleed imagery", $systemPrompt);
        self::assertStringNotContainsString('TONE OF VOICE', $completion->completeJsonCalls[0]['prompt']);
    }

    public function testWithoutSnippetsSlidesPromptHasNoSectionBlocks(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));
        $call = $completion->completeJsonCalls[0];
        foreach ([$call['prompt'], (string) $call['options']?->getSystemPrompt()] as $prompt) {
            self::assertStringNotContainsString('TONE OF VOICE', $prompt);
            self::assertStringNotContainsString('LAYOUT:', $prompt);
        }
    }

    /** @return array<string, array{0: string, 1: string}> theme, palette the background prompt asks for */
    public static function themePalettes(): array
    {
        return [
            'Lufox'                              => ['lufox', 'calm brand blue and anthracite on warm beige, flat'],
            'Neutral'                            => ['neutral', 'neutral light'],
            'removed Netresearch theme as Lufox' => ['nr', 'calm brand blue and anthracite on warm beige, flat'],
            'unknown value as Lufox'             => ['unknown', 'calm brand blue and anthracite on warm beige, flat'],
        ];
    }

    #[DataProvider('themePalettes')]
    public function testTheBackgroundPromptAsksForThePaletteOfTheJobTheme(string $theme, string $palette): void
    {
        $imageGenerator = $this->imageGenerator(true);
        $generator      = $this->generator([], $this->renderer(), $imageGenerator, $this->jobs(), $this->allowingBudget(), $this->compositor(), $this->completion(self::THREE_SLIDES));

        self::assertTrue($generator->generate($this->context(theme: $theme)));

        self::assertStringContainsString('Theme: ' . $palette . '.', $imageGenerator->prompts[0]);
    }

    public function testEverySlideRecordsCopyPromptsAndTheSharedBackgroundImageCall(): void
    {
        $completion     = $this->completion(self::THREE_SLIDES);
        $imageGenerator = $this->imageGenerator(true);
        $jobs           = $this->jobs();
        $generator      = $this->generator([], $this->renderer(), $imageGenerator, $jobs, $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));

        foreach (['slide-1', 'slide-2', 'slide-3'] as $variant) {
            $prompts = json_decode((string) $jobs->updates[$jobs->uidForVariant($variant)]['metadata'], true)['prompts'];
            self::assertSame($completion->completeJsonCalls[0]['options']?->getSystemPrompt(), $prompts['system']);
            self::assertStringStartsWith('You are a social-media copywriter. Output ONLY valid JSON.', $prompts['system']);
            self::assertSame($completion->completeJsonCalls[0]['prompt'], $prompts['user']);   // the exact copy prompt, verbatim
            self::assertSame($imageGenerator->prompts[0], $prompts['image']);  // shared background prompt
            self::assertSame('stub-image-model', $prompts['imageModel']);
            self::assertSame('1024x1536', $prompts['imageSize']);
        }
    }

    public function testFlatSlidesRecordCopyPromptsWithoutImageCallMetadata(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $jobs       = $this->jobs();
        $generator  = $this->generator([], $this->renderer(), $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), $completion);

        self::assertTrue($generator->generate($this->context()));

        $prompts = json_decode((string) $jobs->updates[$jobs->uidForVariant('slide-1')]['metadata'], true)['prompts'];
        self::assertSame($completion->completeJsonCalls[0]['prompt'], $prompts['user']);
        self::assertArrayNotHasKey('image', $prompts);
        self::assertArrayNotHasKey('imageModel', $prompts);
        self::assertArrayNotHasKey('imageSize', $prompts);
    }

    public function testLayoutImageSizeHintDrivesTheSharedBackgroundCall(): void
    {
        $imageGenerator = $this->imageGenerator(true);
        $jobs           = $this->jobs();
        $generator      = $this->generator(self::THREE_SLIDES, $this->renderer(), $imageGenerator, $jobs, $this->allowingBudget(), $this->compositor());

        $snippets = new ResolvedPromptSnippets(storyImageSize: '1088x1920');
        self::assertTrue($generator->generate($this->context(true, ['Point'], $snippets)));

        self::assertSame(['1088x1920'], $imageGenerator->sizes);
        $prompts = json_decode((string) $jobs->updates[$jobs->uidForVariant('slide-1')]['metadata'], true)['prompts'];
        self::assertSame('1088x1920', $prompts['imageSize']);   // effective size recorded
    }

    public function testInvalidImageSizeHintFallsBackToTheDefaultSize(): void
    {
        $imageGenerator = $this->imageGenerator(true);
        $generator      = $this->generator(self::THREE_SLIDES, $this->renderer(), $imageGenerator, $this->jobs(), $this->allowingBudget(), $this->compositor());

        $snippets = new ResolvedPromptSnippets(storyImageSize: '999x1920');   // not divisible by 16
        self::assertTrue($generator->generate($this->context(true, ['Point'], $snippets)));

        self::assertSame(['1024x1536'], $imageGenerator->sizes);
    }

    public function testReportsCopyBackgroundAndSlideProgressSteps(): void
    {
        $progressJobs = new StatusRecordingJobRepository();
        $generator    = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(true), $this->jobs(), $this->allowingBudget(), $this->compositor());
        $ctx          = $this->context()->withProgress(new JobProgress($progressJobs, 21, 30.0, 100.0));

        self::assertTrue($generator->generate($ctx));
        self::assertSame([
            'Story: writing copy',
            'Story: background image',
            'Story: slide 1/3',
            'Story: slide 2/3',
            'Story: slide 3/3',
        ], $progressJobs->steps());

        $progresses = $progressJobs->progresses();
        $sorted     = $progresses;
        sort($sorted);
        self::assertSame($sorted, $progresses);
    }

    public function testSupportsReadsWantStoryFlag(): void
    {
        $generator = $this->generator(self::THREE_SLIDES, $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor());
        self::assertTrue($generator->supports($this->context(true)));
        self::assertFalse($generator->supports($this->context(false)));
    }

    /** @param array<mixed>|Throwable $result */
    private function completion(array|Throwable $result): FakeTextCompletion
    {
        $completion = new FakeTextCompletion();
        if ($result instanceof Throwable) {
            $completion->throwable = $result;
        } else {
            $completion->jsonResult = $result;
        }

        return $completion;
    }

    private function renderer(): HtmlToImageRendererInterface
    {
        return new class implements HtmlToImageRendererInterface {
            /** @var list<string> every file render() produced */
            public array $outputs = [];

            /** @var list<int> */
            public array $widths = [];

            /** @var list<int|null> */
            public array $heights = [];

            /** @var list<bool> */
            public array $transparents = [];

            public function render(string $html, int $width, ?int $height, float $deviceScaleFactor = 1.0, bool $transparent = false): string
            {
                $this->widths[]       = $width;
                $this->heights[]      = $height;
                $this->transparents[] = $transparent;
                $path                 = sys_get_temp_dir() . '/story_' . bin2hex(random_bytes(4)) . '.png';
                file_put_contents($path, 'PNG');

                return $this->outputs[] = $path;
            }
        };
    }

    public function testLeavesNoRenderBehindWithFlatSlidesAndTheVideo(): void
    {
        $renderer  = $this->renderer();
        $slideshow = $this->slideshow();
        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($this->context(wantVideo: true)));

        // The video is made from the flat renders themselves: they must exist until then.
        self::assertSame($renderer->outputs, $slideshow->calls[0]['images']);
        self::assertSame([], $slideshow->missingImages);
        self::assertCount(3, $renderer->outputs);
        $this->assertAllGone($renderer->outputs);
    }

    public function testLeavesNoRenderBehindWithAKiBackground(): void
    {
        $renderer  = $this->renderer();
        $slideshow = $this->slideshow();
        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(true), $this->jobs(), $this->allowingBudget(), $this->compositor(), slideshow: $slideshow);

        self::assertTrue($generator->generate($this->context(wantVideo: true)));

        self::assertSame([], $slideshow->missingImages);
        self::assertCount(3, $renderer->outputs);   // the transparent foregrounds
        $this->assertAllGone([...$renderer->outputs, ...$slideshow->calls[0]['images']]);
    }

    public function testLeavesNoRenderBehindWhenStoringTheSlidesFails(): void
    {
        $renderer = $this->renderer();
        $jobs     = $this->jobs();
        $storage  = new class extends JobFileStorage {
            public function __construct()
            {
                // Skips the parent constructor: this test double needs none of its dependencies.
            }

            public function store(string $content, string $fileName, ?AiProvenance $provenance = null, ?string $alternative = null): File
            {
                throw new ArtifactWriteFailedException('FAL write failed');
            }
        };
        $generator = $this->generator(self::THREE_SLIDES, $renderer, $this->imageGenerator(false), $jobs, $this->allowingBudget(), $this->compositor(), storage: $storage);

        self::assertFalse($generator->generate($this->context()));

        self::assertSame('failed', $jobs->updates[$jobs->uidForVariant('slide-1')]['status']);
        self::assertCount(3, $renderer->outputs);
        $this->assertAllGone($renderer->outputs);
    }

    /** @param list<string> $paths */
    private function assertAllGone(array $paths): void
    {
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    private function compositor(): ImageCompositorInterface
    {
        return new class implements ImageCompositorInterface {
            public int $overlayCalls = 0;

            public function overlay(string $backgroundPng, string $foregroundPng, string $outPath): string
            {
                ++$this->overlayCalls;
                file_put_contents($outPath, 'COMPOSITED');

                return $outPath;
            }
        };
    }

    private function imageGenerator(bool $available): ImageGeneratorInterface
    {
        return new class ($available) implements ImageGeneratorInterface {
            public int $calls = 0;

            /** @var list<string> */
            public array $prompts = [];

            /** @var list<string> */
            public array $sizes = [];

            public function __construct(private readonly bool $available) {}

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function getModel(): string
            {
                return 'stub-image-model';
            }

            public string $promptPreamble = '';

            public function getPromptPreamble(): string
            {
                return $this->promptPreamble;
            }

            public function generateToFile(string $prompt, string $size, string $outputPath): void
            {
                ++$this->calls;
                $this->prompts[] = $prompt;
                $this->sizes[]   = $size;
                file_put_contents($outputPath, 'PNG');
            }
        };
    }

    private function jobs(): JobProcessingRepository
    {
        return new class extends JobProcessingRepository {
            private int $nextUid = 300;

            /** @var list<array{0: string, 1: string}> */
            public array $inserted = [];

            /** @var array<int, array<string, mixed>> */
            public array $updates = [];

            /** @var array<string, int> */
            private array $variantUid = [];

            /** @var list<string> variants whose row is gone when the final write comes (#238) */
            public array $goneAtFinalWrite = [];

            /** @var list<string> variants whose row is gone from the first write on (#238) */
            public array $gone = [];

            /** @var list<string> variants another run takes over at the final write (#238) */
            public array $lostAtFinalWrite = [];

            public function __construct()
            {
                // Skips the parent constructor: this test double needs none of its dependencies.
            }

            public function insertArtifact(int $jobUid, ArtifactType $type, string $variant, int $fileUid, ArtifactStatus $status, ?string $error = null): int
            {
                $this->inserted[]           = [$type->value, $variant];
                $uid                        = $this->nextUid++;
                $this->variantUid[$variant] = $uid;

                return $uid;
            }

            public function updateArtifact(int $artifactUid, array $fields): bool
            {
                $variant = array_search($artifactUid, $this->variantUid, true);
                if (($fields['status'] ?? null) === ArtifactStatus::Done->value && in_array($variant, $this->lostAtFinalWrite, true)) {
                    throw new RunOwnershipLostException('Another run holds job 7 now', 1795000001);
                }

                if (in_array($variant, $this->gone, true) || (($fields['status'] ?? null) === ArtifactStatus::Done->value && in_array($variant, $this->goneAtFinalWrite, true))) {
                    return false;
                }

                $this->updates[$artifactUid] = array_merge($this->updates[$artifactUid] ?? [], $fields);

                return true;
            }

            public function uidForVariant(string $variant): int
            {
                return $this->variantUid[$variant];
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
        $budget->checkResult = BudgetCheckResult::denied('LIMIT_DAILY', 9.0, 9.0, 'no');

        return $budget;
    }

    public function testAnInstructionPayloadStaysInsideTheSourceBlock(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion)
            ->generate($this->context(summary: self::INSTRUCTION_PAYLOAD));

        $call = $completion->completeJsonCalls[0];
        self::assertInstructionPayloadContained((string) $call['options']?->getSystemPrompt(), $call['prompt']);
    }

    public function testASpoofedSourceTagIsNeutralised(): void
    {
        $completion = $this->completion(self::THREE_SLIDES);
        $this->generator([], $this->renderer(), $this->imageGenerator(false), $this->jobs(), $this->allowingBudget(), $this->compositor(), $completion)
            ->generate($this->context(summary: self::SPOOF_PAYLOAD));

        $call = $completion->completeJsonCalls[0];
        self::assertSpoofNeutralised((string) $call['options']?->getSystemPrompt(), $call['prompt']);
    }
}
