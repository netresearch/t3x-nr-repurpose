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
use Netresearch\NrRepurpose\Domain\Enum\Theme;
use Netresearch\NrRepurpose\Generator\Image\ImageGeneratorInterface;
use Netresearch\NrRepurpose\Generator\Support\DiagramBodySanitizer;
use Netresearch\NrRepurpose\Persistence\JobProcessingRepository;
use Netresearch\NrRepurpose\Pipeline\GenerationContext;
use Netresearch\NrRepurpose\Pipeline\SourceMaterial;
use Netresearch\NrRepurpose\Provenance\DigitalSourceType;
use Netresearch\NrRepurpose\Rendering\HtmlToImageRendererInterface;
use Netresearch\NrRepurpose\Rendering\ImageCompositorInterface;
use Netresearch\NrRepurpose\Resource\JobFileStorage;
use Netresearch\NrRepurpose\Service\CallerSource;
use Netresearch\NrRepurpose\Service\JobLlmOptions;
use Netresearch\NrRepurpose\Service\TextCompletionInterface;
use Netresearch\NrRepurpose\SourceReview\SourceReviewGate;
use Psr\Log\LoggerInterface;
use Throwable;
use TYPO3\CMS\Core\View\ViewFactoryInterface;

/**
 * Produces a branded diagram in three artifact rows for empirical comparison (spec §8):
 *   - html      : LLM-built branded HTML rendered opaque to PNG (labels 100% correct, reference)
 *   - html_bg   : DALL-E background image + the same HTML rendered transparent + compositor overlay
 *   - ki_image  : full DALL-E text-to-image from a content-derived prompt (fully AI-rendered, weakest)
 *
 * The diagram width is 1200px, auto-height. The LLM body call is budget-middleware guarded;
 * the two image-generation calls (Specialized, not middleware-guarded) are gated manually. An
 * image variant that is over budget / unavailable is marked failed; the html variant has no
 * Specialized call so it always proceeds (so a budget-starved run still yields one usable diagram).
 */
class SchaubildGenerator extends AbstractGenerator
{
    use RendersThemeTemplates;

    private const int WIDTH = 1200;

    // Default gpt-image landscape size; a layout snippet may override it via its
    // metadata {"imageSize":"WxH"} (see AbstractGenerator::resolveImageSize()).
    private const string IMAGE_SIZE = '1536x1024';

    private const float IMAGE_COST = 0.05;

