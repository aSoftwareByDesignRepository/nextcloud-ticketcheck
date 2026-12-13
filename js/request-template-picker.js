/**
 * Portal create — request-template picker + client-side prefill
 * (spec: request-templates-2026-12-12 FM-06).
 *
 * Templates are embedded server-side for exactly the projects the
 * actor may submit into. Picking one assigns control VALUES only
 * (textContent/.value only — never HTML insertion, NN-03). A field the user
 * has edited is never overwritten (NN-05): dirty = user-edited and
 * value differs from what a template last applied (baseline compare
 * also catches programmatic draft restores). "General request"
 * never clears user text. Missing category/priority options fail
 * soft (field left untouched). Malformed payload → General only.
 */
(function () {
    'use strict';

    var FIELD_IDS = {
        title: 'title',
        description: 'description',
        category: 'category',
        priority: 'priority',
    };

    function tSafe(form, key, fallback, params) {
        var text = '';
        if (form && form.dataset) {
            // data-i18n-* attributes are camelCased on dataset.
            var map = {
                request_type: 'i18nRequestType',
                general_request: 'i18nTemplateGeneral',
                template_applied: 'i18nTemplateApplied',
                template_not_applied: 'i18nTemplateNotApplied',
            };
            text = form.dataset[map[key] || ''] || '';
        }
        if (!text && typeof window.t === 'function') {
            var translated = window.t('ticketcheck', key, {});
            if (translated && translated !== key) {
                text = translated;
            }
        }
        if (!text) {
            text = fallback || key;
        }
        if (params && typeof params === 'object') {
            Object.keys(params).forEach(function (paramKey) {
                text = text.split('{' + paramKey + '}').join(String(params[paramKey]));
            });
        }
        return text;
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function init() {
        var form = document.getElementById('create-ticket-form');
        var container = document.getElementById('tc-request-template-picker');
        var liveRegion = document.getElementById('tc-request-template-live');
        if (!form || !container) {
            return;
        }

        var data = {};
        try {
            var dataEl = document.getElementById('tc-request-templates-data');
            var parsed = dataEl ? JSON.parse(dataEl.textContent || '{}') : {};
            if (parsed && typeof parsed === 'object') {
                data = parsed;
            }
        } catch (e) {
            if (typeof console !== 'undefined' && console.warn) {
                console.warn('[request-templates] ignoring malformed embedded payload', e);
            }
            data = {};
        }

        var fields = {};
        var baseline = {};
        var lastApplied = {};
        var userEdited = {};
        Object.keys(FIELD_IDS).forEach(function (key) {
            var node = document.getElementById(FIELD_IDS[key]);
            fields[key] = node || null;
            baseline[key] = node ? node.value : '';
            lastApplied[key] = null;
            userEdited[key] = false;
            if (node) {
                var markEdited = function () {
                    userEdited[key] = true;
                };
                node.addEventListener('input', markEdited);
                node.addEventListener('change', markEdited);
            }
        });

        function isDirty(key) {
            var node = fields[key];
            if (!node) {
                return true;
            }
            var current = node.value;
            if (lastApplied[key] !== null && current === lastApplied[key]) {
                return false;
            }
            // Touch-and-revert to the initial value is clean again —
            // the sticky edit flag alone would block prefill forever.
            if (current === baseline[key]) {
                return false;
            }
            if (userEdited[key]) {
                return true;
            }
            return current !== baseline[key];
        }

        function selectHasValue(selectEl, value) {
            if (!selectEl || !selectEl.options) {
                return false;
            }
            for (var i = 0; i < selectEl.options.length; i++) {
                if (String(selectEl.options[i].value) === String(value)) {
                    return true;
                }
            }
            return false;
        }

        function applyField(key, value) {
            var node = fields[key];
            if (!node || value === null || value === undefined || value === '') {
                return false;
            }
            if (isDirty(key)) {
                return false;
            }
            node.value = String(value);
            lastApplied[key] = String(value);
            userEdited[key] = false;
            return true;
        }

        /** Prefill from a template row; returns the applied template name or '' when nothing applied. */
        function applyTemplate(tpl) {
            if (!tpl) {
                return '';
            }
            var applied = 0;
            if (applyField('title', tpl.subject)) {
                applied++;
            }
            if (applyField('description', tpl.body)) {
                applied++;
            }
            if (tpl.category_key && selectHasValue(fields.category, tpl.category_key)) {
                if (applyField('category', tpl.category_key)) {
                    applied++;
                }
            }
            if (tpl.priority && selectHasValue(fields.priority, tpl.priority)) {
                if (applyField('priority', tpl.priority)) {
                    applied++;
                }
            }
            return applied > 0 ? String(tpl.name || '') : '';
        }

        function announceApplied(name) {
            if (!liveRegion || !name) {
                return;
            }
            liveRegion.textContent = tSafe(form, 'template_applied', 'Form fields filled from template {name}', { name: name });
        }

        function currentProjectId() {
            var radios = document.querySelectorAll('input[name="project_id"]');
            for (var i = 0; i < radios.length; i++) {
                if (radios[i].checked) {
                    return radios[i].value || '';
                }
            }
            var selectEl = document.getElementById('project_id');
            if (selectEl) {
                return selectEl.value || '';
            }
            return '';
        }

        function clearContainer() {
            while (container.firstChild) {
                container.removeChild(container.firstChild);
            }
            container.hidden = true;
        }

        function renderForProject(projectId) {
            // Shape-validate the embedded payload: a non-array entry
            // (corrupt/hostile embed) degrades to General-only instead
            // of throwing inside the project-change handler.
            var templates = (projectId && Array.isArray(data[projectId])) ? data[projectId] : [];
            if (liveRegion) {
                liveRegion.textContent = '';
            }
            if (!projectId) {
                clearContainer();
                return;
            }
            // AC-4: a selected project with zero templates still offers
            // the single "General request" row (form behaves as before).
            container.hidden = false;
            while (container.firstChild) {
                container.removeChild(container.firstChild);
            }

            var generalLabel = tSafe(form, 'general_request', 'General request');
            var heading = tSafe(form, 'request_type', 'Request type');
            var total = templates.length + 1;

            function onPick(tpl) {
                if (!tpl) {
                    // General request: never clears user text, and any
                    // stale "applied" announcement is cleared.
                    if (liveRegion) {
                        liveRegion.textContent = '';
                    }
                    return;
                }
                var appliedName = applyTemplate(tpl);
                if (appliedName) {
                    announceApplied(appliedName);
                } else if (liveRegion) {
                    // Nothing applied (every field dirty, or a name-only
                    // template): say so instead of leaving the selected
                    // radio announcing a prefill that never happened.
                    liveRegion.textContent = tSafe(form, 'template_not_applied', 'Template {name} not applied - your entries were kept', { name: String(tpl.name || '') });
                }
            }

            if (total <= 6) {
                var fieldset = el('fieldset', 'helpdesk-form-group tc-field tc-request-template-picker');
                fieldset.appendChild(el('legend', 'helpdesk-form-label', heading));
                var optionsWrap = el('div', 'portal-project-picker__options');

                function radioRow(idSuffix, labelText, hintText, checked, onChange) {
                    var wrap = el('div', 'portal-project-picker__item');
                    var label = el('label', 'portal-project-picker__option');
                    var input = document.createElement('input');
                    input.type = 'radio';
                    input.name = 'request_template';
                    input.className = 'portal-project-picker__input';
                    input.id = 'tc-template-' + idSuffix;
                    input.value = idSuffix;
                    input.checked = checked;
                    input.addEventListener('change', function () {
                        if (input.checked) {
                            onChange();
                        }
                    });
                    var card = el('span', 'portal-project-picker__card');
                    card.appendChild(el('span', 'portal-project-picker__name', labelText));
                    if (hintText) {
                        card.appendChild(el('span', 'portal-project-picker__meta helpdesk-text-muted', hintText));
                    }
                    label.appendChild(input);
                    label.appendChild(card);
                    wrap.appendChild(label);
                    return wrap;
                }

                optionsWrap.appendChild(radioRow('general', generalLabel, '', true, function () {
                    onPick(null);
                }));
                templates.forEach(function (tpl, index) {
                    optionsWrap.appendChild(radioRow('tpl-' + index, tpl.name || '', tpl.hint || '', false, function () {
                        onPick(tpl);
                    }));
                });
                fieldset.appendChild(optionsWrap);
                container.appendChild(fieldset);
                return;
            }

            var group = el('div', 'helpdesk-form-group tc-field tc-request-template-picker');
            var labelEl = el('label', 'helpdesk-form-label', heading);
            labelEl.setAttribute('for', 'tc-template-select');
            var select = document.createElement('select');
            select.id = 'tc-template-select';
            select.className = 'helpdesk-form-control';
            var generalOpt = document.createElement('option');
            generalOpt.value = '';
            generalOpt.textContent = generalLabel;
            select.appendChild(generalOpt);
            templates.forEach(function (tpl, index) {
                var opt = document.createElement('option');
                opt.value = String(index);
                opt.textContent = tpl.hint ? (tpl.name + ' — ' + tpl.hint) : (tpl.name || '');
                select.appendChild(opt);
            });
            select.addEventListener('change', function () {
                if (select.value === '') {
                    onPick(null);
                    return;
                }
                onPick(templates[Number(select.value)] || null);
            });
            group.appendChild(labelEl);
            group.appendChild(select);
            container.appendChild(group);
        }

        function refresh() {
            renderForProject(currentProjectId());
        }

        // Project controls are server-rendered (radio group or select);
        // bind directly so draft-restore change events also re-render.
        var projectControls = [];
        var radiosNow = document.querySelectorAll('input[name="project_id"]');
        for (var r = 0; r < radiosNow.length; r++) {
            projectControls.push(radiosNow[r]);
        }
        var projectSelect = document.getElementById('project_id');
        if (projectSelect && projectControls.indexOf(projectSelect) === -1) {
            projectControls.push(projectSelect);
        }
        projectControls.forEach(function (control) {
            control.addEventListener('change', refresh);
            control.addEventListener('input', refresh);
        });

        // Draft restore (guest-ticket-form) sets values programmatically —
        // in single-project mode without a project change event. Reset
        // the picker selection to General for the restored project.
        form.addEventListener('tc:portal-draft-applied', refresh);

        refresh();

        if (typeof window !== 'undefined') {
            window.TicketCheckRequestTemplatePicker = {
                applyTemplate: applyTemplate,
                isDirty: isDirty,
                renderForProject: renderForProject,
            };
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
