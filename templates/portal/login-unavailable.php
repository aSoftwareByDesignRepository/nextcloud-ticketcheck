<?php
/** @var \OCP\IL10N $l */
$reason = (string)($_['reason'] ?? '');
// #37: core-login action with a safe local redirect target (supplied by the
// controller/middleware); absent only on legacy render paths.
$ncLoginUrl = (string)($_['ncLoginUrl'] ?? '');
// #38: branded instance name for the sign-in label.
$brandName = (string)($_['instanceName'] ?? 'Nextcloud');
?>
<div class="tc-portal-auth" data-page="portal-login">
	<h1><?php p($l->t('portal_sign_in')); ?></h1>
	<p class="tc-page-lead" role="alert"><?php p($reason !== '' ? $reason : $l->t('portal_login_unavailable')); ?></p>
	<?php if ($ncLoginUrl !== ''): ?>
		<p><a class="primary tc-btn" href="<?php p($ncLoginUrl); ?>"><?php p($l->t('sign_in_with_instance', [$brandName])); ?></a></p>
	<?php endif; ?>
	<p class="tc-hint"><?php p($l->t('portal_contact_admin')); ?></p>
</div>
