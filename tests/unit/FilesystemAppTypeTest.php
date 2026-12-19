<?php

declare(strict_types=1);

namespace Unit;

use PHPUnit\Framework\TestCase;

final class FilesystemAppTypeTest extends TestCase {
	public function testAppIsLoadedAsFilesystemExtension(): void {
		$info = simplexml_load_string(file_get_contents(__DIR__ . '/../../appinfo/info.xml'));

		self::assertNotFalse($info);
		self::assertTrue(isset($info->types->filesystem));
	}
}
