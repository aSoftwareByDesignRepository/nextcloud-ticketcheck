<?php
/** Settings sub-page: Ticket statuses (workflow columns). */
use OCA\Ticketcheck\Service\IconCatalog;
$statuses = is_array($_['ticketStatuses'] ?? null) ? $_['ticketStatuses'] : [];
?>
<section class="tc-section" id="settings-statuses-heading" aria-labelledby="tc-statuses-heading">
	<span id="ticket-statuses" class="tc-anchor-target" aria-hidden="true"></span>
	<h2 id="tc-statuses-heading" class="helpdesk-sr-only"><?php p($l->t('Ticket statuses')); ?></h2>
	<div class="helpdesk-card">
		<div class="helpdesk-card__body">
			<p class="helpdesk-form-help"><?php p($l->t('settings_statuses_lead')); ?></p>

			<div class="helpdesk-form-group tc-field tc-field--full-width">
				<label for="tc-new-status-label" class="helpdesk-form-label"><?php p($l->t('add_status')); ?></label>
				<div class="settings-kb-category-add-row">
					<input type="text" id="tc-new-status-label" class="helpdesk-form-control" maxlength="60" placeholder="<?php p($l->t('status_example_review')); ?>">
					<select id="tc-new-status-state" class="helpdesk-form-control" aria-label="<?php p($l->t('status_state_class')); ?>">
						<option value="open"><?php p($l->t('status_state_open')); ?></option>
						<option value="waiting"><?php p($l->t('status_state_waiting')); ?></option>
						<option value="closed"><?php p($l->t('status_state_closed')); ?></option>
					</select>
					<button type="button" id="tc-add-status-btn" class="helpdesk-btn helpdesk-btn--primary"><?php p($l->t('add_button')); ?></button>
				</div>
				<span class="helpdesk-form-help"><?php p($l->t('status_add_help')); ?></span>
			</div>

			<ul id="tc-status-list" class="helpdesk-list settings-kb-category-list tc-category-list">
				<?php foreach ($statuses as $status): ?>
					<li data-key="<?php p((string)$status['key']); ?>" data-state="<?php p((string)$status['stateClass']); ?>" data-builtin="<?php p(!empty($status['builtin']) ? '1' : '0'); ?>" class="settings-kb-category-item tc-category-item tc-status-item">
						<div class="tc-category-item__main">
							<span class="tc-category-item__label"><?php p((string)$status['label']); ?></span>
							<code class="tc-category-item__key"><?php p((string)$status['key']); ?></code>
							<span class="helpdesk-badge"><?php p((string)$status['stateClass']); ?></span>
							<?php if (empty($status['enabled'])): ?><span class="helpdesk-badge helpdesk-badge--secondary"><?php p($l->t('disabled')); ?></span><?php endif; ?>
						</div>
						<div class="tc-status-item__actions">
							<?php if (empty($status['builtin'])): ?>
								<button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" data-status-toggle="<?php p((string)$status['key']); ?>"><?php p(!empty($status['enabled']) ? $l->t('disable') : $l->t('enable')); ?></button>
								<button type="button" class="helpdesk-btn helpdesk-btn--danger helpdesk-btn--sm" data-status-delete="<?php p((string)$status['key']); ?>"><?php p($l->t('delete')); ?></button>
							<?php else: ?>
								<span class="helpdesk-text-muted"><?php p($l->t('builtin_status')); ?></span>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>

			<div class="helpdesk-form-actions">
				<button type="button" id="tc-status-export-btn" class="helpdesk-btn helpdesk-btn--secondary"><?php p($l->t('export_button')); ?></button>
				<button type="button" id="tc-status-import-btn" class="helpdesk-btn helpdesk-btn--secondary"><?php p($l->t('import_button')); ?></button>
				<input type="file" id="tc-status-import-file" accept="application/json" hidden>
			</div>
		</div>
	</div>
</section>
