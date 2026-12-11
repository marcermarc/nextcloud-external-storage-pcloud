<?php

declare(strict_types=1);

namespace Unit;

use PHPUnit\Framework\TestCase;

final class FilesystemAppTypeTest extends TestCase {
	public function testAppIsLoadedAsFilesystemExtension(): void {
		$info = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');

		self::assertNotFalse($info);
		self::assertNotEmpty($info->types->filesystem);
	}
}
