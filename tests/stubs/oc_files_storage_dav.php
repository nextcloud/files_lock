<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

abstract class DAV implements Storage {
	public function getPropfindPropertyValue(string $path, string $propertyName): mixed {
	}
}
