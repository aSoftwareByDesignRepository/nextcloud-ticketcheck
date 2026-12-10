/**
 * Project detail — internal requester intake card
 * (spec: requester-intake-2026-12-09 FM-04).
 *
 * Additive to project-detail.js / project-groups.js: mode radios, intake
 * group link/unlink and the group-search combobox. Zero reloads; mutations
 * announce through TicketCheckMessaging and optimistic mode changes revert
 * on failure.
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
                text = text.replace(new RegExp('\\{' + paramKey + '\\}', 'g'), String(params[paramKey]));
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

    document.addEventListener('DOMContentLoaded', function () {
        const card = document.getElementById('project-intake-card');
        if (!card || !api()) {
            return;
        }
        const projectId = card.getAttribute('data-project-id');
        if (!projectId) {
            return;
        }
        const canManage = card.getAttribute('data-can-manage') === '1';
        const listEl = card.querySelector('[data-intake-links-list]');
        const emptyEl = card.querySelector('[data-intake-links-empty]');
        const warningEl = card.querySelector('[data-intake-warning]');

        function currentMode() {
            return card.getAttribute('data-intake-mode') || 'closed';
        }

        function setMode(mode) {
            card.setAttribute('data-intake-mode', mode);
            const input = card.querySelector('[data-intake-mode-input][value="' + mode + '"]');
            if (input) {
                input.checked = true;
            }
        }

        function hasVisibleLinks() {
            if (!listEl) {
                return false;
            }
            return Array.from(listEl.querySelectorAll('li.tc-project-intake-row')).some(function (row) {
                return row.getAttribute('data-missing') !== '1';
            });
        }

        function refreshWarning() {
            if (!warningEl) {
                return;
            }
            const showWarning = currentMode() === 'groups' && !hasVisibleLinks();
            warningEl.hidden = !showWarning;
        }

        function refreshEmptyState() {
            if (!listEl || !emptyEl) {
                return;
            }
            const count = listEl.querySelectorAll('li.tc-project-intake-row').length;
            listEl.hidden = count === 0;
            emptyEl.hidden = count > 0;
        }

        // ── mode radios ──────────────────────────────────────────────────

        let modePending = false;
        card.querySelectorAll('[data-intake-mode-input]').forEach(function (input) {
            input.addEventListener('change', function () {
                if (!canManage || !input.checked) {
                    return;
                }
                if (modePending) {
                    setMode(currentMode());
                    return;
                }
                const previous = currentMode();
                const next = input.value;
                if (next === previous) {
                    return;
                }
                modePending = true;
                input.setAttribute('aria-busy', 'true');
                card.querySelectorAll('[data-intake-mode-input]').forEach(function (radio) {
                    radio.disabled = true;
                });

                api().put('/apps/ticketcheck/api/projects/' + projectId + '/intake', { mode: next })
                    .then(function (data) {
                        if (data && data.success) {
                            setMode(next);
                            refreshWarning();
                            announce(tSafe('requester_intake_mode_updated', 'Requester intake updated'), 'success');
                            return;
                        }
                        setMode(previous);
                        refreshWarning();
                        announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    })
                    .catch(function (err) {
                        setMode(previous);
                        refreshWarning();
                        announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    })
                    .finally(function () {
                        modePending = false;
                        input.removeAttribute('aria-busy');
                        card.querySelectorAll('[data-intake-mode-input]').forEach(function (radio) {
                            radio.disabled = false;
                        });
                    });
            });
        });

        // ── rows + unlink ────────────────────────────────────────────────

        function bindRow(row) {
            const unlinkBtn = row.querySelector('[data-intake-unlink]');
            if (!unlinkBtn) {
                return;
            }
            unlinkBtn.addEventListener('click', async function () {
                const gid = row.getAttribute('data-group-id');
                if (!gid) {
                    return;
                }
                const displayName = row.getAttribute('data-display-name') || gid;
                const C = window.TicketCheckComponents;
                if (!C || typeof C.confirmDialog !== 'function') {
                    return;
                }
                const ok = await C.confirmDialog({
                    title: tSafe('requester_intake_unlink_group', 'Remove requester group'),
                    body: tSafe('requester_intake_unlink_confirm', 'Remove {group} from this project intake? Its members can no longer submit to this project.', { group: displayName }),
                    confirmLabel: tSafe('requester_intake_unlink_group', 'Remove requester group'),
                    danger: true,
                });
                if (!ok) {
                    return;
                }
                unlinkBtn.disabled = true;
                api().del('/apps/ticketcheck/api/projects/' + projectId + '/requester-groups/' + encodeURIComponent(gid))
                    .then(function (data) {
                        if (data && data.success) {
                            row.remove();
                            refreshEmptyState();
                            refreshWarning();
                            announce(tSafe('requester_intake_group_unlinked', 'Requester group removed'), 'success');
                            return;
                        }
                        unlinkBtn.disabled = false;
                        announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    })
                    .catch(function (err) {
                        unlinkBtn.disabled = false;
                        announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                    });
            });
        }

        if (listEl) {
            listEl.querySelectorAll('li.tc-project-intake-row').forEach(bindRow);
        }

        function buildRow(link) {
            const gid = String(link.group_id || '');
            const displayName = String(link.display_name || gid);
            const memberCount = typeof link.member_count === 'number' ? link.member_count : null;

            const li = el('li', 'helpdesk-member-card helpdesk-project-detail-member-card tc-project-intake-row');
            li.setAttribute('data-group-id', gid);
            li.setAttribute('data-display-name', displayName);
            li.setAttribute('data-member-count', memberCount === null ? '' : String(memberCount));
            li.setAttribute('data-missing', link.missing ? '1' : '0');

            const info = el('div', 'helpdesk-member-card__info');
            const avatar = el('div', 'helpdesk-member-avatar', displayName.charAt(0).toUpperCase() || '?');
            avatar.setAttribute('aria-hidden', 'true');
            const text = el('div', 'helpdesk-member-text');
            const topline = el('div', 'helpdesk-member-topline');
            topline.appendChild(el('span', 'helpdesk-member-name', displayName));
            if (link.missing) {
                topline.appendChild(el('span', 'tc-badge tc-badge--warning tc-group-stale-badge', tSafe('group_not_found', 'Group not found')));
            }
            text.appendChild(topline);
            text.appendChild(el('div', 'helpdesk-member-email',
                memberCount === null ? gid : tSafe('group_member_count', '{count} members', { count: String(memberCount) })));
            info.appendChild(avatar);
            info.appendChild(text);
            li.appendChild(info);

            if (canManage) {
                const actions = el('div', 'helpdesk-member-actions');
                const btn = el('button', 'helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon');
                btn.type = 'button';
                btn.setAttribute('data-intake-unlink', '');
                btn.setAttribute('data-group-id', gid);
                btn.setAttribute('aria-label', tSafe('requester_intake_unlink_group', 'Remove requester group'));
                btn.textContent = '×';
                actions.appendChild(btn);
                li.appendChild(actions);
            }
            return li;
        }

        function appendRow(link) {
            if (!listEl) {
                return;
            }
            const gid = String(link.group_id || '');
            let existing = null;
            listEl.querySelectorAll('li.tc-project-intake-row').forEach(function (row) {
                if (row.getAttribute('data-group-id') === gid) {
                    existing = row;
                }
            });
            const row = buildRow(link);
            if (existing) {
                existing.replaceWith(row);
            } else {
                listEl.appendChild(row);
            }
            bindRow(row);
            listEl.hidden = false;
            if (emptyEl) {
                emptyEl.hidden = true;
            }
            refreshWarning();
        }

        // ── link dialog ──────────────────────────────────────────────────

        const dialog = document.getElementById('intake-group-dialog');
        const linkBtn = document.getElementById('intake-link-group-btn');
        if (!dialog || !linkBtn) {
            return;
        }
        const form = document.getElementById('intake-group-form');
        const searchInput = document.getElementById('intake-group-search');
        const hiddenId = document.getElementById('intake-group-id');
        const resultsEl = document.getElementById('intake-group-search-results');
        const statusEl = document.getElementById('intake-group-search-status');
        const formStatus = document.getElementById('intake-group-form-status');
        const submitBtn = document.getElementById('intake-group-submit');
        const cancelBtn = document.getElementById('intake-group-cancel');
        const groupIdError = dialog.querySelector('[data-intake-field-error="group_id"]');

        let selectedGroup = null;
        let debounceTimer = null;
        let abortController = null;
        let activeIndex = -1;
        let resultItems = [];
        let submitting = false;

        function setFieldError(node, message) {
            if (!node) {
                return;
            }
            node.textContent = message || '';
            node.hidden = !message;
            if (searchInput) {
                if (message) {
                    searchInput.setAttribute('aria-invalid', 'true');
                } else {
                    searchInput.removeAttribute('aria-invalid');
                }
            }
        }

        function setStatus(node, message, isError) {
            if (!node) {
                return;
            }
            node.textContent = message || '';
            node.hidden = !message;
            node.classList.toggle('tc-select-combobox__status--error', Boolean(isError));
        }

        function clearSelection() {
            selectedGroup = null;
            hiddenId.value = '';
            submitBtn.disabled = true;
        }

        function closeResults() {
            resultsEl.hidden = true;
            resultsEl.replaceChildren();
            resultItems = [];
            activeIndex = -1;
            searchInput.setAttribute('aria-expanded', 'false');
            searchInput.removeAttribute('aria-activedescendant');
        }

        function selectGroup(group) {
            selectedGroup = group;
            hiddenId.value = group.id;
            searchInput.value = group.displayName || group.id;
            closeResults();
            setFieldError(groupIdError, '');
            submitBtn.disabled = false;
        }

        function renderResults(groups) {
            resultsEl.replaceChildren();
            resultItems = [];
            activeIndex = -1;
            const available = (groups || []).filter(function (g) {
                return g && g.id;
            });
            if (!available.length) {
                closeResults();
                if (searchInput.value.trim().length >= 1) {
                    setStatus(statusEl, tSafe('no_matching_groups', 'No matching groups found.'), false);
                }
                return;
            }
            available.forEach(function (group, index) {
                const btn = el('button', 'tc-select-combobox__option');
                btn.type = 'button';
                btn.setAttribute('role', 'option');
                btn.id = 'intake-group-opt-' + index;

                btn.appendChild(el('span', 'tc-select-combobox__option-label', group.displayName || group.id));
                const hintBits = [];
                if (group.displayName && group.displayName !== group.id) {
                    hintBits.push(group.id);
                }
                if (typeof group.member_count === 'number') {
                    hintBits.push(tSafe('group_member_count', '{count} members', { count: String(group.member_count) }));
                }
                if (hintBits.length) {
                    btn.appendChild(el('span', 'tc-select-combobox__option-hint', hintBits.join(' · ')));
                }

                btn.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                });
                btn.addEventListener('pointerdown', function (event) {
                    if (event.button !== 0) {
                        return;
                    }
                    event.preventDefault();
                    event.stopPropagation();
                    selectGroup(group);
                });
                resultsEl.appendChild(btn);
                resultItems.push(btn);
            });
            resultsEl.hidden = false;
            searchInput.setAttribute('aria-expanded', 'true');
            setStatus(statusEl, tSafe('groups_found_count', '{count} groups found', { count: String(available.length) }), false);
        }

        function runSearch() {
            const q = searchInput.value.trim();
            if (q.length >= 1 && q.length < 2) {
                if (abortController) {
                    abortController.abort();
                    abortController = null;
                }
                closeResults();
                setStatus(statusEl, tSafe('group_search_min_chars', 'Type at least 2 characters to search.'), false);
                return;
            }
            if (q.length < 1) {
                if (abortController) {
                    abortController.abort();
                    abortController = null;
                }
                closeResults();
                setStatus(statusEl, '');
                return;
            }
            if (abortController) {
                abortController.abort();
            }
            abortController = typeof AbortController !== 'undefined' ? new AbortController() : null;
            setStatus(statusEl, tSafe('loading', 'Loading…'), false);

            api().get(
                '/apps/ticketcheck/api/projects/' + projectId + '/groups/search',
                { q: q },
                abortController ? { signal: abortController.signal } : undefined
            )
                .then(function (data) {
                    if (!data || !data.success) {
                        throw new Error((data && data.error) || tSafe('an_error_occurred', 'An error occurred'));
                    }
                    renderResults(data.groups || []);
                })
                .catch(function (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    closeResults();
                    setStatus(statusEl, (err && err.message) || tSafe('an_error_occurred', 'An error occurred'), true);
                });
        }

        searchInput.addEventListener('input', function () {
            clearSelection();
            window.clearTimeout(debounceTimer);
            debounceTimer = window.setTimeout(runSearch, 250);
        });

        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeResults();
                setStatus(statusEl, '');
                return;
            }
            if (event.key === 'ArrowDown' && resultItems.length) {
                event.preventDefault();
                activeIndex = Math.min(activeIndex + 1, resultItems.length - 1);
                resultItems.forEach(function (btn, i) {
                    btn.setAttribute('aria-selected', i === activeIndex ? 'true' : 'false');
                });
                searchInput.setAttribute('aria-activedescendant', resultItems[activeIndex].id);
                resultItems[activeIndex].scrollIntoView({ block: 'nearest' });
                return;
            }
            if (event.key === 'ArrowUp' && resultItems.length) {
                event.preventDefault();
                activeIndex = Math.max(activeIndex - 1, 0);
                resultItems.forEach(function (btn, i) {
                    btn.setAttribute('aria-selected', i === activeIndex ? 'true' : 'false');
                });
                searchInput.setAttribute('aria-activedescendant', resultItems[activeIndex].id);
                resultItems[activeIndex].scrollIntoView({ block: 'nearest' });
                return;
            }
            if (event.key === 'Enter' && resultItems.length && !resultsEl.hidden) {
                event.preventDefault();
                const pick = activeIndex >= 0 && resultItems[activeIndex] ? resultItems[activeIndex] : resultItems[0];
                pick.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, cancelable: true, button: 0 }));
            }
        });

        document.addEventListener('pointerdown', function (event) {
            if ((!dialog.contains(event.target) || (event.target !== searchInput && !resultsEl.contains(event.target))) && dialog.open) {
                closeResults();
            }
        }, true);

        linkBtn.addEventListener('click', function () {
            form.reset();
            clearSelection();
            setFieldError(groupIdError, '');
            setStatus(statusEl, '');
            setStatus(formStatus, '');
            closeResults();
            dialog.showModal();
            searchInput.focus();
        });

        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () {
                dialog.close();
            });
        }
        dialog.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                dialog.close();
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (submitting) {
                return;
            }
            const gid = (hiddenId.value || '').trim();
            if (!gid || !selectedGroup) {
                setFieldError(groupIdError, tSafe('select_a_group', 'Select a group'));
                return;
            }
            submitting = true;
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            setStatus(formStatus, tSafe('loading', 'Loading…'));

            api().post('/apps/ticketcheck/api/projects/' + projectId + '/requester-groups', { group_id: gid })
                .then(function (data) {
                    if (data && data.success && data.link) {
                        const link = Object.assign({}, data.link);
                        if (typeof link.display_name !== 'string' || link.display_name === '') {
                            link.display_name = selectedGroup.displayName || link.group_id;
                        }
                        if (typeof link.member_count !== 'number') {
                            link.member_count = typeof selectedGroup.member_count === 'number' ? selectedGroup.member_count : null;
                        }
                        appendRow(link);
                        dialog.close();
                        announce(tSafe('requester_intake_group_linked', 'Requester group added'), 'success');
                        return;
                    }
                    const fields = (data && data.fields) || {};
                    if (fields.group_id) {
                        setFieldError(groupIdError, String(fields.group_id));
                    }
                    setStatus(formStatus, (data && data.error) || tSafe('an_error_occurred', 'An error occurred'), true);
                })
                .catch(function (err) {
                    setStatus(formStatus, (err && err.message) || tSafe('an_error_occurred', 'An error occurred'), true);
                })
                .finally(function () {
                    submitting = false;
                    submitBtn.removeAttribute('aria-busy');
                    submitBtn.disabled = !hiddenId.value;
                });
        });
    });
})();
