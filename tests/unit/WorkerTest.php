<?php

declare(strict_types=1);

namespace Unit;

use OCA\ExternalStoragePcloud\AppInfo\Application;
use OCA\ExternalStoragePcloud\Controller\OauthController;
use OCA\ExternalStoragePcloud\Service\Connections;
use OCA\ExternalStoragePcloud\Service\WorkerClient;
use OCA\ExternalStoragePcloud\Settings\Admin;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase {
	private const ORIGIN = 'https://oauth.example.org';
	private const CALLBACK = 'https://nc.example.org/nc/index.php/apps/externalstoragepcloud/oauth/callback';

	public static function invalidOrigins(): array {
		return [['http://oauth.example'], ['https://me:pass@origin.example'], ['https://oauth.example:5000'],
			['https://oauth.example/callback'], ['https://oauth.example?url=foo'], ['https://127.0.0.1'], ['https://localhost']];
	}

	#[DataProvider('invalidOrigins')]
	public function testInvalidOrigin(string $origin): void {
		$this->expectException(\InvalidArgumentException::class);
		WorkerClient::origin($origin);
	}

	public function testOriginNormalization(): void {
		self::assertSame(self::ORIGIN, WorkerClient::origin(' HTTPS://OAuth.example.org/ '));
	}

	public function testNeverSendVerifierToChangedWorker(): void {
		$http = $this->createMock(IClient::class);
		$http->expects(self::never())->method('post');
		$this->expectException(\RuntimeException::class);
		(new WorkerClient($http))->poll('https://new.example', ['worker' => self::ORIGIN]);
	}

	public function testWorkerFlowWithoutLocalSecret(): void {
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(function ($app, $key) {
			self::assertSame('worker_url', $key);
			return self::ORIGIN;
		});
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn(self::CALLBACK);
		$urls->method('linkToRoute')->willReturn('/settings');
		$flow = str_repeat('a', 64);
		$polls = 0;
		$challenge = '';
		$client = $this->createMock(IClient::class);
		$client->expects(self::exactly(4))->method('post')->willReturnCallback(function ($url, $options) use (&$challenge, $flow, &$polls) {
			self::assertFalse($options['allow_redirects']);
			if ($url === self::ORIGIN . '/start') {
				$body = json_decode($options['body'], true);
				self::assertSame('https://nc.example.org', $body['site']);
				self::assertSame(['site', 'challenge'], array_keys($body));
				$challenge = $body['challenge'];
				$result = ['flow' => $flow, 'code' => 'TEST-2345', 'expires_in' => 300];
			} elseif ($url === self::ORIGIN . '/poll') {
				$body = json_decode($options['body'], true);
				self::assertSame($challenge, hash('sha256', $body['verifier']));
				self::assertSame($flow, $body['flow']);
				self::assertSame(['flow', 'verifier'], array_keys($body));
				$result = $polls++ === 0 ? ['status' => 'pending'] : [
					'status' => 'connected', 'locationid' => 2, 'access_token' => 'demo-token',
				];
			} else {
				self::assertSame('https://eapi.pcloud.com/userinfo', $url);
				self::assertSame('Bearer demo-token', $options['headers']['Authorization']);
				$result = ['result' => 0, 'userid' => 999990050];
			}
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(json_encode($result));
			return $response;
		});
		$service = $this->createStub(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$connections = Server::get(Connections::class);
		$session = Server::get(ISession::class);
		$controller = new OauthController(Application::APP_ID, Server::get(IRequest::class), $config,
			$session, $urls, $connections, $service);
		$id = substr(hash('sha256', '2/999990050'), 0, 24);
		try {
			self::assertSame('/settings#pcloud-settings', $controller->start()->getRedirectURL());
			$pending = $session->get(OauthController::PAIRING);
			self::assertSame($challenge, hash('sha256', $pending['verifier']));
			self::assertSame('TEST-2345', $pending['code']);
			self::assertSame(['status' => 'stale'], $controller->poll('wrong')->getData());
			self::assertSame(['status' => 'pending'], $controller->poll($flow)->getData());
			self::assertSame(['status' => 'connected'], $controller->poll($flow)->getData());
			self::assertTrue($session->get('pcloud_notice')['success']);
			self::assertSame('demo-token', $connections->get($id)['token']);
			self::assertNull($session->get(OauthController::PAIRING));
			self::assertSame(['status' => 'stale'], $controller->poll($flow)->getData());
		} finally {
			Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, 'account_' . $id);
			$session->remove(OauthController::PAIRING);
			$session->remove('pcloud_notice');
		}
	}

	public function testPairingPageAndExpiry(): void {
		$session = Server::get(ISession::class);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key) => $key === 'worker_url' ? self::ORIGIN : '');
		$settings = new Admin($config, $session, Server::get(Connections::class));
		$public = ['flow' => str_repeat('c', 64), 'code' => 'ABCD-5678'];
		$data = $public + ['worker' => self::ORIGIN, 'verifier' => str_repeat('f', 64), 'account' => ''];
		try {
			$session->set(OauthController::PAIRING, $data + ['expires' => time() + 300]);
			$form = $settings->getForm();
			self::assertSame($public, $form->getParams()['pairing']);
			$html = $form->render();
			self::assertStringContainsString('ABCD-5678', $html);
			self::assertStringContainsString(self::ORIGIN . '/pair?flow=' . $data['flow'], $html);
			self::assertStringContainsString('referrerpolicy="origin"', $html);
			self::assertStringNotContainsString($data['verifier'], $html);
			$session->set(OauthController::PAIRING, $data + ['expires' => time() - 1]);
			self::assertNull($settings->getForm()->getParams()['pairing']);
			self::assertNull($session->get(OauthController::PAIRING));
		} finally {
			$session->remove(OauthController::PAIRING);
		}
	}

	public function testCancelAndTimeout(): void {
		$session = Server::get(ISession::class);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturn(self::ORIGIN);
		$flow = str_repeat('d', 64);
		$verifier = str_repeat('e', 64);
		$client = $this->createMock(IClient::class);
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('{"status":"denied"}');
		$client->expects(self::once())->method('post')->with(self::ORIGIN . '/cancel',
			self::callback(fn ($options) => json_decode($options['body'], true) === ['flow' => $flow, 'verifier' => $verifier]))->willReturn($response);
		$service = $this->createStub(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$controller = new OauthController(Application::APP_ID, Server::get(IRequest::class), $config,
			$session, $this->createStub(IURLGenerator::class), Server::get(Connections::class), $service);
		$data = compact('flow', 'verifier') + ['worker' => self::ORIGIN];
		try {
			$session->set(OauthController::PAIRING, $data + ['expires' => time() - 1]);
			self::assertSame(['status' => 'failed'], $controller->poll($flow)->getData());
			$session->set(OauthController::PAIRING, $data + ['expires' => time() + 300]);
			$controller->cancel('another-flow');
			self::assertIsArray($session->get(OauthController::PAIRING));
			$controller->cancel($flow);
			self::assertNull($session->get(OauthController::PAIRING));
		} finally {
			$session->remove(OauthController::PAIRING);
			$session->remove('pcloud_notice');
		}
	}
}
