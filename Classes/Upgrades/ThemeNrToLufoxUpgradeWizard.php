<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Upgrades;

use Netresearch\NrRepurpose\Domain\Enum\Theme;
use TYPO3\CMS\Core\Attribute\UpgradeWizard;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Upgrades\DatabaseUpdatedPrerequisite;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardInterface;

/**
 * The Netresearch theme ("nr") was removed. Jobs that still name it are moved to the Lufox
 * theme, so the record shows the theme the job renders in.
 */
#[UpgradeWizard(ThemeNrToLufoxUpgradeWizard::IDENTIFIER)]
final readonly class ThemeNrToLufoxUpgradeWizard implements UpgradeWizardInterface
{
    public const string IDENTIFIER = 'nrRepurpose_themeNrToLufox';

    private const string TABLE = 'tx_nrrepurpose_domain_model_job';

    private const string REMOVED_THEME = 'nr';

    public function __construct(private ConnectionPool $connectionPool) {}

    public function getTitle(): string
    {
        return 'Repurpose: move jobs from the removed Netresearch theme to the Lufox theme';
    }

    public function getDescription(): string
    {
        return 'The Netresearch theme was removed. Jobs that still name it render in the Lufox theme already; '
            . 'this wizard stores the Lufox theme on them, so the record shows the theme it renders in.';
    }

    public function updateNecessary(): bool
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE)
            ->count('uid', self::TABLE, ['theme' => self::REMOVED_THEME]) > 0;
    }

    public function executeUpdate(): bool
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['theme' => Theme::Lufox->value], ['theme' => self::REMOVED_THEME]);

        return true;
    }

    /** @return list<class-string> */
    public function getPrerequisites(): array
    {
        return [DatabaseUpdatedPrerequisite::class];
    }
}
