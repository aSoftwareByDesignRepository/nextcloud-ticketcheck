<?php
/** Settings sub-page: TimeCapture feature and ProjectCheck accounting controls. */
$tc = is_array($_['timeCaptureSettings'] ?? null) ? $_['timeCaptureSettings'] : [];
$sync = is_array($tc['syncCounts'] ?? null) ? $tc['syncCounts'] : [];
?>
<section class="tc-section" id="settings-time-capture-heading" aria-label="<?php p($l->t('timecapture_title')); ?>">
    <div class="helpdesk-card">
        <div class="helpdesk-card__body">
            <form id="time-capture-settings-form" class="tc-form" method="post" action="<?php p($_['urlGenerator']->linkToRoute('ticketcheck.settings.updateTimeCapture')); ?>" data-helpdesk-submit-feedback="1">
                <fieldset class="helpdesk-form-group tc-field tc-field--full-width">
                    <legend class="helpdesk-form-label"><?php p($l->t('timecapture_admin_features')); ?></legend>
                    <input type="hidden" name="timecapture_enabled" value="0">
                    <input type="hidden" name="timecapture_projectcheck_enabled" value="0">
                    <input type="hidden" name="timecapture_require_project" value="0">
                    <span class="tc-field tc-field--checkbox">
                        <input type="checkbox" name="timecapture_enabled" id="tc-setting-capture-enabled" value="1" <?php if (!empty($tc['timeCaptureEnabled'])) { p('checked'); } ?>>
                        <label for="tc-setting-capture-enabled"><?php p($l->t('timecapture_admin_enable')); ?></label>
                        <span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('timecapture_admin_enable_help')); ?></span>
                    </span>
                    <span class="tc-field tc-field--checkbox">
                        <input type="checkbox" name="timecapture_projectcheck_enabled" id="tc-setting-pc-enabled" value="1" <?php if (!empty($tc['projectCheckSyncEnabled'])) { p('checked'); } ?>>
                        <label for="tc-setting-pc-enabled"><?php p($l->t('timecapture_admin_pc_enable')); ?></label>
                        <span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('timecapture_admin_pc_enable_help')); ?></span>
                    </span>
                    <span class="tc-field tc-field--checkbox">
                        <input type="checkbox" name="timecapture_require_project" id="tc-setting-require-project" value="1" <?php if (!empty($tc['projectRequired'])) { p('checked'); } ?>>
                        <label for="tc-setting-require-project"><?php p($l->t('timecapture_admin_require_project')); ?></label>
                        <span class="helpdesk-form-help tc-field__hint-block"><?php p($l->t('timecapture_admin_require_project_help')); ?></span>
                    </span>
                </fieldset>
                <div class="helpdesk-form-actions">
                    <button type="submit" class="helpdesk-btn helpdesk-btn--primary"><?php p($l->t('save_settings')); ?></button>
                </div>
            </form>
        </div>
    </div>
    <div class="helpdesk-card">
        <div class="helpdesk-card__header"><h2 class="helpdesk-card__title"><?php p($l->t('timecapture_admin_diagnostics')); ?></h2></div>
        <div class="helpdesk-card__body">
            <dl class="helpdesk-description-list">
                <dt><?php p($l->t('timecapture_sync_none')); ?></dt><dd><?php p((int)($sync['none'] ?? 0)); ?></dd>
                <dt><?php p($l->t('timecapture_sync_pending')); ?></dt><dd><?php p((int)($sync['pending'] ?? 0)); ?></dd>
                <dt><?php p($l->t('timecapture_sync_synced')); ?></dt><dd><?php p((int)($sync['synced'] ?? 0)); ?></dd>
                <dt><?php p($l->t('timecapture_sync_failed')); ?></dt><dd><?php p((int)($sync['failed'] ?? 0)); ?></dd>
                <dt><?php p($l->t('timecapture_sync_blocked')); ?></dt><dd><?php p((int)($sync['blocked'] ?? 0)); ?></dd>
            </dl>
            <p class="helpdesk-text-muted"><?php p($l->t('timecapture_admin_diagnostics_help')); ?></p>
        </div>
    </div>
</section>
