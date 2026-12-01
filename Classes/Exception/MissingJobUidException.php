<?php

/*
 * Copyright (c) 2025-2026 Netresearch DTT GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrRepurpose\Exception;

use RuntimeException;

/**
 * Raised when a job still has no uid after it was persisted, so no message can name it.
 * Extends RuntimeException so existing catch contracts keep working.
 */
final class MissingJobUidException extends RuntimeException {}
