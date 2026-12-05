<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Unit\Domain\Model;

use Netresearch\NrLlm\Provider\AbstractProvider;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactStatus;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactType;
use Netresearch\NrRepurpose\Domain\Model\Artifact;
use Netresearch\NrRepurpose\Domain\Model\Job;
use Netresearch\NrRepurpose\Domain\ValueObject\ArtifactTypeSummary;
use Netresearch\NrRepurpose\Domain\ValueObject\PromptSnippetSelection;
use Netresearch\NrRepurpose\Ingestion\SourceUrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

final class JobTest extends TestCase
{
    public function testAPickedSourceShowsItsLabelInsteadOfItsValue(): void
    {
        $job = new Job();
        $job->setSourceValue('10');
        $job->setSourceLabel('About [10]');

        self::assertSame('About [10]', $job->getSourceValueForDisplay());
    }

    /** @return array<string, array{int, string}> */
    public static function depthLabels(): array
    {
        return ['the page alone' => [0, '0'], 'the deepest named level' => [4, '4'], 'all levels' => [99, 'all']];
    }

    #[DataProvider('depthLabels')]
    public function testTheDepthPicksTheFormsLabel(int $depth, string $key): void
    {
        $job = new Job();
        $job->setSourceDepth($depth);

        self::assertSame($key, $job->getSourceDepthLabelKey());
    }

    /**
     * The text formats are opt-in, the media artifacts are not: an upgraded installation
     * must not start making four extra LLM calls per job without anyone choosing that.
     */
    public function testANewJobRequestsTheMediaArtifactsButNoTextFormat(): void
    {
        $job = new Job();

        self::assertTrue($job->isWantPodcast());
        self::assertTrue($job->isWantSchaubild());
        self::assertTrue($job->isWantStory());
        self::assertFalse($job->isWantExecSummary());
        self::assertFalse($job->isWantFaq());
        self::assertFalse($job->isWantSocialPost());
        self::assertFalse($job->isWantNewsletter());
    }

    public function testANewJobUsesTheLufoxTheme(): void
    {
        self::assertSame('lufox', (new Job())->getTheme());
    }

    /** @return array<string, array{string, string}> stored theme, theme the record shows */
    public static function storedThemes(): array
    {
        return [
            'Lufox'                     => ['lufox', 'lufox'],
            'neutral'                   => ['neutral', 'neutral'],
            'removed Netresearch theme' => ['nr', 'lufox'],
            'unknown value'             => ['unknown', 'lufox'],
        ];
    }

    /**
     * The job view prints the label of the job's theme (theme.<value>); a job that still names
     * the removed Netresearch theme shows the Lufox theme it renders in, not a missing label.
     */
    #[DataProvider('storedThemes')]
    public function testAStoredThemeOtherThanNeutralReadsAsLufox(string $stored, string $theme): void
    {
        $job = new Job();
        $job->setTheme($stored);

        self::assertSame($theme, $job->getTheme());
    }

    /** @return array<string, array{string, string}> stored value, shown value */
    public static function sourceValues(): array
    {
        return [
            'credentials, query and fragment' => ['https://user:secret@example.com/doc.pdf?token=abc#frag', 'https://example.com/doc.pdf'],
            'plain URL'                       => ['https://example.com/doc.pdf', 'https://example.com/doc.pdf'],
            'no URL (attached PDF)'           => ['', ''],
            'not a URL'                       => ['user:secret@example.com/doc.pdf', SourceUrlRedactor::PLACEHOLDER],
        ];
    }

    #[DataProvider('sourceValues')]
    public function testTheSourceValueForDisplayLeavesOutCredentialsAndQuery(string $stored, string $shown): void
    {
        $job = new Job();
        $job->setSourceValue($stored);

        self::assertSame($shown, $job->getSourceValueForDisplay());
        self::assertSame($stored, $job->getSourceValue(), 'the job keeps the URL as entered');
    }

    public function testArtifactTypeSummariesAreEmptyForAJobWithoutArtifacts(): void
    {
        self::assertSame([], (new Job())->getArtifactTypeSummaries());
    }

