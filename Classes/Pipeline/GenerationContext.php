<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Pipeline;

use Netresearch\NrRepurpose\Domain\ValueObject\AiLabelSettings;
use Netresearch\NrRepurpose\Domain\ValueObject\CapabilityGrants;
use Netresearch\NrRepurpose\Domain\ValueObject\ContentBrief;
use Netresearch\NrRepurpose\Domain\ValueObject\JobSnapshot;
use Netresearch\NrRepurpose\Domain\ValueObject\ResolvedPromptSnippets;
use Netresearch\NrRepurpose\Domain\ValueObject\SourceDocument;
use Netresearch\NrRepurpose\SourceReview\SourceReviewGate;

/**
 * Bundled, immutable per-run pipeline state. Built by GenerationOrchestrator after ingestion
 * and analysis; consumed unchanged by every ArtifactGeneratorInterface implementation.
 *
 * The progress reporter is the only per-generator part: the orchestrator derives one
 * context per generator via withProgress() so each generator reports into its own
 * progress band. A null reporter (e.g. in unit tests) makes reporting a no-op.
 */
final readonly class GenerationContext
{
    /** @param array<string, mixed> $briefReview */
    public function __construct(
        public JobSnapshot $job,
        public SourceDocument $document,
        public ContentBrief $brief,
        public string $theme,   // 'lufox' | 'neutral'; the renderers read any other value as 'lufox'
        public int $beUser,     // for BudgetService::check()
        public ResolvedPromptSnippets $snippets = new ResolvedPromptSnippets(),
        public ?JobProgress $progress = null,
        // What the job owner's groups grant; none unless the orchestrator resolved it.
        public CapabilityGrants $grants = new CapabilityGrants(false, false),
        // AI-label settings of the run (ADR-005); the default shows no visible labels.
        public AiLabelSettings $aiLabel = new AiLabelSettings(),
        public ?SourceReviewGate $sourceReview = null,
        public array $briefReview = [],
    ) {}

    public function jobUid(): int
    {
        return $this->job->uid;
    }

    /** Derive the per-generator context carrying that generator's progress reporter. */
    public function withProgress(JobProgress $progress): self
    {
        return new self(
            $this->job,
            $this->document,
            $this->brief,
            $this->theme,
            $this->beUser,
            $this->snippets,
            $progress,
            $this->grants,
            $this->aiLabel,
            $this->sourceReview,
            $this->briefReview,
        );
    }
}
