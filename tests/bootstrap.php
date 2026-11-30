<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Server;

if (!defined('PHPUNIT_RUN')) {
	define('PHPUNIT_RUN', 1);
}

require_once __DIR__ . '/../../../lib/base.php';
require_once __DIR__ . '/../../../tests/autoload.php';

\OC::$composerAutoloader->addPsr4('OCA\\FilesLock\\Tests\\', __DIR__ . '/', true);

Server::get(IAppManager::class)->loadApp('files_lock');

// files_sharing stops updating share mounts right away once a process has been
// handling share events for longer than this, which a whole test run always does
Server::get(IAppConfig::class)->setValueFloat('files_sharing', 'update_cutoff_time', -1);