    public function testArtifactTypeSummariesGroupArtifactsByTypeInEnumOrder(): void
    {
        $job = new Job();
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Story, ArtifactStatus::Failed));
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Podcast, ArtifactStatus::Done));
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Schaubild, ArtifactStatus::Pending));

        $summaries = $job->getArtifactTypeSummaries();

        self::assertSame(
            [ArtifactType::Podcast, ArtifactType::Schaubild, ArtifactType::Story],
            array_map(static fn (ArtifactTypeSummary $summary): ArtifactType => $summary->type, $summaries),
        );
        self::assertSame(
            [ArtifactStatus::Done, ArtifactStatus::Pending, ArtifactStatus::Failed],
            array_map(static fn (ArtifactTypeSummary $summary): ArtifactStatus => $summary->status, $summaries),
        );
    }

    public function testArtifactTypeSummariesAggregateAllVariantsOfOneType(): void
    {
        $job = new Job();
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Schaubild, ArtifactStatus::Done));
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Schaubild, ArtifactStatus::Failed));
        $job->getArtifacts()->attach($this->artifact(ArtifactType::Schaubild, ArtifactStatus::Done));

        $summaries = $job->getArtifactTypeSummaries();

        self::assertCount(1, $summaries);
        self::assertSame(ArtifactType::Schaubild, $summaries[0]->type);
        self::assertSame(ArtifactStatus::Failed, $summaries[0]->status);
    }

    public function testGetStoryArtifactsReturnsOnlyStorySlidesInSlideIndexOrder(): void
    {
        $job = new Job();
        $job->getArtifacts()->attach($this->storyArtifact('schaubild', 'html', 1));
        // uid order (11, 12) contradicts slide order: the slideIndex metadata must win.
        $job->getArtifacts()->attach($this->storyArtifact('story', 'slide-2', 11, 2));
        $job->getArtifacts()->attach($this->storyArtifact('story', 'slide-1', 12, 1));
        $job->getArtifacts()->attach($this->storyArtifact('podcast', 'default', 2));

        $slides = $job->getStoryArtifacts();

        self::assertCount(2, $slides);
        self::assertSame(['slide-1', 'slide-2'], array_map(
            static fn (Artifact $a): string => $a->getVariant(),
            $slides,
        ));
    }

    public function testGetStoryArtifactsFallsBackToUidOrderWithoutSlideIndexMetadata(): void
    {
        $job = new Job();
        $job->getArtifacts()->attach($this->storyArtifact('story', 'late', 12));
        $job->getArtifacts()->attach($this->storyArtifact('story', 'early', 11));

        self::assertSame(['early', 'late'], array_map(
            static fn (Artifact $a): string => $a->getVariant(),
            $job->getStoryArtifacts(),
        ));
    }

    public function testGetStoryArtifactsIsEmptyWithoutStorySlides(): void
    {
        $job = new Job();
        $job->getArtifacts()->attach($this->storyArtifact('podcast', 'default', 1));

        self::assertSame([], $job->getStoryArtifacts());
    }

    public function testDoneStoryArtifactIsTheFirstFinishedSlideInSlideOrder(): void
    {
        $job    = new Job();
        $failed = $this->storyArtifact('story', 'slide-1', 13, 1);
        $second = $this->storyArtifact('story', 'slide-2', 12, 2);
        $third  = $this->storyArtifact('story', 'slide-3', 11, 3);
        $failed->_setProperty('status', 'failed');
        $second->_setProperty('status', 'done');
        $third->_setProperty('status', 'done');
        $job->getArtifacts()->attach($third);
        $job->getArtifacts()->attach($failed);
        $job->getArtifacts()->attach($second);

        self::assertSame($second, $job->getDoneStoryArtifact());
    }

    public function testNoDoneStoryArtifactWhenEverySlideFailed(): void
    {
        $job   = new Job();
        $slide = $this->storyArtifact('story', 'slide-1', 11, 1);
        $slide->_setProperty('status', 'failed');
        $job->getArtifacts()->attach($slide);

        self::assertNull($job->getDoneStoryArtifact());
    }

    public function testPromptSnippetSelectionIsEmptyByDefault(): void
    {
        $job = new Job();

        self::assertSame('', $job->getPromptSnippets());
        self::assertTrue($job->getPromptSnippetSelection()->isEmpty());
    }

    public function testPromptSnippetSelectionRoundTripsThroughTheJsonColumn(): void
    {
        $job = new Job();
        $job->setPromptSnippetSelection(new PromptSnippetSelection(audience: 5, tone: 6, personas: [7, 8], storyStyle: 9));

        // Persisted as the agreed JSON shape ...
        self::assertSame(
            ['audience' => 5, 'tone' => 6, 'personas' => [7, 8], 'schaubild' => ['layout' => 0, 'style' => 0], 'story' => ['layout' => 0, 'style' => 9]],
            json_decode($job->getPromptSnippets(), true),
        );

        // ... and read back as an equal value object.
        $restored = $job->getPromptSnippetSelection();
        self::assertSame(5, $restored->audience);
        self::assertSame([7, 8], $restored->personas);
        self::assertSame(9, $restored->storyStyle);
    }

    private function artifact(ArtifactType $type, ArtifactStatus $status): Artifact
    {
        return new class ($type, $status) extends Artifact {
            public function __construct(ArtifactType $type, ArtifactStatus $status)
            {
                $this->type   = $type->value;
                $this->status = $status->value;
            }
        };
    }

    /** Raw-string variant with explicit uid + optional slideIndex metadata — getStoryArtifacts() sorts by slideIndex, then uid. */
    private function storyArtifact(string $type, string $variant, int $uid, ?int $slideIndex = null): Artifact
    {
        $artifact = new Artifact();
        $artifact->_setProperty('type', $type);
        $artifact->_setProperty('variant', $variant);
        $artifact->_setProperty('uid', $uid);
        if ($slideIndex !== null) {
            $artifact->_setProperty('metadata', json_encode(['slideIndex' => $slideIndex], JSON_THROW_ON_ERROR));
        }

        return $artifact;
    }

    /**
     * The lease covers the longest stretch a live run goes without renewing its claim (#238):
     * one nr-llm dispatch inside the documented provider limit, its retry backoff, and the local
     * work after it. It stays below the doctrine transport's 3600 s redelivery.
     */
    public function testTheLeaseCoversTheLongestDispatchTheDocumentationAllows(): void
    {
        $providerLimit = Job::PROVIDER_DISPATCH_LIMIT_SECONDS;
        $localWork     = 300;  // ffmpeg and poppler after a call
        $retries       = (new ReflectionClassConstant(AbstractProvider::class, 'MAX_RETRIES_LIMIT'))->getValue();
        self::assertIsInt($retries);

        // AbstractProvider::sendRequest(): 0.1 s × 2^attempt before each retry, capped at 30 s.
        $backoff = 0.0;
        for ($attempt = 1; $attempt <= $retries; ++$attempt) {
            $backoff += $attempt >= 9 ? 30.0 : 0.1 * (2 ** $attempt);
        }

        self::assertGreaterThanOrEqual($providerLimit + $backoff + $localWork, Job::RUN_LEASE_SECONDS);
        self::assertLessThan(3600, Job::RUN_LEASE_SECONDS);
    }
}
