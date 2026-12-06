(function () {
    'use strict';

    const ALLOWED_EXTENSIONS = ['jpg','jpeg','png','gif','webp','pdf','doc','docx','odt','xls','xlsx','ods','ppt','pptx','odp','txt','rtf','zip','7z'];
    const ALLOWED_MIME_TYPES = [
        'image/jpeg','image/png','image/gif','image/webp','application/pdf','application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint','application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text','application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation','text/plain','text/rtf','application/rtf',
        'application/zip','application/x-zip-compressed','application/x-7z-compressed'
    ];

    function tSafe(key, fallback, vars) {
        if (window.t) {
            const translated = window.t('ticketcheck', key, vars || {});
            if (translated && translated !== key) return translated;
        }
        return fallback || key;
    }

    function formatBytes(bytes) {
        if (bytes === null || bytes === undefined || bytes === '') return '';
        const n = Number(bytes);
        if (!Number.isFinite(n) || n < 0) return '';
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function hasAllowedExtension(name) {
        const ext = String(name || '').split('.').pop().toLowerCase();
        return ALLOWED_EXTENSIONS.indexOf(ext) !== -1;
    }

    function endpoint(root, ticketId) {
        const explicit = root.getAttribute('data-tc-files-attach-url');
        if (explicit && explicit.trim() !== '') {
            return explicit.replace('__TICKET_ID__', encodeURIComponent(String(ticketId)));
        }
        if (window.OC && typeof window.OC.generateUrl === 'function') {
            return window.OC.generateUrl('/apps/ticketcheck/tickets/' + encodeURIComponent(String(ticketId)) + '/attachments/from-files');
        }
        throw new Error(tSafe('files_picker_unavailable', 'The Files picker is not available.'));
    }

    async function attachOne(root, ticketId, fileId) {
        if (!window.TicketCheckApi || typeof window.TicketCheckApi.post !== 'function') {
            throw new Error(tSafe('files_picker_unavailable', 'The Files picker is not available.'));
        }
        return window.TicketCheckApi.post(endpoint(root, ticketId), { fileId: fileId });
    }

    function fallbackDeviceSelection(root) {
        const form = formFor(root);
        const selection = { count: 0, bytes: 0 };
        if (!form) return selection;
        form.querySelectorAll('input[type="file"]').forEach(function (input) {
            Array.from(input.files || []).forEach(function (file) {
                selection.count += 1;
                selection.bytes += Number(file.size) || 0;
            });
        });
        return selection;
    }

    function deviceSelection(root) {
        const state = root.__tcDeviceAttachmentSelection;
        if (state && state.form === formFor(root)) {
            return state;
        }
        return fallbackDeviceSelection(root);
    }

    function pickedBytes(root) {
        return pickedRows(root).reduce(function (sum, row) {
            return sum + (Number(row && row.size) || 0);
        }, 0);
    }

    function remainingSlots(root) {
        return Math.max(0, 10 - deviceSelection(root).count - pickedRows(root).length);
    }

    function remainingBytes(root) {
        return Math.max(0, 25 * 1024 * 1024 - deviceSelection(root).bytes - pickedBytes(root));
    }

    document.addEventListener('ticketcheck:device-attachments-changed', function (event) {
        const detail = event && event.detail ? event.detail : null;
        if (!detail || !detail.form) return;
        document.querySelectorAll('[data-tc-files-attach]').forEach(function (root) {
            if (formFor(root) !== detail.form) return;
            root.__tcDeviceAttachmentSelection = {
                form: detail.form,
                count: Math.max(0, Number(detail.count) || 0),
                bytes: Math.max(0, Number(detail.bytes) || 0),
            };
            announceRemaining(root);
        });
    });

    function announceRemaining(root) {
        const status = root.querySelector('[data-tc-files-attach-status]');
        if (!status) return;
        const remaining = remainingSlots(root);
        status.textContent = tSafe('files_attach_remaining_count', '{count} attachment slots remaining', { count: String(remaining) });
    }

    function pickedRows(root) {
        return Array.isArray(root.__tcFilesPicked) ? root.__tcFilesPicked : [];
    }

    function setPickedRows(root, rows) {
        root.__tcFilesPicked = rows.slice(0, 10);
        syncPendingInput(root);
        renderPending(root);
    }

    function formFor(root) {
        return root.closest('form');
    }

    function hiddenInput(root) {
        const form = formFor(root);
        if (!form) return null;
        let input = form.querySelector('input[name="attachment_file_ids"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'attachment_file_ids';
            input.value = '[]';
            form.appendChild(input);
        }
        return input;
    }

    function syncPendingInput(root) {
        const input = hiddenInput(root);
        if (!input) return;
        const ids = pickedRows(root).map(function (row) { return row.fileId; }).filter(function (id) { return id > 0; });
        input.value = JSON.stringify(ids);
    }

    function renderPending(root) {
        const list = root.querySelector('[data-tc-files-attach-list]');
        if (!list) return;
        list.textContent = '';
        pickedRows(root).forEach(function (row, index) {
            const item = document.createElement('span');
            item.className = 'tc-files-attach__selected helpdesk-badge';
            const label = document.createElement('span');
            const size = formatBytes(row.size);
            label.textContent = row.name + (size ? ' (' + size + ')' : '');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'tc-files-attach__remove';
            remove.setAttribute('aria-label', tSafe('remove_file_selection', 'Remove {name}', { name: row.name }));
            remove.textContent = '×';
            remove.addEventListener('click', function () {
                const rows = pickedRows(root).slice();
                rows.splice(index, 1);
                setPickedRows(root, rows);
                announceRemaining(root);
                const openBtn = root.querySelector('[data-tc-files-attach-open]');
                if (openBtn) openBtn.focus();
            });
            item.appendChild(label);
            item.appendChild(remove);
            list.appendChild(item);
        });
    }

    function ensurePendingChrome(root) {
        if (!root.querySelector('[data-tc-files-attach-notice]')) {
            const notice = document.createElement('div');
            notice.className = 'helpdesk-form-help tc-files-attach__notice';
            notice.setAttribute('data-tc-files-attach-notice', '');
            notice.textContent = tSafe(
                'files_attach_copy_notice',
                'TicketCheck stores a copy. Visibility follows this ticket or comment, not the original Files share or folder permissions.'
            );
            root.appendChild(notice);
        }
        if (!root.querySelector('[data-tc-files-attach-list]')) {
            const list = document.createElement('div');
            list.className = 'tc-files-attach__selected-list';
            list.setAttribute('data-tc-files-attach-list', '');
            root.appendChild(list);
        }
    }

    function pick(options) {
        if (!window.CheckFilesPicker || typeof window.CheckFilesPicker.pickFiles !== 'function') {
            return Promise.reject(new Error(tSafe('files_picker_unavailable', 'The Files picker is not available.')));
        }
        return window.CheckFilesPicker.pickFiles(Object.assign({
            appId: 'ticketcheck',
            title: tSafe('select_files_to_attach', 'Select files to attach'),
            mimeTypes: ALLOWED_MIME_TYPES,
        }, options || {}));
    }

    function initPending(root, openBtn, status) {
        ensurePendingChrome(root);
        syncPendingInput(root);
        renderPending(root);
        announceRemaining(root);
        root.addEventListener('ticketcheck:files-attach-clear', function () {
            setPickedRows(root, []);
            announceRemaining(root);
        });
        const form = formFor(root);
        if (form && !form.__tcFilesAttachResetBound) {
            form.__tcFilesAttachResetBound = true;
            form.addEventListener('change', function (event) {
                if (event.target && event.target.matches && event.target.matches('input[type="file"]')) {
                    announceRemaining(root);
                }
            });
            form.addEventListener('reset', function () {
                window.setTimeout(function () {
                    form.querySelectorAll('[data-tc-files-attach]').forEach(function (childRoot) {
                        setPickedRows(childRoot, []);
                    });
                }, 0);
            });
        }

        openBtn.addEventListener('click', async function () {
            openBtn.disabled = true;
            status.textContent = '';
            try {
                if (remainingSlots(root) === 0) {
                    status.textContent = tSafe('files_attach_limit_reached', 'Attachment limit reached. Remove a file first.');
                    return;
                }
                const rows = await pick({ multiSelect: true });
                if (!Array.isArray(rows) || rows.length === 0) return;
                const merged = pickedRows(root).slice();
                const maxAdditional = remainingSlots(root);
                let addedCount = 0;
                let addedBytes = 0;
                let rejectedType = false;
                let rejectedLimit = false;
                rows.forEach(function (row) {
                    if (!row || !(row.fileId > 0)) return;
                    if (!hasAllowedExtension(row.name)) {
                        rejectedType = true;
                        return;
                    }
                    if (merged.some(function (existing) { return existing.fileId === row.fileId; })) return;
                    const rowBytes = Number(row.size) || 0;
                    if (addedCount >= maxAdditional || addedBytes + rowBytes > remainingBytes(root)) {
                        rejectedLimit = true;
                        return;
                    }
                    merged.push(row);
                    addedCount += 1;
                    addedBytes += rowBytes;
                });
                if (rejectedType) {
                    status.textContent = tSafe('file_type_not_allowed_files_attach', 'This file type cannot be attached.');
                } else if (rejectedLimit) {
                    status.textContent = tSafe('upload_limit_exceeded', 'Upload limit exceeded. Please upload up to 10 files and keep total size under 25MB.');
                }
                setPickedRows(root, merged);
                if (!rejectedType && !rejectedLimit) {
                    status.textContent = tSafe('files_attach_selected_and_remaining', 'Selected files: {selected}. Attachment slots remaining: {remaining}.', {
                        selected: String(pickedRows(root).length),
                        remaining: String(remainingSlots(root)),
                    });
                }
            } catch (err) {
                status.textContent = (err && err.message) || tSafe('an_error_occurred', 'An error occurred');
            } finally {
                openBtn.disabled = false;
                openBtn.focus();
            }
        });
    }

    function initImmediate(root, openBtn, status) {
        ensurePendingChrome(root);
        const ticketId = openBtn.getAttribute('data-ticket-id');
        if (!ticketId) return;
        openBtn.addEventListener('click', async function () {
            openBtn.disabled = true;
            status.textContent = '';
            try {
                const rows = await pick({ multiSelect: false });
                const row = Array.isArray(rows) ? rows[0] : null;
                if (!row || !(row.fileId > 0)) return;
                if (!hasAllowedExtension(row.name)) {
                    status.textContent = tSafe('file_type_not_allowed_files_attach', 'This file type cannot be attached.');
                    return;
                }
                status.textContent = tSafe('uploading', 'Uploading…');
                const data = await attachOne(root, ticketId, row.fileId);
                if (!data || data.success !== true || !data.attachment) {
                    throw new Error((data && (data.message || data.error)) || tSafe('upload_failed', 'Upload failed'));
                }
                status.textContent = data.message || tSafe('file_uploaded', 'File uploaded successfully');
                window.setTimeout(function () { window.location.reload(); }, 500);
            } catch (err) {
                status.textContent = (err && err.message) || tSafe('an_error_occurred', 'An error occurred');
            } finally {
                openBtn.disabled = false;
                openBtn.focus();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-tc-files-attach]').forEach(function (root) {
            const openBtn = root.querySelector('[data-tc-files-attach-open]');
            const status = root.querySelector('[data-tc-files-attach-status]');
            if (!openBtn || !status) return;
            const mode = root.getAttribute('data-tc-files-attach-mode') || (formFor(root) ? 'pending' : 'immediate');
            if (mode === 'immediate') initImmediate(root, openBtn, status);
            else initPending(root, openBtn, status);
        });
    });
}());
