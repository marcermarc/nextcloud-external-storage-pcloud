<?php

/** @var array $_ */
/** @var \OCP\IL10N $l */

style('externalstoragepcloud', 'admin');
$urls = \OCP\Server::get(\OCP\IURLGenerator::class);
$viaWorker = $_['workerUrl'] !== '';
$pairing = $_['pairing'];
$ready = !$pairing && ($viaWorker || ($_['clientId'] !== '' && $_['hasClientSecret']));
if ($pairing) {
	script('externalstoragepcloud', 'pairing');
}
$action = static function (string $route, string $label, string $id = '') use ($urls, $_): void { ?>
	<form method="post" action="<?php p($urls->linkToRoute('externalstoragepcloud.oauth.' . $route)); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<input type="hidden" name="account" value="<?php p($id); ?>">
		<button type="submit"><?php p($label); ?></button>
	</form>
<?php }; ?>
<div class="section" id="pcloud-settings">
	<h2><?php p($l->t('pCloud connections')); ?></h2>
	<?php if ($_['notice']) { ?>
		<p role="status" class="<?php p($_['notice']['success'] ? 'success' : 'error'); ?>"><?php p($l->t($_['notice']['message'])); ?></p>
	<?php } ?>
	<form id="pcloud-worker-form" action="<?php p($urls->linkToRoute('externalstoragepcloud.settings.worker')); ?>" method="post">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<label for="pcloud-worker-url"><?php p($l->t('OAuth Worker URL (optional)')); ?></label>
		<input id="pcloud-worker-url" type="url" name="url" value="<?php p($_['workerUrl']); ?>" placeholder="https://pcloud-oauth.example.workers.dev">
		<p><?php p($l->t('Only use a trusted Worker. It handles new access tokens. Clear this field and save to return to direct OAuth.')); ?></p>
		<button type="submit"><?php p($l->t('Save Worker URL')); ?></button>
	</form>
	<?php if ($viaWorker) { ?>
		<p><?php p($l->t('Register this Worker callback in your pCloud application.')); ?></p>
		<code><?php p($_['workerUrl'] . '/callback'); ?></code>
		<?php if ($pairing) { ?>
			<form id="pcloud-pairing" method="post" action="<?php p($urls->linkToRoute('externalstoragepcloud.oauth.cancel')); ?>"
				data-poll-url="<?php p($urls->linkToRoute('externalstoragepcloud.oauth.poll')); ?>">
				<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
				<input type="hidden" name="flow" value="<?php p($pairing['flow']); ?>">
				<p><?php p($l->t('Enter this code on the Worker within five minutes. Check the Nextcloud address and never share the code.')); ?></p>
				<code><?php p($pairing['code']); ?></code>
				<a href="<?php p($_['workerUrl'] . '/pair?flow=' . $pairing['flow']); ?>" target="_blank" rel="noopener" referrerpolicy="origin"><?php p($l->t('Open pairing in a new tab')); ?></a>
				<p role="status"><?php p($l->t('Waiting for approval. Return to this tab to finish pairing automatically.')); ?></p>
				<button type="submit"><?php p($l->t('Cancel pairing')); ?></button>
			</form>
		<?php } ?>
	<?php } else { ?>
	<p><?php p($l->t('Nextcloud callback for direct OAuth')); ?></p>
	<code><?php p($urls->linkToRouteAbsolute('externalstoragepcloud.oauth.callback')); ?></code>
	<form id="pcloud-credentials-form" action="<?php p($urls->linkToRoute('externalstoragepcloud.settings.save')); ?>" method="post">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<label for="pcloud-client-id"><?php p($l->t('Client ID')); ?></label>
		<input id="pcloud-client-id" name="client_id" value="<?php p($_['clientId']); ?>" required>
		<label for="pcloud-client-secret"><?php p($l->t('Client secret')); ?></label>
		<input id="pcloud-client-secret" name="client_secret" type="password" autocomplete="new-password" <?php if (!$_['hasClientSecret']) { print_unescaped('required'); } ?>>
		<p><?php p($l->t('Leave blank to keep the current secret for the same Client ID.')); ?></p>
		<button type="submit" class="primary"><?php p($l->t('Save credentials')); ?></button>
	</form>
	<?php } ?>
	<?php if ($_['legacy']) {
		$action('migrate', $l->t('Verify and import previous connection'));
	}
	if ($ready) {
		$action('start', $l->t('Connect pCloud account'));
	} ?>
	<?php if ($_['accounts']) { ?>
		<p><?php p($l->t('Select a saved account in the external storage list. Disconnecting removes local credentials and disables its mounts.')); ?></p>
	<?php } ?>
	<?php foreach ($_['accounts'] as $id => $account) { ?>
		<div class="pcloud-account">
			<strong><?php p($account['label'] . ($account['region'] === 2 ? ' (EU)' : ' (US)')); ?></strong>
			<?php $action('verify', $l->t('Test connection'), $id);
			if ($ready) {
				$action('start', $l->t('Reconnect'), $id);
			}
			$action('disconnect', $l->t('Disconnect'), $id); ?>
		</div>
	<?php } ?>
</div>
