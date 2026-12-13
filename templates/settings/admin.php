<?php

/** @var array $_ */
/** @var \OCP\IL10N $l */

script('externalstoragepcloud', 'admin');
style('externalstoragepcloud', 'admin');

$urlGenerator = \OCP\Server::get(\OCP\IURLGenerator::class);
$saveUrl = $urlGenerator->linkToRoute('externalstoragepcloud.settings.save');
$startUrl = $urlGenerator->linkToRoute('externalstoragepcloud.oauth.start');
$clientId = $_['clientId'];
$hasClientSecret = $_['hasClientSecret'];
$isConnected = $_['isConnected'];
$locationId = (int)$_['locationId'];
?>
<div class="section" id="pcloud-settings">
	<h2><?php p($l->t('pCloud connection')); ?></h2>
	<p><?php p($l->t('Set your pCloud OAuth application credentials once, then authorize the pCloud account for Nextcloud.')); ?></p>

	<form id="pcloud-credentials-form" action="<?php p($saveUrl); ?>" method="post">
		<input type="hidden" name="requesttoken" value="">
		<label for="pcloud-client-id"><?php p($l->t('pCloud Client ID')); ?></label>
		<input id="pcloud-client-id" name="client_id" type="text" value="<?php p($clientId); ?>" autocomplete="off" required>

		<label for="pcloud-client-secret"><?php p($l->t('pCloud Client Secret')); ?></label>
		<input id="pcloud-client-secret" name="client_secret" type="password" value="" autocomplete="new-password" <?php if (!$hasClientSecret) { print_unescaped('required'); } ?>>
		<p class="hint"><?php p($l->t('Leave blank to keep the currently saved secret.')); ?></p>

		<button type="submit" class="primary"><?php p($l->t('Save pCloud application credentials')); ?></button>
	</form>

	<?php if (!empty($_['message'])) { ?>
		<div class="msg <?php p($_['messageType'] === 'success' ? 'success' : 'error'); ?>"><?php p($_['message']); ?></div>
	<?php } ?>

	<div class="pcloud-connection-status">
		<strong><?php p($l->t('Account status:')); ?></strong>
		<?php if ($isConnected) { ?>
			<span class="success"><?php p($l->t('Connected')); ?></span>
		<?php } else { ?>
			<span><?php p($l->t('Not connected')); ?></span>
		<?php } ?>
	</div>

	<?php if ($isConnected) { ?>
		<p><?php p($l->t('Connected account region: %s', [$locationId === 2 ? 'Europe' : 'US'])); ?></p>
	<?php } ?>

	<p class="hint">
		<?php p($l->t('In your pCloud developer app, register this exact redirect URI:')); ?><br>
		<code><?php p($urlGenerator->linkToRouteAbsolute('externalstoragepcloud.oauth.callback')); ?></code>
	</p>

	<?php if ($clientId !== '' && $hasClientSecret) { ?>
		<a class="button primary" href="<?php p($startUrl); ?>"><?php p($isConnected ? $l->t('Reconnect pCloud account') : $l->t('Connect pCloud account')); ?></a>
	<?php } else { ?>
		<button class="button" disabled><?php p($l->t('Save the Client ID and Client Secret to connect pCloud.')); ?></button>
	<?php } ?>

	<p class="hint"><?php p($l->t('After connecting, add a pCloud mount under External storage and use this connected account’s access token.')); ?></p>
</div>
