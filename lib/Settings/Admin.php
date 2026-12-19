<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Settings;

use OCA\ExternalStoragePcloud\AppInfo\Application;
use OCA\ExternalStoragePcloud\Controller\OauthController;
use OCA\ExternalStoragePcloud\Service\Connections;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\ISession;
use OCP\Settings\ISettings;

/**
 * @psalm-api Registered in appinfo/info.xml
 * @psalm-import-type Pairing from \OCA\ExternalStoragePcloud\Service\WorkerClient
 */
final class Admin implements ISettings {
	public function __construct(
		private IAppConfig $config,
		private ISession $session,
		private Connections $connections,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		/** @var array{message:string,success:bool}|null $notice */
		$notice = $this->session->get('pcloud_notice');
		$this->session->remove('pcloud_notice');
		$workerUrl = $this->config->getValueString(Application::APP_ID, 'worker_url');
		/** @var Pairing|null $pending */
		$pending = $this->session->get(OauthController::PAIRING);
		$pairing = null;
		if (is_array($pending)) {
			if ($workerUrl !== '' && $workerUrl === $pending['worker'] && $pending['expires'] > time()) {
				$pairing = ['flow' => $pending['flow'], 'code' => $pending['code']];
			} else {
				$this->session->remove(OauthController::PAIRING);
				$notice ??= ['success' => false, 'message' => 'Pairing expired or settings changed. Start again.'];
			}
		}
		return new TemplateResponse(Application::APP_ID, 'settings/admin', [
			'clientId' => $this->config->getValueString(Application::APP_ID, 'client_id'),
			'notice' => $notice,
			'workerUrl' => $workerUrl,
			'pairing' => $pairing,
			'hasClientSecret' => $this->config->getValueString(Application::APP_ID, 'client_secret', '', true) !== '',
			'legacy' => $this->config->getValueString(Application::APP_ID, 'access_token', '', true) !== '',
			'accounts' => $this->connections->all(),
		], TemplateResponse::RENDER_AS_BASE);
	}

	#[\Override]
	public function getSection(): string {
		return 'externalstorages';
	}

	#[\Override]
	public function getPriority(): int {
		return 35;
	}
}
