<?php

/*
 * Copyright (c) 2025-2026 Netresearch DTT GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Exception;

use RuntimeException;

/**
 * Raised when the bytes of an artifact cannot be written on their way into FAL storage.
 * Extends RuntimeException so existing catch contracts keep working.
 */
final class ArtifactWriteFailedException extends RuntimeException {}
