<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Settings;

use OCA\FilesLock\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\Settings\IDelegatedSettings;
use OCP\Util;

class Admin implements IDelegatedSettings {
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'files_lock-admin');
		Util::addStyle(Application::APP_ID, 'files_lock-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	#[\Override]
	public function getSection(): string {
		return 'server';
	}

	#[\Override]
	public function getPriority(): int {
		return 90;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('File locks');
	}

	#[\Override]
	public function getAuthorizedAppConfig(): array {
		return [];
	}
}
