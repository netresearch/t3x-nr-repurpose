<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Generator;

use Netresearch\NrLlm\Service\BudgetServiceInterface;
use Netresearch\NrLlm\Service\Option\ChatOptions;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactStatus;
use Netresearch\NrRepurpose\Domain\Enum\ArtifactType;
use Netresearch\NrRepurpose\Domain\Enum\FailureReason;
use Netresearch\NrRepurpose\Domain\Enum\StorySlideRole;
use Netresearch\NrRepurpose\Domain\Enum\Theme;
use Netresearch\NrRepurpose\Exception\RunOwnershipLostException;
use Netresearch\NrRepurpose\Generator\Image\ImageGeneratorInterface;
use Netresearch\NrRepurpose\Generator\Support\StorySlide;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Pipeline\GenerationContext;
use Netresearch\NrRepurpose\Pipeline\SourceMaterial;
use Netresearch\NrRepurpose\Provenance\DigitalSourceType;
use Netresearch\NrRepurpose\Rendering\HtmlToImageRendererInterface;
use Netresearch\NrRepurpose\Rendering\ImageCompositorInterface;
use Netresearch\NrRepurpose\Rendering\SlideshowRendererInterface;
use Netresearch\NrRepurpose\Resource\JobFileStorage;
use Netresearch\NrRepurpose\Service\CallerSource;
use Netresearch\NrRepurpose\Service\JobLlmOptions;
use Netresearch\NrRepurpose\Service\TextCompletionInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\View\ViewFactoryInterface;

/**
 * Produces a multi-slide 9:16 Instagram-story carousel (1080x1920 PNG per slide, spec §10).
 * ONE LLM call (budget-middleware guarded CompletionService; planned cost scales with the
 * expected slide count) writes the copy for every slide: a cover (hook/title), one slide per
 * key point (at most four) and an outro (takeaway + source attribution) — capped at six
 * slides total. Each slide is rendered from the branded 9:16 template into its own artifact
 * row (variant "slide-1" … "slide-N", slide role/index/total in the metadata); a failed
 * slide render fails only that slide's artifact, not its siblings.
 *
 * Optionally (when the image service is available and within budget) ONE shared KI
 * background is generated and composited behind every slide — visual coherence and a single
 * image cost. The KI background is best-effort: over budget / unavailable / a generation
 * error falls back to flat renders.
 *
 * With `want_video` the finished slides also become one silent MP4 (artifact type video):
 * each slide zooms in slowly for four seconds and cross-fades into the next. It is made
 * from the slide images of this run, so it needs the story and makes no further AI call.
 */
class StoryGenerator extends AbstractGenerator
{
    use RendersThemeTemplates;

    private const int WIDTH = 1080;

    private const int HEIGHT = 1920;

    // Default gpt-image portrait size; the 2:3 image is composited as a background behind
    // the 9:16 story canvas, so the aspect difference is fine. A layout snippet may
    // override it via its metadata {"imageSize":"WxH"} (AbstractGenerator::resolveImageSize()).
    private const string IMAGE_SIZE = '1024x1536';

    private const float IMAGE_COST = 0.05;

    private const float COPY_COST_PER_SLIDE = 0.01;

    private const int MAX_POINT_SLIDES = 4;

    private const int MAX_SLIDES = 6;

    // Copy limits the prompt asks the LLM for; the parser enforces the same limits so
    // non-compliant copy cannot overflow the fixed 9:16 slide layout.
    private const int MAX_HEADLINE_CHARS = 60;

    private const int MAX_SUBLINE_CHARS = 110;

    private const string COPY_SYSTEM_PROMPT = 'You are a social-media copywriter. Output ONLY valid JSON.';

    public const VIDEO_SECONDS_PER_SLIDE = 4.0;

    public function __construct(
        JobProcessingRepository $jobs,
        BudgetServiceInterface $budget,
        LoggerInterface $logger,
        private readonly TextCompletionInterface $completion,
        private readonly HtmlToImageRendererInterface $renderer,
        private readonly ImageCompositorInterface $compositor,
        private readonly ImageGeneratorInterface $imageGenerator,
        private readonly JobFileStorage $fileStorage,
        private readonly ViewFactoryInterface $viewFactory,
        // Optional so a construction without it keeps working; the container injects it.
        private readonly ?SlideshowRendererInterface $slideshow = null,
    ) {
        parent::__construct($jobs, $budget, $logger);
    }

    protected function viewFactory(): ViewFactoryInterface
    {
        return $this->viewFactory;
    }

    public function supports(GenerationContext $ctx): bool
    {
        return $ctx->job->wantStory;
    }

