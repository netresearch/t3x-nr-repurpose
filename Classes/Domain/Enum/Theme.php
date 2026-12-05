<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Domain\Enum;

/**
 * The look of the rendered diagram, story, slide deck and handout, chosen per job.
 * Lufox is the default.
 */
enum Theme: string
{
    case Lufox   = 'lufox';
    case Neutral = 'neutral';

    /**
     * The theme a stored job value stands for. Only "neutral" selects the neutral theme; any
     * other value selects Lufox, including "nr" of the removed Netresearch theme, which a job
     * keeps until the upgrade wizard ThemeNrToLufoxUpgradeWizard has run.
     */
    public static function fromStored(string $value): self
    {
        return $value === self::Neutral->value ? self::Neutral : self::Lufox;
    }
}
