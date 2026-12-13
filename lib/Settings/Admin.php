<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Settings\IDelegatedSettings;

class Admin implements IDelegatedSettings {
	public function __construct(
		private IAppConfig $appConfig,
		private IL10N $l10n,
		private IRequest $request,
	) {
	}

	public function getForm(): TemplateResponse {
		$token = $this->appConfig->getValueString('externalstoragepcloud', 'access_token', '', true);

		return new TemplateResponse('externalstoragepcloud', 'settings/admin', [
			'clientId' => $this->appConfig->getValueString('externalstoragepcloud', 'client_id'),
			'message' => (string)$this->request->getParam('message', ''),
			'messageType' => (string)$this->request->getParam('messageType', ''),
			'hasClientSecret' => $this->appConfig->getValueString('externalstoragepcloud', 'client_secret', '', true) !== '',
			'isConnected' => $token !== '',
			'locationId' => $this->appConfig->getValueInt('externalstoragepcloud', 'locationid', 1),
		], TemplateResponse::RENDER_AS_BASE);
	}

	public function getSection(): string {
		return 'externalstorages';
	}

	public function getPriority(): int {
		return 35;
	}

	public function getName(): ?string {
		return $this->l10n->t('pCloud connection');
	}

	public function getAuthorizedAppConfig(): array {
		return [];
	}
}
