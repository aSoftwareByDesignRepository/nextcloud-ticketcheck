<?php
/**
 * Settings sub-page: Email notifications.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */

$emailSettings = $_['emailSettings'] ?? [];
?>
<section class="tc-section" id="settings-email-heading" aria-label="<?php p($l->t('Email notifications')); ?>">
	<div class="helpdesk-card">
		<div class="helpdesk-card__body">
			<form id="email-settings-form" class="tc-form" data-helpdesk-submit-feedback="1">
				<div class="tc-form-grid">
					<div class="helpdesk-form-group tc-field tc-field--full-width">
						<label for="email-from-name" class="helpdesk-form-label">
							<?php p($l->t('from_name_label')); ?>
						</label>
						<input type="text"
							id="email-from-name"
							name="from_name"
							value="<?php p($emailSettings['from_name'] ?? ''); ?>"
							placeholder="<?php p($l->t('your_company_support_placeholder')); ?>"
							class="helpdesk-form-control"
							autocomplete="organization">
						<span class="helpdesk-form-help"><?php p($l->t('from_name_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="enabled"
							id="email-enabled"
							<?php if (($emailSettings['enabled'] ?? '') === 'yes') {
								p('checked');
							} ?>>
						<label for="email-enabled"><?php p($l->t('enable_email_notifications')); ?></label>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="daily_digest_enabled"
							id="daily-digest-enabled"
							<?php if (($emailSettings['daily_digest_enabled'] ?? '') === 'yes') {
								p('checked');
							} ?>>
						<label for="daily-digest-enabled"><?php p($l->t('enable_daily_digest_emails')); ?></label>
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('enable_daily_digest_emails_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="weekly_digest_enabled"
							id="weekly-digest-enabled"
							<?php if (($emailSettings['weekly_digest_enabled'] ?? 'yes') === 'yes') {
								p('checked');
							} ?>>
						<label for="weekly-digest-enabled"><?php p($l->t('enable_weekly_digest_emails')); ?></label>
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('enable_weekly_digest_emails_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="external_customer_mail_enabled"
							id="external-customer-mail-enabled"
							<?php if (($emailSettings['external_customer_mail_enabled'] ?? 'yes') === 'yes') {
								p('checked');
							} ?>>
						<label for="external-customer-mail-enabled"><?php p($l->t('external_customer_mail_enabled_label')); ?></label>
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('external_customer_mail_enabled_help')); ?></span>
					</div>

					<?php
						// PM-06: address-level cap (0 disables). Default 10/h.
					?>
					<div class="helpdesk-form-group tc-field">
						<label for="external-address-cap" class="helpdesk-form-label"><?php p($l->t('external_leg_global_hourly_cap_label')); ?></label>
						<input type="number" min="0" max="1000" step="1" inputmode="numeric"
							id="external-address-cap" name="external_leg_global_hourly_cap"
							value="<?php p((string)($emailSettings['external_leg_global_hourly_cap'] ?? '10')); ?>"
							class="helpdesk-form-control">
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('external_leg_global_hourly_cap_help')); ?></span>
					</div>

					<?php
						// PM-06: hashed suppressions (global opt-out tier). Clearing
						// rides the same settings save; the address itself is never
						// rendered or stored in the template.
						$suppressedAddresses = is_array($emailSettings['suppressed_addresses'] ?? null) ? $emailSettings['suppressed_addresses'] : [];
						if ($suppressedAddresses !== []):
					?>
					<div class="helpdesk-form-group tc-field tc-field--full-width" id="email-suppressed-addresses">
						<span class="helpdesk-form-label"><?php p($l->t('email_suppressed_addresses_label')); ?></span>
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('email_suppressed_addresses_help')); ?></span>
						<ul class="tc-suppressed-list">
							<?php foreach ($suppressedAddresses as $suppressedHash): ?>
								<li>
									<label>
										<input type="checkbox" name="clear_suppressed[]" value="<?php p((string)$suppressedHash); ?>">
										<code><?php p((string)$suppressedHash); ?></code>
										<?php p($l->t('email_suppressed_clear_hint')); ?>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
					<?php endif; ?>

					<fieldset class="tc-field tc-field--full-width">
						<legend class="tc-fieldset__legend"><?php p($l->t('individual_mail_types')); ?></legend>
						<div class="tc-form-grid">
						<?php
						// FM-19 (#19): one row per new per-type global; labels reuse
						// the per-user email_pref_* keys, help is the single
						// email_global_type_admin_help key on every row.
						$fm19GlobalRows = [
							'ticket_assignment_email_enabled' => 'email_pref_ticket_assignment',
							'new_ticket_in_project_email_enabled' => 'email_pref_new_ticket_in_project',
							'customer_reply_email_enabled' => 'email_pref_customer_reply',
							'project_member_added_email_enabled' => 'email_pref_project_member_added',
							'guest_ticket_created_email_enabled' => 'email_pref_guest_ticket_created',
							'guest_ticket_updated_email_enabled' => 'email_pref_guest_ticket_updated',
							'guest_ticket_status_changed_email_enabled' => 'email_pref_guest_ticket_status_changed',
							'guest_ticket_comment_email_enabled' => 'email_pref_guest_ticket_comment',
						];
						foreach ($fm19GlobalRows as $fm19GlobalKey => $fm19LabelKey) {
							$fm19Id = str_replace('_', '-', $fm19GlobalKey);
						?>
						<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
							<input type="checkbox"
								name="<?php p($fm19GlobalKey); ?>"
								id="<?php p($fm19Id); ?>"
								class="tc-email-global-type"
								data-email-global-type="<?php p($fm19GlobalKey); ?>"
								aria-describedby="<?php p($fm19Id); ?>-help"
								<?php if (($emailSettings[$fm19GlobalKey] ?? 'yes') === 'yes') {
									p('checked');
								} ?>>
							<label for="<?php p($fm19Id); ?>"><?php p($l->t($fm19LabelKey)); ?></label>
							<span id="<?php p($fm19Id); ?>-help" class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('email_global_type_admin_help')); ?></span>
						</div>
						<?php } ?>
						</div>
					</fieldset>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="email_attachments_enabled"
							id="email-attachments-enabled"
							data-email-global-type="email_attachments_enabled"
							aria-describedby="email-attachments-enabled-help"
							<?php if (($emailSettings['email_attachments_enabled'] ?? 'yes') === 'yes') {
								p('checked');
							} ?>>
						<label for="email-attachments-enabled"><?php p($l->t('email_attachments_enabled_label')); ?></label>
						<span id="email-attachments-enabled-help" class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('email_attachments_enabled_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--full-width">
						<label for="email-attachments-max-mib" class="helpdesk-form-label">
							<?php p($l->t('email_attachments_max_total_bytes_label')); ?>
						</label>
						<input type="number"
							id="email-attachments-max-mib"
							name="email_attachments_max_mib"
							value="<?php p((string)(int)round(((int)($emailSettings['email_attachments_max_total_bytes'] ?? '8388608')) / 1048576)); ?>"
							min="0"
							max="25"
							step="1"
							inputmode="numeric"
							class="helpdesk-form-control"
							aria-describedby="email-attachments-max-mib-help">
						<span id="email-attachments-max-mib-help" class="helpdesk-form-help"><?php p($l->t('email_attachments_max_total_bytes_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--full-width">
						<label for="inbound-email-address" class="helpdesk-form-label">
							<?php p($l->t('inbound_email_address_label')); ?>
						</label>
						<input type="email"
							id="inbound-email-address"
							name="inbound_email_address"
							value="<?php p($emailSettings['inbound_email_address'] ?? ''); ?>"
							placeholder="<?php p($l->t('support_email_placeholder')); ?>"
							autocomplete="email"
							inputmode="email"
							class="helpdesk-form-control">
						<span class="helpdesk-form-help"><?php p($l->t('inbound_email_address_help')); ?></span>
					</div>

					<div class="helpdesk-form-group tc-field tc-field--checkbox tc-field--full-width">
						<input type="checkbox"
							name="inbound_email_enabled"
							id="inbound-email-enabled"
							<?php if (($emailSettings['inbound_email_enabled'] ?? 'no') === 'yes') {
								p('checked');
							} ?>>
						<label for="inbound-email-enabled"><?php p($l->t('inbound_email_enabled_label')); ?></label>
						<span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('inbound_email_enabled_help')); ?></span>
					</div>

					<div class="helpdesk-alert helpdesk-alert--info tc-field tc-field--full-width" role="status">
						<p class="helpdesk-alert__text"><?php p($l->t('inbound_email_webhook_security_help')); ?></p>
					</div>
					<?php if (($emailSettings['inbound_email_webhook_provider'] ?? 'generic') === 'sendgrid') { ?>
						<div class="helpdesk-alert helpdesk-alert--warning tc-field tc-field--full-width" role="alert">
							<p class="helpdesk-alert__text"><?php p($l->t('inbound_email_webhook_sendgrid_unsupported')); ?></p>
						</div>
					<?php } ?>
				</div>

				<div class="helpdesk-form-actions helpdesk-form-actions--compact">
					<button type="submit" class="helpdesk-btn helpdesk-btn--primary">
						<?php p($l->t('save_settings')); ?>
					</button>
				</div>
			</form>
		</div>
	</div>
</section>
