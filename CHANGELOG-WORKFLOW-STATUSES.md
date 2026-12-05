# Workflow statuses (2026-12-04) - implementation notes

- Added custom ticket status registry (`helpdesk_ticket_statuses`) with builtin statuses: New, In progress, Waiting, Done.
- Admins can add/relabel/reorder/disable custom statuses and delete custom statuses only after reassignment.
- Status transitions are deterministic by lifecycle class (open/waiting/closed): non-closed -> any enabled status; closed -> any enabled non-closed status. This intentionally generalizes legacy `done -> in_progress` reopen.
- Unknown/legacy status keys remain readable but are not selectable as write targets.
- Companion/web contracts expose additive `statusLabel` and `stateClass` fields.
- "Attach from Nextcloud Files" copies selected files into ticket attachments (no live link/sync). Guest-contained portal users are blocked server-side.
