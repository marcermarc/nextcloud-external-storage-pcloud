<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Controller;

use OCA\ExternalStoragePcloud\Service\Connections;
use OCA\ExternalStoragePcloud\Service\PcloudClient;
use OCA\ExternalStoragePcloud\Service\WorkerClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;

/**
 * @psalm-api Nextcloud routes in appinfo/routes.php
 * @psalm-type SessionPairing = array{worker:string, flow:string, code:string, verifier:string, expires:int, account:string}
 * @psalm-type DirectState = array{state:string, expires:int, client?:string, account:string}
 */
final class OauthController extends Controller {
	private const STATE = 'pcloud_oauth_state';
	public const PAIRING = 'pcloud_pairing';
	private PcloudClient $api;
	private WorkerClient $worker;

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $config,
		private ISession $session,
		private IURLGenerator $urls,
		private Connections $connections,
		IClientService $clients,
	) {
		parent::__construct($appName, $request);
		$this->api = new PcloudClient($clients->newClient());
		$this->worker = new WorkerClient($clients->newClient());
	}

	// All routes retain Nextcloud's default administrator requirement.
	#[UseSession]
	public function start(string $account = ''): RedirectResponse {
		if ($account !== '' && !isset($this->connections->all()[$account])) {
			return $this->message('Unknown pCloud account.');
		}
		$this->session->remove(self::STATE);
		$this->session->remove(self::PAIRING);
		$origin = $this->config->getValueString($this->appName, 'worker_url');
		$callback = $this->urls->linkToRouteAbsolute($this->appName . '.oauth.callback');
		if ($origin !== '') {
			try {
				$pending = $this->worker->begin($origin, $callback);
				$this->session->set(self::PAIRING, $pending + ['account' => $account]);
				return $this->settings();
			} catch (\Exception) {
				return $this->message('Could not start pairing. Check the Worker URL and version.');
			}
		}
		$client = $this->config->getValueString($this->appName, 'client_id');
		if ($client === '' || $this->config->getValueString($this->appName, 'client_secret', '', true) === '') {
			return $this->message('Save the client credentials first.');
		}
		$state = bin2hex(random_bytes(32));
		$this->session->set(self::STATE, compact('state', 'account', 'client') + ['expires' => time() + 600]);
		return new RedirectResponse('https://my.pcloud.com/oauth2/authorize?' . http_build_query([
			'client_id' => $client,
			'response_type' => 'code',
			'redirect_uri' => $callback,
			'state' => $state,
		]));
	}

	#[UseSession]
	#[NoCSRFRequired]
	public function callback(string $state = '', string $code = '', string $locationid = ''): RedirectResponse {
		/** @var DirectState|null $pending */
		$pending = $this->session->get(self::STATE);
		if (!is_array($pending) || !hash_equals($pending['state'], $state) || $pending['expires'] <= time()) {
			return $this->message('The pCloud connection request expired or is invalid. Please try again.');
		}
		$this->session->remove(self::STATE);
		$origin = $this->config->getValueString($this->appName, 'worker_url');
		try {
			if ($origin !== '' || !isset($pending['client']) || $pending['client'] !== $this->config->getValueString($this->appName, 'client_id')
				|| $code === '' || !in_array($locationid, ['1', '2'], true)) {
				return $this->message('Authorization cancelled or connection settings changed.');
			}
			$region = (int)$locationid;
			$response = $this->api->request($region, '', 'oauth2_token', [
				'client_id' => $pending['client'],
				'client_secret' => $this->config->getValueString($this->appName, 'client_secret', '', true),
				'code' => $code,
			]);
			$token = $response['access_token'] ?? '';
			if (!is_string($token) || $token === '') {
				return $this->message('No access token was returned.');
			}
			$info = $this->api->request($region, $token, 'userinfo');
			$this->connections->save($token, $region, $info, $pending['account']);
			return $this->message('Account verified. Select it in the external storage list.', true);
		} catch (\UnexpectedValueException) {
			return $this->message('Account mismatch. Reconnect with the same account or add another one.');
		} catch (\Exception) {
			return $this->message('Connection failed. Check the OAuth settings and start a new login.');
		}
	}

	/** @return SessionPairing|null */
	private function pairing(): ?array {
		/** @var SessionPairing|null $pending */
		$pending = $this->session->get(self::PAIRING);
		return $pending;
	}

	#[UseSession]
	public function poll(string $flow): JSONResponse {
		$pending = $this->pairing();
		if (!is_array($pending) || !hash_equals($pending['flow'], $flow)) {
			return new JSONResponse(['status' => 'stale']);
		}
		$origin = $this->config->getValueString($this->appName, 'worker_url');
		if ($pending['expires'] <= time() || $pending['worker'] !== $origin) {
			return $this->finish('Pairing expired or settings changed. Start again.');
		}
		try {
			$result = $this->worker->poll($origin, $pending);
			if ($result['status'] === 'pending') {
				return new JSONResponse(['status' => 'pending']);
			}
			if ($result['status'] !== 'connected' || !isset($result['locationid'], $result['access_token'])) {
				return $this->finish('Pairing cancelled or expired. Start again.');
			}
			$region = $result['locationid'];
			$token = $result['access_token'];
			$info = $this->api->request($region, $token, 'userinfo');
			$this->connections->save($token, $region, $info, $pending['account']);
			return $this->finish('Account verified. Select it in the external storage list.', true);
		} catch (\UnexpectedValueException) {
			return $this->finish('Account mismatch. Reconnect with the same account or add another one.');
		} catch (\Exception) {
			return $this->finish('Pairing failed. Check the Worker and start again.');
		}
	}

	private function finish(string $message, bool $success = false): JSONResponse {
		$this->session->remove(self::PAIRING);
		$this->session->set('pcloud_notice', compact('message', 'success'));
		return new JSONResponse(['status' => $success ? 'connected' : 'failed']);
	}

	#[UseSession]
	public function cancel(string $flow): RedirectResponse {
		$pending = $this->pairing();
		if (is_array($pending) && hash_equals($pending['flow'], $flow)) {
			$this->session->remove(self::PAIRING);
			try {
				$this->worker->poll($this->config->getValueString($this->appName, 'worker_url'), $pending, true);
			} catch (\Exception) {
				// Local proof is gone. An unreachable Worker expires the flow independently.
			}
		}
		return $this->settings();
	}

	#[UseSession]
	public function disconnect(string $account): RedirectResponse {
		if (($this->pairing()['account'] ?? null) === $account) {
			$this->session->remove(self::PAIRING);
		}
		$this->connections->disconnect($account);
		return $this->message('Local credentials removed. Associated mounts are unavailable until reconnection.', true);
	}

	#[UseSession]
	public function verify(string $account): RedirectResponse {
		try {
			$data = $this->connections->get($account);
			$info = $this->api->request($data['region'], $data['token'], 'userinfo');
			$this->connections->save($data['token'], $data['region'], $info, $account);
			return $this->message('pCloud account verified.', true);
		} catch (\Exception) {
			return $this->message('Account verification failed. Check connectivity or reconnect.');
		}
	}

	#[UseSession]
	public function migrate(): RedirectResponse {
		$token = $this->config->getValueString($this->appName, 'access_token', '', true);
		$region = $this->config->getValueInt($this->appName, 'locationid', 1);
		try {
			if ($token === '') {
				return $this->message('No previous connection found.');
			}
			$info = $this->api->request($region, $token, 'userinfo');
			$this->connections->save($token, $region, $info);
			$this->config->deleteKey($this->appName, 'access_token');
			$this->config->deleteKey($this->appName, 'locationid');
			return $this->message('Previous connection imported.', true);
		} catch (\Exception) {
			return $this->message('Import failed. Check the previous token and region.');
		}
	}

	private function message(string $message, bool $success = false): RedirectResponse {
		$this->session->set('pcloud_notice', compact('message', 'success'));
		return $this->settings();
	}

	private function settings(): RedirectResponse {
		return new RedirectResponse($this->urls->linkToRoute('settings.AdminSettings.index', ['section' => 'externalstorages']) . '#pcloud-settings');
	}
}
