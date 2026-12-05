<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Functional\Upgrades;

use Netresearch\NrRepurpose\Tests\Functional\AbstractFunctionalTestCase;
use Netresearch\NrRepurpose\Upgrades\ThemeNrToLufoxUpgradeWizard;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardRegistry;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The Netresearch theme ("nr") was removed; the upgrade wizard moves the jobs that still name
 * it to the Lufox theme and leaves every other theme as it is.
 */
final class ThemeNrToLufoxUpgradeWizardTest extends AbstractFunctionalTestCase
{
    private const string TABLE = 'tx_nrrepurpose_domain_model_job';

    private function seedJob(string $theme): int
    {
        $conn = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $conn->insert(self::TABLE, [
            'pid'   => 0, 'source_type' => 'url', 'source_value' => 'https://example.com/',
            'theme' => $theme, 'status' => 'queued',
        ]);

        return (int) $conn->lastInsertId();
    }

    private function themeOf(int $uid): string
    {
        $value = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['theme'], self::TABLE, ['uid' => $uid])
            ->fetchOne();
        self::assertIsString($value);

        return $value;
    }

    private function wizard(): ThemeNrToLufoxUpgradeWizard
    {
        $wizard = $this->get(UpgradeWizardRegistry::class)->getUpgradeWizard(ThemeNrToLufoxUpgradeWizard::IDENTIFIER);
        self::assertInstanceOf(ThemeNrToLufoxUpgradeWizard::class, $wizard);

        return $wizard;
    }

    public function testTheWizardIsRegisteredUnderItsIdentifier(): void
    {
        self::assertTrue($this->get(UpgradeWizardRegistry::class)->hasUpgradeWizard(ThemeNrToLufoxUpgradeWizard::IDENTIFIER));
    }

    public function testJobsWithTheRemovedThemeMoveToLufoxAndTheOthersStay(): void
    {
        $nr      = $this->seedJob('nr');
        $lufox   = $this->seedJob('lufox');
        $neutral = $this->seedJob('neutral');
        $wizard  = $this->wizard();

        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        self::assertSame('lufox', $this->themeOf($nr));
        self::assertSame('lufox', $this->themeOf($lufox));
        self::assertSame('neutral', $this->themeOf($neutral));
        self::assertFalse($wizard->updateNecessary());
    }

    public function testNoUpdateIsNecessaryWithoutAJobOfTheRemovedTheme(): void
    {
        $this->seedJob('lufox');
        $this->seedJob('neutral');

        self::assertFalse($this->wizard()->updateNecessary());
    }
}