    private const string HTML_SYSTEM_PROMPT = 'You are an information designer. Output a raw HTML fragment only — '
        . 'no Markdown, no code fences.';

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
    ) {
        parent::__construct($jobs, $budget, $logger);
    }

    protected function viewFactory(): ViewFactoryInterface
    {
        return $this->viewFactory;
    }

    public function supports(GenerationContext $ctx): bool
    {
        return $ctx->job->wantSchaubild;
    }

    public function generate(GenerationContext $ctx): bool
    {
        $jobUid = $ctx->jobUid();

        $ctx->progress?->step('Schaubild: building HTML', 0.05);

        try {
            $htmlOpaque  = $this->renderDiagramHtml($ctx, false);
            $opaqueHints = $this->completion->lastGuardrailHints();
        } catch (Throwable $e) {
            // The html and ki_image variants are built from this text, so none can
            // follow. The reason belongs on an artifact: the job's other formats go on.
            $this->failArtifactFrom($this->jobs->insertArtifact($jobUid, ArtifactType::Schaubild, 'html', 0, ArtifactStatus::Pending), $jobUid, 'Schaubild', $e);

            return false;
        }

        // A second completion, with a text of its own: a stop on it costs the
        // html_bg variant alone.
        $htmlTransparent   = '';
        $transparentHints  = [];
        $transparentFailed = null;
        try {
            // The transparent render only feeds the html_bg variant, which a missing
            // generate_vision grant refuses anyway: skip its completion call then.
            if ($ctx->grants->vision) {
                $htmlTransparent  = $this->renderDiagramHtml($ctx, true);
                $transparentHints = $this->completion->lastGuardrailHints();
            }
        } catch (Throwable $e) {
            $transparentFailed = $e;
        }

        // The exact diagram-body LLM prompts, recorded in every variant's metadata
        // (transparency: the result view shows what was actually sent).
        $llmPrompts = ['system' => $this->diagramSystemPrompt($ctx), 'user' => $this->diagramBodyPrompt($ctx)];
        // Layout snippets may hint a custom AI-image size; resolved once so an invalid
        // hint logs a single warning. The html variant (Chromium render) is unaffected.
        $imageSize = $this->resolveImageSize($ctx->snippets->schaubildImageSize, self::IMAGE_SIZE);

        $ctx->progress?->step('Schaubild: variant html (1/3)', 0.4);
        // Each text variant carries the hints on its own text. The ki_image variant is an
        // image from a prompt of its own and shows no generated text, so it carries none.
        $ok = $this->generateHtmlVariant($ctx, $jobUid, $htmlOpaque, $llmPrompts, $opaqueHints);
        $ctx->progress?->step('Schaubild: variant html_bg (2/3)', 0.6);
        if ($transparentFailed instanceof Throwable) {
            $this->failArtifactFrom($this->jobs->insertArtifact($jobUid, ArtifactType::Schaubild, 'html_bg', 0, ArtifactStatus::Pending), $jobUid, 'Schaubild', $transparentFailed);
        } else {
            $ok = $this->generateHtmlBgVariant($ctx, $jobUid, $htmlTransparent, $llmPrompts, $imageSize, $transparentHints) || $ok;
        }

        $ctx->progress?->step('Schaubild: variant ki_image (3/3)', 0.8);
        if ($this->generateKiImageVariant($ctx, $jobUid, $htmlOpaque, $imageSize)) {
            return true;
        }

        return $ok;
    }

    /**
     * Variant 1 — deterministic Chromium screenshot of the branded HTML.
     *
     * @param array{system: string, user: string}        $llmPrompts
     * @param list<array{kind: string, message: string}> $hints
     */
    private function generateHtmlVariant(
        GenerationContext $ctx,
        int $jobUid,
        string $html,
        array $llmPrompts,
        array $hints,
    ): bool {
        $artifactUid = $this->jobs->insertArtifact(
            $jobUid,
            ArtifactType::Schaubild,
            'html',
            0,
            ArtifactStatus::Pending,
        );
        $pngPath = null;
        try {
            $this->reviewArtifact(
                $ctx,
                $artifactUid,
                SourceReviewGate::htmlText($html),
                'diagram text (rendered image not inspected)',
            );
            // AI-written copy set into the human-made branded template.
            $provenance = $this->provenance(
                $ctx,
                DigitalSourceType::CompositeWithTrainedAlgorithmicMedia,
            );
            $pngPath = $this->renderer->render($html, self::WIDTH, null, 2.0, false);
            $file    = $this->fileStorage->store(
                (string) file_get_contents($pngPath),
                'schaubild-html.png',
                $provenance,
                $ctx->brief->title,
            );

            return $this->storeArtifact(
                $artifactUid,
                $jobUid,
                [
                    'file_uid'    => $file->getUid(),
                    'source_html' => $html,
                    'metadata'    => json_encode(
                        [
                            'variant' => 'html',
                            'width'   => self::WIDTH,
                            'prompts' => $this->promptsMetadata(
                                system: $llmPrompts['system'],
                                user: $llmPrompts['user'],
                            ),
                            'aiLabel' => $provenance->toArray(),
                        ] + $this->guardrailHintsMetadata($hints),
                        JSON_THROW_ON_ERROR,
                    ),
                    'status' => ArtifactStatus::Done->value,
                ],
            );
        } catch (Throwable $e) {
            $this->failArtifactFrom(
                $artifactUid,
                $jobUid,
                'Schaubild html variant',
                $e,
            );

            return false;
        } finally {
            // Also when the render or the FAL write fails: the worker runs long.
            $this->discardRenderedFile($pngPath);
        }
    }

    /**
     * Variant 2 — AI background image, transparent HTML overlay composited on top.
     *
     * @param array{system: string, user: string}        $llmPrompts
     * @param list<array{kind: string, message: string}> $hints
     */
    private function generateHtmlBgVariant(
        GenerationContext $ctx,
        int $jobUid,
        string $transparentHtml,
        array $llmPrompts,
        string $imageSize,
        array $hints,
    ): bool {
        $artifactUid = $this->jobs->insertArtifact(
            $jobUid,
            ArtifactType::Schaubild,
            'html_bg',
            0,
            ArtifactStatus::Pending,
        );
        if (!$ctx->grants->vision) {
            $this->failArtifact(
                $artifactUid,
                $jobUid,
                self::DENIED_VISION,
                FailureReason::NotPermitted,
            );

            return false;
        }

        if (!$this->specializedAllowed(
            $ctx,
            self::IMAGE_COST,
            $this->imageGenerator->isAvailable(),
        )) {
            $this->failArtifact(
                $artifactUid,
                $jobUid,
                'AI budget exhausted or image service unavailable',
                FailureReason::BudgetOrService,
            );

            return false;
        }

        $tmpDir = null;
        $fgPath = null;
        try {
            $bgPrompt  = $this->backgroundPrompt($ctx);
            $candidate = "Diagram overlay text:\n" . SourceReviewGate::htmlText($transparentHtml) . "\n\nBackground image prompt:\n" . $bgPrompt;
            $this->reviewArtifact(
                $ctx,
                $artifactUid,
                $candidate,
                'diagram overlay text and background image prompt (rendered image not inspected)',
            );
            $tmpDir = $this->makeTempDir();
            $bgPath = $tmpDir . '/bg.png';
            $ctx->progress?->step(
                'Schaubild: generating background image',
                0.65,
            );
            $this->imageGenerator->generateToFile(
                $bgPrompt,
                $imageSize,
                $bgPath,
            );

            $fgPath = $this->renderer->render(
                $transparentHtml,
                self::WIDTH,
                null,
                2.0,
                true,
            );
            $outPath = $tmpDir . '/composited.png';
            $this->compositor->overlay($bgPath, $fgPath, $outPath);

            $provenance = $this->provenance(
                $ctx,
                DigitalSourceType::CompositeWithTrainedAlgorithmicMedia,
                ['image' => $this->imageGenerator->getModel()],
            );
            $file = $this->fileStorage->store(
                (string) file_get_contents($outPath),
                'schaubild-html-bg.png',
                $provenance,
                $ctx->brief->title,
            );

            return $this->storeArtifact(
                $artifactUid,
                $jobUid,
                [
                    'file_uid'    => $file->getUid(),
                    'source_html' => $transparentHtml,
                    'metadata'    => json_encode(
                        [
                            'variant' => 'html_bg',
                            'bgModel' => $this->imageGenerator->getModel(),
                            'prompts' => $this->promptsMetadata(
                                system: $llmPrompts['system'],
                                user: $llmPrompts['user'],
                                image: $bgPrompt,
                                imageModel: $this->imageGenerator->getModel(),
                                imageSize: $imageSize,
                            ),
                            'aiLabel' => $provenance->toArray(),
                        ] + $this->guardrailHintsMetadata($hints),
                        JSON_THROW_ON_ERROR,
                    ),
                    'status' => ArtifactStatus::Done->value,
                ],
            );
        } catch (Throwable $e) {
            $this->failArtifactFrom(
                $artifactUid,
                $jobUid,
                'Schaubild html_bg variant',
                $e,
            );

            return false;
        } finally {
            $this->discardRenderedFile($fgPath);
            $this->removeTempDir($tmpDir);
        }
    }

    /** Variant 3 — full AI text-to-image from a content-derived prompt (no img2img available). */
    private function generateKiImageVariant(
        GenerationContext $ctx,
        int $jobUid,
        string $referenceHtml,
        string $imageSize,
    ): bool {
        $artifactUid = $this->jobs->insertArtifact(
            $jobUid,
            ArtifactType::Schaubild,
            'ki_image',
            0,
            ArtifactStatus::Pending,
        );
        if (!$ctx->grants->vision) {
            $this->failArtifact(
                $artifactUid,
                $jobUid,
                self::DENIED_VISION,
                FailureReason::NotPermitted,
            );

            return false;
        }

        if (!$this->specializedAllowed(
            $ctx,
            self::IMAGE_COST,
            $this->imageGenerator->isAvailable(),
        )) {
            $this->failArtifact(
                $artifactUid,
                $jobUid,
                'AI budget exhausted or image service unavailable',
                FailureReason::BudgetOrService,
            );

            return false;
        }

        $tmpDir = null;
        try {
            $tmpDir   = $this->makeTempDir();
            $outPath  = $tmpDir . '/ki.png';
            $kiPrompt = $this->kiImagePrompt($ctx);
            $this->reviewArtifact(
                $ctx,
                $artifactUid,
                $kiPrompt,
                'image generation prompt (finished image not inspected)',
            );
            $this->imageGenerator->generateToFile(
                $kiPrompt,
                $imageSize,
                $outPath,
            );

            // Fully model-rendered. The visible corner label is not applied here: this
            // variant never passes the HTML renderer (ADR-005).
            $provenance = $this->provenance(
                $ctx,
                DigitalSourceType::TrainedAlgorithmicMedia,
                ['image' => $this->imageGenerator->getModel()],
            );
            $file = $this->fileStorage->store(
                (string) file_get_contents($outPath),
                'schaubild-ki.png',
                $provenance,
                $ctx->brief->title,
            );

            return $this->storeArtifact(
                $artifactUid,
                $jobUid,
                [
                    'file_uid'    => $file->getUid(),
                    'source_html' => $referenceHtml,
                    'metadata'    => json_encode(
                        [
                            'variant' => 'ki_image',
                            'model'   => $this->imageGenerator->getModel(),
                            'prompts' => $this->promptsMetadata(
                                image: $kiPrompt,
                                imageModel: $this->imageGenerator->getModel(),
                                imageSize: $imageSize,
                            ),
                            'aiLabel' => $provenance->toArray(),
                        ],
                        JSON_THROW_ON_ERROR,
                    ),
                    'status' => ArtifactStatus::Done->value,
                ],
            );
        } catch (Throwable $e) {
            $this->failArtifactFrom(
                $artifactUid,
                $jobUid,
                'Schaubild ki_image variant',
                $e,
            );

            return false;
        } finally {
            $this->removeTempDir($tmpDir);
        }
    }

    /**
     * The system prompt of the diagram-body LLM call: role, the source-material rule, the
     * task, the output language and the editor's Schaubild snippets — everything the
     * extension decides. Recorded in the artifact metadata (prompts.system).
     */
    private function diagramSystemPrompt(GenerationContext $ctx): string
    {
        $prompt = self::HTML_SYSTEM_PROMPT . "\n\n" . SourceMaterial::SYSTEM_RULE . "\n\n"
            . 'Task: Produce the inner HTML body of an INFOGRAPHIC that visualises the source material — '
            . 'not a text document. Lay it out as distinct visual blocks (cards / columns / a simple flow), '
            . 'each with a short heading and the key figure or term made prominent; use inline CSS '
            . 'styles for layout, spacing, colour accents and typographic hierarchy. Avoid long '
            . 'paragraphs and plain bullet lists. Self-contained HTML only (no <html>/<head>, no '
            . 'external assets). Keep every label, number and term exactly as given. '
            . 'Write text in ' . SourceMaterial::language($ctx->brief->language) . '.';
        if ($ctx->snippets->schaubildSections !== '') {
            $prompt .= "\n\n" . $ctx->snippets->schaubildSections;
        }

        return $prompt;
    }

    /**
     * The user prompt of the diagram-body LLM call: only the source-derived brief fields,
     * as one SourceMaterial block. Recorded in the artifact metadata (prompts.user).
     */
    private function diagramBodyPrompt(GenerationContext $ctx): string
    {
        $brief = $ctx->brief;

        return SourceMaterial::wrap(sprintf(
            "Title: %s\nSummary: %s\nKey points:\n- %s",
            $brief->title,
            $brief->summary,
            implode("\n- ", $brief->keyPoints),
        ));
    }

    /**
     * Build the branded diagram HTML: ask the LLM for the diagram BODY (factual content),
     * then wrap it in the theme template (StandaloneView). Seam isolated for unit testing.
     */
    protected function renderDiagramHtml(GenerationContext $ctx, bool $transparent): string
    {
        $brief   = $ctx->brief;
        $options = JobLlmOptions::forJob((new ChatOptions(
            temperature: 0.3,
            systemPrompt: $this->diagramSystemPrompt($ctx),
            beUserUid: $ctx->beUser,
            plannedCost: 0.03,
        ))->withCallerSource(CallerSource::EXTENSION, CallerSource::GENERATE_DIAGRAM), $ctx->job);
        // The body is model output steered by the source text: only static, styled markup
        // reaches the template, which outputs it unescaped.
        $bodyHtml = DiagramBodySanitizer::sanitize(self::stripCodeFences($this->completion->completeMarkdown($this->diagramBodyPrompt($ctx), $options)));

        return $this->renderTemplate('Schaubild', $ctx->theme, [
            'title'       => $brief->title,
            'bodyHtml'    => $bodyHtml,
            'transparent' => $transparent,
            'language'    => $brief->language,
            // Visible corner label, null when the aiLabelImages setting is off (ADR-005).
            'aiLabel' => $ctx->aiLabel->imageLabel,
        ]);
    }

    /**
     * Strip a single Markdown code fence the LLM sometimes wraps the HTML fragment in
     * (```html … ```), which would otherwise render as literal text. Plain string ops
     * (no regex) keep this simple and backtracking-safe.
     */
    protected static function stripCodeFences(string $html): string
    {
        $trimmed = trim($html);
        if (!str_starts_with($trimmed, '```')) {
            return $trimmed;
        }

        // Drop the opening fence (``` plus an optional language tag): up to the first
        // newline for a multi-line fence, or — for a single-line fence like
        // "```html<p>…</p>```" — up to the first '<' so the HTML fragment is preserved.
        $newlinePos = strpos($trimmed, "\n");
        if ($newlinePos !== false) {
            $trimmed = substr($trimmed, $newlinePos + 1);
        } else {
            $tagPos  = strpos($trimmed, '<');
            $trimmed = $tagPos !== false ? substr($trimmed, $tagPos) : '';
        }

        // Drop a trailing closing fence.
        $trimmed = rtrim($trimmed);
        if (str_ends_with($trimmed, '```')) {
            $trimmed = substr($trimmed, 0, -3);
        }

        return trim($trimmed);
    }

    private function backgroundPrompt(GenerationContext $ctx): string
    {
        return $this->withImagePreamble(sprintf(
            'Abstract, subtle background for an infographic about "%s". Soft gradients, no text, '
            . 'leave the center calm for an overlay. Theme: %s.',
            $ctx->brief->title,
            match (Theme::fromStored($ctx->theme)) {
                Theme::Lufox   => 'calm brand blue and anthracite on warm beige, flat',
                Theme::Neutral => 'neutral light',
            },
        ) . $this->imageHints($ctx));
    }

    private function kiImagePrompt(GenerationContext $ctx): string
    {
        $keyPoints = implode('; ', $ctx->brief->keyPoints);

        return $this->withImagePreamble(sprintf(
            'A polished infographic/diagram illustrating "%s". Key points: %s. '
            . 'Flat modern style, clear sections and arrows.',
            $ctx->brief->title,
            $keyPoints,
        ) . $this->imageHints($ctx));
    }

    /**
     * Prepend the editor-maintained style preamble (the steering nr-llm Configuration's
     * system prompt) so it is part of the exact prompt sent AND recorded in the metadata.
     * Empty preamble keeps the prompt byte-identical.
     */
    private function withImagePreamble(string $prompt): string
    {
        $preamble = $this->imageGenerator->getPromptPreamble();

        return $preamble !== '' ? $preamble . "\n\n" . $prompt : $prompt;
    }

    /**
     * Style/audience guidance for the image prompts, woven in from the job's resolved
     * prompt snippets. Empty without snippets, keeping the prompts byte-identical.
     */
    private function imageHints(GenerationContext $ctx): string
    {
        $hints = '';
        if ($ctx->snippets->styleHint !== '') {
            $hints .= ' Visual style: ' . $ctx->snippets->styleHint;
        }

        if ($ctx->snippets->audienceHint !== '') {
            $hints .= ' Target audience: ' . $ctx->snippets->audienceHint;
        }

        return $hints;
    }
}