    public function generate(GenerationContext $ctx): bool
    {
        $jobUid = $ctx->jobUid();

        try {
            $ctx->progress?->step('Story: writing copy', 0.05);
            $slides = $this->buildSlides($ctx);
            // Every slide's copy comes from this one answer, so each slide carries its hints.
            $hints = $this->completion->lastGuardrailHints();
        } catch (Throwable $e) {
            $this->failStoryUpfront($jobUid, $e);

            return false;
        }

        if ($slides === []) {
            $this->failStoryUpfront(
                $jobUid,
                'Story generation error: the LLM returned no usable slides',
            );

            return false;
        }

        $prepared = $this->prepareSlides($ctx, $slides, $hints);
        if ($prepared === []) {
            return false;
        }

        // Layout snippets may hint a custom AI-image size; resolved once so an invalid
        // hint logs a single warning. The slide renders (Chromium) are unaffected.
        $imageSize = $this->resolveImageSize(
            $ctx->snippets->storyImageSize,
            self::IMAGE_SIZE,
        );
        $ctx->progress?->step('Story: background image', 0.3);
        $backgroundPath = $this->generateSharedBackground($ctx, $imageSize);

        $total       = count($slides);
        $images      = [];
        $videoScript = [];
        try {
            foreach ($slides as $i => $slide) {
                if (!isset($prepared[$i])) {
                    continue;
                }

                $ctx->progress?->step(
                    sprintf('Story: slide %d/%d', $i + 1, $total),
                    0.4 + 0.6 * $i / $total,
                );
                $image = $this->generateSlideArtifact(
                    $ctx,
                    $jobUid,
                    $slide,
                    $i + 1,
                    $total,
                    $backgroundPath,
                    $imageSize,
                    $prepared[$i],
                    $hints,
                );
                if ($image !== null) {
                    $images[]      = $image;
                    $videoScript[] = $slide->headline . "\n" . $slide->subline;
                }
            }

            $ok = $images !== [];
            if ($ok && $this->slideshow instanceof SlideshowRendererInterface && $ctx->job->wantVideo) {
                $ctx->progress?->step('Story: video', 0.95);
                $this->generateVideoArtifact(
                    $ctx,
                    $jobUid,
                    $this->slideshow,
                    $images,
                    implode("\n\n", $videoScript),
                );
            }

            return $ok;
        } finally {
            // The slide images are kept until the video is made from them. A flat slide is
            // the renderer's own output file; the worker runs long, so remove them here.
            foreach ($images as $image) {
                $this->discardRenderedFile($image);
            }
        }
    }

    /**
     * One pending artifact row per slide, with its metadata and the source review of its
     * copy. A slide whose row is gone or whose review failed is left out.
     *
     * @param list<StorySlide>                           $slides
     * @param list<array{kind: string, message: string}> $hints  the guardrail hints on the carousel copy
     *
     * @return array<int, int> slide index => artifact uid
     */
    private function prepareSlides(GenerationContext $ctx, array $slides, array $hints): array
    {
        $jobUid   = $ctx->jobUid();
        $prepared = [];
        foreach ($slides as $i => $slide) {
            $artifactUid = $this->jobs->insertArtifact(
                $jobUid,
                ArtifactType::Story,
                'slide-' . ($i + 1),
                0,
                ArtifactStatus::Pending,
            );
            // The row is gone already (#238): nothing to review or render for this slide.
            if (!$this->jobs->updateArtifact(
                $artifactUid,
                [
                    'metadata' => json_encode(
                        [
                            'role'       => $slide->role->value,
                            'slideIndex' => $i + 1,
                            'slideTotal' => count($slides),
                        ] + $this->guardrailHintsMetadata($hints),
                        JSON_THROW_ON_ERROR,
                    ),
                ],
            )) {
                $this->logger->warning('A story slide row is gone before its review; the slide is skipped', [
                    'job'      => $jobUid,
                    'artifact' => $artifactUid,
                    'slide'    => $i + 1,
                ]);

                continue;
            }

            try {
                $this->reviewArtifact(
                    $ctx,
                    $artifactUid,
                    $slide->headline . "\n" . $slide->subline,
                    'story slide copy (image not inspected)',
                );
                $prepared[$i] = $artifactUid;
            } catch (Throwable $e) {
                $this->failArtifactFrom(
                    $artifactUid,
                    $jobUid,
                    'Story source fidelity',
                    $e,
                );
            }
        }

        return $prepared;
    }

