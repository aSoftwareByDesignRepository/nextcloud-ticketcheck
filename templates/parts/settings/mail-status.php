<?php
/**
 * Settings sub-page: Mail diagnostics (read-only, W5 / PM-08).
 *
 * Rendered from MailDiagnosticsService: inbound rows + outbox ledger, hashed
 * recipients only, and a redacted bundle. No mutation control exists here.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

$tcMailStatus = is_array($_['mailStatus'] ?? null) ? $_['mailStatus'] : [];
$tcMailEvents = is_array($tcMailStatus['events'] ?? null) ? $tcMailStatus['events'] : [];
$tcMailBundle = is_array($_['mailStatusBundle'] ?? null) ? $_['mailStatusBundle'] : [];
$tcMailReviewUrl = (string)($_['mailStatusReviewUrl'] ?? '#');
$tcNotRecorded = '—';
?>
<section class="tc-section" id="settings-mail-status-heading" aria-label="<?php p($l->t('Mail diagnostics')); ?>">

	<div class="helpdesk-card">
		<div class="helpdesk-card__body">
			<h3 class="helpdesk-card__title"><?php p($l->t('mail_status_summary_heading')); ?></h3>
			<dl class="tc-imap-status-facts">
				<div>
					<dt><?php p($l->t('mail_status_review_count')); ?></dt>
					<dd>
						<?php p((string)(int)($tcMailStatus['review_count'] ?? 0)); ?>
						<a href="<?php p($tcMailReviewUrl); ?>"><?php p($l->t('mail_status_review_link')); ?></a>
					</dd>
				</div>
				<div>
					<dt><?php p($l->t('mail_status_outbox_pending')); ?></dt>
					<dd><?php p((string)(int)($tcMailStatus['outbox_pending'] ?? 0)); ?></dd>
				</div>
				<div>
					<dt><?php p($l->t('mail_status_outbox_failed')); ?></dt>
					<dd><?php p((string)(int)($tcMailStatus['outbox_failed'] ?? 0)); ?></dd>
				</div>
			</dl>
		</div>
	</div>

	<div class="helpdesk-card" id="mail-status-events-card">
		<div class="helpdesk-card__body">
			<h3 class="helpdesk-card__title"><?php p($l->t('mail_status_events_heading', [(string)(int)($tcMailStatus['limit'] ?? 50)])); ?></h3>
			<?php if ($tcMailEvents === []): ?>
				<p class="helpdesk-text-muted" id="mail-status-empty"><?php p($l->t('mail_status_events_empty')); ?></p>
			<?php else: ?>
				<table class="helpdesk-table tc-table--cards" id="mail-status-events">
					<thead>
						<tr>
							<th scope="col"><?php p($l->t('mail_status_col_direction')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_event')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_transport')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_reason')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_recipient')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_attachments')); ?></th>
							<th scope="col"><?php p($l->t('mail_status_col_time')); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($tcMailEvents as $tcEvent): ?>
							<tr>
								<td data-cell="<?php p($l->t('mail_status_col_direction')); ?>"><?php p((string)($tcEvent['direction'] ?? '')); ?></td>
								<td data-cell="<?php p($l->t('mail_status_col_event')); ?>"><?php p((string)($tcEvent['event'] ?? '')); ?></td>
								<td data-cell="<?php p($l->t('mail_status_col_transport')); ?>"><?php p((string)($tcEvent['transport'] ?? '')); ?></td>
								<td data-cell="<?php p($l->t('mail_status_col_reason')); ?>"><code><?php p((string)($tcEvent['reason'] ?? '')); ?></code></td>
								<td data-cell="<?php p($l->t('mail_status_col_recipient')); ?>"><code><?php p((string)($tcEvent['recipient'] ?? '')); ?></code></td>
								<td data-cell="<?php p($l->t('mail_status_col_attachments')); ?>">
									<?php
									$tcCount = $tcEvent['attachments_count'] ?? null;
									$tcBytes = $tcEvent['attachments_bytes'] ?? null;
									p($tcCount === null ? $tcNotRecorded : ((string)(int)$tcCount . ' / ' . (string)(int)$tcBytes . ' B'));
									?>
								</td>
								<td data-cell="<?php p($l->t('mail_status_col_time')); ?>"><?php p((string)($tcEvent['timestamp'] ?? '')); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="helpdesk-form-help"><?php p($l->t('mail_status_attachment_note')); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<div class="helpdesk-card">
		<div class="helpdesk-card__body">
			<h3 class="helpdesk-card__title"><?php p($l->t('mail_status_bundle_heading')); ?></h3>
			<p class="helpdesk-form-help"><?php p($l->t('mail_status_bundle_help')); ?></p>
			<button type="button" id="mail-status-copy" class="helpdesk-btn helpdesk-btn--secondary">
				<?php p($l->t('mail_status_bundle_copy')); ?>
			</button>
			<pre id="mail-status-bundle" class="tc-mail-status-bundle" tabindex="0"><?php p(json_encode($tcMailBundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'); ?></pre>
		</div>
	</div>
</section>
