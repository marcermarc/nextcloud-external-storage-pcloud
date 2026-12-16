<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AdminRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
		parent::__construct($appName, $request);
	}

	#[AdminRequired]
	public function save(): TemplateResponse {
		if (!$this->isAdmin()) {
			return $this->renderSettings('Only administrators can change pCloud credentials.', false);
		}

		$clientId = trim((string)$this->request->getParam('client_id', ''));
		$clientSecret = trim((string)$this->request->getParam('client_secret', ''));
		if ($clientId === '') {
			return $this->renderSettings('pCloud Client ID is required.', false);
		}
		if (!$this->isValidClientId($clientId)) {
			return $this->renderSettings('pCloud Client ID contains invalid characters or is too long.', false);
		}

		$this->appConfig->setValueString($this->appName, 'client_id', $clientId);
		if ($clientSecret !== '') {
			$this->appConfig->setValueString($this->appName, 'client_secret', $clientSecret, lazy: true, sensitive: true);
		}

		return $this->renderSettings('pCloud application credentials saved.', true);
	}

	/**
	 * pCloud client IDs are opaque alphanumeric strings. Reject control characters,
	 * whitespace and overlong values to avoid storing malformed credentials.
	 */
	private function isValidClientId(string $clientId): bool {
		return preg_match('/^[A-Za-z0-9._\-]{1,128}$/', $clientId) === 1;
	}

	private function isAdmin(): bool {
		$user = $this->userSession->getUser();
		return $user !== null && $this->groupManager->isAdmin($user->getUID());
	}

	private function renderSettings(string $message, bool $success): TemplateResponse {
		return new TemplateResponse('externalstoragepcloud', 'settings/admin', [
			'clientId' => $this->appConfig->getValueString($this->appName, 'client_id'),
			'hasClientSecret' => $this->appConfig->getValueString($this->appName, 'client_secret', '', true) !== '',
			'isConnected' => $this->appConfig->getValueString($this->appName, 'access_token', '', true) !== '',
			'locationId' => $this->appConfig->getValueInt($this->appName, 'locationid', 1),
			'message' => $message,
			'messageType' => $success ? 'success' : 'error',
		], TemplateResponse::RENDER_AS_BASE);
	}
}
