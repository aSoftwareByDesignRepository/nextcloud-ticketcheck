(function () {
    'use strict';

    function t(key, fallback, vars) {
        if (window.t) return window.t('ticketcheck', key, vars || {});
        return fallback || key;
    }
    function esc(s) { return String(s ?? '').replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
    function notifyError(message) {
        const text = String(message || t('an_error_occurred', 'An error occurred'));
        if (window.TicketCheckMessaging && typeof window.TicketCheckMessaging.announce === 'function') {
            window.TicketCheckMessaging.announce(text, 'error');
        }
    }
    async function api(url, options) {
        const res = await fetch(url, Object.assign({
            headers: Object.assign({ 'requesttoken': OC.requestToken, 'OCS-APIREQUEST': 'true', 'Content-Type': 'application/json', 'Accept': 'application/json' }, (options && options.headers) || {}),
            credentials: 'same-origin',
        }, options || {}));
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            const err = new Error(data.error || data.message || ('HTTP ' + res.status));
            err.data = data; err.status = res.status; throw err;
        }
        return data;
    }
    function url(path) { return OC.generateUrl('/apps/ticketcheck' + path); }

    function components() {
        return window.TicketCheckComponents || null;
    }

    function confirmAction(body) {
        const C = components();
        if (!C || typeof C.confirmAction !== 'function') return Promise.resolve(false);
        return C.confirmAction(body, {
            title: t('confirm_delete', 'Delete?'),
            confirmLabel: t('delete', 'Delete'),
            danger: true,
        });
    }

    function chooseReplacementStatus(excludedKey) {
        const C = components();
        if (!C || typeof C.openModal !== 'function') return Promise.resolve(null);
        return new Promise(function (resolve) {
            const options = Array.from(document.querySelectorAll('#tc-status-list li[data-key]'))
                .filter(function (li) { return li.getAttribute('data-key') !== excludedKey; })
                .map(function (li) {
                    return {
                        key: li.getAttribute('data-key'),
                        label: (li.querySelector('.tc-category-item__label') || {}).textContent || li.getAttribute('data-key'),
                    };
                })
                .filter(function (row) { return row.key && row.key !== excludedKey; });
            if (!options.length) {
                resolve(null);
                return;
            }
            let select = null;
            C.openModal({
                title: t('status_reassign_title', 'Move tickets before deleting'),
                primaryLabel: t('delete', 'Delete'),
                cancelLabel: t('cancel', 'Cancel'),
                danger: true,
                resolve: function (result) { resolve(result === true && select ? select.value : null); },
                onCancel: function () { resolve(null); },
                render: function () {
                    const wrap = C.createElement('div', { class: 'tc-status-reassign' });
                    wrap.appendChild(C.createElement('p', {
                        text: t('status_reassign_prompt', 'Choose the status that existing tickets should receive.'),
                    }));
                    select = C.createElement('select', {
                        class: 'helpdesk-input',
                        attrs: { 'aria-label': t('status_reassign_prompt', 'Choose the status that existing tickets should receive.') },
                    });
                    options.forEach(function (row) {
                        const opt = document.createElement('option');
                        opt.value = row.key;
                        opt.textContent = row.label + ' (' + row.key + ')';
                        select.appendChild(opt);
                    });
                    wrap.appendChild(select);
                    return wrap;
                },
                onSubmit: function () { return true; },
            });
        });
    }

    function renderRow(status) {
        const li = document.createElement('li');
        li.className = 'settings-kb-category-item tc-category-item tc-status-item';
        li.dataset.key = status.key;
        li.dataset.state = status.stateClass;
        li.dataset.builtin = status.builtin ? '1' : '0';
        const actions = status.builtin
            ? `<span class="helpdesk-text-muted">${esc(t('builtin_status','Builtin status'))}</span>`
            : `<button type="button" class="helpdesk-btn helpdesk-btn--secondary helpdesk-btn--sm" data-status-toggle="${esc(status.key)}">${esc(status.enabled ? t('disable','Disable') : t('enable','Enable'))}</button>
               <button type="button" class="helpdesk-btn helpdesk-btn--danger helpdesk-btn--sm" data-status-delete="${esc(status.key)}">${esc(t('delete','Delete'))}</button>`;
        li.innerHTML = `
            <div class="tc-category-item__main">
                <span class="tc-category-item__label">${esc(status.label || status.key)}</span>
                <code class="tc-category-item__key">${esc(status.key)}</code>
                <span class="helpdesk-badge">${esc(status.stateClass)}</span>
                ${status.enabled ? '' : `<span class="helpdesk-badge helpdesk-badge--secondary">${esc(t('disabled','Disabled'))}</span>`}
                <span class="helpdesk-text-muted">${esc(String(status.ticketCount || 0))} ${esc(t('tickets','tickets'))}</span>
            </div>
            <div class="tc-status-item__actions">${actions}</div>`;
        return li;
    }

    async function refresh() {
        const list = document.getElementById('tc-status-list');
        if (!list) return;
        const data = await api(url('/api/settings/ticket-statuses'));
        const rows = Array.isArray(data) ? data : (data.statuses || []);
        list.textContent = '';
        rows.forEach((row) => list.appendChild(renderRow(row)));
    }

    document.addEventListener('DOMContentLoaded', function () {
        const addBtn = document.getElementById('tc-add-status-btn');
        const labelInput = document.getElementById('tc-new-status-label');
        const stateInput = document.getElementById('tc-new-status-state');
        const list = document.getElementById('tc-status-list');
        const exportBtn = document.getElementById('tc-status-export-btn');
        const importBtn = document.getElementById('tc-status-import-btn');
        const importFile = document.getElementById('tc-status-import-file');
        if (!list) return;

        if (addBtn) addBtn.addEventListener('click', async function () {
            const label = (labelInput.value || '').trim();
            if (!label) return;
            addBtn.disabled = true;
            try {
                const locale = (OC.getLanguage && OC.getLanguage()) || 'en';
                const labels = {}; labels[locale] = label;
                await api(url('/api/settings/ticket-statuses'), { method: 'POST', body: JSON.stringify({ labels: labels, stateClass: stateInput.value || 'open' }) });
                labelInput.value = '';
                await refresh();
            } catch (e) { notifyError((e && e.message) || t('an_error_occurred','An error occurred')); }
            finally { addBtn.disabled = false; }
        });

        list.addEventListener('click', async function (e) {
            const toggle = e.target.closest('[data-status-toggle]');
            const del = e.target.closest('[data-status-delete]');
            try {
                if (toggle) {
                    const key = toggle.getAttribute('data-status-toggle');
                    const li = toggle.closest('li');
                    const enabled = li ? !li.querySelector('.helpdesk-badge--secondary') : true;
                    await api(url('/api/settings/ticket-statuses/' + encodeURIComponent(key)), { method: 'PUT', body: JSON.stringify({ enabled: !enabled }) });
                    await refresh();
                }
                if (del) {
                    const key = del.getAttribute('data-status-delete');
                    let reassignTo = '';
                    const countText = del.closest('li')?.querySelector('.helpdesk-text-muted')?.textContent || '';
                    if (/[1-9]/.test(countText)) {
                        reassignTo = await chooseReplacementStatus(key) || '';
                        if (!reassignTo) return;
                    } else if (!(await confirmAction(t('confirm_delete', 'Delete?')))) {
                        return;
                    }
                    const q = reassignTo ? ('?reassign_to=' + encodeURIComponent(reassignTo)) : '';
                    await api(url('/api/settings/ticket-statuses/' + encodeURIComponent(key) + q), { method: 'DELETE' });
                    await refresh();
                }
            } catch (err) { notifyError((err && err.message) || t('an_error_occurred','An error occurred')); }
        });

        if (exportBtn) exportBtn.addEventListener('click', async function () {
            const data = await api(url('/api/settings/ticket-statuses/export'));
            const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'ticketcheck-statuses.json';
            a.click();
            URL.revokeObjectURL(a.href);
        });
        if (importBtn && importFile) {
            importBtn.addEventListener('click', function () { importFile.click(); });
            importFile.addEventListener('change', async function () {
                const file = importFile.files && importFile.files[0];
                if (!file) return;
                try {
                    const payload = JSON.parse(await file.text());
                    await api(url('/api/settings/ticket-statuses/import'), { method: 'POST', body: JSON.stringify({ payload: payload }) });
                    await refresh();
                } catch (err) { notifyError((err && err.message) || t('an_error_occurred','An error occurred')); }
                importFile.value = '';
            });
        }
    });
})();
