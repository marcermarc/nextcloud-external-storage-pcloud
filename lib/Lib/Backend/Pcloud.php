<?php

declare(strict_types=1);

namespace OCA\ExternalStoragePcloud\Lib\Backend;

use OCA\Files_External\Lib\Backend\Backend;
use OCA\Files_External\Lib\DefinitionParameter;
use OCP\IL10N;

class Pcloud extends Backend {
	public function __construct(IL10N $l) {
		$this->setIdentifier('pcloud')
			->setStorageClass(\OCA\ExternalStoragePcloud\Lib\Storage\Pcloud::class)
			->setText($l->t('pCloud'))
			->addParameters([
				(new DefinitionParameter('access_token', $l->t('pCloud Access Token')))->setType(DefinitionParameter::VALUE_PASSWORD),
				(new DefinitionParameter('locationid', $l->t('pCloud region (1 = US, 2 = EU)')))->setFlag(DefinitionParameter::FLAG_OPTIONAL),
				(new DefinitionParameter('root', $l->t('pCloud folder ID (0 for the account root)')))->setFlag(DefinitionParameter::FLAG_OPTIONAL),
			]);
	}
}
