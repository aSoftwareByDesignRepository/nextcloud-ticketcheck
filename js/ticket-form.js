/**
 * Ticket form JavaScript
 * - multi-field validation feedback
 * - attachment append/remove support
 * - draft autosave/restore
 * - robust API error parsing
 */

// TC-MULTI-ASSIGN: staged chip <li data-uid> rows serialize to the hidden
// co_assignees CSV (replace-set semantics — the posted CSV is the whole set).
function tcSyncCoAssigneesHidden() {
    const hidden = document.getElementById('co_assignees');
    const chips = document.getElementById('coassignee-chips');
    if (!hidden || !chips) return;
    hidden.value = Array.from(chips.querySelectorAll('li[data-uid]'))
        .map((li) => li.dataset.uid)
        .filter(Boolean)
        .join(',');
}

document.addEventListener('DOMContentLoaded', function () {
    function notify(message, kind) {
        const text = String(message || '');
        if (window.TicketCheckMessaging && typeof TicketCheckMessaging.announce === 'function') {
            TicketCheckMessaging.announce(text, kind || 'error');
            return;
        }
        if (typeof OC !== 'undefined' && OC.Notification && typeof OC.Notification.showTemporary === 'function') {
            OC.Notification.showTemporary(text, { type: kind || 'error' });
            return;
        }
        const host = document.getElementById('app-content') || document.body;
        const box = document.createElement('div');
        box.className = 'helpdesk-alert helpdesk-alert--error helpdesk-mb-md';
        box.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        box.textContent = text;
        host.insertAdjacentElement('afterbegin', box);
        setTimeout(() => {
            if (box.parentNode) {
                box.parentNode.removeChild(box);
            }
        }, 6000);
    }
    function showAlert(message) {
        notify(message, 'error');
    }

    const form = document.getElementById('ticket-form');
    if (!form) return;
    const templateI18n = {
        please_check_required_fields: form.dataset.i18nPleaseCheckRequiredFields || '',
        field_required: form.dataset.i18nFieldRequired || '',
        restore_draft_prompt: form.dataset.i18nRestoreDraftPrompt || '',
        restore_draft_button: form.dataset.i18nRestoreDraftButton || '',
        discard_draft_button: form.dataset.i18nDiscardDraftButton || '',
        'or drag and drop here': form.dataset.i18nOrDragDropHere || '',
        files_selected: form.dataset.i18nFilesSelected || '',
        remove_attachment: form.dataset.i18nRemoveAttachment || '',
        file_too_large: form.dataset.i18nFileTooLarge || '',
        upload_limit_exceeded: form.dataset.i18nUploadLimitExceeded || '',
        server_error_try_again_later: form.dataset.i18nServerErrorTryAgainLater || '',
        an_error_occurred: form.dataset.i18nAnErrorOccurred || '',
        loading_users: form.dataset.i18nLoadingUsers || '',
        unassigned: form.dataset.i18nUnassigned || '',
        max_file_size: form.dataset.i18nMaxFileSize || '',
        updating: form.dataset.i18nUpdating || '',
        creating: form.dataset.i18nCreating || '',
        ticket_updated: form.dataset.i18nTicketUpdated || '',
        ticket_created: form.dataset.i18nTicketCreated || '',
        error: form.dataset.i18nError || '',
        project_search_placeholder: form.dataset.i18nProjectSearchPlaceholder || '',
        project_search_help: form.dataset.i18nProjectSearchHelp || '',
        project_search_results_count: form.dataset.i18nProjectSearchResultsCount || '',
        project_search_no_results: form.dataset.i18nProjectSearchNoResults || '',
    };

    const isEdit = form.getAttribute('data-is-edit') === '1';
    const ticketId = form.getAttribute('data-ticket-id') || 'new';
    const draftKey = `ticketcheck:ticket-form:${isEdit ? 'edit' : 'create'}:${ticketId}`;

    const projectSelect = document.getElementById('project_id');
    const projectSearchInput = document.getElementById('project-search-input');
    const projectSearchStatus = document.getElementById('project-search-status');
    const customerDisplay = document.getElementById('customer-info-display');
    const customerText = document.getElementById('customer-display-text');
    const assignedToSelect = document.getElementById('assigned_to');
    const coAssigneePick = document.getElementById('coassignee-pick');
    const coAssigneeChips = document.getElementById('coassignee-chips');
    const customerFilter = document.getElementById('customer_filter');

    const fileInput = document.getElementById('ticket-attachments');
    const previewList = document.getElementById('ticket-attachment-preview');
    const fileCountText = document.getElementById('file-count-text');
    let errorBox = document.getElementById('ticket-form-errors');
    let errorList = document.getElementById('ticket-form-errors-list');
    let draftPromptBox = null;
    function ensureErrorBox() {
        if (!errorBox) {
            errorBox = document.getElementById('ticket-form-errors');
        }
        if (!errorList && errorBox) {
            errorList = errorBox.querySelector('#ticket-form-errors-list')
                || document.getElementById('ticket-form-errors-list');
        }
        if (errorBox && errorList) {
            errorBox.classList.add('helpdesk-form-error-summary');
            if (!errorBox.hasAttribute('role')) {
                errorBox.setAttribute('role', 'alert');
            }
            return { errorBox, errorList };
        }
        errorBox = document.createElement('div');
        errorBox.id = 'ticket-form-errors';
        errorBox.className = 'helpdesk-alert helpdesk-alert--error helpdesk-form-error-summary helpdesk-mb-md';
        errorBox.setAttribute('role', 'alert');
        errorBox.hidden = true;

        const content = document.createElement('div');
        content.className = 'helpdesk-alert__content';
        const title = document.createElement('p');
        title.className = 'helpdesk-alert__title';
        title.textContent = tSafe('please_check_required_fields', 'Bitte prüfen Sie alle Pflichtfelder.');
        errorList = document.createElement('ul');
        errorList.id = 'ticket-form-errors-list';
        errorList.className = 'helpdesk-form-errors-list';

        content.appendChild(title);
        content.appendChild(errorList);
        errorBox.appendChild(content);
        const hint = document.getElementById('ticket-form-required-hint');
        if (hint && hint.parentNode === form) {
            hint.insertAdjacentElement('afterend', errorBox);
        } else {
            form.prepend(errorBox);
        }
        return { errorBox, errorList };
    }

    function normalizePickerText(value) {
        return String(value || '').trim().toLocaleLowerCase();
    }

    function syncProjectComboboxBeforeValidate() {
        if (!projectSelect || !projectSearchInput) {
            return;
        }
        if (projectSelect.value && String(projectSelect.value).trim() !== '') {
            return;
        }
        const query = (projectSearchInput.value || '').trim();
        if (!query) {
            return;
        }
        const queryNorm = normalizePickerText(query);
        // Exact match only — an `includes` hit would silently file the
        // ticket under the first project containing the typed substring.
        const match = Array.from(projectSelect.options).find(function (option, index) {
            if (index === 0 || option.disabled) {
                return false;
            }
            return normalizePickerText(option.textContent) === queryNorm;
        });
        if (match) {
            projectSelect.value = match.value;
            projectSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function hideDraftPrompt() {
        if (!draftPromptBox) return;
        draftPromptBox.remove();
        draftPromptBox = null;
    }

    function showDraftPrompt(draftData) {
        hideDraftPrompt();
        draftPromptBox = document.createElement('div');
        draftPromptBox.className = 'helpdesk-alert helpdesk-alert--warning helpdesk-mb-md';
        draftPromptBox.setAttribute('role', 'status');
        draftPromptBox.setAttribute('aria-live', 'polite');

        const content = document.createElement('div');
        content.className = 'helpdesk-alert__content';
        const text = document.createElement('div');
        text.className = 'helpdesk-alert__text';
        text.textContent = tSafe('restore_draft_prompt', 'A saved draft was found. Do you want to restore it?');
        const actions = document.createElement('div');
        actions.className = 'helpdesk-form-actions helpdesk-form-actions--compact';

        const restoreBtn = document.createElement('button');
        restoreBtn.type = 'button';
        restoreBtn.className = 'helpdesk-btn helpdesk-btn--primary helpdesk-btn--sm';
        restoreBtn.textContent = tSafe('restore_draft_button', 'Restore Draft');
        restoreBtn.addEventListener('click', () => {
            const d = draftData;
            const projectEl = document.getElementById('project_id');
            if (projectEl) projectEl.value = d.project_id || '';
            const titleEl = document.getElementById('title');
            if (titleEl) titleEl.value = d.title || '';
            const descEl = document.getElementById('description');
            if (descEl) descEl.value = d.description || '';
            const catEl = document.getElementById('category');
            if (catEl) catEl.value = d.category || '';
            if (window.tcResourcePicker && Array.isArray(d.resources)) {
                window.tcResourcePicker.setValues(d.resources);
            } else {
                const resEl = document.getElementById('resources');
                if (resEl && Array.isArray(d.resources)) {
                    Array.from(resEl.options).forEach((o) => { o.selected = d.resources.includes(o.value); });
                }
            }
            const priEl = document.getElementById('priority');
            if (priEl) priEl.value = d.priority || '';
            const stEl = document.getElementById('status');
            if (stEl) stEl.value = d.status || '';
            const asEl = document.getElementById('assigned_to');
            if (asEl) asEl.value = d.assigned_to || '';
            draftHydrated = true;
            hideDraftPrompt();
            const projectElAfter = document.getElementById('project_id');
            if (projectElAfter && projectElAfter.value) {
                projectElAfter.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });

        const discardBtn = document.createElement('button');
        discardBtn.type = 'button';
        discardBtn.className = 'helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm';
        discardBtn.textContent = tSafe('discard_draft_button', 'Discard Draft');
        discardBtn.addEventListener('click', () => {
            clearDraft();
            hideDraftPrompt();
        });

        actions.appendChild(restoreBtn);
        actions.appendChild(discardBtn);
        content.appendChild(text);
        content.appendChild(actions);
        draftPromptBox.appendChild(content);
        form.prepend(draftPromptBox);
    }


    let selectedFiles = [];
    const maxPerFileSize = 10 * 1024 * 1024;
    const maxTotalFiles = 10;
    const maxTotalSize = 25 * 1024 * 1024;
    let draftHydrated = false;

    function tSafe(key, fallback) {
        if (templateI18n[key]) {
            return templateI18n[key];
        }
        try {
            const value = t('ticketcheck', key);
            return value && value !== key ? value : fallback;
        } catch (e) {
            return fallback;
        }
    }

    function tFormat(key, fallback, params) {
        let text = tSafe(key, fallback);
        Object.keys(params || {}).forEach((name) => {
            text = text.replace(new RegExp('\\{' + name + '\\}', 'g'), params[name]);
        });
        return text;
    }

    function projectOptionsForQuery(query) {
        if (!projectSelect) {
            return [];
        }
        const normalized = (query || '').trim().toLowerCase();
        const customerIdFilter = (customerFilter && customerFilter.value) ? customerFilter.value : '';

        return Array.from(projectSelect.options)
            .filter((option, index) => index > 0 && !option.disabled)
            .filter((option) => {
                const optCustomerId = String(option.dataset.customerId || '');
                const matchesCustomer = customerIdFilter === '' || optCustomerId === customerIdFilter;
                const label = (option.textContent || '').trim().toLowerCase();
                const customerName = (option.dataset.customerName || '').trim().toLowerCase();
                const customerEmail = (option.dataset.customerEmail || '').trim().toLowerCase();
                const matchesText = normalized === ''
                    || label.includes(normalized)
                    || customerName.includes(normalized)
                    || customerEmail.includes(normalized);
                return matchesCustomer && matchesText;
            })
            .map((option) => ({
                value: option.value,
                label: (option.textContent || '').trim(),
                dataset: {
                    customerId: option.dataset.customerId || '',
                    customerName: option.dataset.customerName || '',
                    customerEmail: option.dataset.customerEmail || '',
                },
            }))
            .slice(0, 25);
    }

    function setFieldError(field, hasError) {
        if (!field) return;
        field.classList.toggle('helpdesk-form-control--error', hasError);
        field.setAttribute('aria-invalid', hasError ? 'true' : 'false');
    }

    function fieldErrorId(field) {
        return `${field.id || field.name || 'field'}-error`;
    }

    function clearInlineFieldError(field) {
        if (!field) return;
        const id = fieldErrorId(field);
        const errorEl = document.getElementById(id);
        if (errorEl) {
            errorEl.remove();
        }
        const describedBy = (field.getAttribute('aria-describedby') || '')
            .split(/\s+/)
            .filter((token) => token && token !== id)
            .join(' ');
        if (describedBy) {
            field.setAttribute('aria-describedby', describedBy);
        } else {
            field.removeAttribute('aria-describedby');
        }
    }

    function hideValidationSummary() {
        const refs = ensureErrorBox();
        if (!refs) {
            return;
        }
        refs.errorBox.hidden = true;
        refs.errorList.replaceChildren();
    }

    function showValidationErrors() {
        const fv = window.TicketCheckFormValidation;
        const refs = ensureErrorBox();
        if (!fv || !refs) {
            return true;
        }
        hideValidationSummary();
        fv.clearAllFieldErrors(form);
        syncProjectComboboxBeforeValidate();
        const result = fv.validateRequired(form, {
            summaryBox: refs.errorBox,
            summaryList: refs.errorList,
            summaryTitle: tSafe('please_check_required_fields', 'Bitte prüfen Sie alle Pflichtfelder.'),
            fieldRequiredMessage: tSafe('field_required', 'Dieses Feld ist erforderlich.'),
        });
        if (result.valid) {
            hideValidationSummary();
        }
        return result.valid;
    }

    function normalizeStatusText() {
        if (!fileCountText) return;
        const hasFiles = selectedFiles.length > 0;
        fileCountText.classList.toggle('helpdesk-upload-dropzone__subtitle--has-files', hasFiles);
        if (!hasFiles) {
            fileCountText.classList.remove('helpdesk-upload-dropzone__subtitle--error');
            fileCountText.textContent = tSafe('or_drag_drop_here', 'or drag and drop here');
            return;
        }
        fileCountText.classList.remove('helpdesk-upload-dropzone__subtitle--error');
        fileCountText.textContent = tFormat('files_selected_count', 'Selected files: {count}', { count: String(selectedFiles.length) });
    }

    function fileIcon(file) {
        if (file.type.startsWith('image/')) return 'IMG';
        if (file.type.includes('pdf')) return 'PDF';
        return 'FILE';
    }

    function renderFiles() {
        document.dispatchEvent(new CustomEvent('ticketcheck:device-attachments-changed', {
            detail: {
                form: form,
                count: selectedFiles.length,
                bytes: selectedFiles.reduce((sum, file) => sum + file.size, 0)
            }
        }));

        if (!previewList) return;
        previewList.replaceChildren();
        normalizeStatusText();
        selectedFiles.forEach((file, index) => {
            const wrap = document.createElement('div');
            wrap.className = 'helpdesk-card helpdesk-mb-xs';

            const body = document.createElement('div');
            body.className = 'helpdesk-card__body';
            body.style.display = 'flex';
            body.style.alignItems = 'center';
            body.style.justifyContent = 'space-between';
            body.style.gap = 'var(--helpdesk-spacing-sm)';

            const left = document.createElement('div');
            left.style.display = 'flex';
            left.style.alignItems = 'center';
            left.style.gap = 'var(--helpdesk-spacing-sm)';
            left.style.minWidth = '0';
            left.style.flex = '1';

            const icon = document.createElement('span');
            icon.textContent = fileIcon(file);
            left.appendChild(icon);

            const meta = document.createElement('div');
            meta.style.minWidth = '0';
            meta.style.flex = '1';

            const name = document.createElement('div');
            name.textContent = file.name;
            name.style.whiteSpace = 'nowrap';
            name.style.overflow = 'hidden';
            name.style.textOverflow = 'ellipsis';

            const size = document.createElement('div');
            size.className = 'helpdesk-text-muted';
            size.textContent = file.size > 1024 * 1024
                ? `${(file.size / (1024 * 1024)).toFixed(2)} MB`
                : `${(file.size / 1024).toFixed(1)} KB`;

            meta.appendChild(name);
            meta.appendChild(size);
            left.appendChild(meta);

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'helpdesk-btn helpdesk-btn--danger helpdesk-btn--sm';
            removeBtn.textContent = tSafe('remove_attachment', 'Anhang entfernen');
            removeBtn.setAttribute('aria-label', `${tSafe('remove_attachment', 'Remove attachment')}: ${file.name}`);
            removeBtn.addEventListener('click', () => {
                selectedFiles.splice(index, 1);
                renderFiles();
                persistDraft();
            });

            body.appendChild(left);
            body.appendChild(removeBtn);
            wrap.appendChild(body);
            previewList.appendChild(wrap);
        });
    }

    function notifyUploadError(message) {
        if (fileCountText) {
            fileCountText.classList.remove('helpdesk-upload-dropzone__subtitle--has-files');
            fileCountText.textContent = message;
            fileCountText.classList.add('helpdesk-upload-dropzone__subtitle--error');
        }
        if (typeof OC !== 'undefined' && OC.Notification && typeof OC.Notification.showTemporary === 'function') {
            OC.Notification.showTemporary(message, { type: 'error' });
            return;
        }
        tcAlert(message);
    }

    function appendFiles(files) {
        let totalSize = selectedFiles.reduce((sum, file) => sum + file.size, 0);
        let lastError = '';
        files.forEach((file) => {
            if (file.size > maxPerFileSize) {
                lastError = tFormat('file_too_large', 'File "{filename}" is too large. Maximum size is 10MB.', { filename: file.name });
                notifyUploadError(lastError);
                return;
            }
            const duplicate = selectedFiles.some((f) => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
            if (duplicate) {
                return;
            }
            if (selectedFiles.length >= maxTotalFiles || totalSize + file.size > maxTotalSize) {
                lastError = tSafe('upload_limit_exceeded', 'Upload limits exceeded');
                notifyUploadError(lastError);
                return;
            }
            selectedFiles.push(file);
            totalSize += file.size;
        });
        renderFiles();
        if (lastError && fileCountText) {
            fileCountText.classList.remove('helpdesk-upload-dropzone__subtitle--has-files');
            fileCountText.textContent = lastError;
            fileCountText.classList.add('helpdesk-upload-dropzone__subtitle--error');
        }
    }

    function bindDropzone(dropTarget) {
        if (!dropTarget) {
            return;
        }
        let dragDepth = 0;
        dropTarget.addEventListener('click', (event) => {
            if (event.target.closest('button, a')) {
                return;
            }
            fileInput.click();
        });
        dropTarget.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                fileInput.click();
            }
        });
        ['dragenter', 'dragover'].forEach((eventName) => {
            dropTarget.addEventListener(eventName, (event) => {
                event.preventDefault();
                event.stopPropagation();
                if (eventName === 'dragenter') {
                    dragDepth += 1;
                }
                dropTarget.classList.add('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('dragleave', (event) => {
            event.preventDefault();
            event.stopPropagation();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) {
                dropTarget.classList.remove('helpdesk-dropzone-active');
            }
        });
        ['dragend', 'drop'].forEach((eventName) => {
            dropTarget.addEventListener(eventName, (event) => {
                event.preventDefault();
                event.stopPropagation();
                dragDepth = 0;
                dropTarget.classList.remove('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('drop', (event) => {
            const droppedFiles = event.dataTransfer ? Array.from(event.dataTransfer.files || []) : [];
            if (droppedFiles.length > 0) {
                appendFiles(droppedFiles);
                persistDraft();
            }
        });
    }

    function loadUsersForProject(projectId, preserveValue) {
        if (!assignedToSelect || !projectId) return;
        const api = window.TicketCheckApi;
        if (!api || typeof api.get !== 'function') {
            return;
        }
        // Keep the existing options until data arrives — wiping first would
        // strand the current assignee (edit page) if the request fails.
        assignedToSelect.disabled = true;
        assignedToSelect.setAttribute('aria-busy', 'true');
        if (coAssigneePick) {
            coAssigneePick.disabled = true;
            coAssigneePick.setAttribute('aria-busy', 'true');
        }

        api.get('/apps/ticketcheck/api/tickets/projects/' + projectId + '/users')
            .then(function (data) {
                assignedToSelect.textContent = '';
                const unassignedOption = document.createElement('option');
                unassignedOption.value = '';
                unassignedOption.textContent = '-- ' + tSafe('unassigned', 'Unassigned') + ' --';
                assignedToSelect.appendChild(unassignedOption);
                if (coAssigneePick) {
                    coAssigneePick.textContent = '';
                    const pickPlaceholder = document.createElement('option');
                    pickPlaceholder.value = '';
                    pickPlaceholder.textContent = tSafe('coassignee_pick_placeholder', 'Select a co-assignee…');
                    coAssigneePick.appendChild(pickPlaceholder);
                }
                if (data.success && Array.isArray(data.users)) {
                    data.users.forEach((user) => {
                        const option = document.createElement('option');
                        option.value = user.user_id;
                        option.textContent = user.user_name;
                        assignedToSelect.appendChild(option);
                        if (coAssigneePick) {
                            coAssigneePick.appendChild(option.cloneNode(true));
                        }
                    });
                    if (preserveValue) assignedToSelect.value = preserveValue;
                    // Chips staged under another project's roster can only fail
                    // server-side validation on submit — drop the ones the new
                    // project does not offer (primary-select preserve parity).
                    if (coAssigneeChips) {
                        const roster = new Set(data.users.map((user) => user.user_id));
                        Array.from(coAssigneeChips.querySelectorAll('li[data-uid]'))
                            .forEach((li) => {
                                if (!roster.has(li.dataset.uid)) li.remove();
                            });
                        tcSyncCoAssigneesHidden();
                    }
                }
                assignedToSelect.disabled = false;
                assignedToSelect.removeAttribute('aria-busy');
                if (coAssigneePick) {
                    coAssigneePick.disabled = false;
                    coAssigneePick.removeAttribute('aria-busy');
                }
            })
            .catch(() => {
                // Options untouched — whatever the server rendered stays valid.
                assignedToSelect.disabled = false;
                assignedToSelect.removeAttribute('aria-busy');
                if (coAssigneePick) {
                    coAssigneePick.disabled = false;
                    coAssigneePick.removeAttribute('aria-busy');
                }
            });
    }

    function currentFormData() {
        const titleEl = document.getElementById('title');
        const descEl = document.getElementById('description');
        const catEl = document.getElementById('category');
        const priEl = document.getElementById('priority');
        const stEl = document.getElementById('status');
        const asEl = document.getElementById('assigned_to');
        return {
            project_id: projectSelect ? projectSelect.value : '',
            title: titleEl ? titleEl.value : '',
            description: descEl ? descEl.value : '',
            category: catEl ? catEl.value : '',
            resources: (function () {
                const resSel = document.getElementById('resources');
                return resSel ? Array.from(resSel.selectedOptions).map((o) => o.value) : [];
            })(),
            priority: priEl ? priEl.value : '',
            status: stEl ? stEl.value : '',
            assigned_to: asEl ? asEl.value : '',
            files: selectedFiles.map((f) => ({ n: f.name, s: f.size, m: f.lastModified }))
        };
    }

    function persistDraft() {
        try {
            localStorage.setItem(draftKey, JSON.stringify({
                savedAt: Date.now(),
                data: currentFormData()
            }));
        } catch (e) {}
    }

    function clearDraft() {
        try { localStorage.removeItem(draftKey); } catch (e) {}
    }

    function restoreDraft() {
        let raw = null;
        try { raw = localStorage.getItem(draftKey); } catch (e) {}
        if (!raw) return;
        try {
            const parsed = JSON.parse(raw);
            if (!parsed || !parsed.data) return;
            showDraftPrompt(parsed.data);
        } catch (e) {}
    }

    if (projectSelect && customerDisplay && customerText) {
        projectSelect.addEventListener('change', function () {
            const option = this.options[this.selectedIndex];
            if (!this.value) {
                customerDisplay.hidden = true;
                if (assignedToSelect) {
                    assignedToSelect.textContent = '';
                    const unassignedOption = document.createElement('option');
                    unassignedOption.value = '';
                    unassignedOption.textContent = '-- ' + tSafe('unassigned', 'Unassigned') + ' --';
                    assignedToSelect.appendChild(unassignedOption);
                }
                if (coAssigneePick) {
                    coAssigneePick.textContent = '';
                    const pickPlaceholder = document.createElement('option');
                    pickPlaceholder.value = '';
                    pickPlaceholder.textContent = tSafe('coassignee_pick_placeholder', 'Select a co-assignee…');
                    coAssigneePick.appendChild(pickPlaceholder);
                }
                persistDraft();
                return;
            }
            const customerName = option.dataset.customerName || '';
            const customerEmail = option.dataset.customerEmail || '';
            customerText.textContent = customerEmail ? `${customerName} (${customerEmail})` : customerName;
            customerDisplay.hidden = false;
            loadUsersForProject(this.value, assignedToSelect ? assignedToSelect.value : '');
            persistDraft();
        });
    }

    let projectCombobox = null;
    const projectSearchResults = document.getElementById('project-search-results');
    if (projectSearchInput && projectSelect && projectSearchResults && window.TicketCheckSelectCombobox) {
        if (!projectSearchInput.placeholder) {
            projectSearchInput.placeholder = tSafe('project_search_placeholder', 'Search project or customer...');
        }
        const projectFieldRoot = projectSearchInput.closest('.tc-select-combobox');
        projectCombobox = window.TicketCheckSelectCombobox.attach({
            root: projectFieldRoot,
            input: projectSearchInput,
            select: projectSelect,
            results: projectSearchResults,
            status: projectSearchStatus,
            externalHelp: true,
            minQueryLength: 0,
            debounceMs: 150,
            allowClear: true,
            clearLabel: tSafe('select_a_project', 'Select a project'),
            helpKey: 'project_search_help',
            noResultsKey: 'project_search_no_results',
            countKey: 'project_search_results_count',
            optionIdPrefix: 'ticket-form-project-opt-',
            getOptions: function (query) {
                return Promise.resolve(projectOptionsForQuery(query));
            },
        });
    }

    if (customerFilter && projectCombobox) {
        customerFilter.addEventListener('change', function () {
            projectCombobox.refresh();
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function (e) {
            appendFiles(Array.from(e.target.files || []));
            fileInput.value = '';
            persistDraft();
        });
        const dropTarget = form.querySelector('[data-attachment-dropzone="ticket-form"]') || form.querySelector('.helpdesk-upload-dropzone');
        bindDropzone(dropTarget);
    }

    // Existing-attachment deletion (edit page only — the buttons render
    // only when $isEdit && $attachments). Confirm first, then DELETE and
    // remove the row without a page reload.
    form.querySelectorAll('.delete-attachment-btn').forEach(function (button) {
        button.addEventListener('click', async function () {
            const attachmentId = this.getAttribute('data-attachment-id');
            const ticketIdAttr = this.getAttribute('data-ticket-id');
            const attachmentItem = this.closest('.helpdesk-attachment-item');
            const C = window.TicketCheckComponents;
            if (!C || typeof C.confirmDialog !== 'function') {
                return;
            }
            const confirmed = await C.confirmDialog({
                title: tSafe('delete', 'Delete'),
                body: tSafe('confirm_delete_attachment', 'Delete this attachment?'),
                confirmLabel: tSafe('delete', 'Delete'),
                danger: true,
            });
            if (!confirmed) {
                return;
            }
            this.disabled = true;
            this.setAttribute('aria-busy', 'true');

            const api = window.TicketCheckApi;
            if (!api || typeof api.del !== 'function') {
                this.disabled = false;
                this.removeAttribute('aria-busy');
                showAlert(tSafe('an_error_occurred', 'An error occurred'));
                return;
            }

            api.del('/apps/ticketcheck/tickets/' + ticketIdAttr + '/attachments/' + attachmentId)
                .then(function (res) {
                    if (!res.success) {
                        throw new Error(res.message || 'Failed to delete attachment');
                    }
                    if (attachmentItem) {
                        attachmentItem.style.transition = 'opacity 0.3s';
                        attachmentItem.style.opacity = '0';
                        setTimeout(() => {
                            attachmentItem.remove();
                            const attachmentsList = document.getElementById('existing-attachments-list');
                            if (attachmentsList && attachmentsList.children.length === 0) {
                                const group = attachmentsList.closest('.helpdesk-form-group');
                                if (group) group.remove();
                            }
                        }, 300);
                    }
                    notify(tSafe('attachment_deleted_successfully', 'Attachment deleted'), 'success');
                })
                .catch((err) => {
                    showAlert(tFormat('error_with_recovery', 'Error: {message}', { message: err.message || tSafe('failed_to_delete_attachment', 'Failed to delete attachment') }));
                    this.disabled = false;
                    this.removeAttribute('aria-busy');
                });
        });
    });

    function clearFieldValidationState(el) {
        if (!el) {
            return;
        }
        setFieldError(el, false);
        clearInlineFieldError(el);
        if (el.id === 'project_id' && projectSearchInput && window.TicketCheckFormValidation) {
            window.TicketCheckFormValidation.setFieldErrorState(projectSearchInput, false);
            window.TicketCheckFormValidation.clearInlineFieldError(projectSearchInput);
        }
        if (el.id === 'project-search-input' && projectSelect && window.TicketCheckFormValidation) {
            window.TicketCheckFormValidation.setFieldErrorState(projectSelect, false);
            window.TicketCheckFormValidation.clearInlineFieldError(projectSelect);
        }
    }

    form.querySelectorAll('input, textarea, select').forEach((el) => {
        el.addEventListener('input', () => {
            hideDraftPrompt();
            if ((el.value || '').trim() !== '') {
                clearFieldValidationState(el);
                hideValidationSummary();
            }
            persistDraft();
        });
        el.addEventListener('change', () => {
            hideDraftPrompt();
            if ((el.value || '').trim() !== '') {
                clearFieldValidationState(el);
                hideValidationSummary();
            }
            persistDraft();
        });
    });

    restoreDraft();
    if (projectSelect && projectSelect.value) {
        loadUsersForProject(projectSelect.value, assignedToSelect ? assignedToSelect.value : '');
        const option = projectSelect.options[projectSelect.selectedIndex];
        if (option && customerDisplay && customerText) {
            const customerName = option.dataset.customerName || '';
            const customerEmail = option.dataset.customerEmail || '';
            customerText.textContent = customerEmail ? `${customerName} (${customerEmail})` : customerName;
            customerDisplay.hidden = false;
        }
    }
    if (draftHydrated) persistDraft();

    let submitInFlight = false;
    let submitCoalesceQueued = false;

    form.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' || e.defaultPrevented) {
            return;
        }
        const target = e.target;
        if (!target || !form.contains(target)) {
            return;
        }
        if (target.tagName === 'TEXTAREA') {
            return;
        }
        if (target.type === 'submit' || target.id === 'ticket-form-submit') {
            return;
        }
        e.preventDefault();
    });

    function resetSubmitUi(submitBtn, submitLabelEl, originalText) {
        if (!submitBtn) {
            return;
        }
        if (window.TicketCheckComponents && TicketCheckComponents.setButtonLoading) {
            TicketCheckComponents.setButtonLoading(submitBtn, false);
        } else {
            submitBtn.disabled = false;
            submitBtn.removeAttribute('aria-busy');
            if (submitLabelEl) {
                submitLabelEl.textContent = originalText;
            }
        }
    }

    function processTicketFormSubmit(submitBtn, submitLabelEl, originalText) {
        if (submitInFlight) {
            return;
        }
        submitInFlight = true;

        hideValidationSummary();

        if (selectedFiles.some((file) => file.size > maxPerFileSize)) {
            submitInFlight = false;
            resetSubmitUi(submitBtn, submitLabelEl, originalText);
            notify(tSafe('max_file_size', 'Maximum file size is 10MB'), 'warning');
            return;
        }
        const totalUploadSize = selectedFiles.reduce((sum, file) => sum + file.size, 0);
        if (selectedFiles.length > maxTotalFiles || totalUploadSize > maxTotalSize) {
            submitInFlight = false;
            resetSubmitUi(submitBtn, submitLabelEl, originalText);
            notify(tSafe('upload_limit_exceeded', 'Upload limits exceeded'), 'warning');
            return;
        }

        if (submitBtn) {
            const loadingLabel = isEdit
                ? tSafe('updating', 'Updating...')
                : tSafe('creating', 'Creating...');
            if (window.TicketCheckComponents && TicketCheckComponents.setButtonLoading) {
                TicketCheckComponents.setButtonLoading(submitBtn, true, loadingLabel);
            } else {
                submitBtn.disabled = true;
                submitBtn.setAttribute('aria-busy', 'true');
                if (submitLabelEl) {
                    submitLabelEl.textContent = loadingLabel;
                }
            }
        }

        syncProjectComboboxBeforeValidate();
        const payload = new FormData(form);
        // Drop the raw file-input entry (an empty File when nothing was
        // picked) — selectedFiles is the single source of truth.
        payload.delete('attachments[]');
        if (projectSelect && projectSelect.value) {
            payload.set('project_id', projectSelect.value);
        }
        selectedFiles.forEach((file) => payload.append('attachments[]', file));

        const api = window.TicketCheckApi;
        if (!api || typeof api.postForm !== 'function' || typeof api.postFormUrl !== 'function') {
            submitInFlight = false;
            resetSubmitUi(submitBtn, submitLabelEl, originalText);
            notify(tSafe('an_error_occurred', 'An error occurred'), 'error');
            return;
        }

        const submitPromise = isEdit
            ? api.postFormUrl(form.getAttribute('data-update-url'), payload)
            : api.postForm('/apps/ticketcheck/tickets', payload);

        submitPromise
            .then(function (data) {
                if (!data.success) {
                    throw new Error(data.message || tSafe('an_error_occurred', 'An error occurred'));
                }
                clearDraft();
                hideValidationSummary();
                const ticketIdValue = data.ticket_id || (data.ticket && data.ticket.id) || form.getAttribute('data-ticket-id');
                notify(isEdit ? tSafe('ticket_updated', 'Ticket updated successfully') : tSafe('ticket_created', 'Ticket created successfully'), 'success');
                if (ticketIdValue) {
                    setTimeout(() => {
                        if (typeof OC !== 'undefined' && OC.generateUrl) {
                            window.location.href = OC.generateUrl('/apps/ticketcheck/tickets/' + ticketIdValue);
                        } else {
                            window.location.reload();
                        }
                    }, 400);
                } else {
                    setTimeout(() => window.location.reload(), 400);
                }
            })
            .catch((error) => {
                submitInFlight = false;
                notify(`${tSafe('error', 'Error')}: ${error.message}`, 'error');
                resetSubmitUi(submitBtn, submitLabelEl, originalText);
            });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (submitInFlight || submitCoalesceQueued) {
            return;
        }
        submitCoalesceQueued = true;

        const submitBtn = document.getElementById('ticket-form-submit') || form.querySelector('button[type="submit"]');
        const submitLabelEl = submitBtn ? submitBtn.querySelector('.ticket-form-submit__text') : null;
        const originalText = submitLabelEl ? submitLabelEl.textContent : (submitBtn ? submitBtn.textContent : '');

        hideValidationSummary();

        queueMicrotask(function () {
            submitCoalesceQueued = false;
            if (submitInFlight) {
                return;
            }
            if (!showValidationErrors()) {
                return;
            }
            processTicketFormSubmit(submitBtn, submitLabelEl, originalText);
        });
    }, true);
});

    // TC-MULTI-ASSIGN: staged co-assignee chips -> hidden co_assignees CSV.
    // Replace-set semantics: the CSV posted is the whole desired set.
    document.addEventListener('DOMContentLoaded', function initCoAssigneeChips() {
        const tSafeLocal = function (k, fb) {
            try { if (typeof t === 'function') { const v = t('ticketcheck', k); if (v && v !== k) return v; } } catch (e) {}
            return fb;
        };
        const pick = document.getElementById('coassignee-pick');
        const hidden = document.getElementById('co_assignees');
        const chips = document.getElementById('coassignee-chips');
        const primarySelect = document.getElementById('assigned_to');
        if (!pick || !hidden || !chips) return;
        const MAX_CO = 10;

        const syncHidden = tcSyncCoAssigneesHidden;

        function addChip(uid, label) {
            uid = (uid || '').trim();
            if (!uid) return;
            if (chips.querySelector('li[data-uid="' + CSS.escape(uid) + '"]')) return;
            if (primarySelect && primarySelect.value === uid) {
                pick.value = '';
                return; // cannot be primary and co at once (server rejects anyway)
            }
            if (chips.querySelectorAll('li[data-uid]').length >= MAX_CO) {
                pick.value = '';
                return;
            }
            const li = document.createElement('li');
            li.className = 'tc-chip';
            li.dataset.uid = uid;
            const span = document.createElement('span');
            span.className = 'tc-chip__label';
            span.textContent = label || uid;
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'tc-chip__remove';
            rm.dataset.uid = uid;
            rm.setAttribute('aria-label', tSafeLocal('remove_co_assignee', 'Remove co-assignee'));
            rm.textContent = '×';
            rm.addEventListener('click', function () { li.remove(); syncHidden(); });
            li.appendChild(span);
            li.appendChild(rm);
            chips.appendChild(li);
            syncHidden();
        }

        pick.addEventListener('change', function () {
            const opt = this.options[this.selectedIndex];
            if (this.value) {
                addChip(this.value, opt ? opt.textContent.trim() : this.value);
            }
            this.value = '';
        });

        chips.addEventListener('click', function (e) {
            const rm = e.target.closest('.tc-chip__remove');
            if (rm) {
                const li = rm.closest('li[data-uid]');
                if (li) { li.remove(); syncHidden(); }
            }
        });

        // Primary change invalidates a staged chip with the same uid.
        if (primarySelect) {
            primarySelect.addEventListener('change', function () {
                const v = primarySelect.value;
                if (!v) return;
                const dup = chips.querySelector('li[data-uid="' + CSS.escape(v) + '"]');
                if (dup) { dup.remove(); syncHidden(); }
            });
        }

        syncHidden();
    });
