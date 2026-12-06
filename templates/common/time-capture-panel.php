<?php
/** Server-authoritative time capture panel. Interactive rows are rendered by ticket-detail.js. */
use OCA\Ticketcheck\Service\IconCatalog;
?>
<section id="tc-time-capture" class="helpdesk-card helpdesk-mb-md tc-time-capture" data-ticket-id="<?php p((int)$_['ticket']->getId()); ?>" data-ticket-number="<?php p($_['ticket']->getTicketNumber()); ?>" aria-labelledby="tc-time-capture-title">
    <div class="helpdesk-card__header">
        <h2 id="tc-time-capture-title" class="helpdesk-card__title"><?php print_unescaped(IconCatalog::render('clock')); ?> <?php p($l->t('timecapture_title')); ?></h2>
    </div>
    <div class="helpdesk-card__body">
        <div class="helpdesk-alert helpdesk-alert--info" role="status" data-tc-capture-feature hidden></div>
        <div class="helpdesk-alert helpdesk-alert--info tc-time-capture-elsewhere" role="status" data-tc-capture-elsewhere hidden>
            <span data-tc-capture-elsewhere-text></span>
            <button type="button" class="helpdesk-btn helpdesk-btn--sm helpdesk-btn--secondary" data-tc-capture-switch><?php p($l->t('timecapture_switch_here')); ?></button>
        </div>
        <div class="ticket-detail-quick-actions-grid tc-time-capture-controls" role="group" aria-label="<?php p($l->t('timecapture_controls')); ?>">
            <button type="button" class="helpdesk-btn helpdesk-btn--primary" data-tc-capture-start><?php p($l->t('timecapture_start')); ?></button>
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-tc-capture-pause hidden><?php p($l->t('timecapture_pause')); ?></button>
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-tc-capture-resume hidden><?php p($l->t('timecapture_resume')); ?></button>
            <button type="button" class="helpdesk-btn helpdesk-btn--primary" data-tc-capture-stop hidden><?php p($l->t('timecapture_stop_book')); ?></button>
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-tc-capture-manual><?php p($l->t('timecapture_manual_entry')); ?></button>
        </div>
        <p class="helpdesk-text-muted" data-tc-capture-active>
            <span role="status" aria-live="polite" data-tc-capture-active-state></span>
            <span aria-hidden="true" data-tc-capture-active-elapsed></span>
        </p>
        <div class="helpdesk-table-responsive tc-time-capture-table-wrap">
            <table class="helpdesk-table helpdesk-table--cards tc-time-capture-table">
                <caption class="helpdesk-sr-only"><?php p($l->t('timecapture_entries_caption')); ?></caption>
                <thead><tr>
                    <th scope="col"><?php p($l->t('timecapture_col_state')); ?></th>
                    <th scope="col"><?php p($l->t('timecapture_col_duration')); ?></th>
                    <th scope="col"><?php p($l->t('timecapture_col_description')); ?></th>
                    <th scope="col"><?php p($l->t('timecapture_col_accounting')); ?></th>
                    <th scope="col"><?php p($l->t('actions')); ?></th>
                </tr></thead>
                <tbody data-tc-capture-rows></tbody>
            </table>
        </div>
        <p class="helpdesk-text-muted" data-tc-capture-empty><?php p($l->t('timecapture_empty')); ?></p>
    </div>
</section>

