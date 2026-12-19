<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Controller;

use OCA\ExternalStoragePcloud\Service\WorkerClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;

/** @psalm-api Nextcloud routes in appinfo/routes.php */
final class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $config,
		private ISession $session,
		private IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[UseSession]
	public function worker(string $url): RedirectResponse {
		try {
			$origin = trim($url) === '' ? '' : WorkerClient::origin($url);
			$this->config->setValueString($this->appName, 'worker_url', $origin);
			$this->session->remove('pcloud_oauth_state');
			$this->session->remove(OauthController::PAIRING);
			$success = true;
			$message = $origin === '' ? 'Direct OAuth selected.' : 'Worker URL saved. Test it by connecting an account.';
		} catch (\InvalidArgumentException) {
			$success = false;
			$message = 'Enter an HTTPS origin without a path, query or port.';
		}
		$this->session->set('pcloud_notice', compact('message', 'success'));
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'externalstorages']) . '#pcloud-settings');
	}

	#[UseSession]
	public function save(): RedirectResponse {
		$id = trim((string)$this->request->getParam('client_id', ''));
		$secret = trim((string)$this->request->getParam('client_secret', ''));
		$previous = $this->config->getValueString($this->appName, 'client_id');
		$success = false;
		if (!preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $id)) {
			$message = 'Invalid pCloud Client ID.';
		} elseif ($secret === '' && ($previous !== $id || $this->config->getValueString($this->appName, 'client_secret', '', true) === '')) {
			$message = 'Enter a secret for this Client ID.';
		} else {
			if ($secret !== '') {
				$this->config->setValueString($this->appName, 'client_secret', $secret, lazy: true, sensitive: true);
			}
			$this->config->setValueString($this->appName, 'client_id', $id);
			$this->session->remove('pcloud_oauth_state');
			$success = true;
			$message = 'pCloud application credentials saved.';
		}
		$this->session->set('pcloud_notice', compact('message', 'success'));
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'externalstorages']) . '#pcloud-settings');
	}
}
