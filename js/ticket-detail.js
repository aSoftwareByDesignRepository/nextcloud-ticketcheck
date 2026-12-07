/**
 * Ticket detail page JavaScript
 * Handles status changes, replies, and file uploads
 */


document.addEventListener('DOMContentLoaded', function () {
    // Geo block (spec geo-maps 2026-12): mount the read-only pin viewer
    // when the ticket carries coords — geo-map.js lazy-loads Leaflet and
    // degrades to text when the tile library cannot load.
    var geoHost = document.querySelector('[data-tc-geo]');
    if (geoHost && window.TCGeoMap && typeof window.TCGeoMap.mountFromHost === 'function') {
        window.TCGeoMap.mountFromHost(geoHost);
    }

    // Nextcloud core sets `dialog { display: block }`; mount on <body> and ensure closed on load.
    // Also restore focus to the invoking control when the dialog closes (WCAG 2.1 AA).
    function prepareNativeDialog(dialogEl) {
        if (!dialogEl) {
            return;
        }
        if (dialogEl.parentElement !== document.body) {
            document.body.appendChild(dialogEl);
        }
        if (dialogEl.open) {
            dialogEl.close();
        }
        if (dialogEl.dataset.tcFocusRestoreBound === '1') {
            return;
        }
        dialogEl.dataset.tcFocusRestoreBound = '1';
        let lastTrigger = null;
        const originalShowModal = typeof dialogEl.showModal === 'function'
            ? dialogEl.showModal.bind(dialogEl)
            : null;
        if (originalShowModal) {
            dialogEl.showModal = function tcShowModal() {
                // Idempotent: a second showModal() on an open dialog throws
                // InvalidStateError — treat it as a no-op.
                if (dialogEl.open) {
                    return;
                }
                const active = document.activeElement;
                lastTrigger = (active instanceof HTMLElement) ? active : null;
                return originalShowModal();
            };
        }
        // modal_restore_contract: resolve the restore target lazily at close
        // time — a rebuilt trigger still counts; fall back to #tc-page-actions
        // first focusable, then the view heading. Never strand focus on body.
        function resolveRestoreTarget() {
            const el = lastTrigger;
            lastTrigger = null;
            if (el && typeof el.focus === 'function' && document.contains(el)) {
                return el;
            }
            const actions = document.getElementById('tc-page-actions');
            if (actions) {
                const actionTarget = actions.querySelector(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
                );
                if (actionTarget) {
                    return actionTarget;
                }
            }
            const heading = document.getElementById('tc-page-title');
            return heading && document.contains(heading) ? heading : null;
        }
        dialogEl.addEventListener('close', function () {
            const restoreTarget = resolveRestoreTarget();
            if (restoreTarget && typeof restoreTarget.focus === 'function') {
                window.setTimeout(function () {
                    try { restoreTarget.focus(); } catch (_) { /* element may be gone */ }
                }, 0);
            }
        });
    }

    document.querySelectorAll('dialog.helpdesk-dialog').forEach(prepareNativeDialog);

    function safeInit(section, fn) {
        try {
            fn();
        } catch (err) {
            console.error('[ticketcheck ticket-detail:' + section + ']', err);
        }
    }

    const QUICK_ACTION_RELOAD_MS = 1500;
    const REPLY_RELOAD_MS = 1000;
    const MAX_REPLY_FILE_BYTES = 10 * 1024 * 1024;
    const MAX_REPLY_FILES = 10;
    const MAX_REPLY_TOTAL_BYTES = 25 * 1024 * 1024;

    /**
     * Canonical user-facing feedback. Prefer TicketCheckMessaging (always loaded
     * on this page). Never call OC.Notification.showTemporary without a guard —
     * OC.Notification is undefined on many Nextcloud setups and throws
     * "Cannot read properties of undefined (reading 'showTemporary')".
     */
    function notify(message, kind) {
        const text = String(message || '');
        const k = kind === 'error' ? 'error' : (kind === 'warning' ? 'warning' : 'success');
        if (window.TicketCheckMessaging && typeof window.TicketCheckMessaging.announce === 'function') {
            window.TicketCheckMessaging.announce(text, k);
            return;
        }
        if (k === 'error' && typeof window.tcAlert === 'function') {
            window.tcAlert(text);
            return;
        }
        if (typeof OC !== 'undefined' && OC.Notification && typeof OC.Notification.showTemporary === 'function') {
            OC.Notification.showTemporary(text, { type: k });
            return;
        }
        const host = document.getElementById('app-content') || document.body;
        const box = document.createElement('div');
        box.className = 'helpdesk-alert helpdesk-alert--' + (k === 'error' ? 'error' : 'success') + ' helpdesk-mb-md';
        box.setAttribute('role', k === 'error' ? 'alert' : 'status');
        box.setAttribute('aria-live', k === 'error' ? 'assertive' : 'polite');
        box.textContent = text;
        host.insertAdjacentElement('afterbegin', box);
        setTimeout(() => {
            if (box.parentNode) {
                box.parentNode.removeChild(box);
            }
        }, k === 'error' ? 7000 : 4000);
    }

    function showAlert(message) {
        notify(message, 'error');
    }

    function showSuccess(message) {
        notify(message, 'success');
    }

    function showQuickActionSuccess(message) {
        const text = String(message || '');
        showSuccess(text);
        const quickActions = document.querySelector('.ticket-detail-quick-actions');
        if (!quickActions) {
            return;
        }
        let feedback = quickActions.querySelector('.ticket-detail-quick-actions-feedback');
        if (!feedback) {
            feedback = document.createElement('p');
            feedback.className = 'ticket-detail-quick-actions-feedback helpdesk-alert helpdesk-alert--success';
            feedback.setAttribute('role', 'status');
            feedback.setAttribute('aria-live', 'polite');
            const body = quickActions.querySelector('.helpdesk-card__body') || quickActions;
            const title = body.querySelector('#ticket-detail-quick-actions-title, .ticket-detail-quick-actions-title');
            if (title) {
                title.insertAdjacentElement('afterend', feedback);
            } else {
                body.prepend(feedback);
            }
        }
        feedback.textContent = text;
        feedback.hidden = false;
    }

    function appUrl(path) {
        if (typeof OC !== 'undefined' && typeof OC.generateUrl === 'function') {
            return OC.generateUrl(path);
        }
        return path;
    }

    const tSafe = (key, fallback, params) => {
        if (typeof window.t === 'function') {
            const translated = window.t('ticketcheck', key, params || {});
            if (translated && translated !== key) {
                return translated;
            }
        }
        return fallback || key;
    };

    // Plural-aware translate — window.n resolves the _sg_::_pl_ combined
    // catalog key and substitutes %n. Never '(s)'-hack a count into a
    // single msgid.
    function nText(singular, plural, count, vars) {
        const c = Number.isFinite(Number(count)) ? Number(count) : 0;
        if (typeof window.n === 'function') {
            return window.n('ticketcheck', singular, plural, c, vars || {});
        }
        let text = String(c === 1 ? singular : plural).replace('%n', String(c));
        Object.keys(vars || {}).forEach(function (k) {
            text = text.split('{' + k + '}').join(String(vars[k]));
        });
        return text;
    }

    function parseTicketId(value) {
        const parsed = parseInt(String(value), 10);
        return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
    }

    function showPickerUnavailable(statusEl, submitBtn) {
        const message = tSafe('picker_init_failed', 'Search could not start. Reload the page and try again.');
        if (statusEl) {
            statusEl.textContent = message;
            statusEl.hidden = false;
            statusEl.classList.add('ticket-detail-merge-status--error');
        }
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        showAlert(message);
    }
    function requireApi() {
        const api = window.TicketCheckApi;
        if (!api) {
            throw new Error(tSafe('an_error_occurred', 'An error occurred'));
        }
        return api;
    }

    function tcApiGet(path, params, options) {
        return requireApi().get(path, params || {}, options || {});
    }

    function tcApiPost(path, body) {
        return requireApi().post(path, body || {});
    }

    function tcApiPostForm(path, formData) {
        return requireApi().postForm(path, formData);
    }

    function tcApiPut(path, body) {
        return requireApi().put(path, body || {});
    }

    function tcApiDel(path, params) {
        return requireApi().del(path, undefined, { params: params || {} });
    }

    /**
     * Upload files one-by-one (shared by reply form and standalone upload).
     * Must live in the outer DOMContentLoaded scope — reply-form and
     * attachments-upload are separate safeInit closures.
     */
    function uploadFilesSequentially(files, uploadPath, commentId) {
        let uploadPromise = Promise.resolve();
        files.forEach((file) => {
            uploadPromise = uploadPromise.then(function () {
                const fileFormData = new FormData();
                fileFormData.append('file', file);
                if (commentId) {
                    fileFormData.append('comment_id', String(commentId));
                }
                return tcApiPostForm(uploadPath, fileFormData).then(function (data) {
                    if (!data.success) {
                        throw new Error(data.message || (tSafe('failed_to_upload_file', 'Failed to upload file') + ': ' + file.name));
                    }
                });
            });
        });
        return uploadPromise;
    }

    function setInlineStatus(statusEl, message, isError) {
        if (!statusEl) return;
        statusEl.textContent = message || '';
        statusEl.classList.toggle('ticket-detail-merge-status--error', Boolean(isError));
    }

    function fetchAssignableUsers(ticketId, query, limit, signal) {
        return tcApiGet('/apps/ticketcheck/api/tickets/' + ticketId + '/assignable-users', {
            query: query || '',
            limit: String(limit || 25),
        }, { signal: signal }).then(function (data) {
            return Array.isArray(data.users) ? data.users : [];
        });
    }

    safeInit('quick-actions', function () {
    // Handle assignment change + searchable assignee combobox
    const assignSelect = document.getElementById('assign-select');
    const assignSearchInput = document.getElementById('assign-search-input');
    const assignSearchStatus = document.getElementById('assign-search-status');
    const assignSearchResults = document.getElementById('assign-search-results');
    const statusSelect = document.getElementById('status-select');
    const prioritySelect = document.getElementById('priority-select');

    // Quick actions serialize: while a PUT is in flight the other controls
    // are disabled, and the success reload only fires once nothing is
    // pending — otherwise a fast second change could be killed mid-flight
    // by the first change's scheduled reload.
    const quickControls = [assignSelect, assignSearchInput, statusSelect, prioritySelect].filter(Boolean);
    let quickActionBusy = false;
    let quickActionReloadTimer = null;
    let assignCombobox = null;

    function setQuickActionsBusy(busy) {
        quickActionBusy = busy;
        quickControls.forEach(function (el) {
            el.disabled = busy;
            if (busy) {
                el.setAttribute('aria-busy', 'true');
            } else {
                el.removeAttribute('aria-busy');
            }
        });
    }

    function scheduleDetailReload() {
        if (quickActionReloadTimer) {
            clearTimeout(quickActionReloadTimer);
        }
        quickActionReloadTimer = setTimeout(function () {
            quickActionReloadTimer = null;
            if (quickActionBusy) {
                scheduleDetailReload();
                return;
            }
            window.location.reload();
        }, QUICK_ACTION_RELOAD_MS);
    }

    // revert() puts the control back on failure so the UI never shows a
    // value the server rejected.
    function runQuickAction(select, request, successMessage, revert) {
        if (quickActionBusy) {
            revert();
            return;
        }
        setQuickActionsBusy(true);
        request
            .then(function (data) {
                if (data && data.success) {
                    select.dataset.knownValue = select.value;
                    showQuickActionSuccess(successMessage);
                    setQuickActionsBusy(false);
                    scheduleDetailReload();
                } else {
                    revert();
                    setQuickActionsBusy(false);
                    showAlert(tSafe('error', 'Error') + ': ' + ((data && data.message) || tSafe('an_error_occurred', 'An error occurred')));
                }
            })
            .catch(function (error) {
                revert();
                setQuickActionsBusy(false);
                console.error('Quick action failed:', error);
                const msg = error.message || tSafe('server_error_try_again_later', 'Server error. Please try again later.');
                showAlert(tSafe('error', 'Error') + ': ' + msg + '\n\n' + tSafe('reload_page_and_verify', 'If this change was applied anyway, reload the page to sync the current state.'));
            });
    }

    if (assignSelect) {
        const assignTicketId = assignSelect.dataset.ticketId;
        assignSelect.dataset.knownValue = assignSelect.value;
        const assignDefaultOption = assignSelect.options[0] ? {
            value: assignSelect.options[0].value,
            label: assignSelect.options[0].textContent || ''
        } : { value: '', label: '-- ' + tSafe('unassigned', 'Unassigned') + ' --' };

        if (assignSearchInput && assignSearchResults && assignTicketId && window.TicketCheckSelectCombobox) {
            assignSearchInput.placeholder = assignSearchInput.placeholder || tSafe('assignee_search_placeholder', 'Search assignee...');
            assignCombobox = window.TicketCheckSelectCombobox.attach({
                root: assignSearchInput.closest('.tc-select-combobox'),
                input: assignSearchInput,
                select: assignSelect,
                results: assignSearchResults,
                status: assignSearchStatus,
                externalHelp: true,
                minQueryLength: 1,
                debounceMs: 250,
                allowClear: true,
                clearLabel: assignDefaultOption.label,
                clearValue: assignDefaultOption.value,
                helpKey: 'user_search_help',
                loadingKey: 'user_search_loading',
                noResultsKey: 'user_search_no_results',
                countKey: 'user_search_results_count',
                optionIdPrefix: 'assign-user-opt-',
                getOptions: function (query, signal) {
                    return fetchAssignableUsers(assignTicketId, query, 25, signal).then(function (users) {
                        return users.map(function (user) {
                            return {
                                value: user.user_id,
                                label: user.user_name,
                            };
                        });
                    });
                },
            });
        }

        assignSelect.addEventListener('change', function () {
            const select = this;
            const prevValue = select.dataset.knownValue || '';
            const revert = function () {
                select.value = prevValue;
                if (assignCombobox && typeof assignCombobox.syncFromSelect === 'function') {
                    assignCombobox.syncFromSelect();
                }
            };
            runQuickAction(
                select,
                tcApiPost('/apps/ticketcheck/tickets/' + select.dataset.ticketId + '/assign', { user_id: select.value || null }),
                tSafe('ticket_assigned_successfully', 'Ticket assigned successfully'),
                revert
            );
        });

        // One-click self-assignment — only rendered when the current user is
        // an assignable agent on this project.
        const assignMeBtn = document.getElementById('assign-me-btn');
        if (assignMeBtn) {
            quickControls.push(assignMeBtn);
            assignMeBtn.addEventListener('click', function () {
                if (quickActionBusy) {
                    return;
                }
                assignSelect.value = this.dataset.assignMe || '';
                if (assignCombobox && typeof assignCombobox.syncFromSelect === 'function') {
                    assignCombobox.syncFromSelect();
                }
                assignSelect.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }
    }

    // Handle status change
    if (statusSelect) {
        statusSelect.dataset.knownValue = statusSelect.value;
        statusSelect.addEventListener('change', function () {
            const select = this;
            const prevValue = select.dataset.knownValue || '';
            runQuickAction(
                select,
                tcApiPut('/apps/ticketcheck/tickets/' + select.dataset.ticketId + '/status', { status: select.value }),
                tSafe('status_updated', 'Status updated successfully'),
                function () { select.value = prevValue; }
            );
        });
    }

    if (prioritySelect) {
        prioritySelect.dataset.knownValue = prioritySelect.value;
        prioritySelect.addEventListener('change', function () {
            const select = this;
            const prevValue = select.dataset.knownValue || '';
            runQuickAction(
                select,
                tcApiPut('/apps/ticketcheck/tickets/' + select.dataset.ticketId, { priority: select.value }),
                tSafe('priority_updated', 'Priority updated successfully'),
                function () { select.value = prevValue; }
            );
        });
    }
    });

    safeInit('reply-form', function () {
    const replyFormEl = document.getElementById('reply-form');
    if (!replyFormEl) {
        return;
    }

    const fileInput = document.getElementById('comment-attachments');
    const previewList = document.getElementById('comment-attachment-preview');
    const dropTarget = replyFormEl.querySelector('[data-attachment-dropzone="ticket-detail-reply"]');
    const dropStatus = dropTarget
        ? (dropTarget.querySelector('.ticket-detail-upload-dropzone-subtitle')
            || dropTarget.querySelector('[data-reply-files-status]'))
        : null;
    const contentInput = replyFormEl.querySelector('#reply-content, textarea[name="content"]');
    const formStatus = document.getElementById('reply-form-status');
    const submitBtn = replyFormEl.querySelector('button[type="submit"]');
    let selectedFiles = [];
    let replySubmitting = false;
    let commentSaved = false;

    function setFormStatus(message, isError) {
        if (!formStatus) {
            return;
        }
        formStatus.textContent = message || '';
        formStatus.hidden = !message;
        formStatus.classList.toggle('helpdesk-alert--error', Boolean(isError));
        formStatus.classList.toggle('helpdesk-alert--success', Boolean(message) && !isError);
        formStatus.setAttribute('role', isError ? 'alert' : 'status');
    }

    function updateDropStatus() {
        if (!dropStatus) {
            return;
        }
        const hasFiles = selectedFiles.length > 0;
        dropStatus.classList.toggle('ticket-detail-upload-dropzone-subtitle--has-files', hasFiles);
        dropStatus.textContent = hasFiles
            ? tSafe('files_selected_count', 'Selected files: {count}', { count: selectedFiles.length })
            : tSafe('or_drag_drop_here', 'or drag and drop here');
    }

    function publishDeviceAttachmentSelection() {
        document.dispatchEvent(new CustomEvent('ticketcheck:device-attachments-changed', {
            detail: {
                form: replyFormEl,
                count: selectedFiles.length,
                bytes: selectedFiles.reduce(function (sum, file) { return sum + file.size; }, 0)
            }
        }));
    }

    function renderPreview() {
        publishDeviceAttachmentSelection();
        if (!previewList) {
            updateDropStatus();
            return;
        }
        previewList.replaceChildren();
        updateDropStatus();
        if (selectedFiles.length === 0) {
            return;
        }

        selectedFiles.forEach(function (file, index) {
            const fileSize = file.size > 1024 * 1024
                ? (file.size / (1024 * 1024)).toFixed(2) + ' MB'
                : (file.size / 1024).toFixed(1) + ' KB';

            const fileItem = document.createElement('div');
            fileItem.className = 'ticket-detail-reply-file';

            const kind = document.createElement('span');
            kind.className = 'ticket-detail-reply-file__kind';
            kind.setAttribute('aria-hidden', 'true');
            kind.textContent = file.type.startsWith('image/')
                ? 'IMG'
                : (file.type.indexOf('pdf') !== -1 ? 'PDF' : 'FILE');

            const meta = document.createElement('div');
            meta.className = 'ticket-detail-reply-file__meta';
            const name = document.createElement('div');
            name.className = 'ticket-detail-reply-file__name';
            name.textContent = file.name;
            const size = document.createElement('div');
            size.className = 'ticket-detail-reply-file__size helpdesk-text-muted';
            size.textContent = fileSize;
            meta.appendChild(name);
            meta.appendChild(size);

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm ticket-detail-reply-file__remove';
            removeBtn.textContent = tSafe('remove_attachment', 'Remove attachment');
            removeBtn.setAttribute('aria-label', tSafe('remove_attachment', 'Remove attachment') + ': ' + file.name);
            removeBtn.addEventListener('click', function () {
                selectedFiles.splice(index, 1);
                renderPreview();
            });

            fileItem.appendChild(kind);
            fileItem.appendChild(meta);
            fileItem.appendChild(removeBtn);
            previewList.appendChild(fileItem);
        });
    }

    function addFiles(incomingFiles) {
        let totalSize = selectedFiles.reduce(function (sum, file) { return sum + file.size; }, 0);
        let lastError = '';
        Array.from(incomingFiles || []).forEach(function (file) {
            if (file.size > MAX_REPLY_FILE_BYTES) {
                lastError = tSafe('file_too_large', 'File "{filename}" is too large. Maximum size is 10MB.', { filename: file.name });
                return;
            }
            if (selectedFiles.length >= MAX_REPLY_FILES) {
                lastError = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
                return;
            }
            if (totalSize + file.size > MAX_REPLY_TOTAL_BYTES) {
                lastError = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
                return;
            }
            const duplicate = selectedFiles.some(function (f) {
                return f.name === file.name && f.size === file.size && f.lastModified === file.lastModified;
            });
            if (!duplicate) {
                selectedFiles.push(file);
                totalSize += file.size;
            }
        });
        renderPreview();
        if (lastError) {
            showAlert(lastError);
            setFormStatus(lastError, true);
        }
    }

    if (fileInput) {
        fileInput.addEventListener('change', function (e) {
            addFiles(e.target.files);
            fileInput.value = '';
        });
    }

    if (dropTarget && fileInput) {
        let dragDepth = 0;
        dropTarget.addEventListener('click', function (event) {
            if (event.target.closest('button, a')) {
                return;
            }
            fileInput.click();
        });
        dropTarget.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                fileInput.click();
            }
        });
        ['dragenter', 'dragover'].forEach(function (eventName) {
            dropTarget.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (eventName === 'dragenter') {
                    dragDepth += 1;
                }
                dropTarget.classList.add('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('dragleave', function (event) {
            event.preventDefault();
            event.stopPropagation();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) {
                dropTarget.classList.remove('helpdesk-dropzone-active');
            }
        });
        ['dragend', 'drop'].forEach(function (eventName) {
            dropTarget.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                dragDepth = 0;
                dropTarget.classList.remove('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('drop', function (event) {
            const droppedFiles = event.dataTransfer ? event.dataTransfer.files : null;
            if (droppedFiles && droppedFiles.length > 0) {
                addFiles(droppedFiles);
            }
        });
    }

    renderPreview();

    // Reply draft autosave — a reload (quick actions schedule one) or a
    // stray navigation must never silently eat a half-typed comment.
    const replyDraftKey = 'ticketcheck:reply-draft:' + String(parseTicketId(replyFormEl.dataset.ticketId) || 'new');
    const isInternalEl = replyFormEl.querySelector('#is-internal, input[name="is_internal"]');
    function persistReplyDraft() {
        try {
            localStorage.setItem(replyDraftKey, JSON.stringify({
                content: contentInput ? contentInput.value : '',
                is_internal: Boolean(isInternalEl && isInternalEl.checked),
            }));
        } catch (e) {}
    }
    function clearReplyDraft() {
        try { localStorage.removeItem(replyDraftKey); } catch (e) {}
    }
    try {
        const raw = localStorage.getItem(replyDraftKey);
        if (raw) {
            const draft = JSON.parse(raw);
            if (draft && typeof draft.content === 'string' && draft.content !== '' && contentInput) {
                contentInput.value = draft.content;
                if (isInternalEl && draft.is_internal) {
                    isInternalEl.checked = true;
                }
            }
        }
    } catch (e) {}
    if (contentInput) {
        contentInput.addEventListener('input', persistReplyDraft);
    }
    if (isInternalEl) {
        isInternalEl.addEventListener('change', persistReplyDraft);
    }

    replyFormEl.addEventListener('submit', function (e) {
        e.preventDefault();
        if (replySubmitting) {
            return;
        }

        const ticketId = parseTicketId(replyFormEl.dataset.ticketId);
        if (!ticketId) {
            showAlert(tSafe('an_error_occurred', 'An error occurred'));
            return;
        }

        const rawContent = contentInput ? String(contentInput.value || '') : String(new FormData(replyFormEl).get('content') || '');
        const content = rawContent.trim();
        if (!content) {
            const msg = tSafe('please_enter_comment', 'Please enter a comment');
            showAlert(msg);
            setFormStatus(msg, true);
            if (contentInput) {
                contentInput.focus();
            }
            return;
        }

        const files = selectedFiles.slice();
        let totalUploadSize = 0;
        for (let i = 0; i < files.length; i++) {
            totalUploadSize += files[i].size;
            if (files[i].size > MAX_REPLY_FILE_BYTES) {
                const msg = tSafe('file_too_large', 'File "{filename}" is too large. Maximum size is 10MB.', { filename: files[i].name });
                showAlert(msg);
                setFormStatus(msg, true);
                return;
            }
        }
        if (files.length > MAX_REPLY_FILES || totalUploadSize > MAX_REPLY_TOTAL_BYTES) {
            const msg = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
            showAlert(msg);
            setFormStatus(msg, true);
            return;
        }

        const isInternalEl = replyFormEl.querySelector('#is-internal, input[name="is_internal"]');
        const filesIdsInput = replyFormEl.querySelector('input[name="attachment_file_ids"]');
        const data = {
            content: content,
            is_internal: Boolean(isInternalEl && isInternalEl.checked),
        };
        if (filesIdsInput && String(filesIdsInput.value || '').trim() !== '' && String(filesIdsInput.value).trim() !== '[]') {
            data.attachment_file_ids = String(filesIdsInput.value).trim();
        }

        const originalText = submitBtn ? submitBtn.textContent : '';
        replySubmitting = true;
        commentSaved = false;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            submitBtn.textContent = tSafe('posting', 'Posting…');
        }
        setFormStatus(tSafe('posting', 'Posting…'), false);

        tcApiPost('/apps/ticketcheck/tickets/' + ticketId + '/comments', data)
            .then(function (commentData) {
                if (!commentData.success) {
                    throw new Error(commentData.message || commentData.error || tSafe('failed_to_add_comment', 'Failed to add comment'));
                }
                commentSaved = true;
                clearReplyDraft();

                if (files.length > 0 && commentData.comment && commentData.comment.id) {
                    if (submitBtn) {
                        submitBtn.textContent = tSafe('uploading_files', 'Uploading files…');
                    }
                    setFormStatus(tSafe('uploading_files', 'Uploading files…'), false);
                    return uploadFilesSequentially(
                        files,
                        '/apps/ticketcheck/tickets/' + ticketId + '/attachments',
                        commentData.comment.id
                    ).then(function () {
                        return { withFiles: true };
                    });
                }
                return { withFiles: false };
            })
            .then(function (result) {
                const successMsg = (result && result.withFiles)
                    ? tSafe('reply_and_files_added_successfully', 'Reply and files added successfully')
                    : tSafe('reply_added_successfully', 'Reply added successfully!');
                showSuccess(successMsg);
                setFormStatus(successMsg, false);
                setTimeout(function () { location.reload(); }, REPLY_RELOAD_MS);
            })
            .catch(function (error) {
                console.error('Error submitting reply:', error);
                // Comment may already be persisted; never allow a silent double-post.
                if (commentSaved) {
                    const partialMsg = tSafe(
                        'reply_saved_files_failed',
                        'Your reply was saved, but some files could not be uploaded. Reloading…'
                    );
                    notify(partialMsg + (error && error.message ? (' ' + error.message) : ''), 'warning');
                    setFormStatus(partialMsg, true);
                    setTimeout(function () { location.reload(); }, REPLY_RELOAD_MS);
                    return;
                }
                const errMsg = tSafe('error', 'Error') + ': ' + ((error && error.message) || tSafe('failed_to_add_comment', 'Failed to add comment'));
                showAlert(errMsg);
                setFormStatus(errMsg, true);
                replySubmitting = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.removeAttribute('aria-busy');
                    submitBtn.textContent = originalText;
                }
            });
    });
    });

    safeInit('attachments-upload', function () {
    const uploadForm = document.getElementById('upload-form');
    if (!uploadForm) {
        return;
    }

    const fileInputEl = document.getElementById('file-input');
    const previewList = document.getElementById('upload-attachment-preview');
    const dropTarget = uploadForm.querySelector('[data-attachment-dropzone="ticket-detail-upload"]');
    const dropStatus = uploadForm.querySelector('[data-upload-files-status]');
    const uploadSubmitBtn = uploadForm.querySelector('button[type="submit"]');
    let selectedFiles = [];
    let uploadSubmitting = false;
    let uploadedCount = 0;

    function updateDropStatus() {
        if (!dropStatus) {
            return;
        }
        const hasFiles = selectedFiles.length > 0;
        dropStatus.classList.toggle('ticket-detail-upload-dropzone-subtitle--has-files', hasFiles);
        dropStatus.textContent = hasFiles
            ? tSafe('files_selected_count', 'Selected files: {count}', { count: selectedFiles.length })
            : tSafe('or_drag_drop_here', 'or drag and drop here');
    }

    function publishDeviceAttachmentSelection() {
        document.dispatchEvent(new CustomEvent('ticketcheck:device-attachments-changed', {
            detail: {
                form: uploadForm,
                count: selectedFiles.length,
                bytes: selectedFiles.reduce(function (sum, file) { return sum + file.size; }, 0)
            }
        }));
    }

    function renderPreview() {
        publishDeviceAttachmentSelection();
        if (!previewList) {
            updateDropStatus();
            return;
        }
        previewList.replaceChildren();
        updateDropStatus();
        if (selectedFiles.length === 0) {
            return;
        }

        selectedFiles.forEach(function (file, index) {
            const fileSize = file.size > 1024 * 1024
                ? (file.size / (1024 * 1024)).toFixed(2) + ' MB'
                : (file.size / 1024).toFixed(1) + ' KB';

            const fileItem = document.createElement('div');
            fileItem.className = 'ticket-detail-reply-file';

            const kind = document.createElement('span');
            kind.className = 'ticket-detail-reply-file__kind';
            kind.setAttribute('aria-hidden', 'true');
            kind.textContent = file.type.startsWith('image/')
                ? 'IMG'
                : (file.type.indexOf('pdf') !== -1 ? 'PDF' : 'FILE');

            const meta = document.createElement('div');
            meta.className = 'ticket-detail-reply-file__meta';
            const name = document.createElement('div');
            name.className = 'ticket-detail-reply-file__name';
            name.textContent = file.name;
            const size = document.createElement('div');
            size.className = 'ticket-detail-reply-file__size helpdesk-text-muted';
            size.textContent = fileSize;
            meta.appendChild(name);
            meta.appendChild(size);

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm ticket-detail-reply-file__remove';
            removeBtn.textContent = tSafe('remove_attachment', 'Remove attachment');
            removeBtn.setAttribute('aria-label', tSafe('remove_attachment', 'Remove attachment') + ': ' + file.name);
            removeBtn.addEventListener('click', function () {
                selectedFiles.splice(index, 1);
                renderPreview();
            });

            fileItem.appendChild(kind);
            fileItem.appendChild(meta);
            fileItem.appendChild(removeBtn);
            previewList.appendChild(fileItem);
        });
    }

    function addFiles(incomingFiles) {
        if (uploadSubmitting) {
            return;
        }
        let totalSize = selectedFiles.reduce(function (sum, file) { return sum + file.size; }, 0);
        let lastError = '';
        Array.from(incomingFiles || []).forEach(function (file) {
            if (file.size > MAX_REPLY_FILE_BYTES) {
                lastError = tSafe('file_too_large', 'File "{filename}" is too large. Maximum size is 10MB.', { filename: file.name });
                return;
            }
            if (selectedFiles.length >= MAX_REPLY_FILES) {
                lastError = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
                return;
            }
            if (totalSize + file.size > MAX_REPLY_TOTAL_BYTES) {
                lastError = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
                return;
            }
            const duplicate = selectedFiles.some(function (f) {
                return f.name === file.name && f.size === file.size && f.lastModified === file.lastModified;
            });
            if (!duplicate) {
                selectedFiles.push(file);
                totalSize += file.size;
            }
        });
        renderPreview();
        if (lastError) {
            showAlert(lastError);
        }
    }

    if (fileInputEl) {
        fileInputEl.addEventListener('change', function (e) {
            addFiles(e.target.files);
            fileInputEl.value = '';
        });
    }

    if (dropTarget && fileInputEl) {
        let dragDepth = 0;
        dropTarget.addEventListener('click', function (event) {
            if (event.target.closest('button, a')) {
                return;
            }
            fileInputEl.click();
        });
        dropTarget.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                fileInputEl.click();
            }
        });
        ['dragenter', 'dragover'].forEach(function (eventName) {
            dropTarget.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (eventName === 'dragenter') {
                    dragDepth += 1;
                }
                dropTarget.classList.add('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('dragleave', function (event) {
            event.preventDefault();
            event.stopPropagation();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) {
                dropTarget.classList.remove('helpdesk-dropzone-active');
            }
        });
        ['dragend', 'drop'].forEach(function (eventName) {
            dropTarget.addEventListener(eventName, function (event) {
                event.preventDefault();
                event.stopPropagation();
                dragDepth = 0;
                dropTarget.classList.remove('helpdesk-dropzone-active');
            });
        });
        dropTarget.addEventListener('drop', function (event) {
            const droppedFiles = event.dataTransfer ? event.dataTransfer.files : null;
            if (droppedFiles && droppedFiles.length > 0) {
                addFiles(droppedFiles);
            }
        });
    }

    renderPreview();

    uploadForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (uploadSubmitting) {
            return;
        }

        const ticketId = parseTicketId(uploadForm.dataset.ticketId);
        if (!ticketId) {
            showAlert(tSafe('an_error_occurred', 'An error occurred'));
            return;
        }
        if (selectedFiles.length === 0) {
            showAlert(tSafe('please_select_file_to_upload', 'Please select a file to upload'));
            return;
        }

        const files = selectedFiles.slice();
        let totalUploadSize = 0;
        for (let i = 0; i < files.length; i++) {
            totalUploadSize += files[i].size;
            if (files[i].size > MAX_REPLY_FILE_BYTES) {
                showAlert(tSafe('file_too_large', 'File "{filename}" is too large. Maximum size is 10MB.', { filename: files[i].name }));
                return;
            }
        }
        if (files.length > MAX_REPLY_FILES || totalUploadSize > MAX_REPLY_TOTAL_BYTES) {
            showAlert(tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.'));
            return;
        }

        const originalText = uploadSubmitBtn ? uploadSubmitBtn.textContent : '';
        uploadSubmitting = true;
        uploadedCount = 0;
        if (uploadSubmitBtn) {
            uploadSubmitBtn.disabled = true;
            uploadSubmitBtn.setAttribute('aria-busy', 'true');
            uploadSubmitBtn.textContent = tSafe('uploading', 'Uploading...');
        }

        let uploadPromise = Promise.resolve();
        files.forEach(function (file) {
            uploadPromise = uploadPromise.then(function () {
                const formData = new FormData();
                formData.append('file', file);
                return tcApiPostForm('/apps/ticketcheck/tickets/' + ticketId + '/attachments', formData).then(function (data) {
                    if (!data.success) {
                        throw new Error(data.message || (tSafe('failed_to_upload_file', 'Failed to upload file') + ': ' + file.name));
                    }
                    uploadedCount += 1;
                });
            });
        });

        uploadPromise
            .then(function () {
                showSuccess(files.length > 1
                    ? tSafe('files_uploaded_count', '{count} files uploaded successfully', { count: files.length })
                    : tSafe('file_uploaded', 'File uploaded successfully'));
                setTimeout(function () { location.reload(); }, 500);
            })
            .catch(function (error) {
                console.error('Error uploading file:', error);
                if (uploadedCount > 0) {
                    notify(
                        tSafe('some_files_uploaded_reload', '{count} file(s) uploaded, but the next upload failed. Reloading…', { count: uploadedCount })
                        + ' ' + ((error && error.message) || tSafe('failed_to_upload_file', 'Failed to upload file')),
                        'warning'
                    );
                    setTimeout(function () { location.reload(); }, REPLY_RELOAD_MS);
                    return;
                }
                showAlert(tSafe('error', 'Error') + ': ' + ((error && error.message) || tSafe('failed_to_upload_file', 'Failed to upload file')));
                uploadSubmitting = false;
                if (uploadSubmitBtn) {
                    uploadSubmitBtn.disabled = false;
                    uploadSubmitBtn.removeAttribute('aria-busy');
                    uploadSubmitBtn.textContent = originalText;
                }
            });
    });
    });

    safeInit('merge-dialog', function () {
        const mergeBtn = document.getElementById('merge-ticket-btn');
        const mergeDialog = document.getElementById('merge-ticket-dialog');
        const mergeForm = document.getElementById('merge-ticket-form');
        const mergeTargetInput = document.getElementById('merge-target-input');
        const mergeTargetIdInput = document.getElementById('merge-target-id');
        const mergeTargetResults = document.getElementById('merge-target-results');
        const mergeTargetStatus = document.getElementById('merge-target-status');
        const mergeSubmitBtn = document.getElementById('merge-dialog-submit');
        const mergeCancelBtn = document.getElementById('merge-dialog-cancel');
        const pickerApi = window.TicketCheckTicketSearchPicker;

        if (!mergeBtn || !mergeDialog || !mergeForm || !mergeTargetInput || !pickerApi) {
            return;
        }

        prepareNativeDialog(mergeDialog);
        const currentTicketId = parseTicketId(mergeBtn.dataset.ticketId);
        if (!currentTicketId) {
            console.error('[ticketcheck] merge dialog: invalid ticket id');
            return;
        }
        let mergePicker = null;
        let mergeSubmitting = false;

        function resetMergeDialog() {
            mergeForm.reset();
            if (mergePicker) {
                mergePicker.reset();
            }
            if (mergeSubmitBtn) {
                mergeSubmitBtn.disabled = true;
            }
        }

        mergePicker = pickerApi.attach({
            root: mergeTargetInput.closest('.tc-entity-search-picker'),
            input: mergeTargetInput,
            hiddenInput: mergeTargetIdInput,
            results: mergeTargetResults,
            status: mergeTargetStatus,
            selection: {
                container: document.getElementById('merge-target-selection'),
                number: document.getElementById('merge-target-selection-number'),
                title: document.getElementById('merge-target-selection-title'),
                meta: document.getElementById('merge-target-selection-meta'),
            },
            sourceTicketId: currentTicketId,
            optionIdPrefix: 'merge-target-option-',
            submitButton: mergeSubmitBtn,
            externalHelp: true,
            messages: {
                minCharsKey: 'merge_search_min_chars',
                loadingKey: 'merge_search_loading',
                noResultsKey: 'merge_search_no_results',
                countKey: 'merge_search_results_count',
                selectedKey: 'merge_target_selected',
                pickFromListKey: 'merge_select_exact_target',
            },
        });

        if (!mergePicker) {
            console.error('[ticketcheck] merge ticket search picker failed to initialize');
            showPickerUnavailable(mergeTargetStatus, mergeSubmitBtn);
        }

        mergeBtn.addEventListener('click', function () {
            resetMergeDialog();
            mergeDialog.showModal();
            if (mergePicker) {
                mergePicker.focus();
            }
        });

        if (mergeCancelBtn) {
            mergeCancelBtn.addEventListener('click', function () {
                mergeDialog.close();
            });
        }

        mergeDialog.addEventListener('close', resetMergeDialog);
        mergeDialog.addEventListener('keydown', function (e) {
            // Host apps (e.g. core notifications) preventDefault() the Escape
            // keydown globally, suppressing the native `cancel` event — close
            // explicitly in every dialog state, not only when results are hidden.
            if (e.key === 'Escape') {
                mergeDialog.close();
            }
        });

        mergeForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (mergeSubmitting || !mergePicker) {
                return;
            }
            const targetId = mergePicker.requireSelectedId();
            if (!targetId) {
                return;
            }
            mergeSubmitting = true;
            if (mergeSubmitBtn) {
                mergeSubmitBtn.disabled = true;
            }
            tcApiPost('/apps/ticketcheck/tickets/' + currentTicketId + '/merge', { target_id: targetId })
                .then(function (data) {
                    if (data.success) {
                        mergeDialog.close();
                        showQuickActionSuccess(tSafe('ticket_merged_successfully', 'Ticket merged successfully'));
                        let targetUrl = appUrl('/apps/ticketcheck/tickets/' + data.target_id);
                        const dropped = Number(data.relations_dropped) || 0;
                        if (dropped > 0) {
                            targetUrl += '?merge_dropped=' + encodeURIComponent(dropped);
                        }
                        window.location.href = targetUrl;
                        return;
                    }
                    const errMsg = data.message || data.error || tSafe('merge_failed', 'Merge failed');
                    if (typeof mergePicker.showError === 'function') {
                        mergePicker.showError(errMsg);
                    } else {
                        (typeof window.tcAlert === "function" ? window.tcAlert : window.alert)(errMsg);
                    }
                })
                .catch(function (err) {
                    const errMsg = (err && err.message) || tSafe('merge_failed', 'Merge failed');
                    if (typeof mergePicker.showError === 'function') {
                        mergePicker.showError(errMsg);
                    } else {
                        (typeof window.tcAlert === "function" ? window.tcAlert : window.alert)(errMsg);
                    }
                })
                .finally(function () {
                    mergeSubmitting = false;
                    if (mergeSubmitBtn && mergePicker) {
                        mergeSubmitBtn.disabled = !mergePicker.hasSelection();
                    }
                });
        });
    });


    safeInit('split-dialog', function () {
    // Split ticket
    const splitBtn = document.getElementById('split-ticket-btn');
    const splitDialog = document.getElementById('split-ticket-dialog');
    const splitForm = document.getElementById('split-ticket-form');
    const splitContainer = document.getElementById('split-tickets-container');
    const splitAddAnother = document.getElementById('split-add-another');
    if (splitBtn && splitDialog && splitForm && splitContainer) {
        const currentTicketId = splitBtn.dataset.ticketId;
        function addSplitEntry(idx) {
            const div = document.createElement('div');
            div.className = 'helpdesk-form-group split-entry';
            const titleId = 'split-title-' + idx;
            const descriptionId = 'split-description-' + idx;

            const heading = document.createElement('div');
            heading.className = 'helpdesk-form-label split-entry-heading';
            heading.textContent = t('ticketcheck', 'split_new_ticket').replace('%n', String(idx + 1));

            const titleLabel = document.createElement('label');
            titleLabel.className = 'helpdesk-form-label split-entry-label';
            titleLabel.setAttribute('for', titleId);
            titleLabel.textContent = t('ticketcheck', 'title');

            const titleInput = document.createElement('input');
            titleInput.type = 'text';
            titleInput.id = titleId;
            titleInput.className = 'split-title helpdesk-form-control';
            titleInput.placeholder = t('ticketcheck', 'title');
            titleInput.required = true;
            titleInput.maxLength = 255;

            const descriptionLabel = document.createElement('label');
            descriptionLabel.className = 'helpdesk-form-label split-entry-label';
            descriptionLabel.setAttribute('for', descriptionId);
            descriptionLabel.textContent = t('ticketcheck', 'description');

            const descriptionInput = document.createElement('textarea');
            descriptionInput.id = descriptionId;
            descriptionInput.className = 'split-desc helpdesk-form-control';
            descriptionInput.rows = 3;
            descriptionInput.placeholder = t('ticketcheck', 'description');
            descriptionInput.required = true;

            div.appendChild(heading);
            div.appendChild(titleLabel);
            div.appendChild(titleInput);
            div.appendChild(descriptionLabel);
            div.appendChild(descriptionInput);
            splitContainer.appendChild(div);
            return titleInput;
        }
        splitBtn.addEventListener('click', function () {
            splitContainer.replaceChildren();
            const firstTitleInput = addSplitEntry(0);
            addSplitEntry(1);
            splitDialog.showModal();
            firstTitleInput.focus();
        });
        if (splitAddAnother) {
            splitAddAnother.addEventListener('click', function () {
                addSplitEntry(splitContainer.querySelectorAll('.split-entry').length).focus();
            });
        }
        const splitCancel = document.getElementById('split-dialog-cancel');
        if (splitCancel) splitCancel.addEventListener('click', () => splitDialog.close());
        splitDialog.addEventListener('keydown', function (e) { if (e.key === 'Escape') splitDialog.close(); });
        splitForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const entries = splitContainer.querySelectorAll('.split-entry');
            const tickets = Array.from(entries).map(el => {
                const tEl = el.querySelector('.split-title');
                const dEl = el.querySelector('.split-desc');
                return { title: (tEl && tEl.value ? tEl.value.trim() : ''), description: (dEl && dEl.value ? dEl.value.trim() : '') };
            }).filter(t => t.title && t.description);
            if (tickets.length < 2) { showAlert(t('ticketcheck', 'split_need_two_or_more')); return; }
            const submitBtn = document.getElementById('split-dialog-submit');
            if (submitBtn) submitBtn.disabled = true;
            tcApiPost('/apps/ticketcheck/api/tickets/' + currentTicketId + '/split', { tickets }).then(function (data) {
                splitDialog.close();
                if (data.success) { showSuccess(t('ticketcheck', 'ticket_split_successfully')); setTimeout(() => location.reload(), 500); }
                else showAlert(data.message || t('ticketcheck', 'split_failed'));
            }).catch(err => showAlert(t('ticketcheck', 'split_failed') + ': ' + err.message)).finally(() => { if (submitBtn) submitBtn.disabled = false; });
        });
    }
    });

    safeInit('add-link-dialog', function () {
        const addLinkBtn = document.getElementById('add-link-btn');
        const addLinkDialog = document.getElementById('add-link-dialog');
        const addLinkForm = document.getElementById('add-link-form');
        const addLinkTargetInput = document.getElementById('add-link-target-input');
        const addLinkTargetIdInput = document.getElementById('add-link-target-id');
        const addLinkTargetResults = document.getElementById('add-link-target-results');
        const addLinkTargetStatus = document.getElementById('add-link-target-status');
        const addLinkSubmitBtn = document.getElementById('add-link-submit');
        const addLinkCancel = document.getElementById('add-link-cancel');
        const pickerApi = window.TicketCheckTicketSearchPicker;

        if (!addLinkBtn || !addLinkDialog || !addLinkForm || !addLinkTargetInput || !pickerApi) {
            return;
        }

        prepareNativeDialog(addLinkDialog);
        const linkTicketId = parseTicketId(addLinkBtn.dataset.ticketId);
        if (!linkTicketId) {
            console.error('[ticketcheck] add-link dialog: invalid ticket id');
            return;
        }
        let linkPicker = null;
        let linkSubmitting = false;

        function resetAddLinkDialog() {
            addLinkForm.reset();
            if (linkPicker) {
                linkPicker.reset();
            }
            if (addLinkSubmitBtn) {
                addLinkSubmitBtn.disabled = true;
            }
        }

        linkPicker = pickerApi.attach({
            root: addLinkTargetInput.closest('.tc-entity-search-picker'),
            input: addLinkTargetInput,
            hiddenInput: addLinkTargetIdInput,
            results: addLinkTargetResults,
            status: addLinkTargetStatus,
            selection: {
                container: document.getElementById('add-link-target-selection'),
                number: document.getElementById('add-link-target-selection-number'),
                title: document.getElementById('add-link-target-selection-title'),
                meta: document.getElementById('add-link-target-selection-meta'),
            },
            sourceTicketId: linkTicketId,
            optionIdPrefix: 'add-link-target-option-',
            submitButton: addLinkSubmitBtn,
            externalHelp: true,
            messages: {
                minCharsKey: 'link_search_min_chars',
                loadingKey: 'link_search_loading',
                noResultsKey: 'link_search_no_results',
                countKey: 'link_search_results_count',
                selectedKey: 'link_target_selected',
                pickFromListKey: 'entity_search_pick_from_list',
            },
        });

        if (!linkPicker) {
            console.error('[ticketcheck] add-link ticket search picker failed to initialize');
            showPickerUnavailable(addLinkTargetStatus, addLinkSubmitBtn);
        }

        addLinkBtn.addEventListener('click', function () {
            resetAddLinkDialog();
            addLinkDialog.showModal();
            if (linkPicker) {
                linkPicker.focus();
            }
        });

        if (addLinkCancel) {
            addLinkCancel.addEventListener('click', function () {
                addLinkDialog.close();
            });
        }

        addLinkDialog.addEventListener('close', resetAddLinkDialog);
        addLinkDialog.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && addLinkTargetResults && addLinkTargetResults.hidden) {
                addLinkDialog.close();
            }
        });

        addLinkForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (linkSubmitting || !linkPicker) {
                return;
            }
            const linkedId = linkPicker.requireSelectedId();
            if (!linkedId) {
                return;
            }
            if (linkedId === linkTicketId) {
                linkPicker.showError(tSafe('merge_same_ticket_error', 'You cannot link a ticket to itself. Choose a different ticket.'));
                return;
            }
            const linkTypeEl = document.getElementById('add-link-type');
            const allowedTypes = ['related', 'blocks', 'blocked_by'];
            let linkType = linkTypeEl ? String(linkTypeEl.value || 'related') : 'related';
            if (!allowedTypes.includes(linkType)) {
                linkType = 'related';
            }
            linkSubmitting = true;
            if (addLinkSubmitBtn) {
                addLinkSubmitBtn.disabled = true;
            }
            tcApiPost('/apps/ticketcheck/api/tickets/' + linkTicketId + '/links', {
                linked_ticket_id: linkedId,
                link_type: linkType,
            }).then(function (data) {
                if (data.success) {
                    addLinkDialog.close();
                    showQuickActionSuccess(tSafe('add_link', 'Link added'));
                    setTimeout(function () { location.reload(); }, QUICK_ACTION_RELOAD_MS);
                    return;
                }
                const errMsg = data.message || tSafe('link_search_failed', 'Could not add link. Try again.');
                linkPicker.showError(errMsg);
            }).catch(function (err) {
                linkPicker.showError((err && err.message) || tSafe('link_search_failed', 'Could not add link. Try again.'));
            }).finally(function () {
                linkSubmitting = false;
                if (addLinkSubmitBtn && linkPicker) {
                    addLinkSubmitBtn.disabled = !linkPicker.hasSelection();
                }
            });
        });
    });

    safeInit('add-watcher-dialog', function () {
    // Add watcher
    const addWatcherBtn = document.getElementById('add-watcher-btn');
    const addWatcherDialog = document.getElementById('add-watcher-dialog');
    const addWatcherForm = document.getElementById('add-watcher-form');
    const addWatcherSearchInput = document.getElementById('add-watcher-search-input');
    const addWatcherSearchStatus = document.getElementById('add-watcher-search-status');
    const addWatcherSearchResults = document.getElementById('add-watcher-search-results');
    const addWatcherUserSelect = document.getElementById('add-watcher-user-id');
    const addWatcherSubmitBtn = document.getElementById('add-watcher-submit');
    if (addWatcherBtn && addWatcherDialog && addWatcherForm) {
        prepareNativeDialog(addWatcherDialog);
        const watcherTicketId = parseTicketId(addWatcherBtn.dataset.ticketId);
        if (!watcherTicketId) {
            console.error('[ticketcheck] add-watcher dialog: invalid ticket id');
            return;
        }
        let watcherCombobox = null;
        let watcherSubmitting = false;

        function updateWatcherSubmitState() {
            if (!addWatcherSubmitBtn || !addWatcherUserSelect) {
                return;
            }
            const userId = addWatcherUserSelect.value ? addWatcherUserSelect.value.trim() : '';
            addWatcherSubmitBtn.disabled = !userId;
        }

        if (addWatcherSearchInput && addWatcherUserSelect && addWatcherSearchResults && window.TicketCheckSelectCombobox) {
            watcherCombobox = window.TicketCheckSelectCombobox.attach({
                root: addWatcherSearchInput.closest('.tc-select-combobox'),
                input: addWatcherSearchInput,
                select: addWatcherUserSelect,
                results: addWatcherSearchResults,
                status: addWatcherSearchStatus,
                externalHelp: true,
                minQueryLength: 1,
                debounceMs: 250,
                helpKey: 'user_search_help',
                loadingKey: 'user_search_loading',
                noResultsKey: 'user_search_no_results',
                countKey: 'user_search_results_count',
                optionIdPrefix: 'watcher-user-opt-',
                getOptions: function (query, signal) {
                    return fetchAssignableUsers(watcherTicketId, query, 25, signal).then(function (users) {
                        return users.map(function (user) {
                            return {
                                value: user.user_id,
                                label: user.user_name,
                            };
                        });
                    });
                },
                onSelect: function () {
                    updateWatcherSubmitState();
                },
            });
        } else if (addWatcherSubmitBtn) {
            addWatcherSubmitBtn.disabled = true;
        }

        function resetWatcherDialog() {
            addWatcherForm.reset();
            if (addWatcherSearchInput) {
                addWatcherSearchInput.value = '';
            }
            if (watcherCombobox && typeof watcherCombobox.close === 'function') {
                watcherCombobox.close();
            }
            if (addWatcherUserSelect) {
                addWatcherUserSelect.value = '';
            }
            if (watcherCombobox && typeof watcherCombobox.syncFromSelect === 'function') {
                watcherCombobox.syncFromSelect();
            }
            updateWatcherSubmitState();
        }

        addWatcherBtn.addEventListener('click', function () {
            resetWatcherDialog();
            addWatcherDialog.showModal();
            if (addWatcherSearchInput) {
                addWatcherSearchInput.focus();
            }
        });
        const addWatcherCancel = document.getElementById('add-watcher-cancel');
        if (addWatcherCancel) {
            addWatcherCancel.addEventListener('click', function () {
                addWatcherDialog.close();
            });
        }
        addWatcherDialog.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && addWatcherSearchResults && addWatcherSearchResults.hidden) {
                addWatcherDialog.close();
            }
        });
        addWatcherDialog.addEventListener('close', function () {
            resetWatcherDialog();
        });

        addWatcherForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (watcherSubmitting) {
                return;
            }
            const userId = addWatcherUserSelect && addWatcherUserSelect.value ? addWatcherUserSelect.value.trim() : '';
            if (!userId) {
                setInlineStatus(addWatcherSearchStatus, tSafe('user_id_required', 'Please choose a person from the search results.'), true);
                if (addWatcherSearchInput) {
                    addWatcherSearchInput.focus();
                }
                return;
            }
            watcherSubmitting = true;
            if (addWatcherSubmitBtn) {
                addWatcherSubmitBtn.disabled = true;
            }
            tcApiPost('/apps/ticketcheck/api/tickets/' + watcherTicketId + '/watchers', { user_id: userId }).then(function (data) {
                if (data.success) {
                    addWatcherDialog.close();
                    showQuickActionSuccess(tSafe('add_watcher', 'Watcher added'));
                    setTimeout(function () { location.reload(); }, QUICK_ACTION_RELOAD_MS);
                    return;
                }
                setInlineStatus(addWatcherSearchStatus, data.message || tSafe('user_search_failed', 'Could not add watcher. Try again.'), true);
            }).catch(function (err) {
                setInlineStatus(addWatcherSearchStatus, (err && err.message) || tSafe('user_search_failed', 'Could not add watcher. Try again.'), true);
            }).finally(function () {
                watcherSubmitting = false;
                updateWatcherSubmitState();
            });
        });
    }
    });

    safeInit('co-assignees', function () {
    // TC-MULTI-ASSIGN: co-assignee + team management (mirrors watcher flow).
    const addCoBtn = document.getElementById('add-coassignee-btn');
    const addCoDialog = document.getElementById('add-coassignee-dialog');
    const addCoForm = document.getElementById('add-coassignee-form');
    const addCoSearchInput = document.getElementById('add-coassignee-search-input');
    const addCoSearchStatus = document.getElementById('add-coassignee-search-status');
    const addCoSearchResults = document.getElementById('add-coassignee-search-results');
    const addCoUserSelect = document.getElementById('add-coassignee-user-id');
    const addCoSubmitBtn = document.getElementById('add-coassignee-submit');
    if (addCoBtn && addCoDialog && addCoForm) {
        prepareNativeDialog(addCoDialog);
        const coTicketId = parseTicketId(addCoBtn.dataset.ticketId);
        if (!coTicketId) {
            console.error('[ticketcheck] add-coassignee dialog: invalid ticket id');
            return;
        }
        let coCombobox = null;
        let coSubmitting = false;

        function updateCoSubmitState() {
            if (!addCoSubmitBtn || !addCoUserSelect) return;
            const userId = addCoUserSelect.value ? addCoUserSelect.value.trim() : '';
            addCoSubmitBtn.disabled = !userId;
        }

        if (addCoSearchInput && addCoUserSelect && addCoSearchResults && window.TicketCheckSelectCombobox) {
            coCombobox = window.TicketCheckSelectCombobox.attach({
                root: addCoSearchInput.closest('.tc-select-combobox'),
                input: addCoSearchInput,
                select: addCoUserSelect,
                results: addCoSearchResults,
                status: addCoSearchStatus,
                externalHelp: true,
                minQueryLength: 1,
                debounceMs: 250,
                helpKey: 'user_search_help',
                loadingKey: 'user_search_loading',
                noResultsKey: 'user_search_no_results',
                countKey: 'user_search_results_count',
                optionIdPrefix: 'coassignee-user-opt-',
                getOptions: function (query, signal) {
                    return fetchAssignableUsers(coTicketId, query, 25, signal).then(function (users) {
                        return users.map(function (user) {
                            return { value: user.user_id, label: user.user_name };
                        });
                    });
                },
                onSelect: function () { updateCoSubmitState(); },
            });
        } else if (addCoSubmitBtn) {
            addCoSubmitBtn.disabled = true;
        }

        function resetCoDialog() {
            addCoForm.reset();
            if (addCoSearchInput) addCoSearchInput.value = '';
            if (coCombobox && typeof coCombobox.close === 'function') coCombobox.close();
            if (addCoUserSelect) addCoUserSelect.value = '';
            if (coCombobox && typeof coCombobox.syncFromSelect === 'function') coCombobox.syncFromSelect();
            updateCoSubmitState();
        }

        addCoBtn.addEventListener('click', function () {
            resetCoDialog();
            addCoDialog.showModal();
            if (addCoSearchInput) addCoSearchInput.focus();
        });
        const addCoCancel = document.getElementById('add-coassignee-cancel');
        if (addCoCancel) {
            addCoCancel.addEventListener('click', function () { addCoDialog.close(); });
        }
        addCoDialog.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && addCoSearchResults && addCoSearchResults.hidden) addCoDialog.close();
        });
        addCoDialog.addEventListener('close', function () { resetCoDialog(); });

        addCoForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (coSubmitting) return;
            const userId = addCoUserSelect && addCoUserSelect.value ? addCoUserSelect.value.trim() : '';
            if (!userId) {
                setInlineStatus(addCoSearchStatus, tSafe('user_id_required', 'Please choose a person from the search results.'), true);
                if (addCoSearchInput) addCoSearchInput.focus();
                return;
            }
            coSubmitting = true;
            if (addCoSubmitBtn) addCoSubmitBtn.disabled = true;
            tcApiPost('/apps/ticketcheck/api/tickets/' + coTicketId + '/co-assignees', { user_id: userId }).then(function (data) {
                if (data.success) {
                    addCoDialog.close();
                    showQuickActionSuccess(tSafe('add_co_assignee', 'Co-assignee added'));
                    setTimeout(function () { location.reload(); }, QUICK_ACTION_RELOAD_MS);
                    return;
                }
                setInlineStatus(addCoSearchStatus, data.message || tSafe('user_search_failed', 'Could not add. Try again.'), true);
            }).catch(function (err) {
                setInlineStatus(addCoSearchStatus, (err && err.message) || tSafe('user_search_failed', 'Could not add. Try again.'), true);
            }).finally(function () {
                coSubmitting = false;
                updateCoSubmitState();
            });
        });
    }

    // Remove co-assignee — confirm before unassigning.
    document.querySelectorAll('.remove-coassignee-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const ticketId = this.dataset.ticketId;
            const userId = this.dataset.userId;
            if (!ticketId || !userId) return;
            const C = window.TicketCheckComponents;
            if (C && typeof C.confirmDialog === 'function') {
                const ok = await C.confirmDialog({
                    title: t('ticketcheck', 'remove_co_assignee'),
                    body: tSafe('remove_coassignee_confirm', 'Remove this co-assignee?'),
                    confirmLabel: t('ticketcheck', 'Remove'),
                    danger: true,
                });
                if (!ok) return;
            }
            this.disabled = true;
            const self = this;
            tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId + '/co-assignees/' + encodeURIComponent(userId)).then(function (data) {
                if (data.success) { showSuccess(t('ticketcheck', 'remove_co_assignee')); setTimeout(function () { location.reload(); }, 500); }
                else { showAlert(data.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; }
            }).catch(function (err) { showAlert(err.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; });
        });
    });

    // Team dialog — group select fed by assignable-groups (NN-09).
    const addTeamBtn = document.getElementById('add-team-btn');
    const addTeamDialog = document.getElementById('add-team-dialog');
    const addTeamForm = document.getElementById('add-team-form');
    const addTeamGroupSelect = document.getElementById('add-team-group-id');
    const addTeamStatus = document.getElementById('add-team-status');
    const addTeamSubmitBtn = document.getElementById('add-team-submit');
    if (addTeamBtn && addTeamDialog && addTeamForm && addTeamGroupSelect) {
        prepareNativeDialog(addTeamDialog);
        const teamTicketId = parseTicketId(addTeamBtn.dataset.ticketId);
        let teamSubmitting = false;
        let teamGroupsLoaded = false;

        function updateTeamSubmitState() {
            if (addTeamSubmitBtn) {
                addTeamSubmitBtn.disabled = !(addTeamGroupSelect.value && addTeamGroupSelect.value.trim());
            }
        }

        function loadTeamGroups() {
            if (teamGroupsLoaded) return;
            setInlineStatus(addTeamStatus, tSafe('team_loading', 'Loading teams…'), false);
            tcApiGet('/apps/ticketcheck/api/tickets/' + teamTicketId + '/assignable-groups').then(function (data) {
                teamGroupsLoaded = true;
                addTeamGroupSelect.innerHTML = '';
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = tSafe('team_select_placeholder', 'Select a team…');
                addTeamGroupSelect.appendChild(placeholder);
                const groups = (data && data.groups) || [];
                groups.forEach(function (g) {
                    const opt = document.createElement('option');
                    opt.value = g.group_id;
                    const fits = g.fits && !g.assigned;
                    opt.disabled = !fits;
                    opt.textContent = g.display_name + ' (' + g.member_count + ')' +
                        (g.assigned ? ' — ' + tSafe('team_already_assigned', 'assigned') : (g.fits ? '' : ' — ' + tSafe('team_too_large', 'over capacity')));
                    addTeamGroupSelect.appendChild(opt);
                });
                setInlineStatus(addTeamStatus, '', false);
                updateTeamSubmitState();
            }).catch(function () {
                setInlineStatus(addTeamStatus, tSafe('team_load_failed', 'Could not load teams.'), true);
            });
        }

        addTeamGroupSelect.addEventListener('change', updateTeamSubmitState);
        addTeamBtn.addEventListener('click', function () {
            addTeamForm.reset();
            updateTeamSubmitState();
            loadTeamGroups();
            addTeamDialog.showModal();
            addTeamGroupSelect.focus();
        });
        const addTeamCancel = document.getElementById('add-team-cancel');
        if (addTeamCancel) {
            addTeamCancel.addEventListener('click', function () { addTeamDialog.close(); });
        }
        addTeamDialog.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') addTeamDialog.close();
        });

        addTeamForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            if (teamSubmitting) return;
            const groupId = addTeamGroupSelect.value ? addTeamGroupSelect.value.trim() : '';
            if (!groupId) {
                setInlineStatus(addTeamStatus, tSafe('team_select_required', 'Select a team first.'), true);
                return;
            }
            const C = window.TicketCheckComponents;
            if (C && typeof C.confirmDialog === 'function') {
                const ok = await C.confirmDialog({
                    title: t('ticketcheck', 'assign_team'),
                    body: tSafe('assign_team_confirm', 'Assign this team? Members will be added as co-assignees.'),
                    confirmLabel: t('ticketcheck', 'assign_team'),
                });
                if (!ok) return;
            }
            teamSubmitting = true;
            if (addTeamSubmitBtn) addTeamSubmitBtn.disabled = true;
            tcApiPost('/apps/ticketcheck/api/tickets/' + teamTicketId + '/teams', { group_id: groupId }).then(function (data) {
                if (data.success) {
                    addTeamDialog.close();
                    showQuickActionSuccess(tSafe('assign_team', 'Team assigned'));
                    setTimeout(function () { location.reload(); }, QUICK_ACTION_RELOAD_MS);
                    return;
                }
                setInlineStatus(addTeamStatus, data.message || tSafe('operation_failed', 'Something went wrong'), true);
            }).catch(function (err) {
                setInlineStatus(addTeamStatus, (err && err.message) || tSafe('operation_failed', 'Something went wrong'), true);
            }).finally(function () {
                teamSubmitting = false;
                updateTeamSubmitState();
            });
        });
    }

    // Remove team.
    document.querySelectorAll('.remove-team-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const ticketId = this.dataset.ticketId;
            const groupId = this.dataset.groupId;
            if (!ticketId || !groupId) return;
            const C = window.TicketCheckComponents;
            if (C && typeof C.confirmDialog === 'function') {
                const ok = await C.confirmDialog({
                    title: t('ticketcheck', 'remove_team'),
                    body: tSafe('remove_team_confirm', 'Remove this team from the queue?'),
                    confirmLabel: t('ticketcheck', 'Remove'),
                    danger: true,
                });
                if (!ok) return;
            }
            this.disabled = true;
            const self = this;
            tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId + '/teams/' + encodeURIComponent(groupId)).then(function (data) {
                if (data.success) { showSuccess(t('ticketcheck', 'remove_team')); setTimeout(function () { location.reload(); }, 500); }
                else { showAlert(data.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; }
            }).catch(function (err) { showAlert(err.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; });
        });
    });

    // Claim team ticket.
    const claimBtn = document.getElementById('claim-team-btn');
    if (claimBtn) {
        claimBtn.addEventListener('click', function () {
            const ticketId = parseTicketId(this.dataset.ticketId);
            if (!ticketId) return;
            this.disabled = true;
            const self = this;
            tcApiPost('/apps/ticketcheck/api/tickets/' + ticketId + '/claim', {}).then(function (data) {
                if (data.success) { showQuickActionSuccess(tSafe('claim_ticket', 'Ticket claimed')); setTimeout(function () { location.reload(); }, 500); }
                else { showAlert(data.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; }
            }).catch(function (err) { showAlert(err.message || tSafe('operation_failed', 'Something went wrong')); self.disabled = false; });
        });
    }
    });

    safeInit('ticket-relations', function () {
    async function confirmRemoval(title, body) {
        const C = window.TicketCheckComponents;
        if (!C || typeof C.confirmDialog !== 'function') {
            return true;
        }
        return C.confirmDialog({ title: title, body: body, confirmLabel: t('ticketcheck', 'Remove'), danger: true });
    }

    // Remove link — single click must not silently drop the relation.
    document.querySelectorAll('.remove-link-btn').forEach(btn => {
        btn.addEventListener('click', async function () {
            const ticketId = this.dataset.ticketId;
            const linkedId = this.dataset.linkedId;
            const linkType = this.dataset.linkType;
            if (!ticketId || !linkedId || !linkType) return;
            if (!await confirmRemoval(t('ticketcheck', 'remove_link'), tSafe('remove_link_confirm', 'Remove this ticket link?'))) {
                return;
            }
            this.disabled = true;
            tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId + '/links', {
                linked_ticket_id: linkedId,
                link_type: linkType,
            }).then(function (data) {
                if (data.success) { showSuccess(t('ticketcheck', 'remove_link')); setTimeout(() => location.reload(), 500); }
                else { showAlert(data.message || tSafe('operation_failed', 'Something went wrong')); btn.disabled = false; }
            }).catch(err => { showAlert(err.message || tSafe('operation_failed', 'Something went wrong')); btn.disabled = false; });
        });
    });

    // Remove watcher — same: confirm before unwatching.
    document.querySelectorAll('.remove-watcher-btn').forEach(btn => {
        btn.addEventListener('click', async function () {
            const ticketId = this.dataset.ticketId;
            const userId = this.dataset.userId;
            if (!ticketId || !userId) return;
            if (!await confirmRemoval(t('ticketcheck', 'remove_watcher'), tSafe('remove_watcher_confirm', 'Remove this watcher? They will no longer get updates for this ticket.'))) {
                return;
            }
            this.disabled = true;
            tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId + '/watchers/' + encodeURIComponent(userId)).then(function (data) {
                if (data.success) { showSuccess(t('ticketcheck', 'remove_watcher')); setTimeout(() => location.reload(), 500); }
                else { showAlert(data.message || tSafe('operation_failed', 'Something went wrong')); btn.disabled = false; }
            }).catch(err => { showAlert(err.message || tSafe('operation_failed', 'Something went wrong')); btn.disabled = false; });
        });
    });

    // Handle ticket deletion — prefer the dependency-analysis modal (shows
    // what will cascade: comments, attachments, links) over a bare confirm.
    const deleteBtn = document.querySelector('[data-delete-ticket-id]');
    if (deleteBtn) {
        deleteBtn.addEventListener('click', async function (e) {
            e.preventDefault();
            const ticketId = this.getAttribute('data-delete-ticket-id');
            const ticketName = this.getAttribute('data-ticket-name') || ('#' + ticketId);

            if (typeof window.showDeletionModal === 'function' && typeof OC !== 'undefined' && OC.generateUrl) {
                window.showDeletionModal({
                    entityType: 'ticket',
                    entityId: ticketId,
                    entityName: ticketName,
                    deleteUrl: OC.generateUrl('/apps/ticketcheck/api/tickets/' + ticketId),
                    onSuccess: function () {
                        window.location.href = appUrl('/apps/ticketcheck/tickets');
                    },
                });
                return;
            }

            const C = window.TicketCheckComponents;
            if (!C || typeof C.confirmDialog !== 'function') {
                return;
            }
            const confirmed = await C.confirmDialog({
                title: t('ticketcheck', 'delete'),
                body: tSafe('delete_ticket_confirm', 'Delete this ticket?\n\nThis will permanently delete the ticket and all its comments and attachments.\n\nThis action cannot be undone.'),
                confirmLabel: t('ticketcheck', 'delete'),
                danger: true,
            });
            if (!confirmed) {
                return;
            }

            const originalText = this.textContent;
            this.disabled = true;
            this.textContent = tSafe('deleting', 'Deleting...');

            try {
                const data = await tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId);

                if (data.success) {
                    showSuccess(tSafe('ticket_deleted_successfully', 'Ticket deleted successfully'));
                    setTimeout(() => {
                        window.location.href = appUrl('/apps/ticketcheck/tickets');
                    }, 500);
                } else {
                    showAlert(tSafe('error', 'Error') + ': ' + (data.message || tSafe('failed_to_delete_ticket', 'Failed to delete ticket')));
                    this.disabled = false;
                    this.textContent = originalText;
                }
            } catch (error) {
                console.error('Error deleting ticket:', error);
                showAlert(tSafe('error', 'Error') + ': ' + tSafe('failed_to_delete_ticket', 'Failed to delete ticket'));
                this.disabled = false;
                this.textContent = originalText;
            }
        });
    }

    safeInit('comment-lifecycle', function () {
        const commentsCard = document.querySelector('.ticket-detail-comments-card[data-ticket-id]');
        if (!commentsCard) {
            return;
        }
        const ticketId = parseTicketId(commentsCard.getAttribute('data-ticket-id'));
        const commentList = commentsCard.querySelector('[data-comment-list]');

        // ---- flash: receipts survive the post-mutation reload ----
        try {
            const flash = window.sessionStorage.getItem('tc-comment-flash');
            if (flash) {
                window.sessionStorage.removeItem('tc-comment-flash');
                notify(flash, 'success');
            }
        } catch (_) { /* storage may be unavailable */ }
        function flashAndReload(message) {
            try {
                window.sessionStorage.setItem('tc-comment-flash', message);
            } catch (_) { /* ignore */ }
            window.location.reload();
        }

        // ---- kebab menus (one open at a time, Escape/outside closes) ----
        let openKebab = null;
        function closeKebab(restoreFocus) {
            if (!openKebab) {
                return;
            }
            const hadFocus = openKebab.menu.contains(document.activeElement);
            openKebab.menu.hidden = true;
            openKebab.button.setAttribute('aria-expanded', 'false');
            if (restoreFocus && hadFocus) {
                openKebab.button.focus();
            }
            openKebab = null;
        }
        document.addEventListener('click', function (event) {
            if (openKebab && !openKebab.wrap.contains(event.target)) {
                closeKebab();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeKebab(true);
            }
        });
        if (commentList) {
            commentList.addEventListener('click', function (event) {
                const button = event.target.closest('[data-comment-kebab]');
                if (button) {
                    const wrap = button.closest('.ticket-detail-comment-actions');
                    const menu = wrap ? wrap.querySelector('.ticket-detail-comment-menu') : null;
                    if (!menu) {
                        return;
                    }
                    if (openKebab && openKebab.menu === menu) {
                        closeKebab();
                        return;
                    }
                    closeKebab();
                    menu.hidden = false;
                    button.setAttribute('aria-expanded', 'true');
                    openKebab = { button: button, menu: menu, wrap: wrap };
                    const firstItem = menu.querySelector('[data-comment-action]');
                    if (firstItem) {
                        firstItem.focus();
                    }
                    return;
                }

                const actionItem = event.target.closest('[data-comment-action]');
                if (!actionItem) {
                    return;
                }
                const item = actionItem.closest('[data-comment-id]');
                const commentId = item ? parseTicketId(item.getAttribute('data-comment-id')) : null;
                if (!commentId) {
                    return;
                }
                const action = actionItem.getAttribute('data-comment-action');
                closeKebab();
                if (action === 'edit') {
                    openEditDialog(item, commentId);
                } else if (action === 'make-internal' || action === 'make-public') {
                    toggleVisibility(commentId, action === 'make-internal');
                } else if (action === 'delete') {
                    openDeleteDialog(item, commentId);
                } else if (action === 'purge') {
                    openPurgeDialog(commentId);
                }
            });
        }

        function lifecycleUrl(suffix) {
            return appUrl('/apps/ticketcheck/tickets/' + ticketId + '/comments/' + suffix);
        }

        function reportLifecycleError(data, fallbackKey) {
            const fields = data && data.fields && typeof data.fields === 'object' ? data.fields : null;
            if (fields) {
                const first = Object.keys(fields)[0];
                if (first) {
                    return String(fields[first]);
                }
            }
            return (data && data.message) || tSafe(fallbackKey, 'An error occurred');
        }

        // ---- edit dialog ----
        const editDialog = document.getElementById('comment-edit-dialog');
        const editForm = document.getElementById('comment-edit-form');
        const editIdInput = document.getElementById('comment-edit-id');
        const editContent = document.getElementById('comment-edit-content');
        const editStatus = document.getElementById('comment-edit-status');
        const editFieldError = document.getElementById('comment-edit-field-error');

        function openEditDialog(item, commentId) {
            if (!editDialog) {
                return;
            }
            editIdInput.value = String(commentId);
            const contentEl = item ? item.querySelector('[data-comment-content]') : null;
            editContent.value = contentEl ? contentEl.textContent : '';
            setInlineStatus(editStatus, '', false);
            if (editFieldError) {
                editFieldError.hidden = true;
                editFieldError.textContent = '';
            }
            editDialog.showModal();
            window.setTimeout(function () {
                editContent.focus();
                editContent.setSelectionRange(editContent.value.length, editContent.value.length);
            }, 0);
        }

        const editCancel = document.getElementById('comment-edit-cancel');
        if (editCancel) {
            editCancel.addEventListener('click', function () {
                editDialog.close();
            });
        }
        if (editForm) {
            editForm.addEventListener('submit', function (event) {
                event.preventDefault();
                const commentId = parseTicketId(editIdInput.value);
                const body = editContent.value;
                if (!commentId || body.trim() === '') {
                    if (editFieldError) {
                        editFieldError.textContent = tSafe('comment_content_required', 'Comment text is required.');
                        editFieldError.hidden = false;
                    }
                    editContent.setAttribute('aria-invalid', 'true');
                    editContent.focus();
                    return;
                }
                editContent.setAttribute('aria-invalid', 'false');
                const submitBtn = document.getElementById('comment-edit-submit');
                submitBtn.disabled = true;
                tcApiPost(lifecycleUrl(commentId + '/update'), { content: body })
                    .then(function (data) {
                        if (!data.success) {
                            throw data;
                        }
                        editDialog.close();
                        flashAndReload(tSafe('comment_updated', 'Comment updated.'));
                    })
                    .catch(function (err) {
                        const msg = reportLifecycleError(err && err.payload ? err.payload : err, 'comment_update_failed');
                        if (editFieldError && err && err.body && err.payload.fields && err.payload.fields.content) {
                            editFieldError.textContent = String(err.payload.fields.content);
                            editFieldError.hidden = false;
                        } else {
                            setInlineStatus(editStatus, msg, true);
                        }
                    })
                    .finally(function () {
                        submitBtn.disabled = false;
                    });
            });
        }

        // ---- visibility toggle: public→internal applies immediately;
        // internal→public confirms first (customer-visible consequence,
        // spec §7.1) ----
        function toggleVisibility(commentId, makeInternal) {
            const doPost = function () {
            tcApiPost(lifecycleUrl(commentId + '/update'), { is_internal: makeInternal ? 'true' : 'false' })
                .then(function (data) {
                    if (!data.success) {
                        throw data;
                    }
                    flashAndReload(makeInternal
                        ? tSafe('comment_now_private', 'Comment is now private.')
                        : tSafe('comment_now_public', 'Comment is now public.'));
                })
                .catch(function (err) {
                    notify(reportLifecycleError(err && err.payload ? err.payload : err, 'comment_update_failed'), 'error');
                });
            };
            if (makeInternal) {
                doPost();
                return;
            }
            const C = window.TicketCheckComponents;
            if (!C || typeof C.confirmDialog !== 'function') {
                // Pack missing → refuse silently; the menu item stays inert
                // rather than exposing an internal note without consent.
                notify(tSafe('an_error_occurred', 'An error occurred'), 'error');
                return;
            }
            C.confirmDialog({
                title: tSafe('comment_make_public', 'Make comment public'),
                body: tSafe('comment_make_public_confirm', 'This will make the comment visible to the customer.'),
                confirmLabel: tSafe('comment_make_public', 'Make comment public'),
            }).then(function (confirmed) {
                if (confirmed) {
                    doPost();
                }
            });
        }

        // ---- delete confirm ----
        const deleteDialog = document.getElementById('comment-delete-dialog');
        const deleteNote = document.getElementById('comment-delete-attachment-note');
        let pendingDeleteId = null;

        function openDeleteDialog(item, commentId) {
            if (!deleteDialog) {
                return;
            }
            pendingDeleteId = commentId;
            const bound = item && item.getAttribute('data-attachment-ids')
                ? item.getAttribute('data-attachment-ids').split(',').filter(Boolean).length
                : 0;
            if (deleteNote) {
                if (bound > 0) {
                    deleteNote.textContent = nText('comment_delete_attachments_warning', 'comment_delete_attachments_warning_plural', bound);
                    deleteNote.hidden = false;
                } else {
                    deleteNote.hidden = true;
                }
            }
            deleteDialog.showModal();
        }
        const deleteCancel = document.getElementById('comment-delete-cancel');
        if (deleteCancel) {
            deleteCancel.addEventListener('click', function () {
                pendingDeleteId = null;
                deleteDialog.close();
            });
        }
        const deleteConfirm = document.getElementById('comment-delete-confirm');
        if (deleteConfirm) {
            deleteConfirm.addEventListener('click', function () {
                if (!pendingDeleteId) {
                    return;
                }
                const cid = pendingDeleteId;
                deleteConfirm.disabled = true;
                tcApiPost(lifecycleUrl(cid + '/delete'), {})
                    .then(function (data) {
                        if (!data.success) {
                            throw data;
                        }
                        deleteDialog.close();
                        flashAndReload(tSafe('comment_deleted', 'Comment deleted.'));
                    })
                    .catch(function (err) {
                        deleteDialog.close();
                        notify(reportLifecycleError(err && err.payload ? err.payload : err, 'comment_delete_failed'), 'error');
                    })
                    .finally(function () {
                        deleteConfirm.disabled = false;
                        pendingDeleteId = null;
                    });
            });
        }

        // ---- purge confirm ----
        const purgeDialog = document.getElementById('comment-purge-dialog');
        let pendingPurgeId = null;

        function openPurgeDialog(commentId) {
            if (!purgeDialog) {
                return;
            }
            pendingPurgeId = commentId;
            purgeDialog.showModal();
        }
        const purgeCancel = document.getElementById('comment-purge-cancel');
        if (purgeCancel) {
            purgeCancel.addEventListener('click', function () {
                pendingPurgeId = null;
                purgeDialog.close();
            });
        }
        const purgeConfirm = document.getElementById('comment-purge-confirm');
        if (purgeConfirm) {
            purgeConfirm.addEventListener('click', function () {
                if (!pendingPurgeId) {
                    return;
                }
                const cid = pendingPurgeId;
                purgeConfirm.disabled = true;
                tcApiPost(lifecycleUrl(cid + '/purge'), {})
                    .then(function (data) {
                        if (!data.success) {
                            throw data;
                        }
                        purgeDialog.close();
                        flashAndReload(tSafe('comment_purged', 'Comment permanently removed.'));
                    })
                    .catch(function (err) {
                        purgeDialog.close();
                        notify(reportLifecycleError(err && err.payload ? err.payload : err, 'comment_purge_failed'), 'error');
                    })
                    .finally(function () {
                        purgeConfirm.disabled = false;
                        pendingPurgeId = null;
                    });
            });
        }

        // ---- select mode + move flow ----
        const selectToggle = document.querySelector('[data-select-mode-toggle]');
        const selectBar = document.querySelector('[data-select-bar]');
        const selectCount = document.querySelector('[data-select-count]');
        const selectMoveBtn = document.querySelector('[data-select-move]');
        const selectCancelBtn = document.querySelector('[data-select-cancel]');
        let selectMode = false;

        function selectedIds(attr) {
            const out = [];
            document.querySelectorAll('input[data-select-' + attr + ']:checked').forEach(function (input) {
                const id = parseTicketId(input.getAttribute('data-select-' + attr));
                if (id) {
                    out.push(id);
                }
            });
            return out;
        }

        function selectedCount() {
            return selectedIds('comment').length + selectedIds('attachment').length;
        }

        function syncSelectUi() {
            const count = selectedCount();
            if (selectCount) {
                selectCount.textContent = nText('move_selected_count', 'move_selected_count_plural', count);
            }
            if (selectMoveBtn) {
                selectMoveBtn.disabled = count === 0;
                selectMoveBtn.textContent = nText('move_items_button', 'move_items_button_plural', count);
            }
        }

        function setSelectMode(on) {
            selectMode = on;
            document.querySelectorAll('[data-comment-select], [data-attachment-select]').forEach(function (wrap) {
                wrap.hidden = !on;
            });
            if (selectToggle) {
                selectToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
                selectToggle.classList.toggle('is-active', on);
            }
            if (selectBar) {
                selectBar.hidden = !on;
            }
            if (!on) {
                document.querySelectorAll('input[data-select-comment]:checked, input[data-select-attachment]:checked').forEach(function (input) {
                    input.checked = false;
                });
            }
            syncSelectUi();
        }

        if (selectToggle) {
            selectToggle.addEventListener('click', function () {
                setSelectMode(!selectMode);
            });
        }
        document.addEventListener('change', function (event) {
            if (event.target.matches('input[data-select-comment], input[data-select-attachment]')) {
                syncSelectUi();
            }
        });
        if (selectCancelBtn) {
            selectCancelBtn.addEventListener('click', function () {
                setSelectMode(false);
            });
        }

        // ---- move dialog ----
        const moveDialog = document.getElementById('comment-move-dialog');
        const moveRecap = document.getElementById('comment-move-recap');
        const moveStatus = document.getElementById('comment-move-status');
        const moveSubmit = document.getElementById('comment-move-submit');
        const moveTargetId = document.getElementById('move-target-ticket-id');
        let movePicker = null;

        function ensureMovePicker() {
            if (movePicker || !window.TicketCheckTicketSearchPicker) {
                return movePicker;
            }
            const input = document.getElementById('move-target-search-input');
            const results = document.getElementById('move-target-search-results');
            const status = document.getElementById('move-target-search-status');
            if (!input || !results || !moveTargetId) {
                return null;
            }
            movePicker = window.TicketCheckTicketSearchPicker.attach({
                input: input,
                hiddenInput: moveTargetId,
                results: results,
                status: status,
                root: document.querySelector('[data-move-picker-root]'),
                sourceTicketId: ticketId,
                purpose: 'move',
                optionIdPrefix: 'tc-move-opt-',
                submitButton: moveSubmit,
                messages: {
                    empty: tSafe('move_search_empty', 'No matching tickets. Try a different search.'),
                    minChars: tSafe('merge_search_min_chars', 'Type at least 2 characters to search')
                }
            });
            return movePicker;
        }

        if (selectMoveBtn) {
            selectMoveBtn.addEventListener('click', function () {
                const comments = selectedIds('comment');
                const attachments = selectedIds('attachment');
                if (comments.length + attachments.length === 0) {
                    return;
                }
                if (moveRecap) {
                    moveRecap.textContent = tSafe(
                        'move_recap',
                        '{comments} and {attachments} will be moved.',
                        {
                            comments: nText('move_recap_comments', 'move_recap_comments_plural', comments.length),
                            attachments: nText('move_recap_attachments', 'move_recap_attachments_plural', attachments.length),
                        }
                    );
                }
                setInlineStatus(moveStatus, '', false);
                if (moveTargetId) {
                    moveTargetId.value = '';
                }
                if (moveSubmit) {
                    moveSubmit.disabled = true;
                }
                const picker = ensureMovePicker();
                if (picker && typeof picker.clear === 'function') {
                    picker.clear();
                }
                moveDialog.showModal();
            });
        }

        const moveCancel = document.getElementById('comment-move-cancel');
        if (moveCancel) {
            moveCancel.addEventListener('click', function () {
                moveDialog.close();
            });
        }

        const moveForm = document.getElementById('comment-move-form');
        if (moveForm) {
            moveForm.addEventListener('submit', function (event) {
                event.preventDefault();
                const targetId = moveTargetId ? parseTicketId(moveTargetId.value) : null;
                if (!targetId) {
                    setInlineStatus(moveStatus, tSafe('move_select_target_required', 'Please choose a target ticket.'), true);
                    return;
                }
                const comments = selectedIds('comment');
                const attachments = selectedIds('attachment');
                const idemKey = 'move-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12);
                moveSubmit.disabled = true;
                tcApiPost('/apps/ticketcheck/tickets/' + ticketId + '/comments/move', {
                    target_ticket_id: targetId,
                    comment_ids: comments,
                    attachment_ids: attachments,
                    idempotency_key: idemKey
                })
                    .then(function (data) {
                        if (!data.success) {
                            throw data;
                        }
                        moveDialog.close();
                        setSelectMode(false);
                        flashAndReload(tSafe('move_completed', 'Items moved successfully.'));
                    })
                    .catch(function (err) {
                        setInlineStatus(moveStatus, reportLifecycleError(err && err.payload ? err.payload : err, 'move_failed'), true);
                        moveSubmit.disabled = false;
                    });
            });
        }
    });
    });

    // NH-01: invite an account-less customer_email to the guest portal.
    const inviteBtn = document.getElementById('tc-invite-customer');
    if (inviteBtn) {
        inviteBtn.addEventListener('click', function () {
            inviteBtn.disabled = true;
            tcApiPost(inviteBtn.dataset.inviteUrl, {})
                .then(function (data) {
                    if (!data.success) {
                        throw data;
                    }
                    inviteBtn.textContent = tSafe('invite_sent_label', 'Invite sent');
                    showSuccess(tSafe('invite_sent', 'Invite e-mail sent to the customer.'));
                })
                .catch(function (err) {
                    inviteBtn.disabled = false;
                    const msg = (err && (err.error || err.message)) || tSafe('invite_failed', 'Could not send the invite.');
                    showAlert(msg);
                });
        });
    }

    // FM-07 server-authoritative time capture panel.
    safeInit('time-capture', function () {
        const root = document.getElementById('tc-time-capture');
        if (!root) {
            return;
        }
        const ticketId = parseInt(root.dataset.ticketId || '0', 10);
        const ticketNumber = String(root.dataset.ticketNumber || '');
        if (!ticketId) {
            return;
        }
        const rowsEl = root.querySelector('[data-tc-capture-rows]');
        const emptyEl = root.querySelector('[data-tc-capture-empty]');
        const activeEl = root.querySelector('[data-tc-capture-active]');
        const activeStateEl = root.querySelector('[data-tc-capture-active-state]') || activeEl;
        const activeElapsedEl = root.querySelector('[data-tc-capture-active-elapsed]');
        const featureEl = root.querySelector('[data-tc-capture-feature]');
        const elsewhereEl = root.querySelector('[data-tc-capture-elsewhere]');
        const elsewhereText = root.querySelector('[data-tc-capture-elsewhere-text]');
        const switchBtn = root.querySelector('[data-tc-capture-switch]');
        const startBtn = root.querySelector('[data-tc-capture-start]');
        const pauseBtn = root.querySelector('[data-tc-capture-pause]');
        const resumeBtn = root.querySelector('[data-tc-capture-resume]');
        const stopBtn = root.querySelector('[data-tc-capture-stop]');
        const manualBtn = root.querySelector('[data-tc-capture-manual]');
        const bookDialog = document.getElementById('tc-time-capture-book-dialog');
        const reviewDialog = document.getElementById('tc-time-capture-review-dialog');
        const bookForm = bookDialog ? bookDialog.querySelector('[data-tc-capture-book-form]') : null;
        const projectSearch = document.getElementById('tc-capture-project-search');
        const projectResults = document.getElementById('tc-capture-project-results');
        const projectIdInput = bookDialog ? bookDialog.querySelector('[data-tc-project-id]') : null;
        const projectSelected = bookDialog ? bookDialog.querySelector('[data-tc-project-selected]') : null;
        const projectPicker = bookDialog ? bookDialog.querySelector('[data-tc-project-picker]') : null;
        const projectDisabled = bookDialog ? bookDialog.querySelector('[data-tc-project-disabled]') : null;
        const defaultUnavailable = bookDialog ? bookDialog.querySelector('[data-tc-default-unavailable]') : null;
        const clearProjectDefault = bookDialog ? bookDialog.querySelector('[data-tc-clear-project-default]') : null;
        const clearSelectedProject = bookDialog ? bookDialog.querySelector('[data-tc-clear-selected-project]') : null;
        const formStatus = bookDialog ? bookDialog.querySelector('[data-tc-capture-form-status]') : null;
        const reviewSummary = reviewDialog ? reviewDialog.querySelector('[data-tc-review-summary]') : null;
        let captures = [];
        let capabilities = {};
        let activeTimer = null;
        let runningElsewhere = null;
        let defaultPcProjectId = null;
        let defaultPcProjectUnavailable = false;
        let defaultPcProject = null;
        let selectedProjectLabel = '';
        function confirmTimeCapture(body, title) {
            const C = window.TicketCheckComponents;
            if (!C || typeof C.confirmAction !== 'function') {
                return Promise.resolve(false);
            }
            return C.confirmAction(body, {
                title: title || txt('timecapture_confirm_title', 'Please confirm'),
                confirmLabel: txt('timecapture_confirm_continue', 'Continue'),
                danger: false,
            });
        }
        let pendingBook = null;
        let bookingMode = 'book';
        let busy = false;
        let tickHandle = null;
        let activeTimerTickBaseMs = 0;
        let lastAnnouncedState = '';

        function txt(key, fallback, params) {
            return tSafe(key, fallback, params);
        }
        function uuid() {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                const r = Math.random() * 16 | 0;
                return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
            });
        }
        function mutationKey() {
            return uuid() + '-' + Date.now().toString(36);
        }
        function isoDate(d) {
            if (window.TicketCheckDates && typeof window.TicketCheckDates.isoDate === 'function') {
                return window.TicketCheckDates.isoDate(d);
            }
            const pad = function (n) { return String(n).padStart(2, '0'); };
            return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        }
        function todayWorkDate() {
            if (window.TicketCheckDates && typeof window.TicketCheckDates.todayIsoDate === 'function') {
                return window.TicketCheckDates.todayIsoDate();
            }
            return isoDate(new Date());
        }
        function workDateTimezone() {
            if (window.TicketCheckDates && typeof window.TicketCheckDates.currentTimezone === 'function') {
                return window.TicketCheckDates.currentTimezone();
            }
            try {
                return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
            } catch (e) {
                return 'UTC';
            }
        }
        function minutesLabel(minutes) {
            const n = Number(minutes || 0);
            return nText('timecapture_minutes', 'timecapture_minutes_plural', n).replace('%n', String(n));
        }
        function secondsLabel(seconds) {
            const total = Math.max(0, Number(seconds || 0));
            const h = Math.floor(total / 3600);
            const m = Math.floor((total % 3600) / 60);
            return h > 0 ? (h + ' h ' + m + ' min') : minutesLabel(Math.max(1, Math.round(total / 60)));
        }
        function syncLabel(capture) {
            const sync = capture.sync || {};
            if (!capture.project || !capture.project.projectId) {
                return txt('timecapture_local_only', 'Local only');
            }
            if (sync.state === 'synced') {
                return txt('timecapture_accounted', 'Accounted');
            }
            if (sync.state === 'blocked') {
                return txt('timecapture_accounting_blocked', 'Accounting blocked');
            }
            if (sync.state === 'failed') {
                return txt('timecapture_accounting_failed', 'Accounting failed');
            }
            return txt('timecapture_not_yet_accounted', 'Not yet accounted');
        }
        function captureError(err) {
            return (err && (err.message || err.error)) || txt('an_error_occurred', 'An error occurred');
        }
        function setBusy(value) {
            busy = !!value;
            [startBtn, pauseBtn, resumeBtn, stopBtn, manualBtn].forEach(function (btn) {
                if (btn) {
                    btn.disabled = busy;
                }
            });
        }
        function captureAction(id, action, body) {
            return tcApiPost('/apps/ticketcheck/api/time-captures/' + id + '/' + action, body || {});
        }
        function refresh() {
            return tcApiGet('/apps/ticketcheck/api/tickets/' + ticketId + '/time-captures', { limit: 50 }).then(function (data) {
                captures = Array.isArray(data.captures) ? data.captures : [];
                capabilities = data.capabilities || {};
                runningElsewhere = data.runningElsewhere || null;
                defaultPcProjectId = data.defaultPcProjectId || null;
                defaultPcProjectUnavailable = data.defaultPcProjectUnavailable === true;
                defaultPcProject = data.defaultPcProject || null;
                renderCaptures();
                renderElsewhere();
                renderProjectState();
            }).catch(function (err) {
                if (featureEl) {
                    featureEl.hidden = false;
                    featureEl.textContent = captureError(err);
                }
            });
        }
        function renderProjectState() {
            const syncAvailable = capabilities.timeCaptureProjectCheckSync === true;
            if (projectPicker) projectPicker.hidden = !syncAvailable;
            if (projectDisabled) projectDisabled.hidden = syncAvailable;
            if (defaultUnavailable) defaultUnavailable.hidden = !(syncAvailable && defaultPcProjectUnavailable);
            if (clearProjectDefault) clearProjectDefault.hidden = !(syncAvailable && defaultPcProjectId);
        }
        function renderElsewhere() {
            if (!elsewhereEl || !elsewhereText) return;
            if (!runningElsewhere) {
                elsewhereEl.hidden = true;
                return;
            }
            elsewhereText.textContent = runningElsewhere.ticketNumber
                ? txt('timecapture_running_elsewhere', 'A timer is running on ticket {number}.', { number: runningElsewhere.ticketNumber }).replace('{number}', runningElsewhere.ticketNumber)
                : txt('timecapture_running_elsewhere_unknown', 'Another timer is running.');
            elsewhereEl.hidden = false;
            if (switchBtn) switchBtn.hidden = false;
        }
        function stopTick() {
            if (tickHandle !== null) {
                window.clearInterval(tickHandle);
                tickHandle = null;
            }
        }
        function renderActive() {
            activeTimer = captures.find(function (capture) { return capture.state === 'running' || capture.state === 'paused'; }) || null;
            const stateText = activeTimer
                ? (activeTimer.state === 'running' ? txt('timecapture_running', 'Timer running') : txt('timecapture_paused', 'Timer paused'))
                : txt('timecapture_no_active_timer', 'No timer is running.');
            // Announce state changes only (polite live region); elapsed ticks are aria-hidden.
            if (stateText !== lastAnnouncedState) {
                if (activeStateEl) activeStateEl.textContent = stateText;
                lastAnnouncedState = stateText;
            }
            const renderElapsed = function () {
                if (!activeElapsedEl) return;
                if (!activeTimer) { activeElapsedEl.textContent = ''; return; }
                const base = Number(activeTimer.elapsedSeconds || 0);
                const extra = activeTimer.state === 'running' && activeTimerTickBaseMs ? Math.max(0, Math.floor((Date.now() - activeTimerTickBaseMs) / 1000)) : 0;
                activeElapsedEl.textContent = ' · ' + secondsLabel(base + extra);
            };
            stopTick();
            if (activeTimer && activeTimer.state === 'running') {
                activeTimerTickBaseMs = Date.now();
                renderElapsed();
                tickHandle = window.setInterval(renderElapsed, 1000);
            } else {
                activeTimerTickBaseMs = 0;
                renderElapsed();
            }
            if (pauseBtn) pauseBtn.hidden = !(activeTimer && activeTimer.canPause);
            if (resumeBtn) resumeBtn.hidden = !(activeTimer && activeTimer.canResume);
            if (stopBtn) stopBtn.hidden = !(activeTimer && activeTimer.canStop);
            if (startBtn) startBtn.hidden = !!(activeTimer && activeTimer.state === 'running');
        }
        function renderCaptures() {
            renderActive();
            if (pauseBtn) pauseBtn.hidden = !(activeTimer && activeTimer.canPause);
            if (resumeBtn) resumeBtn.hidden = !(activeTimer && activeTimer.canResume);
            if (stopBtn) stopBtn.hidden = !(activeTimer && activeTimer.canStop);
            if (startBtn) startBtn.hidden = !!(activeTimer && activeTimer.state === 'running');
            if (emptyEl) emptyEl.hidden = captures.length > 0;
            if (!rowsEl) return;
            rowsEl.textContent = '';
            captures.forEach(function (capture) {
                const tr = document.createElement('tr');
                const stateTd = document.createElement('td');
                stateTd.setAttribute('data-cell', txt('timecapture_col_state', 'State'));
                const badge = document.createElement('span');
                badge.className = 'helpdesk-badge helpdesk-badge--' + String(capture.state).replace('_', '-');
                badge.textContent = txt('timecapture_state_' + capture.state, capture.state);
                stateTd.appendChild(badge);
                const durationTd = document.createElement('td');
                durationTd.setAttribute('data-cell', txt('timecapture_col_duration', 'Duration'));
                durationTd.textContent = capture.state === 'booked' ? minutesLabel(capture.durationMinutes) : secondsLabel(capture.elapsedSeconds || 0);
                const descTd = document.createElement('td');
                descTd.setAttribute('data-cell', txt('timecapture_col_description', 'Description'));
                descTd.textContent = capture.description || '—';
                const syncTd = document.createElement('td');
                syncTd.setAttribute('data-cell', txt('timecapture_col_accounting', 'Accounting'));
                const syncParts = [syncLabel(capture)];
                if (capture.billingStatus) {
                    syncParts.push(txt('timecapture_billing_' + capture.billingStatus, capture.billingStatus));
                }
                if (capture.conflictReason) {
                    syncParts.push(txt('timecapture_conflict_' + capture.conflictReason, capture.conflictReason));
                }
                syncTd.textContent = syncParts.join(' · ');
                const actionsTd = document.createElement('td');
                actionsTd.setAttribute('data-cell', txt('actions', 'Actions'));
                actionsTd.className = 'helpdesk-table-actions';
                function addAction(label, handler, primary) {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'helpdesk-btn helpdesk-btn--sm ' + (primary ? 'helpdesk-btn--primary' : 'helpdesk-btn--secondary');
                    b.textContent = label;
                    b.addEventListener('click', handler);
                    actionsTd.appendChild(b);
                }
                if (capture.canStop) addAction(txt('timecapture_stop_book', 'Stop and book'), function () { stopCapture(capture); }, true);
                if (capture.canCorrect) addAction(txt('timecapture_correct', 'Correct'), function () { openBookDialog(capture, 'correct'); });
                if (capture.canRetrySync) addAction(txt('timecapture_retry_sync', 'Retry sync'), function () { mutate(captureAction(capture.id, 'retry-sync', { clientMutationId: mutationKey() })); });
                if (capture.canCancel) addAction(txt('timecapture_cancel', 'Cancel'), function () { mutate(captureAction(capture.id, 'cancel', { expectedUpdatedAt: capture.updatedAt, clientMutationId: mutationKey() })); });
                if (capture.canVoid) addAction(txt('timecapture_void', 'Void'), function () { mutate(captureAction(capture.id, 'void', { expectedUpdatedAt: capture.updatedAt, clientMutationId: mutationKey() })); });
                tr.appendChild(stateTd); tr.appendChild(durationTd); tr.appendChild(descTd); tr.appendChild(syncTd); tr.appendChild(actionsTd);
                rowsEl.appendChild(tr);
            });
        }
        function mutate(promise) {
            if (busy) return Promise.resolve();
            setBusy(true);
            return promise.then(function () {
                return refresh();
            }).catch(function (err) {
                showAlert(captureError(err));
            }).finally(function () {
                setBusy(false);
            });
        }
        function defaultDescription() {
            return txt('timecapture_default_description', 'Ticket {number}', { number: ticketNumber }).replace('{number}', ticketNumber);
        }
        function renderSelectedProjectState() {
            if (clearSelectedProject) clearSelectedProject.hidden = !(projectIdInput && projectIdInput.value);
        }
        function projectLabel(project) {
            if (!project) return '';
            const name = typeof project.name === 'string' ? project.name.trim() : (typeof project.label === 'string' ? project.label.trim() : '');
            if (!name) return '';
            const customer = typeof project.customerName === 'string' ? project.customerName.trim() : '';
            return customer ? name + ' · ' + customer : name;
        }
        function setProjectSelection(id, label, helpText) {
            if (!projectIdInput || !projectSelected) return;
            selectedProjectLabel = label || '';
            projectIdInput.value = id ? String(id) : '';
            if (projectSearch) projectSearch.value = label || '';
            projectSelected.textContent = helpText || txt('timecapture_project_optional', 'Optional: choose a ProjectCheck project.');
            renderSelectedProjectState();
        }
        function fillProjectDefault(defaultId, project) {
            if (!projectIdInput || !projectSelected) return;
            if (defaultId) {
                const label = projectLabel(project);
                setProjectSelection(
                    defaultId,
                    label,
                    label
                        ? txt('timecapture_project_default_selected', 'Ticket default project is selected.')
                        : txt('timecapture_project_default_unavailable', 'The ticket default project is not available.')
                );
            } else {
                setProjectSelection(null, '', txt('timecapture_project_optional', 'Optional: choose a ProjectCheck project.'));
            }
        }
        function fillCaptureLinkedProject(project) {
            if (!project || !project.projectId) {
                fillProjectDefault(null);
                return;
            }
            const label = projectLabel(project);
            const available = project.identityState === 'available' && label !== '';
            if (available) {
                setProjectSelection(project.projectId, label, txt('timecapture_project_capture_linked', 'Linked to this time capture.'));
                return;
            }
            setProjectSelection(
                project.projectId,
                label,
                label
                    ? txt('timecapture_project_capture_unavailable_named', 'Linked to this time capture: {project} (no longer available).', { project: label })
                    : txt('timecapture_project_capture_unavailable', 'The linked ProjectCheck project is unavailable or no longer accessible.')
            );
        }
        function openBookDialog(capture, mode) {
            if (!bookDialog || !bookForm) return;
            bookingMode = mode;
            pendingBook = { capture: capture };
            bookForm.reset();
            bookForm.querySelector('[data-tc-book-capture-id]').value = capture.id;
            document.getElementById('tc-capture-work-date').value = (mode === 'correct' && capture.workDate) ? capture.workDate : todayWorkDate();
            document.getElementById('tc-capture-duration').value = capture.durationMinutes || Math.max(1, Math.round((capture.elapsedSeconds || 60) / 60));
            document.getElementById('tc-capture-description').value = capture.description || defaultDescription();
            const captureProject = capture.project && capture.project.projectId ? capture.project : null;
            if (mode === 'correct' && captureProject) {
                fillCaptureLinkedProject(captureProject);
            } else {
                const seededProject = capabilities.timeCaptureProjectCheckSync === true ? defaultPcProjectId : null;
                fillProjectDefault(seededProject, defaultPcProject);
            }
            if (projectResults) projectResults.hidden = true;
            if (formStatus) formStatus.hidden = true;
            if (typeof bookDialog.showModal === 'function') bookDialog.showModal();
        }
        function stopCapture(capture) {
            mutate(captureAction(capture.id, 'stop', { clientMutationId: mutationKey() }).then(function (data) {
                const stopped = data && data.capture ? data.capture : capture;
                openBookDialog(stopped, 'book');
            }));
        }
        function payloadForPending() {
            const capture = pendingBook.capture;
            const projectRaw = projectIdInput ? projectIdInput.value : '';
            return {
                expectedUpdatedAt: capture.updatedAt,
                workDate: document.getElementById('tc-capture-work-date').value,
                durationMinutes: parseInt(document.getElementById('tc-capture-duration').value, 10),
                description: document.getElementById('tc-capture-description').value.trim(),
                pcProjectId: projectRaw ? parseInt(projectRaw, 10) : null,
                clientMutationId: mutationKey(),
                workDateTimezone: workDateTimezone(),
            };
        }
        function submitPending() {
            if (!pendingBook) return;
            const capture = pendingBook.capture;
            const payload = pendingBook.payload;
            const saveDefault = bookForm && bookForm.querySelector('[data-tc-save-project-default]').checked && payload.pcProjectId;
            const request = bookingMode === 'manual'
                ? tcApiPost('/apps/ticketcheck/api/tickets/' + ticketId + '/time-captures/manual', payload)
                : (bookingMode === 'correct'
                    ? requireApi().request('/apps/ticketcheck/api/time-captures/' + capture.id, { method: 'PATCH', body: payload })
                    : captureAction(capture.id, 'book', payload));
            mutate(request.then(function () {
                if (saveDefault) {
                    return tcApiPut('/apps/ticketcheck/api/tickets/' + ticketId + '/billing-project', { pcProjectId: payload.pcProjectId });
                }
            }).then(function () {
                if (bookDialog && bookDialog.open) bookDialog.close();
                showSuccess(txt('timecapture_booked_success', 'Time capture booked.'));
            }));
        }
        if (startBtn) startBtn.addEventListener('click', function () {
            mutate(tcApiPost('/apps/ticketcheck/api/tickets/' + ticketId + '/time-captures/start', { clientCaptureId: uuid() }));
        });
        if (switchBtn) switchBtn.addEventListener('click', function () {
            if (!runningElsewhere) return;
            const msg = txt('timecapture_switch_confirm', 'Switching pauses the other timer and starts a new timer on this ticket.');
            void confirmTimeCapture(msg, txt('timecapture_switch_title', 'Switch timer?')).then(function (confirmed) {
                if (!confirmed) return;
                mutate(tcApiPost('/apps/ticketcheck/api/tickets/' + ticketId + '/time-captures/start', { clientCaptureId: uuid() }));
            });
        });
        if (pauseBtn) pauseBtn.addEventListener('click', function () {
            if (activeTimer) mutate(captureAction(activeTimer.id, 'pause', { clientMutationId: mutationKey() }));
        });
        if (resumeBtn) resumeBtn.addEventListener('click', function () {
            if (activeTimer) mutate(captureAction(activeTimer.id, 'resume', { clientMutationId: mutationKey() }));
        });
        if (stopBtn) stopBtn.addEventListener('click', function () {
            if (activeTimer) stopCapture(activeTimer);
        });
        if (manualBtn) manualBtn.addEventListener('click', function () {
            const pseudo = { id: 0, updatedAt: '', elapsedSeconds: 3600, description: defaultDescription(), project: null };
            openBookDialog(pseudo, 'manual');
        });
        if (bookForm) bookForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!pendingBook) return;
            const payload = payloadForPending();
            if (!payload.workDate || !Number.isFinite(payload.durationMinutes) || payload.durationMinutes < 1) {
                if (formStatus) {
                    formStatus.textContent = txt('timecapture_invalid_booking', 'Enter a valid date and duration.');
                    formStatus.hidden = false;
                }
                return;
            }
            if (capabilities.timeCaptureRequireProject === true && capabilities.timeCaptureProjectCheckSync === true && !payload.pcProjectId) {
                if (formStatus) {
                    formStatus.textContent = txt('timecapture_project_required', 'Choose a ProjectCheck project for this booking.');
                    formStatus.hidden = false;
                }
                return;
            }
            if (bookingMode === 'manual') {
                payload.clientCaptureId = uuid();
                delete payload.expectedUpdatedAt;
                pendingBook.payload = payload;
            } else {
                pendingBook.payload = payload;
            }
            const removingAccounting = bookingMode === 'correct'
                && pendingBook.capture
                && pendingBook.capture.project
                && pendingBook.capture.project.projectId
                && pendingBook.capture.pcTimeEntryId
                && !payload.pcProjectId;
            const continueBooking = function () {
                if (payload.pcProjectId) {
                    if (reviewSummary) {
                        reviewSummary.innerHTML = '';
                        [['timecapture_work_date', payload.workDate], ['timecapture_duration_minutes', minutesLabel(payload.durationMinutes)], ['timecapture_project', selectedProjectLabel || (projectSelected ? projectSelected.textContent : '')]].forEach(function (pair) {
                            const dt = document.createElement('dt'); dt.textContent = txt(pair[0], pair[0]);
                            const dd = document.createElement('dd'); dd.textContent = pair[1];
                            reviewSummary.appendChild(dt); reviewSummary.appendChild(dd);
                        });
                    }
                    if (bookDialog.open) bookDialog.close();
                    if (reviewDialog && typeof reviewDialog.showModal === 'function') reviewDialog.showModal();
                    return;
                }
                submitPending();
            };
            if (removingAccounting) {
                const msg = txt('timecapture_remove_accounting_confirm', 'This removes the linked ProjectCheck accounting entry. The time capture will remain local only. Continue?');
                if (bookDialog.open) bookDialog.close();
                void confirmTimeCapture(msg, txt('timecapture_remove_accounting_title', 'Remove accounting link?')).then(function (confirmed) {
                    if (!confirmed) {
                        if (typeof bookDialog.showModal === 'function') bookDialog.showModal();
                        return;
                    }
                    payload.confirmRemoveAccounting = true;
                    pendingBook.payload = payload;
                    continueBooking();
                });
                return;
            }
            continueBooking();
        });
        const cancelBtn = bookDialog ? bookDialog.querySelector('[data-tc-capture-cancel]') : null;
        if (cancelBtn) cancelBtn.addEventListener('click', function () { bookDialog.close(); });
        if (clearSelectedProject) clearSelectedProject.addEventListener('click', function () {
            setProjectSelection(null, '', txt('timecapture_project_optional', 'Optional: choose a ProjectCheck project.'));
        });
        if (clearProjectDefault) clearProjectDefault.addEventListener('click', function () {
            tcApiDel('/apps/ticketcheck/api/tickets/' + ticketId + '/billing-project').then(function () {
                defaultPcProjectId = null;
                fillProjectDefault(null);
                renderProjectState();
                showSuccess(txt('timecapture_project_default_cleared', 'Ticket default project cleared.'));
            }).catch(function (err) {
                showAlert(captureError(err));
            });
        });
        const backBtn = reviewDialog ? reviewDialog.querySelector('[data-tc-review-back]') : null;
        if (backBtn) backBtn.addEventListener('click', function () {
            reviewDialog.close();
            if (bookDialog && typeof bookDialog.showModal === 'function') bookDialog.showModal();
        });
        const confirmBtn = reviewDialog ? reviewDialog.querySelector('[data-tc-review-confirm]') : null;
        if (confirmBtn) confirmBtn.addEventListener('click', function () {
            reviewDialog.close();
            submitPending();
        });
        if (projectSearch) projectSearch.addEventListener('focus', function () {
            if (projectIdInput && projectIdInput.value && projectSearch.value) {
                projectSearch.select();
            }
        });
        if (projectSearch) projectSearch.addEventListener('input', function () {
            if (projectIdInput && projectIdInput.value) {
                projectIdInput.value = '';
                selectedProjectLabel = '';
                if (projectSelected) projectSelected.textContent = txt('timecapture_project_optional', 'Optional: choose a ProjectCheck project.');
                renderSelectedProjectState();
            }
            const q = projectSearch.value.trim();
            if (q.length < 2) {
                projectResults.hidden = true;
                return;
            }
            tcApiGet('/apps/ticketcheck/api/projectcheck-projects/search', { q: q, limit: 8 }).then(function (data) {
                projectResults.textContent = '';
                const projects = data.projects || [];
                if (!projects.length) {
                    const empty = document.createElement('div');
                    empty.className = 'tc-select-combobox__option';
                    empty.textContent = txt('timecapture_no_projects', 'No bookable ProjectCheck projects found.');
                    projectResults.appendChild(empty);
                }
                projects.forEach(function (project) {
                    const option = document.createElement('button');
                    option.type = 'button';
                    option.className = 'tc-select-combobox__option';
                    option.setAttribute('role', 'option');
                    option.textContent = project.name + (project.customerName ? ' · ' + project.customerName : '');
                    option.addEventListener('click', function () {
                        const label = projectLabel(project);
                        setProjectSelection(project.projectId, label, label);
                        projectResults.hidden = true;
                    });
                    projectResults.appendChild(option);
                });
                projectResults.hidden = false;
            }).catch(function () {
                projectResults.hidden = true;
            });
        });
        refresh();
    });

});