<dialog id="tc-time-capture-book-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="tc-time-capture-book-title">
    <h2 id="tc-time-capture-book-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('timecapture_book_title')); ?></h2>
    <p class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('timecapture_book_desc')); ?></p>
    <form method="dialog" class="tc-form" data-tc-capture-book-form novalidate>
        <input type="hidden" name="captureId" data-tc-book-capture-id>
        <div class="helpdesk-form-group tc-field">
            <label class="helpdesk-form-label helpdesk-form-label--required" for="tc-capture-work-date"><?php p($l->t('timecapture_work_date')); ?></label>
            <input class="helpdesk-form-control" id="tc-capture-work-date" name="workDate" type="date" required data-field="workDate">
        </div>
        <div class="helpdesk-form-group tc-field">
            <label class="helpdesk-form-label helpdesk-form-label--required" for="tc-capture-duration"><?php p($l->t('timecapture_duration_minutes')); ?></label>
            <input class="helpdesk-form-control" id="tc-capture-duration" name="durationMinutes" type="number" min="1" step="1" required data-field="durationMinutes">
        </div>
        <div class="helpdesk-form-group tc-field">
            <label class="helpdesk-form-label" for="tc-capture-description"><?php p($l->t('timecapture_description')); ?></label>
            <textarea class="helpdesk-form-control" id="tc-capture-description" name="description" rows="3" maxlength="1000" data-field="description"></textarea>
        </div>
        <div class="helpdesk-form-group tc-field" data-tc-project-picker>
            <label class="helpdesk-form-label" for="tc-capture-project-search"><?php p($l->t('timecapture_project')); ?></label>
            <input class="helpdesk-form-control" id="tc-capture-project-search" type="search" autocomplete="off" aria-controls="tc-capture-project-results" aria-expanded="false" aria-autocomplete="list" placeholder="<?php p($l->t('timecapture_project_search')); ?>">
            <input type="hidden" name="pcProjectId" data-tc-project-id data-field="pcProjectId">
            <div id="tc-capture-project-results" class="tc-select-combobox__results" role="listbox" hidden></div>
            <p class="helpdesk-form-help" data-tc-project-selected><?php p($l->t('timecapture_project_optional')); ?></p>
            <button type="button" class="helpdesk-btn helpdesk-btn--link" data-tc-clear-selected-project hidden><?php p($l->t('clear_selection')); ?></button>
        </div>
        <p class="helpdesk-form-help" data-tc-project-disabled hidden><?php p($l->t('timecapture_project_unavailable')); ?></p>
        <p class="helpdesk-form-help" data-tc-default-unavailable hidden><?php p($l->t('timecapture_project_default_unavailable')); ?></p>
        <div class="helpdesk-form-group">
            <label class="helpdesk-checkbox"><input type="checkbox" data-tc-save-project-default> <span><?php p($l->t('timecapture_save_project_default')); ?></span></label>
            <button type="button" class="helpdesk-btn helpdesk-btn--link" data-tc-clear-project-default hidden><?php p($l->t('timecapture_clear_project_default')); ?></button>
        </div>
        <div class="helpdesk-alert ticket-detail-dialog-status" data-tc-capture-form-status role="alert" aria-live="assertive" hidden></div>
        <div class="helpdesk-form-actions ticket-detail-dialog-actions">
            <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-tc-capture-cancel><?php p($l->t('cancel_button')); ?></button>
            <button type="submit" class="helpdesk-btn helpdesk-btn--primary"><?php p($l->t('timecapture_confirm_booking')); ?></button>
        </div>
    </form>
</dialog>

<dialog id="tc-time-capture-review-dialog" class="helpdesk-dialog ticket-detail-dialog" aria-labelledby="tc-time-capture-review-title">
    <h2 id="tc-time-capture-review-title" class="helpdesk-dialog__title ticket-detail-dialog-title"><?php p($l->t('timecapture_review_title')); ?></h2>
    <p class="helpdesk-text-muted ticket-detail-dialog-desc"><?php p($l->t('timecapture_review_desc')); ?></p>
    <dl class="helpdesk-description-list" data-tc-review-summary></dl>
    <div class="helpdesk-form-actions ticket-detail-dialog-actions">
        <button type="button" class="helpdesk-btn helpdesk-btn--secondary" data-tc-review-back><?php p($l->t('timecapture_review_back')); ?></button>
        <button type="button" class="helpdesk-btn helpdesk-btn--primary" data-tc-review-confirm><?php p($l->t('timecapture_review_confirm')); ?></button>
    </div>
</dialog>