    /**
     * The story slides as one MP4. A failed render fails only the video row; the slides
     * stay done, so the story itself still counts as produced.
     *
     * @param non-empty-list<string> $images slide PNGs in order
     */
    private function generateVideoArtifact(
        GenerationContext $ctx,
        int $jobUid,
        SlideshowRendererInterface $slideshow,
        array $images,
        string $script,
    ): void {
        $artifactUid = $this->jobs->insertArtifact(
            $jobUid,
            ArtifactType::Video,
            'default',
            0,
            ArtifactStatus::Pending,
        );
        $provenance = $this->provenance(
            $ctx,
            DigitalSourceType::CompositeWithTrainedAlgorithmicMedia,
        );
        $metadata = [
            'width'           => self::WIDTH,
            'height'          => self::HEIGHT,
            'slides'          => count($images),
            'secondsPerSlide' => self::VIDEO_SECONDS_PER_SLIDE,
            'aiLabel'         => $provenance->toArray(),
        ];

        try {
            $this->reviewArtifact(
                $ctx,
                $artifactUid,
                $script,
                'story video copy (images and video not inspected)',
            );
            $video = $slideshow->render(
                $images,
                self::WIDTH,
                self::HEIGHT,
                self::VIDEO_SECONDS_PER_SLIDE,
                [
                    'comment'           => $provenance->describeAscii(),
                    'AIGenerated'       => 'true',
                    'DigitalSourceType' => $provenance->sourceType->value,
                ],
            );
            try {
                $file = $this->fileStorage->store(
                    (string) file_get_contents($video),
                    'story-video.mp4',
                    $provenance,
                );
            } finally {
                // Also when the FAL write fails: the worker runs long.
                if (is_file($video)) {
                    // $video is the slideshow renderer's own temp file, never user input.
                    unlink($video); // nosemgrep: php.lang.security.unlink-use.unlink-use
                }
            }

            // The video does not decide the story's success; a gone row is only logged.
            $this->storeArtifact(
                $artifactUid,
                $jobUid,
                [
                    'file_uid' => $file->getUid(),
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'status'   => ArtifactStatus::Done->value,
                ],
            );
        } catch (Throwable $e) {
            $this->failArtifactFrom($artifactUid, $jobUid, 'Story video', $e);
        }
    }

    /**
     * The system prompt of the carousel-copy LLM call: role, the source-material rule, the
     * task with its limits and JSON shape, the output language and the editor's story
     * snippets. Recorded in each slide's artifact metadata (prompts.system).
     */
    private function copySystemPrompt(GenerationContext $ctx): string
    {
        $prompt = self::COPY_SYSTEM_PROMPT . "\n\n" . SourceMaterial::SYSTEM_RULE . "\n\n" . sprintf(
            'Task: Write an Instagram story carousel for the source material: first a "cover" slide with a '
            . 'punchy hook/title, then one "point" slide per key point, and finally an "outro" slide with the '
            . 'main takeaway and the source attribution. Headline <=%d chars and subline <=%d chars '
            . 'per slide. Write in %s. Output ONLY JSON '
            . '{"slides":[{"role":"cover|point|outro","headline":"...","subline":"..."}]}.',
            self::MAX_HEADLINE_CHARS,
            self::MAX_SUBLINE_CHARS,
            SourceMaterial::language($ctx->brief->language),
        );
        if ($ctx->snippets->storySections !== '') {
            $prompt .= "\n\n" . $ctx->snippets->storySections;
        }

        return $prompt;
    }

    /**
     * The user prompt of the carousel-copy LLM call: only the source-derived brief fields
     * and the source label, as one SourceMaterial block. Recorded in each slide's artifact
     * metadata (prompts.user).
     */
    private function carouselPrompt(GenerationContext $ctx): string
    {
        $brief = $ctx->brief;

        return SourceMaterial::wrap(sprintf(
            "Title: %s\nSummary: %s\nKey points:\n- %s\nSource: %s",
            $brief->title,
            $brief->summary,
            implode("\n- ", array_slice($brief->keyPoints, 0, self::MAX_POINT_SLIDES)),
            $ctx->document->sourceLabel,
        ));
    }

    /**
     * Ask the LLM once for the whole carousel and parse it into usable slides.
     *
     * @return list<StorySlide>
     */
    private function buildSlides(GenerationContext $ctx): array
    {
        $keyPoints = array_slice($ctx->brief->keyPoints, 0, self::MAX_POINT_SLIDES);
        $options   = JobLlmOptions::forJob((new ChatOptions(
            temperature: 0.5,
            responseFormat: 'json',
            systemPrompt: $this->copySystemPrompt($ctx),
            beUserUid: $ctx->beUser,
            // cover + one slide per key point + outro; capped at MAX_SLIDES by the point cap.
            plannedCost: self::COPY_COST_PER_SLIDE * (count($keyPoints) + 2),
        ))->withCallerSource(CallerSource::EXTENSION, CallerSource::GENERATE_STORY), $ctx->job);

        return $this->parseSlides($this->completion->completeJson($this->carouselPrompt($ctx), $options));
    }

