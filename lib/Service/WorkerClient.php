<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

use OCP\Http\Client\IClient;

/** @psalm-type Pairing = array{worker:string, flow:string, code:string, verifier:string, expires:int, account?:string} */
final class WorkerClient {
	public function __construct(private IClient $http) {
	}

	/** Only HTTPS origins on the standard port. Never follow a server-supplied exchange URL. */
	public static function origin(string $input): string {
		$url = strtolower(trim($input));
		if (!preg_match('~^https://([a-z0-9.-]+)/?$~D', $url, $parts)
			|| !str_contains($parts[1], '.') || str_ends_with($parts[1], '.')
			|| filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
			|| filter_var($parts[1], FILTER_VALIDATE_IP) !== false) {
			throw new \InvalidArgumentException('Invalid Worker URL');
		}
		return 'https://' . $parts[1];
	}

	/** @return Pairing */
	public function begin(string $origin, string $nextcloudUrl): array {
		$parts = parse_url($nextcloudUrl);
		if (!isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
			throw new \InvalidArgumentException('Cannot determine Nextcloud origin');
		}
		$site = strtolower($parts['scheme'] . '://' . $parts['host']);
		if (isset($parts['port']) && $parts['port'] !== ($parts['scheme'] === 'https' ? 443 : 80)) {
			$site .= ':' . $parts['port'];
		}
		$verifier = bin2hex(random_bytes(32));
		$expires = time() + 300;
		$response = $this->post($origin, '/start', [
			'site' => $site,
			'challenge' => hash('sha256', $verifier),
		]);
		$flow = $response['flow'] ?? null;
		$code = $response['code'] ?? null;
		if (!is_string($flow) || !preg_match('/^[a-f0-9]{64}$/D', $flow)
			|| !is_string($code) || !preg_match('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/D', $code)
			|| ($response['expires_in'] ?? null) !== 300) {
			throw new \RuntimeException('Invalid pairing response');
		}
		return compact('flow', 'code', 'verifier', 'expires') + ['worker' => $origin];
	}

	/**
	 * @param Pairing $pending
	 * @return array{status:'pending'|'invalid'|'denied'}|array{status:'connected',locationid:1|2,access_token:string}
	 */
	public function poll(string $origin, #[\SensitiveParameter] array $pending, bool $cancel = false): array {
		if ($origin === '' || $pending['worker'] !== $origin || $pending['expires'] <= time()) {
			throw new \RuntimeException('Invalid pairing session');
		}
		$data = $this->post($origin, $cancel ? '/cancel' : '/poll', [
			'flow' => $pending['flow'], 'verifier' => $pending['verifier'],
		]);
		$status = $data['status'] ?? '';
		if (in_array($status, ['pending', 'invalid', 'denied'], true)) {
			return ['status' => $status];
		}
		if ($cancel || $status !== 'connected' || !isset($data['locationid'], $data['access_token'])
			|| !in_array($data['locationid'], [1, 2], true)
			|| !is_string($data['access_token']) || $data['access_token'] === ''
			|| preg_match('/[\x00-\x20\x7f]/', $data['access_token'])) {
			throw new \RuntimeException('Invalid Worker response');
		}
		return ['status' => 'connected', 'locationid' => $data['locationid'], 'access_token' => $data['access_token']];
	}

	private function post(string $origin, string $path, #[\SensitiveParameter] array $data): array {
		$response = $this->http->post(self::origin($origin) . $path, [
			'allow_redirects' => false,
			'connect_timeout' => 8,
			'timeout' => 25,
			'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
			'body' => json_encode($data, JSON_THROW_ON_ERROR),
		]);
		if ($response->getStatusCode() !== 200) {
			throw new \RuntimeException('Worker request failed');
		}
		$body = $response->getBody();
		if (!is_string($body)) {
			throw new \RuntimeException('Expected a JSON body from the Worker');
		}
		$result = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
		if (!is_array($result)) {
			throw new \RuntimeException('Expected an object from the Worker');
		}
		return $result;
	}
}
