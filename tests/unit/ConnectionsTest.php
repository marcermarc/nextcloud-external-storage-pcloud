<?php

declare(strict_types=1);

namespace Unit;

use OCA\ExternalStoragePcloud\AppInfo\Application;
use OCA\ExternalStoragePcloud\Controller\OauthController;
use OCA\ExternalStoragePcloud\Lib\Backend\Pcloud;
use OCA\ExternalStoragePcloud\Lib\Storage\ConnectedStorage;
use OCA\ExternalStoragePcloud\Service\Connections;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class ConnectionsTest extends TestCase {
	private Connections $connections;
	private array $ids = [];

	protected function setUp(): void {
		$this->connections = Server::get(Connections::class);
	}

	protected function tearDown(): void {
		foreach ($this->ids as $id) {
			Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, 'account_' . $id);
		}
	}

	private function connect(int $region): string {
		$id = $this->connections->save('first-token', $region, ['userid' => 999990040, 'email' => 'offline@example.test']);
		$this->ids[] = $id;
		return $id;
	}

	public function testSystemMountAndReconnect(): void {
		$id = $this->connect(2);
		self::assertNotSame($id, $this->connect(1));
		self::assertTrue(Server::get(IAppConfig::class)->isSensitive(Application::APP_ID, 'account_' . $id, true));
		self::assertStringNotContainsString('first-token', json_encode($this->connections->all()));
		$backend = new Pcloud($this->createStub(IL10N::class), $id, 'Demo');
		self::assertFalse($backend->isAllowedVisibleFor(BackendService::VISIBILITY_PERSONAL));
		$storage = new StorageConfig();
		$storage->setType(StorageConfig::MOUNT_TYPE_ADMIN);
		$storage->setBackendOptions(['root' => '123']);
		$backend->manipulateStorageConfig($storage);
		self::assertSame(['root' => '123', 'pcloud_account' => $id], $storage->getBackendOptions());
		$mount = new ConnectedStorage($storage->getBackendOptions());
		$this->connections->save('renewed', 2, ['userid' => 999990040], $id);
		self::assertSame('renewed', $this->connections->get($id)['token']);
		self::assertSame($mount->getId(), (new ConnectedStorage($storage->getBackendOptions()))->getId());
		$this->connections->disconnect($id);
		$this->expectException(StorageNotAvailableException::class);
		new ConnectedStorage($storage->getBackendOptions());
	}

	public function testDifferentAccountCannotReplaceConnection(): void {
		$id = $this->connect(1);
		$this->expectException(\UnexpectedValueException::class);
		$this->connections->save('different', 1, ['userid' => 123], $id);
	}

	public function testPersonalMountRejected(): void {
		$backend = new Pcloud($this->createStub(IL10N::class), 'demo', 'Demo');
		$storage = new StorageConfig();
		$storage->setType(StorageConfig::MOUNT_TYPE_PERSONAL);
		$this->expectException(StorageNotAvailableException::class);
		$backend->manipulateStorageConfig($storage);
	}

	public function testCallbackValidatesStateAndUsesEuHostOnce(): void {
		$id = $this->connect(2);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn ($app, $key) => ['client_id' => 'client', 'client_secret' => 'secret'][$key] ?? '');
		$client = $this->createMock(IClient::class);
		$client->expects(self::exactly(2))->method('post')->willReturnCallback(function ($url, $options) {
			self::assertStringStartsWith('https://eapi.pcloud.com/', $url);
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			if (str_ends_with($url, 'oauth2_token')) {
				self::assertSame('secret', $options['body']['client_secret']);
				self::assertSame('code', $options['body']['code']);
				$response->method('getBody')->willReturn('{"result":0,"access_token":"new"}');
			} else {
				self::assertSame('Bearer new', $options['headers']['Authorization']);
				$response->method('getBody')->willReturn('{"result":0,"userid":999990040}');
			}
			return $response;
		});
		$service = $this->createStub(IClientService::class);
		$service->method('newClient')->willReturn($client);
		$session = Server::get(ISession::class);
		$controller = new OauthController(Application::APP_ID, Server::get(IRequest::class), $config,
			$session, Server::get(IURLGenerator::class), $this->connections, $service);
		$controller->start($id);
		$controller->callback('invalid', 'code', '2');
		self::assertFalse($session->get('pcloud_notice')['success']);
		$url = $controller->start($id)->getRedirectURL();
		parse_str(parse_url($url, PHP_URL_QUERY), $params);
		$controller->callback($params['state'], 'code', '2');
		self::assertTrue($session->get('pcloud_notice')['success']);
		self::assertSame('new', $this->connections->get($id)['token']);
		$controller->callback($params['state'], 'code', '2');
		self::assertFalse($session->get('pcloud_notice')['success']);
	}
}