    /**
     * Tolerant parse of the LLM carousel JSON: entries without a headline (or that are not
     * objects) are skipped, unknown roles degrade to "point", and the total is capped at
     * MAX_SLIDES.
     *
     * @param array<mixed> $data
     *
     * @return list<StorySlide>
     */
    private function parseSlides(array $data): array
    {
        $rawSlides = is_array($data['slides'] ?? null) ? $data['slides'] : [];

        $slides = [];
        foreach ($rawSlides as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $headline = is_scalar($raw['headline'] ?? null) ? trim((string) $raw['headline']) : '';
            if ($headline === '') {
                continue;
            }

            $subline = is_scalar($raw['subline'] ?? null) ? trim((string) $raw['subline']) : '';
            $role    = (is_scalar($raw['role'] ?? null) ? StorySlideRole::tryFrom((string) $raw['role']) : null)
                ?? StorySlideRole::Point;

            $slides[] = new StorySlide(
                $role,
                mb_substr($headline, 0, self::MAX_HEADLINE_CHARS),
                mb_substr($subline, 0, self::MAX_SUBLINE_CHARS),
            );
            if (count($slides) >= self::MAX_SLIDES) {
                break;
            }
        }

        return $slides;
    }

    /**
     * Generate the single KI background shared by all slides (visual coherence, one image
     * cost). Best-effort: no generate_vision grant, over budget, service unavailable or a
     * generation error all fall back to flat renders (null).
     */
    private function generateSharedBackground(GenerationContext $ctx, string $imageSize): ?string
    {
        if (!$ctx->grants->vision) {
            return null;
        }

        if (!$this->specializedAllowed($ctx, self::IMAGE_COST, $this->imageGenerator->isAvailable())) {
            return null;
        }

        try {
            $backgroundPath = $this->makeTempDir() . '/bg.png';
            $this->imageGenerator->generateToFile($this->backgroundPrompt($ctx), $imageSize, $backgroundPath);

            return $backgroundPath;
        } catch (Throwable $e) {
            // Another run took the job over: no background failed, and the run stops (#238).
            $lost = RunOwnershipLostException::in($e);
            if ($lost instanceof RunOwnershipLostException) {
                throw $lost;
            }

            $this->logger->warning('Story background generation failed, falling back to flat slides', [
                'job'    => $ctx->jobUid(),
                'reason' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Render one slide into its own artifact row; a failure fails only this slide.
     * Returns the rendered PNG for the video, or null when the slide failed. The caller
     * removes the returned PNG; every other render is removed here.
     *
     * @param list<array{kind: string, message: string}> $hints the guardrail hints on the carousel copy
     */
    private function generateSlideArtifact(
        GenerationContext $ctx,
        int $jobUid,
        StorySlide $slide,
        int $index,
        int $total,
        ?string $backgroundPath,
        string $imageSize,
        int $artifactUid,
        array $hints,
    ): ?string {
        // The copy was checked and persisted before the shared background was generated.
        $hasBackground = $backgroundPath !== null;
        // AI-written copy (and optionally an AI background) in the branded template.
        $provenance = $this->provenance(
            $ctx,
            DigitalSourceType::CompositeWithTrainedAlgorithmicMedia,
            $hasBackground ? ['image' => $this->imageGenerator->getModel()] : [],
        );
        $metadata = [
            'width'      => self::WIDTH,
            'height'     => self::HEIGHT,
            'background' => $hasBackground ? 'ki' : 'flat',
            'role'       => $slide->role->value,
            'slideIndex' => $index,
            'slideTotal' => $total,
            // Every slide carries the full copy prompts; the shared background image
            // prompt/model/size only when a KI background was actually composited.
            'prompts' => $this->promptsMetadata(
                system: $this->copySystemPrompt($ctx),
                user: $this->carouselPrompt($ctx),
                image: $hasBackground ? $this->backgroundPrompt($ctx) : null,
                imageModel: $hasBackground ? $this->imageGenerator->getModel() : null,
                imageSize: $hasBackground ? $imageSize : null,
            ),
            'aiLabel' => $provenance->toArray(),
        ] + $this->guardrailHintsMetadata($hints);

        $fgPath     = null;
        $pngPath    = null;
        $handedOver = false;
        try {
            $html = $this->renderSlideHtml(
                $ctx,
                $slide,
                $index,
                $total,
                $backgroundPath !== null,
            );

            if ($backgroundPath !== null) {
                $fgPath = $this->renderer->render(
                    $html,
                    self::WIDTH,
                    self::HEIGHT,
                    1.0,
                    true,
                );
                $pngPath = $this->makeTempDir() . '/slide.png';
                $this->compositor->overlay($backgroundPath, $fgPath, $pngPath);
            } else {
                $pngPath = $this->renderer->render(
                    $html,
                    self::WIDTH,
                    self::HEIGHT,
                    1.0,
                    false,
                );
            }

            // The slide's own copy is its alt text.
            $alternative = $slide->subline === ''
                ? $slide->headline
                : $slide->headline . ' – ' . $slide->subline;
            $file = $this->fileStorage->store(
                (string) file_get_contents($pngPath),
                sprintf('story-slide-%d.png', $index),
                $provenance,
                $alternative,
            );
            if (!$this->storeArtifact(
                $artifactUid,
                $jobUid,
                [
                    'file_uid'    => $file->getUid(),
                    'source_html' => $html,
                    'metadata'    => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'status'      => ArtifactStatus::Done->value,
                ],
            )) {
                return null;
            }

            $handedOver = true;

            return $pngPath;
        } catch (Throwable $e) {
            // Keep the slide identity on the failed row so the result view can still place it.
            // JSON_THROW_ON_ERROR matches the success path; $metadata is a fixed shape of
            // local scalars, so encoding cannot actually fail here.
            $this->jobs->updateArtifact(
                $artifactUid,
                ['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)],
            );
            $this->failArtifactFrom(
                $artifactUid,
                $jobUid,
                sprintf('Story slide %d/%d', $index, $total),
                $e,
            );

            return null;
        } finally {
            // The transparent foreground is composited into $pngPath and not needed after.
            $this->discardRenderedFile($fgPath);
            // A slide not handed to the caller is removed here, also when a lost claim (#238)
            // ends the run from the final write or the failure write.
            if (!$handedOver) {
                $this->discardRenderedFile($pngPath);
            }
        }
    }

    /**
     * No usable slides (LLM error or empty/garbage carousel): record one failed story row
     * so the result view surfaces the failure. An exception goes through failArtifactFrom(),
     * so the text model's own message stays in the server log.
     */
    private function failStoryUpfront(int $jobUid, string|Throwable $reason): void
    {
        $artifactUid = $this->jobs->insertArtifact($jobUid, ArtifactType::Story, 'default', 0, ArtifactStatus::Pending);
        if ($reason instanceof Throwable) {
            $this->failArtifactFrom($artifactUid, $jobUid, 'Story generation', $reason);

            return;
        }

        $this->failArtifact($artifactUid, $jobUid, $reason, FailureReason::AnswerUnusable);
    }

    /** Build one branded 9:16 slide HTML; seam isolated for unit testing. */
    protected function renderSlideHtml(GenerationContext $ctx, StorySlide $slide, int $index, int $total, bool $transparent): string
    {
        return $this->renderTemplate('Story', $ctx->theme, [
            'headline'    => $slide->headline,
            'subline'     => $slide->subline,
            'role'        => $slide->role->value,
            'slideIndex'  => $index,
            'slideTotal'  => $total,
            'sourceLabel' => $ctx->document->sourceLabel,
            'transparent' => $transparent,
            // Visible corner label, null when the aiLabelImages setting is off (ADR-005).
            'aiLabel' => $ctx->aiLabel->imageLabel,
        ]);
    }

    private function backgroundPrompt(GenerationContext $ctx): string
    {
        $prompt = sprintf(
            'Vertical 9:16 abstract background for an Instagram story about "%s". No text, soft '
            . 'gradients, leave space top and bottom for overlaid copy. Theme: %s.',
            $ctx->brief->title,
            match (Theme::fromStored($ctx->theme)) {
                Theme::Lufox   => 'calm brand blue and anthracite on warm beige, flat',
                Theme::Neutral => 'neutral light',
            },
        );

        // Prepend the editor-maintained style preamble (the steering nr-llm Configuration's
        // system prompt) so it is part of the exact prompt sent AND recorded in the metadata.
        $preamble = $this->imageGenerator->getPromptPreamble();

        return $preamble !== '' ? $preamble . "\n\n" . $prompt : $prompt;
    }
}
