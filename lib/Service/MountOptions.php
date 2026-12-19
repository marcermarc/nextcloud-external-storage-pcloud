<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Service;

final class MountOptions {
	public static function root(array $options): int {
		$value = $options['root'] ?? '';
		if ($value === '') {
			return 0;
		}
		if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)
			|| (string)(int)$value !== (string)$value) {
			throw new \InvalidArgumentException('Expected a non-negative pCloud folder ID');
		}
		return (int)$value;
	}

	public static function region(array $options): int {
		return match ($options['locationid'] ?? '') {
			'', '1', 1 => 1,
			'2', 2 => 2,
			default => throw new \InvalidArgumentException('Expected pCloud region 1 or 2'),
		};
	}
}
