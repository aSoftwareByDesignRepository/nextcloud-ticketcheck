/**
 * Project detail — linked groups card (spec: project-group-membership).
 *
 * Additive to project-detail.js: link/unlink/role-change flows for
 * hd_proj_groups, the group-search combobox in the link dialog, and live
 * effective-roster refresh (via pills + group-only rows) — zero reloads.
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

    /**
     * Native-dialog focus restore contract (mirrors ticket-detail.js):
     * a rebuilt/removed trigger falls back to #tc-page-actions, then the
     * view heading — focus never strands on <body>.
     */
    function prepareNativeDialog(dialogEl) {
        if (!dialogEl || dialogEl.dataset.tcFocusRestoreBound === '1') {
            return;
        }
        dialogEl.dataset.tcFocusRestoreBound = '1';
        let lastTrigger = null;
        const originalShowModal = typeof dialogEl.showModal === 'function'
            ? dialogEl.showModal.bind(dialogEl)
            : null;
        if (originalShowModal) {
            dialogEl.showModal = function tcShowModal() {
                if (dialogEl.open) {
                    return;
                }
                const active = document.activeElement;
                lastTrigger = (active instanceof HTMLElement) ? active : null;
                return originalShowModal();
            };
        }
        dialogEl.addEventListener('close', function () {
            const el = lastTrigger;
            lastTrigger = null;
            let target = (el && document.contains(el)) ? el : null;
            if (!target) {
                const actions = document.getElementById('tc-page-actions');
                if (actions) {
                    target = actions.querySelector('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])');
                }
            }
            if (!target) {
                const heading = document.getElementById('tc-page-title');
                target = heading && document.contains(heading) ? heading : null;
            }
            if (target && typeof target.focus === 'function') {
                window.setTimeout(function () {
                    try { target.focus(); } catch (_) { /* element may be gone */ }
                }, 0);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        const card = document.getElementById('project-groups-card');
        if (!card || !api()) {
            return;
        }
        const projectId = card.getAttribute('data-project-id');
        if (!projectId) {
            return;
        }
        const canManage = document.getElementById('link-group-btn') !== null;

        const listEl = card.querySelector('[data-group-links-list]');
        const emptyEl = card.querySelector('[data-group-links-empty]');
        const pending = new Set();

        // ── popover menus ────────────────────────────────────────────────

        function closeAllGroupMenus() {
            card.querySelectorAll('[data-group-menu-popover]').forEach(function (pop) {
                pop.classList.add('helpdesk-hidden');
            });
            card.querySelectorAll('[data-group-menu][aria-expanded]').forEach(function (btn) {
                btn.setAttribute('aria-expanded', 'false');
            });
        }

        document.addEventListener('click', function (event) {
            if (!event.target.closest('[data-group-menu-popover]') && !event.target.closest('[data-group-menu]')) {
                closeAllGroupMenus();
            }
        });

        function bindGroupRow(row) {
            const menuBtn = row.querySelector('[data-group-menu]');
            const popover = row.querySelector('[data-group-menu-popover]');
            if (menuBtn && popover) {
                menuBtn.addEventListener('click', function () {
                    const isHidden = popover.classList.contains('helpdesk-hidden');
                    closeAllGroupMenus();
                    if (isHidden) {
                        popover.classList.remove('helpdesk-hidden');
                        menuBtn.setAttribute('aria-expanded', 'true');
                    }
                });
            }
            row.querySelectorAll('[data-group-role-option]').forEach(function (opt) {
                opt.addEventListener('click', function () {
                    if (this.disabled || this.getAttribute('aria-disabled') === 'true') {
                        return;
                    }
                    const gid = row.getAttribute('data-group-id');
                    const newRole = this.value;
                    if (!gid || !newRole) {
                        return;
                    }
                    const key = 'role:' + gid;
                    if (pending.has(key)) {
                        return;
                    }
                    pending.add(key);
                    this.disabled = true;
                    const self = this;
                    api().put('/apps/ticketcheck/api/projects/' + projectId + '/groups/' + encodeURIComponent(gid), { role: newRole })
                        .then(function (data) {
                            if (data && data.success) {
                                const badge = row.querySelector('[data-group-role-badge]');
                                if (badge) {
                                    badge.textContent = newRole;
                                }
                                closeAllGroupMenus();
                                announce(tSafe('group_role_updated', 'Group role updated'), 'success');
                                refreshEffectiveMembers();
                                return;
                            }
                            announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .catch(function (err) {
                            announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .finally(function () {
                            pending.delete(key);
                            self.disabled = false;
                        });
                });
            });
            const unlinkBtn = row.querySelector('[data-group-unlink]');
            if (unlinkBtn) {
                unlinkBtn.addEventListener('click', async function () {
                    const gid = row.getAttribute('data-group-id');
                    const displayName = row.getAttribute('data-display-name') || gid;
                    const memberCount = row.getAttribute('data-member-count');
                    if (!gid) {
                        return;
                    }
                    const C = window.TicketCheckComponents;
                    const n = parseInt(memberCount || '0', 10);
                    const body = n > 0
                        ? tSafe('unlink_group_confirm_count', 'Unlink {group}? Up to {count} members without a direct seat will lose group-derived access.', { group: displayName, count: String(n) })
                        : tSafe('unlink_group_confirm', 'Unlink {group}? Members without a direct seat lose group-derived access.', { group: displayName });
                    if (!C || typeof C.confirmDialog !== 'function') {
                        return;
                    }
                    closeAllGroupMenus();
                    const ok = await C.confirmDialog({
                        title: tSafe('unlink_group', 'Unlink group'),
                        body: body,
                        confirmLabel: tSafe('unlink_group', 'Unlink group'),
                        danger: true,
                    });
                    if (!ok) {
                        return;
                    }
                    const key = 'unlink:' + gid;
                    if (pending.has(key)) {
                        return;
                    }
                    pending.add(key);
                    api().del('/apps/ticketcheck/api/projects/' + projectId + '/groups/' + encodeURIComponent(gid))
                        .then(function (data) {
                            if (data && data.success) {
                                row.remove();
                                if (listEl && listEl.querySelectorAll('li').length === 0) {
                                    listEl.hidden = true;
                                    if (emptyEl) {
                                        emptyEl.hidden = false;
                                    }
                                }
                                announce(tSafe('group_unlinked', 'Group unlinked'), 'success');
                                refreshEffectiveMembers();
                                return;
                            }
                            announce((data && data.error) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .catch(function (err) {
                            announce((err && err.message) || tSafe('an_error_occurred', 'An error occurred'), 'error');
                        })
                        .finally(function () {
                            pending.delete(key);
                        });
                });
            }
        }

        if (listEl) {
            listEl.querySelectorAll('li.tc-project-group-row').forEach(bindGroupRow);
        }

        // ── live effective-roster refresh ────────────────────────────────

        /**
         * Rebuild group-only member rows and via pills after a link
         * mutation — the roster view always reflects live state.
         */
        function refreshEffectiveMembers() {
            api().get('/apps/ticketcheck/api/projects/' + projectId + '/members/effective')
                .then(function (data) {
                    if (!data || !data.success || !Array.isArray(data.members)) {
                        return;
                    }
                    applyEffectiveMembers(data.members);
                })
                .catch(function () { /* roster refresh is best-effort */ });
        }

        function applyEffectiveMembers(members) {
            const viaMap = {};
            const groupOnly = [];
            members.forEach(function (m) {
                const uid = String(m.user_id || '');
                if (!uid) {
                    return;
                }
                const names = Array.isArray(m.via_group_names) ? m.via_group_names.map(String) : [];
                if (names.length) {
                    viaMap[uid] = names;
                }
                if (m.id === null || m.id === undefined) {
                    groupOnly.push(m);
                }
            });

            const membersList = document.querySelector('.tc-project-detail-members-list');
            if (membersList) {
                // via pills on direct rows
                const pillUids = {};
                membersList.querySelectorAll('[data-via-badge]').forEach(function (pill) {
                    const uid = pill.getAttribute('data-user-id');
                    const names = viaMap[uid] || [];
                    if (names.length) {
                        pill.textContent = tSafe('via_group', 'via {group}', { group: names.join(', ') });
                        pill.hidden = false;
                        pillUids[uid] = true;
                    } else {
                        pill.remove();
                    }
                });
                membersList.querySelectorAll('[data-role-badge]').forEach(function (badge) {
                    const uid = badge.getAttribute('data-user-id');
                    const names = viaMap[uid] || [];
                    if (!names.length || pillUids[uid]) {
                        return;
                    }
                    const pill = el('span', 'tc-badge tc-badge--muted tc-member-via-badge', tSafe('via_group', 'via {group}', { group: names.join(', ') }));
                    pill.setAttribute('data-via-badge', '');
                    pill.setAttribute('data-user-id', uid);
                    pill.setAttribute('title', tSafe('member_via_groups_title', 'Also a member via linked groups'));
                    badge.parentNode.insertBefore(pill, badge.nextSibling);
                });

                // group-only rows: rebuild wholesale
                membersList.querySelectorAll('li[data-group-member]').forEach(function (li) {
                    li.remove();
                });
                groupOnly.forEach(function (m) {
                    membersList.appendChild(buildGroupMemberRow(m));
                });
            }

            const countEl = document.getElementById('project-members-count');
            if (countEl) {
                const directCount = members.length - groupOnly.length;
                countEl.textContent = groupOnly.length
                    ? tSafe('members_count_direct_via', '{direct} direct · {via} via groups', { direct: String(directCount), via: String(groupOnly.length) })
                    : String(directCount);
            }
        }

        function buildGroupMemberRow(m) {
            const uid = String(m.user_id || '');
            const name = String(m.user_name || uid);
            const names = Array.isArray(m.via_group_names) ? m.via_group_names.map(String) : [];

            const li = el('li', 'helpdesk-member-card helpdesk-project-detail-member-card tc-project-detail-member-card--full tc-project-detail-member-card--group');
            li.setAttribute('data-group-member', '');
            li.setAttribute('data-user-id', uid);

            const info = el('div', 'helpdesk-member-card__info');
            const avatar = el('div', 'helpdesk-member-avatar', name.charAt(0).toUpperCase() || '?');
            avatar.setAttribute('aria-hidden', 'true');
            const text = el('div', 'helpdesk-member-text');
            const topline = el('div', 'helpdesk-member-topline');
            topline.appendChild(el('span', 'helpdesk-member-name', name));
            topline.appendChild(el('span', 'helpdesk-badge', String(m.role || 'Support User')));
            const pill = el('span', 'tc-badge tc-badge--muted tc-member-via-badge', tSafe('via_group', 'via {group}', { group: names.join(', ') }));
            pill.setAttribute('title', tSafe('member_via_groups_title', 'Also a member via linked groups'));
            topline.appendChild(pill);
            text.appendChild(topline);
            if (m.user_email) {
                text.appendChild(el('div', 'helpdesk-member-email', String(m.user_email)));
            }
            info.appendChild(avatar);
            info.appendChild(text);
            li.appendChild(info);

            if (canManage) {
                const actions = el('div', 'helpdesk-member-actions');
                const btn = el('button', 'helpdesk-btn helpdesk-btn--sm helpdesk-btn--danger helpdesk-btn--icon', '×');
                btn.type = 'button';
                btn.disabled = true;
                btn.setAttribute('aria-disabled', 'true');
                const reason = tSafe('remove_disabled_group_member', 'Managed via linked group — unlink the group to remove access');
                btn.setAttribute('title', reason);
                btn.setAttribute('aria-label', reason);
                actions.appendChild(btn);
                li.appendChild(actions);
            }
            return li;
        }

        // ── link dialog ──────────────────────────────────────────────────

        const dialog = document.getElementById('link-group-dialog');
        const linkBtn = document.getElementById('link-group-btn');
        if (!dialog || !linkBtn) {
            return;
        }
        prepareNativeDialog(dialog);

        const form = document.getElementById('link-group-form');
        const searchInput = document.getElementById('link-group-search');
        const hiddenId = document.getElementById('link-group-id');
        const resultsEl = document.getElementById('link-group-search-results');
        const statusEl = document.getElementById('link-group-search-status');
        const volumeHint = document.getElementById('link-group-volume-hint');
        const formStatus = document.getElementById('link-group-form-status');
        const submitBtn = document.getElementById('link-group-submit');
        const cancelBtn = document.getElementById('link-group-cancel');
        const roleSelect = document.getElementById('link-group-role');
        const groupIdError = dialog.querySelector('[data-field-error="group_id"]');
        const roleError = dialog.querySelector('[data-field-error="role"]');

        let selectedGroup = null;
        let debounceTimer = null;
        let abortController = null;
        let activeIndex = -1;
        let resultItems = [];

        function setFieldError(elNode, message) {
            if (!elNode) {
                return;
            }
            elNode.textContent = message || '';
            elNode.hidden = !message;
            const control = elNode === groupIdError ? searchInput : roleSelect;
            if (control) {
                if (message) {
                    control.setAttribute('aria-invalid', 'true');
                } else {
                    control.removeAttribute('aria-invalid');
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
            if (volumeHint) {
                volumeHint.hidden = true;
                volumeHint.textContent = '';
            }
            submitBtn.disabled = true;
        }

        function selectGroup(group) {
            selectedGroup = group;
            hiddenId.value = group.id;
            searchInput.value = group.displayName || group.id;
            closeResults();
            setFieldError(groupIdError, '');
            if (volumeHint) {
                const count = typeof group.member_count === 'number' ? group.member_count : null;
                if (count !== null && count > 50) {
                    volumeHint.textContent = tSafe('large_group_hint', 'This group has {count} members — all of them receive the role.', { count: String(count) });
                    volumeHint.hidden = false;
                } else {
                    volumeHint.hidden = true;
                    volumeHint.textContent = '';
                }
            }
            submitBtn.disabled = false;
        }

        function closeResults() {
            resultsEl.hidden = true;
            resultsEl.replaceChildren();
            resultItems = [];
            activeIndex = -1;
            searchInput.setAttribute('aria-expanded', 'false');
            searchInput.removeAttribute('aria-activedescendant');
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
                btn.id = 'link-group-opt-' + index;

                const label = el('span', 'tc-select-combobox__option-label', group.displayName || group.id);
                btn.appendChild(label);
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
            if (!dialog.contains(event.target) || (event.target !== searchInput && !resultsEl.contains(event.target))) {
                if (dialog.open) {
                    closeResults();
                }
            }
        }, true);

        linkBtn.addEventListener('click', function () {
            form.reset();
            clearSelection();
            setFieldError(groupIdError, '');
            setFieldError(roleError, '');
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

        function buildGroupRow(link) {
            const gid = String(link.group_id || '');
            const displayName = String(link.display_name || gid);
            const role = String(link.role || 'Support User');
            const memberCount = typeof link.member_count === 'number' ? link.member_count : null;

            const li = el('li', 'helpdesk-member-card helpdesk-project-detail-member-card tc-project-group-row');
            li.setAttribute('data-group-id', gid);
            li.setAttribute('data-display-name', displayName);
            li.setAttribute('data-member-count', memberCount === null ? '' : String(memberCount));
            li.setAttribute('data-missing', '0');

            const info = el('div', 'helpdesk-member-card__info');
            const avatar = el('div', 'helpdesk-member-avatar', displayName.charAt(0).toUpperCase() || '?');
            avatar.setAttribute('aria-hidden', 'true');
            const text = el('div', 'helpdesk-member-text');
            const topline = el('div', 'helpdesk-member-topline');
            topline.appendChild(el('span', 'helpdesk-member-name', displayName));
            const badge = el('span', 'helpdesk-badge', role);
            badge.setAttribute('data-group-role-badge', '');
            topline.appendChild(badge);
            text.appendChild(topline);
            text.appendChild(el('div', 'helpdesk-member-email',
                memberCount === null ? gid : tSafe('group_member_count', '{count} members', { count: String(memberCount) })));
            info.appendChild(avatar);
            info.appendChild(text);
            li.appendChild(info);

            if (canManage) {
                const actions = el('div', 'helpdesk-member-actions');
                const menuBtn = el('button', 'helpdesk-btn helpdesk-btn--sm helpdesk-btn--icon tc-group-menu-btn', '☰');
                menuBtn.type = 'button';
                menuBtn.setAttribute('data-group-menu', '');
                menuBtn.setAttribute('data-group-id', gid);
                menuBtn.setAttribute('aria-haspopup', 'menu');
                menuBtn.setAttribute('aria-expanded', 'false');
                menuBtn.setAttribute('aria-label', tSafe('group_row_options', 'Group options'));

                const pop = el('div', 'helpdesk-popover helpdesk-hidden');
                pop.setAttribute('data-group-menu-popover', '');
                pop.setAttribute('data-group-id', gid);
                pop.setAttribute('role', 'menu');
                pop.appendChild(el('div', 'helpdesk-text-muted helpdesk-project-detail-role-help', tSafe('change_member_role', 'Change role')));
                ['Support User', 'Agent', 'Admin'].forEach(function (r) {
                    const opt = el('button', 'helpdesk-popover__item', tSafe(roleKey(r), r));
                    opt.type = 'button';
                    opt.setAttribute('data-group-role-option', '');
                    opt.value = r;
                    opt.setAttribute('role', 'menuitem');
                    pop.appendChild(opt);
                });
                pop.appendChild(el('div', 'helpdesk-popover__divider'));
                const unlink = el('button', 'helpdesk-popover__item helpdesk-popover__item--danger', tSafe('unlink_group', 'Unlink group'));
                unlink.type = 'button';
                unlink.setAttribute('data-group-unlink', '');
                unlink.setAttribute('role', 'menuitem');
                pop.appendChild(unlink);

                actions.appendChild(menuBtn);
                actions.appendChild(pop);
                li.appendChild(actions);
            }
            return li;
        }

        function roleKey(role) {
            return role === 'Admin' ? 'admin' : (role === 'Agent' ? 'agent' : 'support_user');
        }

        function appendGroupRow(link) {
            if (!listEl) {
                return;
            }
            const targetGid = String(link.group_id || '');
            let existing = null;
            listEl.querySelectorAll('li.tc-project-group-row').forEach(function (li) {
                if (li.getAttribute('data-group-id') === targetGid) {
                    existing = li;
                }
            });
            const row = buildGroupRow(link);
            if (existing) {
                existing.replaceWith(row);
            } else {
                listEl.appendChild(row);
            }
            bindGroupRow(row);
            listEl.hidden = false;
            if (emptyEl) {
                emptyEl.hidden = true;
            }
        }

        let submitting = false;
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

            api().post('/apps/ticketcheck/api/projects/' + projectId + '/groups', {
                group_id: gid,
                role: roleSelect.value || 'Support User',
            })
                .then(function (data) {
                    if (data && data.success && data.link) {
                        const link = Object.assign({}, data.link);
                        if (typeof link.display_name !== 'string' || link.display_name === '') {
                            link.display_name = selectedGroup.displayName || link.group_id;
                        }
                        if (typeof link.member_count !== 'number') {
                            link.member_count = typeof selectedGroup.member_count === 'number' ? selectedGroup.member_count : null;
                        }
                        appendGroupRow(link);
                        dialog.close();
                        announce(tSafe('group_linked', 'Group linked'), 'success');
                        refreshEffectiveMembers();
                        return;
                    }
                    const fields = (data && data.fields) || {};
                    if (fields.group_id) {
                        setFieldError(groupIdError, String(fields.group_id));
                    }
                    if (fields.role) {
                        setFieldError(roleError, String(fields.role));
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
