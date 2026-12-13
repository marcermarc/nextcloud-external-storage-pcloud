<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AdminRequired;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use pCloud\Sdk\App as PcloudApp;
use pCloud\Sdk\Exception as PcloudException;
use Psr\Log\LoggerInterface;

class OauthController extends Controller {
	private const STATE_SESSION_KEY = 'pcloud_oauth_state';

	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private ISession $session,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	#[AdminRequired]
	#[NoCSRFRequired]
	public function start(): RedirectResponse {
		if (!$this->isAdmin()) {
			throw new \OCP\Files\ForbiddenException('Only administrators can connect the pCloud account.');
		}

		$clientId = trim($this->appConfig->getValueString($this->appName, 'client_id'));
		if ($clientId === '') {
			return $this->settingsMessage('error', 'Set the pCloud Client ID first.');
		}

		$state = bin2hex(random_bytes(32));
		$this->session->set(self::STATE_SESSION_KEY, $state);
		$client = new PcloudApp();
		$client->setAppKey($clientId);
		$client->setRedirectURI($this->callbackUrl());
		return new RedirectResponse($client->getAuthorizeCodeUrl() . '&state=' . rawurlencode($state));
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function callback(): RedirectResponse {
		$state = (string)$this->request->getParam('state', '');
		$expectedState = (string)$this->session->get(self::STATE_SESSION_KEY);
		$this->session->remove(self::STATE_SESSION_KEY);
		if ($expectedState === '' || !hash_equals($expectedState, $state)) {
			return $this->settingsMessage('error', 'OAuth state validation failed. Start the connection process again.');
		}

		$code = (string)$this->request->getParam('code', '');
		$locationId = (int)$this->request->getParam('locationid', 0);
		if ($code === '' || !in_array($locationId, [1, 2], true)) {
			return $this->settingsMessage('error', 'pCloud did not return a valid authorization code or region.');
		}

		$clientId = trim($this->appConfig->getValueString($this->appName, 'client_id'));
		$clientSecret = trim($this->appConfig->getValueString($this->appName, 'client_secret', '', true));
		if ($clientId === '' || $clientSecret === '') {
			return $this->settingsMessage('error', 'Configure the pCloud Client ID and Client Secret, then try again.');
		}

		try {
			$client = new PcloudApp();
			$client->setAppKey($clientId);
			$client->setAppSecret($clientSecret);
			$client->setRedirectURI($this->callbackUrl());
			$token = $client->getTokenFromCode($code, $locationId);
			if (empty($token['access_token'])) {
				return $this->settingsMessage('error', 'pCloud did not return an access token.');
			}

			$this->appConfig->setValueString($this->appName, 'access_token', (string)$token['access_token'], lazy: true, sensitive: true);
			$this->appConfig->setValueInt($this->appName, 'locationid', (int)$token['locationid'], sensitive: false);
			return $this->settingsMessage('success', 'pCloud account connected. You can now create a pCloud mount in External storage.');
		} catch (PcloudException $e) {
			$this->logger->error('pCloud OAuth token exchange failed: ' . $e->getMessage(), ['app' => $this->appName]);
			return $this->settingsMessage('error', 'Could not exchange the pCloud authorization code. Check the application settings and try again.');
		} catch (\Throwable $e) {
			$this->logger->error('Unexpected error during pCloud OAuth callback: ' . $e->getMessage(), ['app' => $this->appName]);
			return $this->settingsMessage('error', 'The pCloud connection failed. Check the Nextcloud log for details.');
		}
	}

	private function isAdmin(): bool {
		$user = $this->userSession->getUser();
		return $user !== null && $this->groupManager->isAdmin($user->getUID());
	}

	private function callbackUrl(): string {
		return $this->urlGenerator->linkToRouteAbsolute($this->appName . '.oauth.callback');
	}

	private function settingsMessage(string $type, string $message): RedirectResponse {
		$url = $this->urlGenerator->linkToRoute('settings.AdminSettings.index', ['section' => 'externalstorages']);
		return new RedirectResponse($url . '#pcloud-' . $type . '=' . rawurlencode($message));
	}
}
