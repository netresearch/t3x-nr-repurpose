<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * The extension icon is the Lufox head in white on the brand-blue tile (lufox-branding,
 * references/typo3.md "Extension icon"). That the backend module keeps its own glyph is
 * checked against the registries in Tests/Functional/Configuration/IconRegistrationTest.
 */
final class IconsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The two paths of the head, from lufox_kopf_weiss.svg of the brand assets. */
    private const string HEAD_CHIN_PATH = 'M163.4742,360.0033';

    private const string HEAD_FACE_PATH = 'M366.4276,56.3897';

    public function testTheExtensionIconIsTheLufoxHeadOnTheBrandTile(): void
    {
        $svg = (string) file_get_contents(self::ROOT . '/Resources/Public/Icons/Extension.svg');

        self::assertMatchesRegularExpression('~<title>[^<]+ - Lufox Digital GmbH</title>~', $svg);
        self::assertStringContainsString('<rect width="64" height="64" rx="8" fill="#2563EB"/>', $svg);
        self::assertStringContainsString('<path fill="#FFFFFF" d="' . self::HEAD_CHIN_PATH, $svg);
        self::assertStringContainsString('<path fill="#FFFFFF" d="' . self::HEAD_FACE_PATH, $svg);
        // No Netresearch teal, no currentColor (the Extension Manager shows the file as <img>)
        // and no inline style (backend CSP, style-src-attr).
        self::assertStringNotContainsString('#2F99A4', $svg);
        self::assertStringNotContainsString('currentColor', $svg);
        self::assertStringNotContainsString('style', $svg);
    }
}
