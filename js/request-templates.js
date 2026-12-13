/**
 * Project detail — request templates card
 * (spec: request-templates-2026-12-12 FM-05).
 *
 * Additive to project-detail.js / project-intake.js: list, create/edit
 * dialog, active toggle, delete confirm. Zero reloads; template text
 * renders via textContent only (NN-03); server field errors land in
 * the dialog's field-error slots and the dialog stays open (AC-2).
 */
(function () {
    'use strict';

    function tSafe(key, fallback, params) {
        if (typeof window.t === 'function') {
            const translated = window.t('ticketcheck', key, params || {});
            if (translated && translated !== key) {
                return translated;
            }
        }
        let text = fallback || key;
        if (params && typeof params === 'object') {
            Object.keys(params).forEach(function (paramKey) {
                text = text.split('{' + paramKey + '}').join(String(params[paramKey]));
            });
        }
        return text;
    }

    function announce(message, type) {
        if (typeof OC !== 'undefined' && OC.Notification && typeof OC.Notification.showTemporary === 'function') {
            OC.Notification.showTemporary(String(message || ''), { type: type || 'info' });
            return;
        }
        if (window.TicketCheckMessaging && typeof TicketCheckMessaging.announce === 'function') {
            TicketCheckMessaging.announce(String(message || ''), type || 'info');
        }
    }

    function api() {
        return window.TicketCheckApi;
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function appUrl(path) {
        if (window.OC && typeof window.OC.generateUrl === 'function') {
            return window.OC.generateUrl(path);
        }
        return path;
    }

    function baseUrl(projectId) {
        return appUrl('/apps/ticketcheck/api/projects/' + encodeURIComponent(String(projectId)) + '/request-templates');
    }

    function apiRequest(method, url, body) {
        const client = api();
        const verb = method.toLowerCase();
        if (client && typeof client.requestUrl === 'function') {
            const options = { method: verb.toUpperCase() };
            if (body !== undefined) {
                options.body = body;
            }
            return client.requestUrl(url, options);
        }
        if (client && verb === 'get' && typeof client.get === 'function') {
            return client.get(url);
        }
        if (client && verb === 'post' && typeof client.post === 'function') {
            return client.post(url, body);
        }
        if (client && verb === 'put' && typeof client.put === 'function') {
            return client.put(url, body);
        }
        if (client && verb === 'delete' && typeof client.del === 'function') {
            return client.del(url);
        }
        return Promise.reject(new Error('API client unavailable'));
    }

    document.addEventListener('DOMContentLoaded', function () {
        const card = document.getElementById('tc-request-templates-card');
        if (!card || !api()) {
            return;
        }
        const projectId = card.getAttribute('data-project-id');
        if (!projectId) {
            return;
        }
        const listEl = card.querySelector('[data-tc-templates-list]');
        const emptyEl = card.querySelector('[data-tc-templates-empty]');
        const addBtn = card.querySelector('[data-tc-template-add]');
        const dialog = document.getElementById('tc-request-template-dialog');
        const form = document.getElementById('tc-request-template-form');
        const deleteDialog = document.getElementById('tc-request-template-delete-dialog');
        if (!listEl || !dialog || !form) {
            return;
        }

        const inputs = {
            id: document.getElementById('tc-template-id'),
            name: document.getElementById('tc-template-name'),
            hint: document.getElementById('tc-template-hint'),
            subject: document.getElementById('tc-template-subject'),
            body: document.getElementById('tc-template-body'),
            category_key: document.getElementById('tc-template-category'),
            priority: document.getElementById('tc-template-priority'),
            sort_order: document.getElementById('tc-template-sort-order'),
            is_active: document.getElementById('tc-template-is-active'),
        };
        const categorySearch = document.getElementById('tc-template-category-search');
        const prioritySearch = document.getElementById('tc-template-priority-search');
        const errorTargets = {
            category_key: categorySearch || inputs.category_key,
            priority: prioritySearch || inputs.priority,
        };
        const submitBtn = document.getElementById('tc-template-submit');
        const cancelBtn = document.getElementById('tc-template-cancel');
        const formStatus = document.getElementById('tc-template-form-status');
        const dialogTitle = document.getElementById('tc-request-template-dialog-title');
        let pendingDeleteId = null;
        let pendingDeleteButton = null;
        let submitting = false;
        let deleting = false;
        let editGeneration = 0;
        let categoryCombobox = null;
        let priorityCombobox = null;

        // Focus rescue across list/dialog rebuilds (shared pack).
        if (window.CheckFocusPreservation && typeof window.CheckFocusPreservation.install === 'function') {
            window.CheckFocusPreservation.install({ prefix: 'tc' });
        }

        function setStatus(message, isError) {
            if (!formStatus) return;
            formStatus.textContent = message || '';
            formStatus.hidden = !message;
            formStatus.classList.toggle('tc-select-combobox__status--error', Boolean(isError));
        }

        // Disabling the focused control drops focus to <body>; when an
        // async round-trip re-enables it, hand focus back — but only if
        // focus did not deliberately move somewhere meaningful meanwhile
        // (e.g. into a dialog that just opened).
        function restoreFocusTo(node) {
            if (!node || typeof node.focus !== 'function') {
                return;
            }
            const active = document.activeElement;
            if (active && active !== document.body) {
                return;
            }
            if (typeof document.contains === 'function' && !document.contains(node)) {
                return;
            }
            try {
                node.focus();
            } catch (e) {}
        }

        function setFieldError(field, message) {
            // NB: slot marker is data-tc-template-error, NOT the shared
            // pack's data-tc-field-error — CheckFieldErrors.clearFieldMarks
            // deletes .tc-field-error[data-tc-field-error] nodes on every
            // validation response (browser-proven 2026-12-13).
            const node = dialog.querySelector('[data-tc-template-error="' + field + '"]');
            if (!node) {
                return false;
            }
            node.textContent = message || '';
            node.hidden = !message;
            const input = errorTargets[field] || inputs[field];
            if (input) {
                const errorId = node.id || ('tc-template-' + field + '-error');
                if (message) {
                    input.setAttribute('aria-invalid', 'true');
                    input.setAttribute('aria-describedby', errorId);
                    // Errors for fields inside the collapsed "More
                    // options" <details> must not land invisibly.
                    let host = node;
                    while (host && host.tagName !== 'DETAILS') {
                        host = host.parentElement;
                    }
                    if (host) {
                        host.open = true;
                    }
                } else {
                    input.removeAttribute('aria-invalid');
                    input.removeAttribute('aria-describedby');
                }
            }
            return true;
        }

        function clearFieldErrors() {
            ['name', 'hint', 'subject', 'body', 'category_key', 'priority', 'sort_order', 'is_active'].forEach(function (field) {
                setFieldError(field, '');
            });
        }

        function applyServerFields(err) {
            const fields = (err && err.payload && err.payload.fields) || (err && err.fields) || null;
            if (!fields || typeof fields !== 'object') {
                return false;
            }
            let applied = false;
            const appliedFields = [];
            Object.keys(fields).forEach(function (field) {
                // Only count errors that actually landed in a slot —
                // unknown keys (e.g. "_") must not masquerade as applied.
                if (setFieldError(field, String(fields[field]))) {
                    applied = true;
                    appliedFields.push(field);
                }
            });
            if (applied) {
                // Move focus to the first invalid field (dialog order)
                // so keyboard/SR users land on the problem, not on a
                // generic status line below the fold.
                const order = ['name', 'body', 'hint', 'subject', 'category_key', 'priority', 'sort_order', 'is_active'];
                for (const field of order) {
                    if (appliedFields.indexOf(field) !== -1) {
                        const target = errorTargets[field] || inputs[field];
                        if (target && typeof target.focus === 'function') {
                            try {
                                target.focus();
                            } catch (e) {}
                        }
                        break;
                    }
                }
            }
            return applied;
        }

        function refreshEmptyState() {
            const count = listEl.querySelectorAll('li.tc-request-template-row').length;
            listEl.hidden = count === 0;
            if (emptyEl) {
                emptyEl.hidden = count > 0;
            }
        }

        function collectPayload() {
            return {
                name: inputs.name ? inputs.name.value : '',
                hint: inputs.hint ? inputs.hint.value : '',
                subject: inputs.subject ? inputs.subject.value : '',
                body: inputs.body ? inputs.body.value : '',
                category_key: inputs.category_key ? inputs.category_key.value : '',
                priority: inputs.priority ? inputs.priority.value : '',
                sort_order: inputs.sort_order ? inputs.sort_order.value : '0',
                is_active: inputs.is_active ? inputs.is_active.checked : true,
            };
        }

        function ensureStaleOption(selectEl, key) {
            if (!selectEl || !key || !selectEl.options) {
                return;
            }
            const exists = Array.from(selectEl.options).some(function (option) {
                return String(option.value) === String(key);
            });
            if (!exists && typeof document.createElement === 'function') {
                const option = document.createElement('option');
                option.value = String(key);
                option.textContent = String(key);
                option.setAttribute('data-tc-stale-option', '1');
                selectEl.appendChild(option);
            }
        }

        function removeStaleOptions(selectEl) {
            if (!selectEl || !selectEl.options) {
                return;
            }
            Array.from(selectEl.options).forEach(function (option) {
                if (option.getAttribute && option.getAttribute('data-tc-stale-option') === '1' && typeof option.remove === 'function') {
                    option.remove();
                }
            });
        }

        function syncComboboxes() {
            [categoryCombobox, priorityCombobox].forEach(function (combobox) {
                try {
                    if (combobox && typeof combobox.syncFromSelect === 'function') {
                        combobox.syncFromSelect();
                    }
                } catch (e) {}
            });
        }

        function attachSelectCombobox(rootId, searchId, resultsId, statusId, selectEl) {
            const searchEl = document.getElementById(searchId);
            const resultsEl = document.getElementById(resultsId);
            if (!searchEl || !resultsEl || !selectEl || selectEl.tagName !== 'SELECT') {
                return null;
            }
            if (!window.TicketCheckSelectCombobox || typeof window.TicketCheckSelectCombobox.attach !== 'function') {
                return null;
            }
            const statusEl = statusId ? document.getElementById(statusId) : null;
            return window.TicketCheckSelectCombobox.attach({
                root: document.getElementById(rootId) || searchEl.parentElement || undefined,
                input: searchEl,
                select: selectEl,
                results: resultsEl,
                status: statusEl || undefined,
                allowClear: true,
                clearValue: '',
                getOptions: function () {
                    return Promise.resolve(Array.from(selectEl.options || []).map(function (option) {
                        return { value: option.value, label: option.textContent || option.value };
                    }));
                },
            });
        }

        categoryCombobox = attachSelectCombobox(
            'tc-template-category-combobox',
            'tc-template-category-search',
            'tc-template-category-results',
            'tc-template-category-status',
            inputs.category_key
        );
        priorityCombobox = attachSelectCombobox(
            'tc-template-priority-combobox',
            'tc-template-priority-search',
            'tc-template-priority-results',
            'tc-template-priority-status',
            inputs.priority
        );

        function fillForm(tpl) {
            inputs.id.value = tpl ? String(tpl.id || '') : '';
            inputs.name.value = tpl ? String(tpl.name || '') : '';
            inputs.hint.value = tpl && tpl.hint ? String(tpl.hint) : '';
            inputs.subject.value = tpl && tpl.subject ? String(tpl.subject) : '';
            inputs.body.value = tpl && tpl.body ? String(tpl.body) : '';
            removeStaleOptions(inputs.category_key);
            if (tpl && tpl.category_key) {
                // Category deleted from the registry since authoring:
                // keep the stored key selectable instead of silently
                // clearing it on the next save.
                ensureStaleOption(inputs.category_key, String(tpl.category_key));
            }
            inputs.category_key.value = tpl && tpl.category_key ? String(tpl.category_key) : '';
            inputs.priority.value = tpl && tpl.priority ? String(tpl.priority) : '';
            inputs.sort_order.value = tpl ? String(tpl.sort_order ?? 0) : '0';
            inputs.is_active.checked = tpl ? tpl.is_active !== false : true;
            if (dialogTitle) {
                dialogTitle.textContent = tpl
                    ? tSafe('request_template_edit', 'Edit request template')
                    : tSafe('request_template_add', 'Add template');
            }
            syncComboboxes();
        }

        function openDialog(tpl) {
            clearFieldErrors();
            setStatus('', false);
            fillForm(tpl || null);
            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            }
            if (inputs.name) {
                inputs.name.focus();
            }
        }

        function closeDialog() {
            if (typeof dialog.close === 'function') {
                dialog.close();
            }
        }

        function findRow(id) {
            let found = null;
            listEl.querySelectorAll('li.tc-request-template-row').forEach(function (row) {
                if (row.getAttribute('data-template-id') === String(id)) {
                    found = row;
                }
            });
            return found;
        }

        function accountLocale() {
            try {
                const lang = document.documentElement ? document.documentElement.lang : '';
                if (lang) {
                    return lang;
                }
                if (window.OC && typeof window.OC.getLocale === 'function') {
                    return window.OC.getLocale() || undefined;
                }
            } catch (e) {
                return undefined;
            }
            return undefined;
        }

        function formatUpdatedAt(iso) {
            if (!iso) {
                return '';
            }
            const date = new Date(String(iso));
            if (Number.isNaN(date.getTime())) {
                return '';
            }
            try {
                // Lens 5 F3: honour the Nextcloud account locale, not the
                // browser default (app precedent: check-dates.js uses
                // OC.getLocale(), kb-comments.js uses document lang).
                // On failure hide the line instead of leaking raw ISO.
                return new Intl.DateTimeFormat(accountLocale(), { dateStyle: 'medium' }).format(date);
            } catch (e) {
                return '';
            }
        }

        function fillRowText(text, tpl) {
            while (text.firstChild) {
                text.removeChild(text.firstChild);
            }
            const topline = el('div', 'helpdesk-member-topline');
            topline.appendChild(el('span', 'helpdesk-member-name', tpl.name || ''));
            if (!tpl.is_active) {
                topline.appendChild(el('span', 'tc-badge tc-badge--warning', tSafe('request_template_inactive', 'Inactive')));
            }
            text.appendChild(topline);
            if (tpl.hint) {
                const hintEl = el('div', 'helpdesk-member-email', tpl.hint);
                // The hint line truncates visually — keep the full text
                // reachable via title instead of silently cutting it.
                hintEl.title = String(tpl.hint);
                text.appendChild(hintEl);
            }
            const updatedLabel = formatUpdatedAt(tpl.updated_at);
            if (updatedLabel) {
                const updatedText = tSafe('request_template_last_updated', 'Last updated: {date}', { date: updatedLabel });
                const updatedEl = el(
                    'div',
                    'helpdesk-member-email helpdesk-text-muted',
                    updatedText
                );
                // Lens 5 F6: the line ellipsizes at 260px (DE dates are
                // long) — keep the full string reachable via title,
                // parity with the hint line above.
                updatedEl.title = updatedText;
                text.appendChild(updatedEl);
            }
        }

        function buildRow(tpl) {
            const li = el('li', 'helpdesk-member-card helpdesk-project-detail-member-card tc-request-template-row');
            li.setAttribute('data-template-id', String(tpl.id));
            li.setAttribute('data-template-name', String(tpl.name || ''));
            li.setAttribute('data-sort-order', String(tpl.sort_order ?? 0));

            const info = el('div', 'helpdesk-member-card__info');
            const text = el('div', 'helpdesk-member-text');
            fillRowText(text, tpl);
            info.appendChild(text);
            li.appendChild(info);

            const actions = el('div', 'helpdesk-member-actions');
            const toggleLabel = el('label', 'helpdesk-form-checkbox');
            const toggle = document.createElement('input');
            toggle.type = 'checkbox';
            toggle.checked = Boolean(tpl.is_active);
            toggle.setAttribute('data-tc-template-active-toggle', '');
            toggle.setAttribute('data-template-id', String(tpl.id));
            toggleLabel.appendChild(toggle);
            toggleLabel.appendChild(el('span', '', tSafe('request_template_active', 'Active')));
            actions.appendChild(toggleLabel);

            const editBtn = el('button', 'helpdesk-btn helpdesk-btn--sm', tSafe('edit', 'Edit'));
            editBtn.type = 'button';
            editBtn.setAttribute('data-tc-template-edit', '');
            editBtn.setAttribute('data-template-id', String(tpl.id));
            actions.appendChild(editBtn);

            const deleteBtn = el('button', 'helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon', '');
            deleteBtn.type = 'button';
            deleteBtn.setAttribute('data-tc-template-delete', '');
            deleteBtn.setAttribute('data-template-id', String(tpl.id));
            const deleteIcon = el('span', '');
            deleteIcon.setAttribute('data-lucide', 'x');
            deleteBtn.appendChild(deleteIcon);
            if (window.TicketCheckIcons && typeof window.TicketCheckIcons.hydrate === 'function') {
                window.TicketCheckIcons.hydrate(deleteBtn);
            } else {
                deleteIcon.textContent = '×';
            }
            actions.appendChild(deleteBtn);

            li.appendChild(actions);
            applyRowLabels(li, tpl);
            bindRow(li);
            return li;
        }

        // Row controls announce their template name (AT users must not
        // re-read row context at every stop in a 25-row list).
        function applyRowLabels(row, tpl) {
            const name = String(tpl.name || '');
            const toggle = row.querySelector('[data-tc-template-active-toggle]');
            if (toggle) {
                toggle.setAttribute('aria-label', tSafe('request_template_active_for', 'Active for {name}', { name: name }));
            }
            const editBtn = row.querySelector('[data-tc-template-edit]');
            if (editBtn) {
                editBtn.setAttribute('aria-label', tSafe('request_template_edit_for', 'Edit {name}', { name: name }));
            }
            const deleteBtn = row.querySelector('[data-tc-template-delete]');
            if (deleteBtn) {
                deleteBtn.setAttribute('aria-label', tSafe('request_template_delete_for', 'Delete template {name}', { name: name }));
            }
        }

        function sortRows() {
            const rows = Array.from(listEl.querySelectorAll('li.tc-request-template-row'));
            const locale = accountLocale();
            rows.sort(function (a, b) {
                const byOrder = (parseInt(a.getAttribute('data-sort-order') || '0', 10) || 0)
                    - (parseInt(b.getAttribute('data-sort-order') || '0', 10) || 0);
                if (byOrder !== 0) {
                    return byOrder;
                }
                return String(a.getAttribute('data-template-name') || '')
                    .localeCompare(String(b.getAttribute('data-template-name') || ''), locale);
            });
            rows.forEach(function (row) {
                listEl.appendChild(row);
            });
        }

        function updateRowInPlace(row, tpl) {
            row.setAttribute('data-template-name', String(tpl.name || ''));
            row.setAttribute('data-sort-order', String(tpl.sort_order ?? row.getAttribute('data-sort-order') ?? 0));
            // Rebuild only the text block — the actions (incl. the
            // focused toggle) keep their nodes, so focus survives.
            const text = row.querySelector('.helpdesk-member-text');
            if (text) {
                fillRowText(text, tpl);
            }
            const toggle = row.querySelector('[data-tc-template-active-toggle]');
            if (toggle) {
                toggle.checked = Boolean(tpl.is_active);
            }
            applyRowLabels(row, tpl);
            sortRows();
        }

        function upsertRow(tpl) {
            const existing = findRow(tpl.id);
            if (existing) {
                updateRowInPlace(existing, tpl);
            } else {
                listEl.appendChild(buildRow(tpl));
                sortRows();
            }
            refreshEmptyState();
        }

        function renderTemplates(templates) {
            while (listEl.firstChild) {
                listEl.removeChild(listEl.firstChild);
            }
            (templates || []).forEach(function (tpl) {
                listEl.appendChild(buildRow(tpl));
            });
            sortRows();
            refreshEmptyState();
        }

        function refreshTemplates() {
            return fetchTemplates().then(function (templates) {
                renderTemplates(templates);
            });
        }

        function fetchTemplates() {
            return apiRequest('get', baseUrl(projectId)).then(function (data) {
                return (data && data.templates) || [];
            });
        }

        function bindRow(row) {
            const id = row.getAttribute('data-template-id');
            const editBtn = row.querySelector('[data-tc-template-edit]');
            const deleteBtn = row.querySelector('[data-tc-template-delete]');
            const toggle = row.querySelector('[data-tc-template-active-toggle]');
            const controls = [editBtn, deleteBtn, toggle].filter(Boolean);

            function setControlsDisabled(disabled) {
                controls.forEach(function (control) {
                    control.disabled = disabled;
                });
            }

            if (editBtn) {
                editBtn.addEventListener('click', function () {
                    // Never open the editor over the delete confirm.
                    if ((deleteDialog && deleteDialog.open) || submitting || deleting) {
                        return;
                    }
                    const generation = ++editGeneration;
                    setControlsDisabled(true);
                    fetchTemplates()
                        .then(function (templates) {
                            if (generation !== editGeneration || (deleteDialog && deleteDialog.open)) {
                                return;
                            }
                            const tpl = templates.find(function (t) { return String(t.id) === String(id); });
                            if (!tpl) {
                                // Deleted elsewhere — refresh the list,
                                // never open a blank dialog for a ghost.
                                announce(tSafe('request_template_gone', 'This template was already deleted. The list has been refreshed.'), 'error');
                                refreshTemplates().catch(function () {});
                                return;
                            }
                            openDialog(tpl);
                        })
                        .catch(function (err) {
                            if (generation !== editGeneration) {
                                return;
                            }
                            announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .finally(function () {
                            setControlsDisabled(false);
                            restoreFocusTo(editBtn);
                        });
                });
            }

            if (deleteBtn) {
                deleteBtn.addEventListener('click', function () {
                    // Invalidate any in-flight edit fetch for this row.
                    editGeneration++;
                    pendingDeleteId = id;
                    pendingDeleteButton = deleteBtn;
                    const desc = document.getElementById('tc-request-template-delete-desc');
                    if (desc) {
                        desc.textContent = tSafe(
                            'request_template_delete_confirm',
                            'Delete template {name}? Requesters will no longer see it.',
                            { name: row.getAttribute('data-template-name') || '' }
                        );
                    }
                    if (deleteDialog && typeof deleteDialog.showModal === 'function') {
                        deleteDialog.showModal();
                    }
                });
            }

            if (toggle) {
                toggle.addEventListener('change', function () {
                    if (toggle.disabled) {
                        return;
                    }
                    const next = toggle.checked;
                    setControlsDisabled(true);
                    apiRequest('put', baseUrl(projectId) + '/' + encodeURIComponent(id), { is_active: next })
                        .then(function (data) {
                            if (data && data.success && data.template) {
                                upsertRow(data.template);
                                announce(tSafe('request_template_saved', 'Request template saved'), 'success');
                                return;
                            }
                            toggle.checked = !next;
                            announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .catch(function (err) {
                            toggle.checked = !next;
                            announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .finally(function () {
                            setControlsDisabled(false);
                            restoreFocusTo(toggle);
                        });
                });
            }
        }

        if (listEl) {
            listEl.querySelectorAll('li.tc-request-template-row').forEach(bindRow);
        }

        // Header Add button and the empty-state CTA share the same opener.
        card.querySelectorAll('[data-tc-template-add]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                editGeneration++;
                openDialog(null);
            });
        });

        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () {
                if (submitting) {
                    return;
                }
                closeDialog();
            });
        }

        function cancelDeleteDialog() {
            pendingDeleteId = null;
            if (deleteDialog && typeof deleteDialog.close === 'function') {
                deleteDialog.close();
            }
            // Lens 3+4 SF-10: explicit focus restore to the opener
            // (harmless alongside the native dialog return; covers
            // environments where return-to-opener does not fire).
            if (pendingDeleteButton && typeof pendingDeleteButton.focus === 'function') {
                pendingDeleteButton.focus();
            }
            pendingDeleteButton = null;
        }

        // NC notifications can preventDefault() the global Escape keydown,
        // suppressing the native dialog cancel event. Close explicitly at
        // dialog level; busy requests still stay open so their outcome is
        // visible (same invariant as the native cancel handlers below).
        dialog.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            if (!submitting) {
                closeDialog();
            }
        });
        if (deleteDialog && typeof deleteDialog.addEventListener === 'function') {
            deleteDialog.addEventListener('keydown', function (event) {
                if (event.key !== 'Escape') {
                    return;
                }
                event.preventDefault();
                if (!deleting) {
                    cancelDeleteDialog();
                }
            });
        }

        // Esc (native dialog cancel) must not close a dialog mid-request:
        // the outcome would land in a closed dialog (invisible errors)
        // or announce a save the user believes they aborted.
        dialog.addEventListener('cancel', function (event) {
            if (submitting) {
                event.preventDefault();
            }
        });
        if (deleteDialog && typeof deleteDialog.addEventListener === 'function') {
            deleteDialog.addEventListener('cancel', function (event) {
                if (deleting) {
                    event.preventDefault();
                }
            });
        }

        const deleteCancel = document.getElementById('tc-template-delete-cancel');
        const deleteConfirm = document.getElementById('tc-template-delete-confirm');
        if (deleteCancel) {
            deleteCancel.addEventListener('click', function () {
                if (deleting) {
                    return;
                }
                cancelDeleteDialog();
            });
        }
        if (deleteConfirm) {
            deleteConfirm.addEventListener('click', function () {
                if (!pendingDeleteId || deleting) {
                    return;
                }
                const id = pendingDeleteId;
                deleting = true;
                deleteConfirm.disabled = true;
                if (deleteCancel) {
                    deleteCancel.disabled = true;
                }
                apiRequest('delete', baseUrl(projectId) + '/' + encodeURIComponent(id))
                    .then(function (data) {
                        if (data && data.success) {
                            const row = findRow(id);
                            if (row) {
                                row.remove();
                            }
                            refreshEmptyState();
                            announce(tSafe('request_template_deleted', 'Request template deleted'), 'success');
                            if (deleteDialog && typeof deleteDialog.close === 'function') {
                                deleteDialog.close();
                            }
                            pendingDeleteId = null;
                            pendingDeleteButton = null;
                            // The row (native focus-return target) is gone;
                            // land focus on the Add button instead of body.
                            if (addBtn && typeof addBtn.focus === 'function') {
                                try {
                                    addBtn.focus();
                                } catch (e) {}
                            }
                            return;
                        }
                        announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    })
                    .catch(function (err) {
                        announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    })
                    .finally(function () {
                        deleting = false;
                        deleteConfirm.disabled = false;
                        if (deleteCancel) {
                            deleteCancel.disabled = false;
                        }
                    });
            });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (submitting) {
                return;
            }
            clearFieldErrors();
            setStatus('', false);
            submitting = true;
            if (submitBtn) {
                submitBtn.disabled = true;
            }
            if (cancelBtn) {
                cancelBtn.disabled = true;
            }

            const editingId = inputs.id.value;
            const payload = collectPayload();
            const request = editingId
                ? apiRequest('put', baseUrl(projectId) + '/' + encodeURIComponent(editingId), payload)
                : apiRequest('post', baseUrl(projectId), payload);

            request
                .then(function (data) {
                    if (data && data.success && data.template) {
                        upsertRow(data.template);
                        closeDialog();
                        announce(tSafe('request_template_saved', 'Request template saved'), 'success');
                        return;
                    }
                    if (data && data.fields) {
                        applyServerFields({ payload: data });
                    }
                    setStatus((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), true);
                })
                .catch(function (err) {
                    const hadFields = applyServerFields(err);
                    if (!hadFields && api().markFields && err && err.payload && err.payload.fields) {
                        api().markFields(err.payload.fields);
                    }
                    setStatus((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), true);
                })
                .finally(function () {
                    submitting = false;
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                    if (cancelBtn) {
                        cancelBtn.disabled = false;
                    }
                    // On failure the dialog stays open and the disabled
                    // submit button held focus — return it. On success
                    // the dialog already closed (native focus return).
                    if (dialog.open) {
                        restoreFocusTo(submitBtn);
                    }
                });
        });
    });
})();
