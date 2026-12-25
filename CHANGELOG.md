# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 2.11.0 - 2026-12-25

### Added

- **Comment attachments in customer notifications:** files attached to a public comment now ride along on the requester notification mail. The reply request carries comment and device files together, stored attachments are bundled under an admin size budget (Settings → E-mail, on by default, 8 MiB total, 0 disables), and the mail honestly lists included and omitted files. A rejected attachment mail is retried once without files so the notification itself is never lost.
- **Sender trust for inbound mail (W1):** an inbound `From` is now only bound to a stored customer identity when it is proven — a trusted relay claim, a DMARC pass scoped to the configured receiving-MX authserv-id, or the signed webhook. Unverified senders still create a ticket with the claimed address, but the ticket is marked "Unverified sender" in its header and in the staff notification, and it is never linked to an existing customer. A new admin policy under Settings → Inbound mail chooses between marking the ticket (default) and setting the mail aside in the review queue.

### Changed

- **Inbound MIME parsing:** body extraction, attachment planning and the IMAP fetch path now read one typed MIME tree instead of three separate walkers, so a provider quirk is classified once. Attachment caps, rejection reasons and existing behavior are unchanged; malformed mail still falls back to the previous text extraction and logs a reason code instead of failing the sync.

### Fixed

- **Inbound sync robustness:** non-file MIME parts (e.g. attached message/rfc822 containers without extractable content) are skipped during planning instead of being fetched and rejected.

## 2.10.0 - 2026-12-20

### Added

- **Trusted relay senders (issue #36):** inbound contact-form mail can now be attributed to the visitor in `Reply-To` when the sending relay is admin-listed and proves itself with a shared `X-Ticketcheck-Relay-Token` header or a DMARC pass scoped to the configured receiving-MX authserv-id. The verified claim drives the ticket's customer, confirmation/agent-reply recipients, dedupe and the per-sender cap; a failed proof lands in the existing review queue as "Relay authentication failed" and stays unread. A per-relay companion cap (50/day) bounds a compromised relay. Configure under Settings → Inbound mail → Advanced.
- **Static Reply-To option for inbound mail:** new "Send the plain mailbox address as Reply-To" checkbox under Settings → Inbound mail sends customer-bound ticket mails with the bare mailbox address instead of `local+{id}-{token}@` plus-addresses — for providers that reject plus-addressing (e.g. STRATO "550 5.1.2"). Replies stay attributable via the signed thread reference already carried in the mail headers.

### Fixed

- **Inbound retry safety:** a crash between creating a ticket or comment from incoming mail and recording the result could duplicate it on the automatic retry. The inbound dedupe hash is now stored on the created object under a unique index, so a retry recovers the existing ticket/comment instead of creating a second one.
- **Shell bottom padding on short views:** the app content wrapper could shrink inside the scrollport and clamp the bottom padding on views shorter than one viewport; it now keeps its content height (pinned by a new e2e contract).

### Changed

- **Project name in ticket notification emails (issue #34):** ticket-scoped mails — new ticket, assignment, customer reply, comment, status change, update and SLA alerts — now name the ticket's project in the subject (`[TicketCheck] [Project] …`) and carry a "Project" row in the body, so members of several projects can tell which project a mail belongs to at a glance. The subject segment is header-sanitized before it reaches the wire.
- **Portal create-ticket density (issue #29):** the guest create form's project/template picker cards and card chrome are compacted to the design-system density level (space-2/3 padding, one-baseline name+meta, md radius); card header/body padding and form rhythm move from space-5 to space-4. The 44px touch floor is unchanged.
- **Portal density beyond create (issue #29):** the same compact-unit treatment now covers the remaining guest portal surfaces — the Knowledge Base hero band and article cards, the "Your Tickets" rows on the portal home, the KB section rhythm, and the portal-home KPI cards (portal-scoped override, staff dashboard unchanged). All spacing stays on design-system tokens; the 44px touch floor is unchanged.
- **Staff density pass (issue #29):** the staff side now matches the compact level the portal already established. The shared page header drops to a 40px icon tile with an `fs-xl` title, the scope strip goes to `space-2/3`, page and section rhythm to `space-4`, and both card systems (`tc-card` and the dominant `helpdesk-card`) to `space-4` padding with `fs-lg` titles. Dashboard KPI tiles, ticket-detail header, kanban columns, export and settings surfaces follow the same scale; form controls use the family `space-2/4` recipe. A new computed-style density contract pins the targets so a future drift fails CI. The 44px (48px primary/danger) touch floor is unchanged.

## 2.9.1 - 2026-12-17

### Fixed

- compact staff ticket form and pin submit actions
- single-source nav exit actions + resolve assignee uid to display name
- trim fr/ru summaries under the 128-char store limit
- sweep workflow-lock contention to 409/429 across mutating endpoints
- map workflow-lock contention to retryable 409 in changeStatus
- recurse nested MIME parts in the BODY[TEXT] fallback
- close 2.9.0 metadata and deterministic gate debt
- resync self-contained dropzone focus ring

### Changed

- sync pending worktree changes
- resync config-transfer
- resync agent-auth co-load variant
- ticketcheck 2.9.0 — fold unreleased fixes into dated entry
- commit pending worktree changes
- resync app-feedback, config-transfer and support-us consumer copies
- import table catalog in backup integrity test
- refresh localized app metadata

## 2.9.0 - 2026-12-16

### Added
- **Request templates per project (issue #17):** project managers can define named request templates (name, title, description, category, priority) for each project from a new card on the project detail page — create, edit, activate/deactivate and delete via dialog, with inline field errors and a 25-template cap per project. Requesters on the customer portal get a template picker that prefills the create form; already-edited fields are never overwritten, the picker hides itself when templates cannot be loaded (with a retry affordance), and "General request" stays template-free. The mobile companion offers the same picker in its create-ticket screen, fed by a new scoped read endpoint that exposes exactly the requester-submittable projects plus the editable category/priority vocabulary.
- **Per-type global mail switches (issue #19):** the E-mail settings page gains an "Individual mail types" fieldset where admins can globally disable specific notification types (ticket assignment, new ticket in project, customer reply, project member added, and the four guest-facing events) for the whole instance. Authentication, test and SLA mail are never suppressible. The existing master switch keeps every per-type saved value untouched while mail is off, and each global suppression is audit-logged. Per-user preferences continue to work underneath the global layer.
- **Shared notification inbox per project (issue #20):** a project can optionally route its new-ticket and customer-reply notifications to a shared mailbox instead of, or in addition to, its members — delivery modes "Members only" (default), "Shared inbox only" and "Shared inbox + members". The fieldset is visible to and writable by app settings managers only (project managers never see it), validated server-side, fan-out de-duplicated against the member recipient set, and every accepted change is audit-logged with masked addresses. Unreachable or invalid mailbox addresses never block delivery to members.
- **Require a project for internal requesters (issue #22):** a new access toggle ("Internal requesters must choose a project") makes the portal project picker mandatory for requester-created tickets — the "General request" option disappears for requesters and the server rejects project-less creates with 400. Guest requests keep the general option unchanged, and submittable/non-existent/non-submittable projects stay indistinguishable (uniform 403).
- **Portal sign-in door (issue #24):** when external customer access is disabled, portal sign-in, code request and verification, magic links and resend are refused uniformly — the OTP form returns the same 202 shape with nothing sent and nothing revealed, correct codes mint no session, and active identity sessions get 403 while remaining revocable. The door fails closed on configuration errors and re-enables cleanly; staff and Nextcloud-guest surfaces are unaffected.

### Fixed
- **Project-only staff landing (issue #18):** staff whose access is limited to specific projects no longer hit a 403 on the app index and ticket list; they land on their scoped ticket list and the sidebar shows exactly the surfaces they may reach. The project form also no longer forces a Customer selection that the backend treats as optional.
- **Time capture panel rendered when disabled (issue #21):** the ticket detail page no longer renders the TimeCapture panel (with a "Permission denied" banner) when the integration is globally disabled — the OFF state is asserted in tests, not just the ON state.
- **Portal language switcher (issue #23):** the language switcher is no longer shown to internal Nextcloud-managed users, and its options now derive from the actually shipped locales (roster-driven) instead of a hardcoded EN/DE list.
- Polish name-validation wording completed in the Polish catalog.
- **KB editor image insert failed after successful upload:** clicking the IMG button (or drag-and-drop / paste) uploaded the image successfully (HTTP 200, `success: true`, image stored and reachable) but then raised `can't access property "hideUploadProgress", this is undefined` and never inserted the image into the article. The upload success callback was a regular `function`, which loses the editor instance as `this` under strict mode; it is now an arrow function like the neighbouring error handler. Images uploaded by failed attempts are unreferenced orphans and are removed automatically by the periodic KB image garbage collection (unreferenced files older than two hours).
- **Nested MIME in inbound mail fallback (issue #33):** when a mail's BODYSTRUCTURE cannot be read and the collector falls back to the raw `BODY[TEXT]` payload, the MIME tree is now walked recursively — nested `multipart/*` containers (the common Outlook `mixed → alternative`/`related` shapes) and `message/rfc822` forwards — and each leaf is decoded by its own `Content-Transfer-Encoding` and charset. Attached text files (`name=`/`filename=`/attachment disposition) are no longer mistaken for the mail body, and stray `--` lines inside a declared text body can no longer split it apart.
- **Concurrent ticket writes now return a retryable conflict instead of a generic error:** every mutating endpoint that runs under the shared workflow lock (status change, ticket update/delete, merge/split, links, watchers, co-assignees and teams, comments, attachments, project member/group/link rosters, requester intake and request templates) now answers workflow-lock contention with HTTP 409 (`workflow_busy_try_again` / `save_in_progress`) — or 429 on the customer portal, matching its rate-limit convention — instead of an opaque 400/500 that looked like a validation failure. Detection is centralized in `TicketWorkflowLock::isContention()` (message plus full cause chain), and the e2e contract specs retry raced mutations on the shared fixture tickets instead of asserting past them.

## 2.8.0 - 2026-12-12

### Changed (whitelabel Tier-1, suite/whitelabel-2026-11-05 — 2026-12-11)

- **Mail brand footer + vendor-neutral footers:** every outgoing mail now carries the configured sender brand (`email_from_name`) as footer line in text and HTML bodies (`EmailService` choke point; guest-portal mail via `GuestMailOutboxService`, which now takes a required `IConfig`). The `email_*_footer` l10n strings no longer name the product in any locale (clause removed, translations otherwise untouched). Stock installs without a configured brand are unaffected in guest mail; staff mail defaults to the existing `Helpdesk` sender name.

### Added
- **Guest visibility diagnostic + safe provisioning default (issue #14):** the Guests admin page now carries a "Guest visibility and sharing" section that warns when `guest_provisioning=nc` makes TicketCheck guests visible in Nextcloud Contacts/share autocomplete for non-TicketCheck staff, shows the effective share-enumeration settings (raw values only for NC-admin-equivalent viewers; delegated guest admins see status + action), and recommends the portal-link identity mode plus the two core sharing restrictions. Fresh installations with zero enabled `helpdesk_customers` users now default to `identity` provisioning (portal magic-link, no NC user created); existing installs keep their configured mode. Ops runbook at `documentation/ticketcheck/ops/guest-visibility-sharing-settings.md`.
- **Multi-assignee tickets (co-assignees + named teams):** a ticket can now carry up to 10 co-assignees alongside the accountable primary assignee. Co-assignees are added/removed per-ticket from a chips+combobox control on the detail page (incremental, CAS-guarded) or staged on the create/edit form via a hidden `co_assignees` CSV field applied as a replace-set inside the mutation's CAS (EC-19: a CSV carrying the chosen primary uid is silently deduped). New schema `helpdesk_ticket_assignees` (unique ticket+user) and `helpdesk_ticket_teams` (persistent named teams, NH-01).
- **Assignment semantics widened:** the `assigned_to=<uid>` list filter, the companion `mine`/`unassigned` queues and the "unassigned" counters now match *any* assignee role (primary OR co) — "tickets person X works on" is complete. `by_assignee` analytics stays primary-only (accountability, spec AS-06); a new `by_any_assignee` counter reports the any-role workload metric (NH-07). CSV export gained a `co_assignees` column (NH-03).
- **Ticket teams:** staff can assign a Nextcloud group as a persistent team (`assignable-groups` roster is members-or-admin gated, counts+fits only — no member-uid enumeration); members are fanned out as co-assignees under the cap. A member of a queued team can **claim** the ticket, becoming primary (queued team rows clear, status `new`→`in_progress`). "My team tickets" quick filter on the list.
- **Notifications & activity:** co-assignees join the recipient union for ticket events (capped, guests excluded); new activity subjects for co-assignee add/remove and team assign/claim; companion push `notifyCoAssigned` fans out to added co-assignees; SLA breach alerts bucket by primary ∪ co so co-only tickets no longer fall into the admins/unassigned path.
- **Merge/delete/uninstall hygiene:** merges transfer non-duplicate co rows and demote a displaced source primary to co-assignee (EC-10); purges, dependency analysis, upgrade backups, uninstall drops and config-transfer manifest all cover both new tables.
- **Escalation rules (NH-04):** new action "add co-assignee" — adds the user as co-assignee when a rule fires (primary untouched; cap-respecting, per-ticket skips logged). New bulk action "Add co-assignee" applies one co-assignee to up to 100 selected tickets with per-ticket skip reporting (NH-06); kanban cards show a co-assignee avatar stack (NH-05).
- **Companion (mobile):** inbox gained the `team` queue (staff only), ticket detail shows the assignees payload (`assignees`, `teams`, server-computed `claimable`), and a new AssigneesSection manages co-assignees, team assign and claim through the same CAS-guarded companion endpoints (NH-02).
- **Inbound mail review queue:** mail that was set aside instead of becoming a ticket or comment (sender not authorized, no matching ticket, invalid reply token, blocked by safety limit or mail policy, empty/unreadable) is listed on an admin-only review page with sender, subject, received time and reason, and the inbound status card now links to that list with the real set-aside count plus a dismissable notice. The list is read-only: messages stay unread in the mailbox for review in the mail client — TicketCheck does not re-file, delete, mark-read or otherwise change mailbox messages from this page.
- **Assignee filter picker (issue #10):** the "Assigned To" filter on the ticket list and the Kanban board is now a searchable combobox — type a name to filter tickets by any assignable agent, in addition to the fixed Anyone / Unassigned / Me options. Suggestions come from the same assignable-staff roster as assignment itself (`GET /api/tickets/filter-options?type=assignee`) and scope to the selected project filter; an applied filter shows the resolved display name, including for users picked via a saved view or a direct `?assigned_to=<uid>` URL.
- **Project group membership:** a project can now link Nextcloud groups to a project role — group members get an effective project role (direct ∪ linked legs, max rank wins) so ticket access, assignable search and project notifications fan out automatically without materializing member rows (new schema `hd_proj_groups`, unique `(project_id, group_id)` idempotency anchor, 50-link cap, 500-member expansion cap with deterministic truncation). Project managers link/unlink/change roles from a new "Linked groups" card on the project detail page — ARIA combobox search (min 2 chars, so the group directory is never dumped), a >50-member volume hint, provenance badges ("via {group}") on the members list, and a stale-group badge when a linked group is deleted (rows are never auto-removed, access just stops applying). Reserved staff groups (`helpdesk_*`, `admin`) are rejected, `helpdesk_customers` members are always excluded from resolution, and group-removed members keep a direct-membership leg only — links never escalate to management. Activity events fire on link/unlink/role change; config-transfer, upgrade backup, uninstall drop and deletion cascade all cover the new table. The companion needs no changes — expansion is server-side and the assignable response shape is frozen by a contract test.
- **Per-project requester intake (issue #16):** internal requesters can now submit tickets directly into specific projects instead of every requester ticket landing unprojected in the central triage queue. Each project gets a requester intake setting (`closed` / `all` / `groups`, default `closed` — zero behaviour change for deployments that configure nothing) with a link table for per-project requester groups. The portal create form gains a project picker for requester actors listing intake-enabled active projects plus any guest-access grants, with an explicit "General request (no project)" option; submission access exposes only the requester's own tickets in that project and never widens staff visibility.

### Added (workflow statuses + Nextcloud Files attachments)
- **Dynamic custom ticket statuses:** administrators can define their own statuses (per-locale labels, order, lifecycle class open/waiting/closed, enable/disable) in settings alongside the four protected builtin statuses. Custom statuses render everywhere the builtin ones do — list/detail/portal/Kanban columns, filters, exports, dashboard, activity and the companion app — and lifecycle-aware logic (open vs waiting vs closed) follows the registry instead of hardcoded keys. Deleting a status that tickets still use requires choosing a reassignment target, applied transactionally; builtin statuses cannot be deleted, disabled or re-classed, and legacy alias keys (`closed`, `resolved`, `working`, …) keep normalizing exactly as before. Status catalogs export/import between instances as upsert-only catalog data (never destructive), ride the config-transfer manifest and the upgrade backup/restore tables.
- **Reopen rule expansion:** reopening is lifecycle-driven — any status whose class is *closed* can reopen toward the open side of the graph instead of only the builtin `done`. This is an intentional behavior widening over pre-registry versions and applies uniformly on web, portal and companion.
- **Attach from Nextcloud Files:** staff and eligible portal users can attach existing Nextcloud files to tickets (standalone card, reply composer, create/edit flows) in addition to device upload. Files are **copied** at attach time — the ticket keeps an immutable byte snapshot, so later edits/moves/deletions of the original never change or break the attachment, and deleting a ticket attachment never touches the user's original file. Copies enforce the same extension/size validation as uploads, are actor-scoped to the picker's own Files view (no admin/service-account resolution, guests never reach Files), and ride the same merge/orphan durability rules as uploaded bytes.
- **Companion Files browser (mobile):** the ticket detail screen gained an "Attach from Nextcloud Files" browser shared across the Check app family — folder navigation, copy-semantics notice, offline-capable (browsing is honestly unavailable offline; cached tickets stay read-only) and capability-aware (hidden when the server predates the feature). The companion also renders dynamic statuses end-to-end: registry-driven bulk transition targets, server-localized labels everywhere, exact legacy behavior against pre-registry servers.

### Changed
- **License and Support & us settings pages restored:** the `license` (mobile seat management) and `support` (Check Partner / invoiceable services / Sponsors) settings sections are routable again — sidebar sub-nav, in-page chip bar, legacy-anchor forwarding and the dedicated e2e specs all cover them once more. `SettingsSectionCatalog::HIDDEN_SECTIONS` is now empty.
- **German copy polish on the restored pages:** fixed the "Offen-Source" heading typo, aligned the `support` chip label with its page title ("Hilfe & Support"), unified seat wording to "Plätze", normalized "abrechenbar" spelling, and matched the commissioned-feature button to its card title. Four shared license-page strings that used informal "du" inside the formal UI were corrected to "Sie" in the family pack (customercheck keeps its informal register via the pack's `informal/` overlay), and the Russian catalog gained the four license-error messages that previously fell back to English.

### Fixed
- **Inbound review count stuck at zero:** the set-aside-mail count on the inbound (IMAP) status card always showed 0 on real installs (and the "Review set-aside mail" link never appeared), even when mail had been set aside. The dependency-injection factory for the inbound-mail config service omitted the message-mapper argument, so the counter silently short-circuited to zero — while unit tests (which inject the mapper directly) and mocked-API e2e stayed green. The factory now wires the mapper, and an unmocked e2e leg (real seeded rows, no API stub) guards the count and the review link.
- Co-assignee set updates validate the entire posted CSV *before* the ticket row is written — a rejected set can no longer leave field edits half-applied.
- `IGroupManager::getUserGroupIds` is now always called with an `IUser` object (resolving the uid first, fail-closed on missing users) — a raw uid would have TypeError'd on the team queue and roster paths.
- **Unreadable collected mail (issue #11):** inbound ticket/comment bodies are now normalized through `MailToText` — HTML-only mail is converted to real plain text (script/style source dropped, block boundaries become line breaks) instead of rendering as raw markup, and MIME parts decode by their declared transfer encoding *and* charset, so non-UTF-8 mail (e.g. windows-1250 quoted-printable) no longer arrives as mojibake. A `text/plain` part that actually carries a full HTML document is detected and converted the same way; when no `BODYSTRUCTURE` is available the best readable MIME leaf is extracted instead of storing boundary/base64 soup.

## 2.7.0 - 2026-11-23

### Added
- **Companion quick actions (mobile):** ticket push notifications now carry an Expo `categoryId`, so the companion can offer tap-level actions — **Reply** (opens the ticket with the composer armed), **Resolve** and **Reopen** (each opens the ticket with a confirmation sheet that names the current→target status). Actions never mutate from the notification itself: the confirm sheet is armed only after a fresh server-side ticket load and is disabled with a visible reason when the target transition is no longer allowed, so a stale or deleted ticket can never write back.
- **Canned replies (mobile):** agents get a template picker in the ticket composer — grouped by category with search — fed by two new read-only companion routes. `GET /companion/api/v1/templates` returns metadata only (`id`, `name`, `category`); `POST /companion/api/v1/templates/{id}/process` renders the body with server-derived ticket/agent variables (caller-supplied variables are ignored), so template content never sits in the list payload and the processed body is inserted at the cursor without touching the rest of the draft.
- Companion bootstrap now reports `capabilities.quickActions` (mirrors live push delivery) and `capabilities.templates` (agent role), so older and newer app/server combinations degrade cleanly in both directions.

- **Account-less customer mail (issue #9):** tickets whose `customer_email` has no matching account or portal identity now receive the same customer-side notifications as portal guests — ticket creation, updates, comments and status changes — on every entry point (web, customer portal, mobile companion, inbound mail, escalation facades). The external leg reuses the tokenized Reply-To/thread anchor so customers can answer by mail when inbound routing is configured; when it is not, the message carries no dead portal link. Address claiming is shared across guest-access, requester, creator and raw legs, so an address covered by an account (including one that opted out of mail) is never mailed twice, and account suppression can never be bypassed by the raw leg. Sends are capped at 5 per ticket+address per hour (ledgered in `helpdesk_mail_outbox`), placeholder/daemon/self-author/own-inbound addresses are never mailed, and suppression decisions are logged reason-coded with hashed candidate identifiers, never raw addresses.
- New admin setting **"Send notifications to customers without an account"** (`external_customer_mail_enabled`, default: on) in the E-mail settings section; it isolates only the external leg — all account-bound recipient legs are unaffected.
- Every external-recipient mail now carries a per-ticket **"Stop receiving e-mails about this ticket"** link. The link opens a public confirmation page (token-signed, no e-mail address in the URL or in logs); confirming records a per-ticket opt-out that suppresses future external sends for that ticket only.
- When the hourly cap suppresses external customer mail, the dropped events are now recovered by a new hourly background job: instead of silent loss, the customer receives **one summary e-mail** per ticket+address per hour ("N updates in the last hour"), deduplicated and rate-limited like the live leg, honoring opt-out and the kill switch.
- Staff viewing a ticket whose customer address has no account get an **"Invite to portal"** action that creates (or reuses) the guest identity, grants the ticket's project, and sends the existing magic-link invite mail.
- The staff create form now hints that an empty customer e-mail falls back to the agent's own address and when customers actually get mail.

### Changed
- Customer-facing notification fan-out moved from controllers into the service layer (`TicketNotificationDispatcher` invoked by `TicketService`), so web, portal, companion and inbound writers produce the identical recipient set and previously silent paths (companion comment/status/assign mail) now notify consistently. Notification dispatch remains strictly soft-fail: mail errors never turn a committed mutation into a client error.
- Outbound mail logging no longer records raw recipient addresses — log lines and error contexts carry a hashed local part plus the domain instead.

### Fixed
- A comment-notification hand-off captured the ticket by value inside the workflow lock, which silently suppressed customer comment mail on one path; the closure now hands the ticket out by reference.

## 2.6.3 - 2026-11-20

### Added
- **Comment lifecycle management (issue #6):** staff can edit any comment, switch a comment between customer-visible and staff-only internal note, and soft-delete it (staff see a "deleted by" note in the thread, customers see a clean thread); helpdesk admins can purge deleted comments permanently for real erasure. Comment authors can edit or delete their own comments within a configurable window (`comment_edit_window_minutes`, default 24h). Edited comments carry an "(edited)" marker on every surface, and edits, deletes, purges and moves are written to the activity log. Available in the web UI and the mobile companion.
- **Selective comment and attachment transfer (issue #7):** staff can select individual comments (bound attachments travel with them automatically) and standalone ticket attachments and move them to another ticket via a search picker. Moves keep the internal flag and original timestamps, clear checklist bindings, are idempotent against retries, and leave an audit line in both ticket threads without leaking the counterpart ticket number to readers who cannot see it. Available in the web UI and the mobile companion.
- **Russian (ru) localization (issue #8):** the app is now fully translated into Russian, including the mobile companion.

### Changed
- The "Mobile license" settings section is hidden until the Prototype Fund grant period ends — the mobile companion cannot launch before that, so the purchase/seat page is temporarily unreachable. The section, its API and all restore wiring stay in place for re-enabling (planned on/after 2027-01-15).

### Fixed
- App-Access user picker: visible "Searching / no matches / search failed" status (aria-live) instead of a silently empty dropdown; Enter picks the highlighted or first result; in-flight searches are aborted on short queries (same for the group picker).

- A non-member carrying `core.defaultapp=ticketcheck` with no provenance at
  all (no flag, marker, or firstrunwizard sentinel — e.g. a mid-write
  leftover) is now unpinned at the next login too, matching the upgrade
  repair step's every-update policy instead of staying trapped until the
  next release (issue #4 follow-up). `files.quota` remains marker-gated so
  admin-set `0 B` quotas are still never touched
- Customer-side comments now actually trigger companion notifications: a
  stale `$user` reference left over from the actor refactor made the
  notification call throw inside its own soft-fail handler, so
  `notifyPublicComment` silently never ran for `addComment` replies
- Settings group pickers (extra groups + requester groups) now flag
  deleted Nextcloud groups with a "Group not found" badge instead of an
  indistinguishable raw group id, so admins can spot and remove stale
  access config
- Dual-role staff (staff group + `helpdesk_requesters`) no longer dead-end
  on their own customer-side tickets: `canPortalViewTicket` unions
  requester-scoped access with staff visibility, so the "My requests"
  deep-link, replies and attachments now work for project members too.
  Dual-role staff may rate their own done tickets (but never other
  customers'), and `/portal/logout` + `/portal/change-password` no longer
  end or misrender their NC-managed session
- **Localization catalog heal** (post-seal corpus pass): restored ~190
  zh_CN/zh_TW strings that were cut mid-sentence plus a truncated Danish
  fragment; fixed a Spanish negation inversion and wrong-word renderings,
  a Swedish wrong-sense value, and Russian entries that dropped clauses
  from their English source

## 2.6.2 - 2026-11-14

### Fixed

- Former guests whose `core.defaultapp` pin was written without provenance
  markers (pre-flag releases) and whom the one-time upgrade repair never
  reached now self-heal at their next login: the `firstrunwizard` `999.0.0`
  sentinel — a value only this app writes — now doubles as provenance for
  the pin pair, so a marker-less former member is unpinned instead of being
  trapped in a portal redirect loop forever (issue #4 follow-up). The
  `portal_pins` provenance flag is also stamped before the pins themselves,
  so a mid-write failure can no longer strand an unmarked pin, and the
  upgrade repair no longer aborts the whole heal when the group-backend
  member lookup or the pin enumeration throws
- Guest creation now stamps the `guest_created_at` provenance marker before
  the `0 B` quota it vouches for, matching the login path: a crash mid-write
  can no longer strand an upload-disabled account whose quota pin no
  cleanup path would ever touch

### Added

- converge on shared family license page (_shared/license-page)

## 2.6.1 - 2026-11-13

### Fixed

- re-sync pack — promote <=480px sheet rule to dialog.tc-dialog
- margin:auto on pack dialog — NC core reset uncenters top-layer dialogs
- render sign-in/sessions page inside the portal shell
- zh_* in parity rosters + bidirectional catalog guards
- armor body-mounted overlay close controls against core repaint
- sync config-transfer pack — schema cache, file-input specificity, sheet clip
- armor .tc-btn--ghost — variant rule + cascade-guard exclusion
- catalog + translate 21 runtime strings invisible to coverage gate
- pack re-sync — positional vsprintf interpolation in js t() helper
- pack re-sync markQueued/closed-dialog + probe leg emitters
- catalog transfer strings + synced pack hardening
- nl Resources label consistency + form rhythm classes
- use tc-space tokens in guest-portal + exempt pre-auth templates
- realign catalog key order to en.json after kb delta
- knowledge-base service/editor + portal snapshots
- heal stranded pre-flag guest pins once at upgrade
- provenance-gate guest-pin self-heal + portal error ink
- keep block-tail fail-closed; pin group-ensure flag on verify
- unpin guest zero-quota on removal too
- unpin stale defaultapp on removal + harden login path
- SLA targets table scrolls inside tc-table-wrap--form at <640px
- staff-page wizard chrome + modal field skin (cramped_form_controls sweep)
- SLA form controls carry family skin (cramped_form_controls)
- tr plural rule, %n view keys, atlas authz coverage
- field-level SLA errors + post-merge papercuts
- deactivated accounts leak into escalation targets + policy preview
- migrated NC guests got empty portal — isGuest() group-checked canonical actor
- OAuth Connect dead for every admin — GET oauth/begin 412
- OTP send dead on ported hosts, migration wizard 412 on GET
- r27 closeout — unhide OTP code block (dead-end), regression spec
- r26 closeout — opaque auth card + migration wizard chrome
- r26 critic closeout — grant/revoke referent resolution, reused flag, wizard craft wave
- harden guest-portal delta — 404 uniformity, unique-conflict paths, l10n
- check the remote peer address after connecting
- Users removed from `helpdesk_customers` no longer stay pinned to the
  TicketCheck portal: the `core.defaultapp` user value the app sets at
  guest login is now cleared on group removal and self-heals on the next
  login for anyone already stuck (there is no user/admin UI for the
  per-user default app, issue #5). The guest zero-quota isolation write
  (`files.quota` = `0 B`) is unpinned the same way — a removed guest kept
  a 0-byte quota and could not upload files. The unpin is strictly
  provenance-gated: only values the app itself wrote are removed (marked
  via `ticketcheck.guest_created_at` / `ticketcheck.portal_pins`), so
  admin-set quotas and default-app choices are preserved — including an
  admin-assigned `0 B` upload-disabled quota on an account the app never
  created. Users pinned by versions that wrote no provenance (member
  logins before `portal_pins` existed) are healed once at upgrade by a
  post-migration repair step: non-members lose the
  `defaultapp`/`firstrunwizard` pins outright, and current members get
  the provenance flag stamped — including the originally reported stuck
  cohort. Guest login handling and the boot-time guest gate are also
  hardened so a failure there can no longer turn a member's login into
  an internal server error
- Creating or renaming a customer to a name or e-mail address that already
  exists now shows a clear "already exists" message (HTTP 409) instead of a
  generic error — duplicate rows were previously only rejected by an opaque
  database error (customer report 2026-11-04). Customer writes are now
  atomic (a failed project assignment rolls back instead of leaving an
  orphan record), and over-length names are rejected with a field-level
  message instead of a database error
- App admins (Nextcloud admins, helpdesk_admins group, dedicated app-admin
  users) can now manage team members and roles in every project — the
  previous seed-only restriction (only on projects without any admin) was
  inconsistent with the rest of the app's admin surfaces
- Adding a member to a nonexistent project no longer returns success and
  writes an orphan member row; the endpoint answers a uniform 404
- Removing or demoting the last project admin is no longer a dead-end
  lock — app admins remain the recovery path on admin-less projects
- Project members card no longer a silent dead end: when the "Add team
  member" form is hidden (no manage rights, or an empty eligible-user
  picker), the roles card now explains why — staff-group gate info for
  managers plus an NC-admin-only link to user management, and a quiet
  "managed by project admins" hint for everyone else (customer report
  2026-11-04)

### Added

- config & data transfer — encrypted test→prod pack
- queueCounts gains unassigned/SLA-breach/hasTickets for Home badge
- configurable SLA targets per priority and business hours
- add Turkish (tr) translation

### Changed

- pack re-sync — replace-confirm token width (cramped_form_controls)
- l10n: complete translations across the app language set
- cover sla section in settings multipage spec
- l10n(tr): complete catalog against current main + canonical format
- change-password leg asserts migrated-guest sessions redirect (D-T13)
- sidebar-stats leg uses a page that renders for migrated guests
- pin e2e multipage spec list to routable catalog — resources leg missing
- release notes drafted from post-tag commits

## 2.6.0 - 2026-11-03

### Added

- Passwordless guest portal: e-mail OTP (6-digit, SHA-256 at rest, ≤5
  SQL-fenced attempts) + single-use magic links, app-owned `tkc_portal`
  sessions (30 d sliding / 365 d absolute) with a bound `tkc_csrf`
  double-submit token, uniform no-oracle login responses
- Guest identities in `helpdesk_guest_identity` with `portal:<id>` actor
  strings, alias table for the staged NC-guest migration, migration wizard
  + `occ ticketcheck:guests:migrate|--rollback|--purge-disabled`, nc_fallback
  bridge, S3 door flip, S4 disable, S5 upgrade gate repair step
- Guest mail outbox with idempotency keys, new-device notices, invite mails
  (magic link, never a password), migration announcements drained before S3
- Staff API for identities (`/api/identities/**`), sign-in/sessions page,
  companion client device tokens (`/companion/api/v1/client/**`, §10.7),
  per-identity e-mail prefs and locale, GDPR disable/erase flows
- `PortalActorResolver` as the single actor authority; tickets, comments,
  watchers, prefs, e-mail, and inbound mail resolve `portal:` actors

### Security

- No plaintext passwords, OTPs, magic tokens, or session tokens persist
- Public portal routes enforce SameSite=Lax HttpOnly Secure cookies,
  Origin checks, AnonRateLimit, and brute-force throttling

### Changed

- All `/portal/**` routes are `#[PublicPage]`; per-ticket access is still
  enforced by `canViewTicketWithProjectAccess`
- `PermissionService` resolves canonical `portal:<id>` actors when a
  `PortalActorResolver` is present (legacy signature still works)

## 2.5.1 - 2026-10-25

### Fixed

- strip injected ZWSP pairs + doubled tokens from sv/pt_BR catalogs
- drop unresolvable /apps/settings/* guest allowlist entries
- staff redirect targets ticket.create, not dead app.index
- sync check-dates programmatic-write repaint (canonical 2026-10-22)
- align media-boundary literals with 768.98px migration
- migrate media boundaries to 769px/768.98px family convention
- purge donor-language bleed and mangles from sv/nb/pl catalogs
- card-header actions + atomic controls clipped at 320px
- plural msgid shipped python-repr strings in 8 catalogs
- meta pills crushed under action buttons at tablet widths
- screenshot-matrix spec — client-side theme + attached-state waits
- post-seal reverify — check-dates style pair, table wrap path, mutation baseline guard
- dark-theme accent-ink token + e2e user-state reset

### Added

- show BMFTR Förderkennzeichen 16IS26S24 + shared-pack resync

### Changed

- assert intro substitutes %s, never literal (shared pack re-sync)
- normalize tarball modes + host-side signature audit (GH #47)

## 2.5.0 - 2026-10-19

### Added

- **Dynamic ticket categories:** categories are now managed entities (DB-backed, editable in settings) instead of a fixed list — administrators can create, rename, and reorder them per workspace.
- **Token-bound thread anchoring for inbound replies:** outgoing ticket mail now stamps HMAC-bound `Message-ID`/`References` roots, so replies whose plus-tag or subject were mangled in transit (gateways, Exchange rewriting, forward-then-reply) still land on the right ticket — while a fabricated `In-Reply-To` is classified `ignored_bad_token`, never a comment.

### Security

- **SSRF TOCTOU on mail dialers:** IMAP/SMTP connections now validate the peer IP after dialing, and private-host dial-out stays behind the explicit opt-in on all dial sites.
- **Strict integer route params:** all 84 integer-id route parameters carry `\d+` requirements — malformed ids (`9x`, `2e3`, `3.5`, `%209`, …) are rejected at routing with 404 instead of reaching int-typed controller params.
- **CSV formula guard completed:** the export guard now also covers the VT (`\x0B`) lead marker, completing the `= + - @ TAB CR VT` set.

### Fixed

- **Inbound mail save→test→enable orchestration:** a stored `tls` vocabulary now maps to STARTTLS on connect (previously detected endpoints were persistable but undialable); the truncation marker survives quote/signature stripping; the UID cursor is preserved on re-enable when `UIDVALIDITY` is unchanged; enable is gated on a test that covers the saved config.
- **Write-failure honesty:** settings rename inputs now revert and announce failure on 422/500 instead of leaving stale text behind; same hardening for KB category rename/reorder.
- **Uniform API error envelope:** `/api*` and `/companion/api*` return a consistent JSON error envelope on 500 instead of an HTML error page.
- License "valid until" dates now resolve to the local calendar day.
- Portal-home tickets table no longer clips at the screen edge.
- shared e2e instance-lock harness
- app-feedback footer parity + contract test sync
- e2e: self-healing fixture for inbound-mail settings spec
- close verify:ui gate debt + 414px matrix coverage
- nh-04: token-bound thread anchoring for inbound replies
- atlas round2: atomic stale-claim reclaim + mobile routing table + flake hardening
- a11y: wrap inbound routing table in tc-table-wrap + add section to a11y matrix
- inbound-mail: close critic advisories + align e2e origin
- pin int-id route params \d+; CSV guard covers VT

- Tokenized Reply-To (`+{ticket}-{token}@`) binds replies to the ticket's customer address; replies from other addresses are triaged, not merged.
- Inbound attachment ingestion with size/count/type validation, wire-size accounting, and quarantine reporting in the ticket body.
- Outbound mail through the configured mailbox SMTP (AUTH LOGIN / XOAUTH2, STARTTLS/SMTPS) when enabled — replies then land back in the watched mailbox.
- Recipient-key routing: plus-tag or alias addresses map inbound mail to a project and category.
- New settings sub-page "Inbound mail" with save → test → enable flow, OAuth connect for Google/Microsoft, and live status (last sync, backlog, errors).
- Security hardening: TLS verification on by default, private-host dial-out behind an explicit opt-in, no-reply/auto-responder suppression on all outbound, dedupe claims in `helpdesk_inbound_msgs`, exponential backoff on connection errors, 30-day retention purge.

### Fixed
- Guest customers can now open tickets that were created by inbound email (portal view no longer 404s on `created_by` markers).


All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 2.3.14 - 2026-10-10

### Changed

- shared app-feedback render (focus-ring + toast-dedup SSOT)
- Atlas farm v3.5.14: contrast/invalid-border fixes + l10n sweep + assign 422 + merge guard

## 2.3.13 - 2026-10-04

### Fixed

- Merge dialog now closes on Escape in every state — it previously stayed open while the merge-target picker was visible, and the native cancel event can be suppressed by other Nextcloud apps.
- API hardening: stricter request validation and error paths.
- Localization fixes.

### Changed

- Atlas v3.5.14 verification pass: expanded contract coverage; store screenshot origins stabilized.

## 2.3.12 - 2026-10-02

### Fixed
- App Store screenshots now point to GitHub-hosted assets in `screenshots/appstore/`. The previous `nextcloud.software-by-design.de` URLs were reachable from browsers but not successfully fetched by the App Store's image-cache worker, so the listing showed `[Screenshot]` placeholders. Using the public GitHub `raw.githubusercontent.com` origin and a new `appstore/` path provides fresh cache keys and a host known to work with `usercontent.apps.nextcloud.com`.

## 2.3.11 - 2026-10-02

### Fixed
- App Store screenshots now use stable, publicly deployed `nextcloud.software-by-design.de` image URLs. This gives App Store ingestion fresh cache keys and avoids the stale `File not found` entries previously cached for the GitHub-hosted URLs.

## 2.3.10 - 2026-10-02

### Fixed
- App Store screenshots now use whitespace-free URL values, preventing the App Store image proxy from treating XML indentation as part of each URL and returning `File not found`.

## 2.3.9 - 2026-10-02

### Added
- **Companion idempotency:** companion mutations accept an optional `X-TC-Idempotency-Key` header (or `idempotencyKey` body field) — a replayed key returns the original result instead of creating a duplicate row (lost-200 / offline-queue double-submit protection, 24 h TTL, scoped per user + route). New `tc_idempotency` table via migration `Version4215Date202610020000`, cleanup via `IdempotencyPurgeJob`.
- Shared field-level error rendering (`js/common/field-errors.js`, `css/common/field-errors.css`): server `fields` error maps now render inline per named control with `aria-invalid`.

### Fixed
- **Companion auth precedence:** a stale session cookie could shadow a valid `Authorization: Basic` credential on `/companion/api/v1/*` (core resolves the cookie session before Basic). `ClientLicenseMiddleware` now treats the explicit credential as authoritative — on identity mismatch the session is re-authenticated (throttled) with it; invalid Basic + foreign cookie returns 401. Web/session auth unchanged.

## 2.3.8 - 2026-09-28

### Added
- Migration `Version4212` covering permission-service schema needs; UI-API contract registry.

### Fixed
- Companion auth throttle returns JSON; compare-and-swap TOCTOU closed by locking the watch under TicketWorkflowLock.
- Tickets list skip-link selector against Nextcloud core collision; mobile-nav, dialog and screenshot-baseline hardening from Atlas passes.
- **Session CSRF guard:** new `SessionCsrfMiddleware` re-validates the request token server-side for every session-authenticated mutation — including routes marked `#[NoCSRFRequired]` and requests carrying `OCS-APIRequest` (a client-controlled header that tells Nextcloud to skip its CSRF check). Basic-auth companion calls and anonymous requests stay exempt; a forged request can no longer opt out of CSRF.

## 2.3.6 - 2026-08-13

### Changed

- Packaging release: version bump for ready4upload / production archive (local install already at 2.3.5).

## 2.3.5 - 2026-08-02

### Changed

- Packaging release: version bump for ready4upload / production archive (local install already at 2.3.4).

## 2.3.4 - 2026-08-02

### Changed

- **Companion invoicing deep links:** Ticket detail and customer detail can open a companion invoicing app's receivables filtered by ProjectCheck `customerId` (TicketCheck customer ids are PC customer ids — no invented name-search mapping), shown only when that app is installed and enabled.

## [2.6.0] — 2026-11-05

### Added

- + NC-guest account migration
- + surface/gate/notification coverage
- — settings CRUD, picker, companion

### Fixed

- — GET oauth/begin 412
- hosts, migration wizard 412 on GET
- — unhide OTP code block (dead-end), regression spec
- — opaque auth card + migration wizard chrome
- — grant/revoke referent resolution, reused flag, wizard craft wave
- — 404 uniformity, unique-conflict paths, l10n
- + legend overflowing at phone width
- + link the existing record
- site
- + %n ticket totals for all locales
- name/email + atomic writes
- + no more silent dead ends
- $resourceKeys in the idempotent closure
- — background:→background-color: on select-matching rules
- + resources redirect test stub
- + agreement/doubled-token sweep
- coverage
- — l10n, tint fill, keyed-import idempotency, guard TOCTOU, spec holes
- break-word)
- 320px
- alternation
- lock
- surfaces

### Changed

- createCustomer
- — regen sync, no semantic change
- ownership
- — atlas-farm artifacts, docs and l10n batch 2026-10-25
- Fund
- side
- side

## [2.3.3] - 2026-08-01

### Changed

- Release packaging for multipage settings and companion access hardening (routes, access picker, settings redirect/chip bar, locale sync).

## [2.3.2] - 2026-07-31

### Changed

- **Multipage settings:** Split the admin settings mega-page into `/settings/{section}` sub-pages (Access, Email, Knowledge base, KB categories, Escalation, License, Support) with sidebar sub-nav, in-page chip bar, legacy `#anchor` forwarding, and section-scoped template data.

## [2.3.1] - 2026-07-30

### Security

- **Companion API hardening:** seat gates on power routes; app-password session proof; honest push capabilities; attachments, filters, watchers, create, and bulk require seats so the official companion cannot bypass licensing or leak guest `RoleDenied` UX; CAS / conflict handling on concurrent updates.

## [2.3.0] - 2026-07-27

### Added

- **Companion S0 (TKC2):** `TKC2` license tables (`tc_license_state`, `tc_mobile_seats`), seat assignment UI, companion JSON API under `/companion/api/v1/*`, `ClientLicenseMiddleware` (402/403 on Basic-auth companion only; web staff + guest portal ungated), bootstrap with signed envelope, NC Notifications for assignment and guest/public comments, capability `ticketcheck.companion.min=1`.

## [2.2.33] - 2026-07-27

### Fixed

- **Upgrade backup restore:** appdata folder restore clears in place when delete is permission-blocked (e.g. root-owned `kb-images` leftovers) and fails closed with actionable errors instead of opaque `NotPermittedException` mid-restore.

### Changed

- **Visual/architecture epic closure:** Settings uses `renderAppPage`; deletion modal wraps `TicketCheckComponents.openModal`; accessibility helpers folded into `common/nav` + `form-validation`; user-facing copy prefers TicketCheck (group IDs unchanged); ARCH-22 EntryController rename waived in `docs/ARCH-STATUS.md`.
- **Sign-off docs:** `docs/ARCH-STATUS.md`, `docs/VISUAL-SIGNOFF.md`, `docs/AUDIT-UAT.md`, `docs/WORKFLOW-SCOPE.md`.

## [2.2.32] - 2026-07-24

### Security

- **removeLinkByPair linked-id oracle closed:** controller resolves+edits both route and linked tickets before pair remove; service pre-lock authz maps missing ≡ foreign to `ticket_not_found` (no lock burn, no 400 `invalid_parameters` vs 404 split).

## [2.2.31] - 2026-07-24

### Security

- **removeLink oracle closed:** ticket authz runs before any link lookup (controller + `removeLinkForTicket`); missing and foreign tickets share `ticket_not_found`; missing links after authz map to `invalid_parameters`.
- **Link/watcher pre-lock authz:** `addLink` / watcher add/remove refuse foreign tickets before taking exclusive workflow locks (merge-style), closing lock-burn and residual probe paths.

## [2.2.30] - 2026-07-24

### Security

- **Portal download existence oracle closed:** missing ticket now returns the same `ticket_not_found` body as foreign-project deny (no more `ticket_or_attachment_not_found` leak). Survivor hop failures are also uniform 404.
- **Inbound process rejects are opaque:** after valid signature, failed `processWebhook` responses always use `invalid_payload` (details stay in logs only) so missing ticket vs unauthorized sender cannot be distinguished over the webhook.

## [2.2.29] - 2026-07-24

### Security

- **Bulk action existence oracle closed:** missing and foreign-project IDs both return `ticket_not_found` (no more `operation_failed` via premature `ticketMapper->find`). Guest / non-overview callers get 403 before any resolve.
- **Portal + assign email soft-fail is Throwable-complete:** create/reply/upload portal notifications and staff assign email no longer let `Error` escape into a false 400/500 after a successful persist.

## [2.2.28] - 2026-07-24

### Security

- **Staff mutate existence oracle closed:** update/updatePost/delete/changeStatus/assign/addComment/uploadAttachment/deleteAttachment/searchAssignableUsers/bulk and the edit form now treat missing and no-project-view as uniform `ticket_not_found` (404); capability deny on a viewable ticket stays 403.
- **Comment/status/assign soft-fail notifications:** email/activity failures after a successful mutation no longer return false 400 (retry → duplicate comments).
- **Split missing/foreign oracle:** missing source and no project view throw `ticket_not_found` (same client mapping as Permission denied), not `split_failed`.
- **Dead createWithAttachments() delegates to store()** so unrouted callers cannot drift from live create compensation.
- **Single-file upload outer catch is Throwable** (staff + portal) so Error after persist returns JSON 400 instead of an uncaught 500.

## [2.2.27] - 2026-07-24

### Security

- **Live-path orphan attach coverage:** staff create compensation tests target routed `store()` (not dead `createWithAttachments()`). Portal create/reply Error compensation covered with mutations that kill narrowing compensate to InvalidArgument only.
- **Portal reply Error align with create:** reply attach wraps `Exception` as upload failure but lets `Error` bubble so comment-level Throwable compensate runs; store/reply outer catches are `Throwable` so guests get JSON 400 instead of an uncaught 500.

## [2.2.26] - 2026-07-24

### Security

- **Create/reply orphan ticket/comment on Error closed:** staff create/store and portal create/reply delete the new ticket/comment on any attach-batch `Throwable` (not only InvalidArgument / ticket_not_found). UpdatePost field-fail compensate also uses `Throwable`.

## [2.2.25] - 2026-07-24

### Security

- **Staff attach batch compensate is Throwable-complete:** `handleMultipleFileUploads` matches portal — partial uploads are cleaned up on `Error` as well as exceptions.
- **Split commit-under-lock proven:** positive unit test + mutation that moves commit after lock release is killed.

## [2.2.24] - 2026-07-24

### Security

- **Inbound replay claim-before-process:** fingerprint is set under the exclusive lock before `processWebhook`, so crash/timeout after a successful comment cannot double-post on provider retry; failed processing releases the claim.
- **Portal attach oracle completes legacy missing-row:** `Ticket not found` (TicketService) maps like `ticket_not_found` (uniform 404, not upload failure).
- **Split commits under workflow locks:** DB commit happens inside `withTicketLocks` (merge-style), closing the lock-release-before-commit window.

### Changed

- **Access-denied:** drop unused empty live-alert region (single assertive alert on the message only).

## [2.2.23] - 2026-07-24

### Security

- **Portal attach authz oracle:** mid-batch `ticket_not_found` is no longer masked as upload failure; create/reply compensate then return uniform 404.
- **Inbound rate-limit lock contention:** unit coverage for fail-closed `LockedException` → HTTP 429 after signature.

### Changed

- **Access-denied a11y:** assertive `role="alert"` on the message only (CTAs outside the alert), forced-colors focus on deny actions.
- **Support & Us:** forced-colors focus rings; absolute license CTAs get `noopener`; section/CSS mutation gauntlet + settings Playwright smoke.

## [2.2.22] - 2026-07-24

### Changed

- **Support & Us polish:** settings chrome matches sibling sections (no double card), Partner block is a real landmark `<section>`, active Block A–H copy in en/de l10n (stale intros removed), WCAG-friendly option grid styles kept.

### Security (prior)

- **Merge-safe attach compensate:** `deleteAttachmentWherever` follows rows moved to a merge survivor during create/upload races (staff + portal batches).
- **App-access deny UX unified:** `AppAccessMiddleware` rethrows so `GuestSecurityMiddleware` owns the terminal 403 (loop-safe logout / guest chrome). Access-denied CTA label matches action (`logout` vs `back_to_nextcloud`).
- **Attach authz denials stay 403:** `processSingleFileUpload` rethrows `AppAccessDeniedException` (no longer masked as upload failure).
- **Guest portal redirect-loop closed:** when `app_access_helpdesk_customers=no` (or deny on an allowlisted path), `GuestSecurityMiddleware` renders a terminal 403 access-denied page instead of redirecting back to `/portal` (`ERR_TOO_MANY_REDIRECTS`). Staff app-access denies also get a terminal 403 (never 302 `/`, which can soft-loop when defaultpage is TicketCheck). Denied guests are offered logout, not defaultpage bounce.
- **Access-denied landmark:** template uses `<main id="tc-denied-main">` for WCAG skip-target / landmark.
- **Portal create/reply attach batches** compensate this-request attachment IDs on failure (aligned with staff), then still delete ticket/comment as second line.
- **Staff `updatePost` attach-first atomicity:** multipart update uploads files before mutating ticket fields; failed batches leave fields untouched. Partial/this-request attaches are compensated on failure (including when field update fails after a successful batch).
- **Guest e2e auth:** global-setup writes `.auth/guest-storage-state.json` from `E2E_GUEST_USER`/`E2E_GUEST_PASSWORD`; portal smoke isolates guest storage from agent state.
- **Mutation gauntlet** for update attach atomicity (`tests/Mutation/run-update-attach-mutations.php`).
- **Portal/staff create+attach atomicity:** failed attach batch compensates by deleting the new ticket (no orphan ticket).
- **Portal reply+attach atomicity:** failed attach batch compensates by deleting the new comment; rate-gate no longer maps upload failures to HTTP 429.
- **`deleteComment` merge-safe:** resolves comment home (survivor after merge), fails loudly on lock/delete failure, retries once on mid-lock move.
- **Staff create/update notifications soft-fail** — email/activity errors no longer return 400 with a live ticket (duplicate-retry trap).
- **Staff create/update attaches fail closed** (no silent partial `success: true`).
- **Mutation gauntlet** for `deleteComment` compensation (`tests/Mutation/run-delete-comment-mutations.php`).
- **Portal `created_by_guest` reflects actual guest membership** (not always true).
- **Merge/link existence oracle closed:** non-editable targets map to uniform `ticket_not_found` (404); merge pre-checks authz before taking exclusive locks.
- **Inbound rate limit only after signature** — leaked webhook token cannot burn the per-IP quota with unsigned requests.
- **Split locks `[source,…children]` in one ascending set** after create (no mid-flight downward lock expansion).
- **Link remove requires canEdit on both endpoints** (aligned with add).
- **Portal create/reply attachment uploads fail closed** when any pending file does not persist.
- **Legacy GET `/tickets/{id}/export/pdf` retired (410)** — CSRF session-exfil (same class as CSV); use Export UI.
- **Ticket delete authz re-checked under workflow lock** (single + bulk) — closes demotion TOCTOU.
- **Attachment delete authz re-checked under workflow lock.**
- **Project member add re-asserts manage + role-rank under lock** (aligned with remove/role-change).
- **Portal survey + create-ticket re-check authz/project under lock/gate.**
- **CSP:** `CspNonceProvider` wraps private NC nonce manager; `CSPTrait` no longer uses `\OC::$server`; guest templates drop app-owned inline styles (KB images use width/height attrs).
- **KB sanitizer** promotes editor `--image-width/height` to HTML attributes (CSP-safe).
- **Authz re-checked under workflow lock** for status/assign/comment/attach (staff + portal) and bulk assign/priority/status — closes demotion/move TOCTOU beyond ticket update.
- **Attachment persist+insert under one ticket lock** (`addAttachmentFromUploadedFile`) — closes merge↔orphan file races; `comment_id` rebound under lock (portal rejects internal).
- **Legacy GET `/tickets/export/csv` retired (410)** — CSRF session-exfil closed; use Export UI/POST.
- **Forced-colors focus rings** extended to combobox options and filter-bar inputs.

### Changed

- Bulk delete button shown for helpdesk admins **and** project admins (`canBulkDeleteTickets`), matching API authz.
- Ticket form project combobox: `aria-required` on the visible search input (not the aria-hidden select).
- **Per-user KB helpful votes** (`hd_kb_helpful` UNIQUE article+user) — ranking inflation closed; idempotent re-votes.
- **Ticket update authz re-checked under workflow lock** (edit + project move) — closes check-then-act after concurrent move/demotion.
- **Ticket delete hops to merge survivor** before authz/cascade (aligned with analyze).
- **Portal KB helpful/comments share guest activity gate + ceiling** (includes KB comment/vote counts).
- **KB HTML sanitizer rejects external `img[src]`** (app-relative TicketCheck KB images only).
- **Attachment upload cleans staged bytes** when DB insert fails after persist.
- **Forced-colors focus rings** on merge/link pickers (WCAG 2.4.7).
- **Guest isolation is deny-by-default:** Boot intercept, template listeners, and `GuestSecurityMiddleware` now block any path not on `GuestAccessAllowlist` (previously a denylist / partial throw left `/settings/admin`, bare `/apps/settings`, and other non-`/apps/*` routes fail-open after logging). Personal settings remain allowlisted; CSRF token refresh added; `/core/` narrowed to js/css/img/l10n/preview only. Unit coverage for admin-settings deny and portal allow.
- **Internal-note attachments no longer downloadable by guests:** Portal and staff download paths deny attachments whose comment is internal unless the viewer may see internal notes (404, no enumeration).
- **Inbound email sender authz matches portal:** Only the ticket `customer_email` may post via webhook (not any guest with project access).
- **Generic inbound webhook requires HMAC signing secret:** Token-only generic webhooks return 503 until a signing secret is configured (Mailgun/SendGrid already fail-closed).
- **Dual-role guest+agent uses guest ticket scoping:** `helpdesk_customers` membership wins for ticket/project authz and internal notes (misconfiguration cannot grant portal “view all”).
- **Project delete cleans `hd_proj_members` and locks all project tickets before cascade.**
- **Guest rate ceiling is unified:** ticket create, replies, and attachment uploads share `countRecentPortalActionsByUser` (tickets + comments + attachments) over a 24h window — standalone uploads can no longer bypass the limit.
- **CSV formula injection neutralized** (`CsvFormulaGuard`) on admin export and ticket CSV download.
- **Rate-limit status API** returns only `{ allowed: bool }` (no counters for quota probing).
- **`closed_at` preserved** when re-saving an already-done ticket (resolution metrics stay honest).
- Removed dead unused guest upload allowlist constants from `CustomerPortalController` (single source of truth remains `AttachmentUploadService`).
- **Bulk actions no longer bypass TicketService:** assign/priority/status/delete go through the same merge-safe, locked service paths as single-ticket mutations (full cascade on delete; SLA recalculation on priority; status validation). Selection capped at 100 tickets.
- **Survey double-submit closed:** UNIQUE(`ticket_id`) on `helpdesk_ticket_surveys` (migration `Version4207`) plus per-ticket workflow lock; unique violations map to “already submitted”.
- **Guest rate-limit race closed:** create/reply/attach re-check the daily ceiling under an exclusive per-user gate so parallel POSTs cannot exceed the limit.
- **Inbound webhook rate-limit fail-closed:** lock contention now counts as limited (no bypass under flood).
- **Status/assign/update serialized** with `TicketWorkflowLock` (same ordered locks as merge/comment/attach).
- **Merge↔content race closed:** Comments, attachments, links, watchers, and deletes take the same ordered `TicketWorkflowLock` as merge/split (re-entrant for nested split→comment). Orphan cleanup after a lost merge race only deletes rows still pointing at the source ticket (never the survivor).
- **Merge-chain IDOR closed:** Comments authorize and notify against the surviving ticket after a merge, never the merged-away source. Staff and portal detail views redirect to the survivor when the viewer is allowed to see it.
- **Guest email match is case-insensitive** for ticket visibility and email-based lookups (PostgreSQL-safe `LOWER()` queries).
- **Inbound webhook replay race closed:** exclusive lock covers check + process + remember so parallel deliveries cannot double-post. Rate-limit increments are serialized the same way.
- **SLA monitor and escalation jobs** take exclusive locks so multi-worker cron cannot double-send alerts or double-apply rules.
- Digest jobs already claim day/week idempotency under locks (daily/weekly).
- **Merge-safe mutations:** Ticket field updates use `UPDATE … WHERE merged_into_id IS NULL`. Comments/attachments that lose a merge race are rolled back (orphan rows deleted). Escalation skips merged rows the same way.
- **SLA alert stamps** write only the alert timestamp columns (no stale full-entity overwrite of concurrent edits).
- **Attachment merge-race cleanup:** Losing an attach-vs-merge race deletes both the DB row and the bytes on disk (no orphan files under the data directory).
- **Attachment delete takes the workflow lock:** deleting an attachment now runs in `TicketService` under the shared ticket lock, deletes the row conditionally (`WHERE ticket_id = …`) before the bytes, and fails closed when a concurrent merge re-pointed the row to the survivor (previously the controller unlinked the file first, unguarded).
- **Escalation uses locked TicketService updates:** cron escalation no longer writes tickets unlocked (closes lost-update races with concurrent agent edits); SLA recalc stays inside `updateTicket`.
- **Merge attachment durability:** files are **copied** to the target before the DB transaction; source originals are deleted only after commit. Crash mid-merge never leaves survivor rows pointing at missing bytes (worst case: orphan copies under the target).
- **Watcher/link remove under workflow locks:** `removeWatcher` / `removeLink` / `removeLinkByPair` take the same ordered ticket locks as merge (no unguarded graph mutation).
- **Split is fully transactional:** children are created inside one DB TX under the source lock; unique-number retries use nested savepoints so PostgreSQL unique violations do not abort the outer TX. Rollback removes all children — no create-then-lock window and no orphan-compensation path.
- **No downward lock expansion:** nested `withTicketLocks` refuses to acquire a lower ticket id while a higher one is held (prevents classic A↔B deadlock with nested callers).
- **Inbound merge-hop sender re-authz:** `addCommentFromEmail` re-checks `customer_email` under the ticket lock (and after merge retry) so a concurrent merge cannot inject comments onto a different survivor.
- **Survey DONE re-checked under lock:** reopen between controller check and insert cannot slip a survey onto an open ticket.
- **Portal reply/attach require open under lock:** guests cannot win a close↔reply race; closed-ticket errors map to 403.
- **Project cascade delete converges:** lock → re-query → retry until membership is stable, plus a leftover sweep.
- **SLA alert stamps take TicketWorkflowLock:** same ordered locks as priority/update (no stamp vs clear race).
- **Guest allowlist uses path-segment boundaries:** `/settings/user` no longer matches `/settings/users`; `portal` / `api/guest` prefixes cannot collide with lookalike paths.
- **Guest allowlist decodes percent-encoding before `..` resolution:** `/portal/%2e%2e/tickets` and double-encoded `%252e` no longer keep a portal prefix match (NUL after decode collapses to `/`).
- **Portal home KPIs are real links** to My Tickets with `?status=` (works without JS; no fake `role="button"` widgets).
- **Guest project-access rewrite serialized** under exclusive per-user lock (wipe+grant cannot lose grants under concurrent admin updates); grant/revoke/delete share the same gate.
- **Guest email uniqueness enforced** (case-insensitive among enabled `helpdesk_customers`) — prevents portal ticket cross-visibility via shared email.
- **Project member picker no longer dumps all Nextcloud users** — only helpdesk agents/admins (closes directory IDOR for project Admins).
- **Project member add/bulkAdd under the same lock** as remove/role-change.
- **Workflow API errors mapped to l10n** (split/link/watcher) — no raw lock/exception text to clients.
- **Staff reply UI gated on `canCommentOnTicket`** (aligned with API for project members).
- **Portal password set serialized** with admin reset (shared password gate).
- **Retired unsafe `ProjectService::deleteProject` / `deleteCustomer`:** fail closed — controllers already use locked `DeletionService` (legacy raw SQL skipped workflow locks, attachment files, links/watchers/surveys, merge shells).
- **KB article delete purges comments** (`deleteByArticleId`); deletion analyze reports `kb_comments`.
- **Watcher/link remove reject merged shells** under lock (defense in depth vs controller survivor hop).
- **Portal KB APIs require published articles:** comments and helpful votes on drafts return not-found (aligned with HTML view).
- **Bundled create/reply attachments consume rate-limit slots:** pending file count is reserved under the guest activity gate (no +10 bypass of the daily ceiling).
- **KB image filenames use `random_bytes`** (harder to guess than `uniqid`).
- **KB images bound to published articles for non-managers:** guests/agents only receive images referenced by a published article body; managers keep editor preview. `Cache-Control: private, no-store` (was public).
- **Guest theming allowlist narrowed** to theme/image/favicon/icon/img/manifest + exact background GET (no `/ajax/`).
- **`/core/preview` removed from guest allowlist** (ticket previews use app download).
- **Merge attachment orphan GC:** hourly SLA monitor deletes unreferenced files under `helpdesk_attachments/{ticketId}/` (hard-crash copy leftovers).
- **KB view/helpful counters are atomic** (`views = views + 1` / `helpful_count = helpful_count + 1`) — concurrent portal reads and votes no longer lose increments.
- **KB image orphan GC:** article delete/update removes unreferenced `kb_*` files; hourly SLA monitor age-guards leftovers (2h, mirrors attachment GC).
- **Project Admin edit aligned with delete:** project admins can edit tickets in their project (same scope as `canDeleteTicket`).
- **Removed dead unrouted `debugMembership` API** and `error_log` in customer guest listing (injected logger only).
- **KB HTML sanitizer blocks protocol-relative URLs** (`//evil…`) for `href`/`src` (aligned with `SafeInternalRedirect`).
- **Project Admin cannot move tickets into foreign projects** / clear project; edit/create/filter directories are membership-scoped (no global customer/project dump). Project moves sync `customer_id`/name/email from the target project.
- **Dual-role cannot manage KB:** `canManageKnowledgeBase()` guest-denies (closes upload/draft-image bypass for guest∩agent).
- **Guest allowlist KB images are GET-only:** `/kb/images/upload` denied; only `kb_*.{jpg,png,gif,webp}` filenames allowed.
- **CSV formula guard strips leading whitespace** before detecting `=+-@` (spreadsheet injection edge case).
- **Staff can bind attachments to internal notes:** `commentBelongsToTicket` includes internal comments when `canViewInternalNotes()` (portal stays public-only).
- **Dual-role guest-deny on admin caps:** delete ticket, project members, settings, export, customer/guest admin.
- **Guest password-fail attempts serialized** under an exclusive per-user gate (parallel wrong-password POSTs cannot exceed 5/15m).
- **Dual-role cannot see agent overview/desklet:** `canViewHelpdeskOverview` guest-denies (portal-only for guest∩agent).
- **Staff dashboard/API/templates/deletion use guest-wins gates** (`canViewHelpdeskOverview` / `canManageSettings`) instead of raw `isAgent()`/`isHelpdeskAdmin()`.
- **Guest allowlist OCS entries corrected:** pathInfo-shaped `/core/avatar/` only; removed dead/misleading `/ocs/v2.php/...` and `user_status` prefixes.
- **Portal attachment dropzones properly labelled** (`label for=` + `aria-labelledby` on the control).
- **Project create/store and admin chrome use guest-wins gates** (`canManageSettings` / `canViewHelpdeskOverview`) so dual-role guest∩admin cannot create projects or see staff overview UI.
- **Portal role badge: guest membership wins** over admin/agent for dual-role users.
- **Open-redirect closed on project `return_to`:** only same-app relative paths accepted (`SafeInternalRedirect`; rejects `//evil`, schemes, non-ticketcheck paths). Client mirrors the check.
- **Guest email fan-out scoped to portal parties:** project guests only receive ticket/comment mail if they created the ticket or match `customer_email` (no leak of other customers’ tickets in a shared project).
- **`SafeInternalRedirect` normalizes `.`/`..`** before the app-prefix check (blocks `/apps/ticketcheck/../../settings/admin`).
- **Portal shell enrichment guest-wins** for `isAdmin`/`isAgent` chrome flags (dual-role).
- **Internal-note activity recipients guest-deny** dual-role guest∩agent.
- **Last project-admin remove/demote serialized** under an exclusive per-project lock.
- **Portal create-ticket GET uses unified rate ceiling** (`countRecentPortalActionsByUser`).
- **Email deep-links are audience-aware:** guests always get portal URLs; staff/watchers/SLA digests always get staff ticket URLs (no allowlist bounce / no portal-without-internal-notes for agents).
- **CSAT survey is guest-only** (staff with view access cannot pollute ratings).
- **Portal attachment download follows merge survivors** (same hop as view/reply).
- **KB `isAdmin` chrome uses `canManageSettings()`** (dual-role guest-wins).
- **Generic inbound webhook is JSON-body-only:** HMAC covers the exact payload fields processed (form/query with empty body rejected).
- **Merge survivor hops completed** for portal upload/links and staff upload/API reads (`resolveTicketForApiRead` + `uploadAttachment`).
- **Activity recipients never include guests** (public and internal events).
- **Watcher emails skip guests** and honor `PREF_CUSTOMER_REPLY` for comment notifications.
- **Staff merge hops completed** for getLinks/getWatchers (use survivor id), deleteAttachment, link/watcher mutations, assign/update/status, bulk assign/priority/status; bulk-delete of merged shells is rejected (no accidental survivor delete).
- **Edit form redirects to survivor** after merge (same as show).
- **apiShow returns the survivor** via `resolveTicketForApiRead`.
- **KB drafts visible only to managers** (`canManageKnowledgeBase`), not every non-guest user.
- **Orphan attachment GC skips files younger than 2 hours** so in-flight merge copies / pre-insert uploads are not unlinked.
- **searchAssignableUsers hops to the survivor** (same project team as assign/watchers).
- **Deletion analyze hops to the survivor** (accurate dependency counts after merge).
- **Staff ticket form dropzone** labelled like portal (`label for=` + `aria-labelledby`).
- **Assignable/watcher allowlist enforced in the service layer** — only helpdesk agents/admins or the ticket’s project members (closes API bypass that emailed arbitrary NC users).
- **Assignable-user search never falls back to all Nextcloud users**.
- **Mailgun webhook replay keys the signature package** (`timestamp`+`token`) so a captured Mailgun signature cannot authorize a swapped body; Mailgun now also requires a signing secret at the webhook gate.
- **Portal CSAT `submitSurvey` hops to the survivor** after merge.
- **Deletion modal never retargets shell delete to the survivor** (shows merge-shell note; cascade cannot wipe the live ticket).
- **Staff status/priority badges use the solid AA palette** (same as portal).
- **List/Kanban view toggle is plain navigation** (`aria-current`, no fake `tablist`).
- **Staff reply dropzone** uses `label for=` + live `role="status"` file count.
- **Kanban card accessible name includes priority/category**.
- **Deleting a survivor also deletes merge shells** pointing at it (locks survivor+shells ascending; closes dangling `merged_into_id` / broken `getActiveTicket` hops). Analyze reports `merged_shells`.
- **Staff show/edit assignee lists no longer fall back to all Nextcloud users** (aligned with API allowlist).
- **Ticket list keyboard/AT:** real title `<a>` (staff + portal); rows no longer get `tabindex` / Enter-Space as widgets (click-to-open remains progressive enhancement).
- **Project cascade locks merge shells** (including cross-project shells) before nested ticket delete — no downward `TicketWorkflowLock` expansion mid-TX; `findByProjectId(..., 0)` for full sets.
- **`removeLink?link_id=` is bound to the route ticket** (`removeLinkForTicket` — link must involve that ticket).
- **Dangling merge-shell GC:** repair step `CleanupDanglingMergeShells` + hourly SLA monitor purge for historical `merged_into_id` orphans.
- **Customers/projects lists** use real title links (same a11y pattern as tickets).

### Fixed

- **Ticket edit status was silently ignored:** `updateTicket` now applies status (with `closed_at` sync) instead of dropping the field from edit forms.
- Ticket number unique-constraint collisions retry with a fresh number (nested savepoints when an outer TX is open).
- Mutating a merged ticket (status/assign/update/attach) is rejected; inbound email still follows the merge chain after sender validation on the survivor.
- Escalation priority changes recalculate SLA deadlines like manual updates.
- Kanban: keyboard-accessible status select (WCAG equivalent to drag-and-drop), focus restore on dialogs, busy-state on guest submit buttons.
- **Disclosure toggles exposed to assistive tech (WCAG 4.1.2):** Chromium demotes `<summary>` styled with flex display to a generic role; all `details > summary` toggles (ticket/portal filters, dashboard quick start) now get an explicit button role with `aria-expanded` synced on toggle (`common/nav.js`, loaded on every page).
- E2E: tickets-list a11y spec targets the app's own skip link (NC ≥ 34 header adds a second one); portal mobile spec asserts real toggle/title box intersection instead of assuming a side-by-side layout.
- Ticket detail actions: clear groups (edit / split-merge / delete), icon-only remove controls, touch-sized mobile buttons, theme-safe header shadow.
- **Ticket delete orphan rows:** deleting a ticket now removes attachment rows, links, watchers, and surveys (no FK cascade previously left orphans).
- **Ticket merge relations:** watchers, links, and surveys transfer to the survivor (duplicates / self-loops dropped safely).
- Search picker focus ring uses the shared WCAG-visible focus token.
- **ProjectMemberController** logs via injected `LoggerInterface` (no `\OC::$server` lookup).
- Portal home: visible Quick Actions heading + lead; help tip is an labelled `aside` with decorative icon hidden from AT; primary CTA description keeps solid primary-text (AA contrast).
- Section rhythm: clearer spacing and subtle dividers between major page sections.
- Portal survey stars use `role="radio"` + `aria-checked` inside a labelled radiogroup (WCAG 4.1.2).

### Changed

- Version aligned to **2.2.14** (`info.xml` + `appinfo/version`) so the survey unique-index migration runs on upgrade.
- Portal satisfaction survey: radiogroup semantics, sticky touch targets, clearer card emphasis; bulk-action bar sticky and visually distinct.

### Added

- Shared `TicketWorkflowLock` for merge/split/comment/attach/link/watcher/delete (ordered exclusive locks, deadlock-safe, request-local re-entrancy); exclusive-key helper for guest rate gates.
- Shared `TicketRelationService` for delete purge + merge transfer of links/watchers/surveys.
- `TicketService` FQCN DI alias (same pattern as PermissionService) so constructor injection resolves reliably.
- Settings note on hardening inbound webhooks with token + signing secret.
- Ticket numbers use `random_int()` instead of `rand()` for stronger uniqueness under concurrency.

## [2.2.12] - 2026-06-12

### Fixed

- **Ticket detail quick actions:** Assignee change no longer throws a DOM `insertBefore` error; success feedback inserts into the correct card body. Quick-action fields (status, priority, assignee) align in one row.
- **Forms:** Safer DOM insertion for guest ticket validation/draft banners; project combobox no longer duplicates static help text.

## [2.2.11] - 2026-06-12

### Fixed

- **Data loss after Nextcloud upgrade:** `UninstallDropTables` preserves tables and settings on disable; full cleanup runs only on app removal.

## [2.2.10] - 2026-06-04

### Fixed

- **SLA breach alert spam**: The hourly SLA monitor now de-duplicates breach notifications. Each response/resolution breach is alerted at most once per cooldown window (default 24h) instead of on every hourly run. The cooldown is configurable via `occ config:app:set ticketcheck sla_alert_cooldown_hours --value=<hours>`.
- Alert timestamps are persisted only after the notification is actually delivered, so tickets whose alert could not be sent (no recipient / email failure) are retried on the next run.
- SLA alert timestamps are cleared when SLA due dates are recalculated (e.g. priority change), so a new breach cycle can alert promptly instead of being blocked by a stale cooldown.

### Added

- New nullable `sla_response_alerted_at` / `sla_resolution_alerted_at` columns on `helpdesk_tickets` (migration `Version4206`) to track when breach alerts were last sent.
- PHPUnit coverage for cooldown suppression, post-delivery timestamp stamping, and the "do not stamp on delivery failure" contract.

## [2.2.8] - 2026-06-04

### Fixed

- **SLA monitor job**: Load all non-done tickets (including legacy statuses such as `open`, `waiting`, `working`) via `TicketMapper::findOpenForSlaMonitoring()` instead of a fixed status whitelist; skip merged tickets. Ensures cron SLA monitoring works after deploy even when the database still stores pre-migration status values.
- **Daily digest job**: Uses `TicketMapper::findOpenTickets()` and shared `TicketMapper::isDoneStatus()` so legacy open statuses are included and done aliases are excluded consistently.
- **Cron regression tests**: PHPUnit guards for removed `firstResponseAt`, SLA `run()` smoke tests, and open/done status contracts.

### Added
- **Linked tickets**: Explicit "blocks" / "related to" links between tickets for dependencies; add/remove links in agent portal; read-only display in guest portal
- **CC / watchers**: Add observers who receive updates without being assignees; watchers are notified on ticket update, status change, and new comment
- **Ticket splitting**: Split one ticket into several when it covers multiple issues; agent-only action in ticket detail view

## [2.2.7] - 2026-06-01

### Fixed

- **SLA monitor job**: Sends real breach/warning emails via `EmailService` (no log-only stub). Staff first-response detection uses agent/admin groups only; resolution SLA near-breach alerts included; duplicate tickets deduplicated per run.
- **Guest passwords**: `GuestPasswordPolicyService` validates against Nextcloud `password_policy` via `ValidatePasswordPolicyEvent`; guest create/reset retry when the server rejects a candidate password.

## [2.2.6] - 2026-06-01

### Fixed

- **SLA monitor job**: Detect first staff response via public comments instead of removed `firstResponseAt` entity field, fixing cron failures (`firstResponseAt is not a valid attribute`).
- **Guest user creation**: Generate passwords with `GuestPasswordPolicyService::generateCompliantPassword()` so auto-created guest accounts satisfy Nextcloud `password_policy` (e.g. numeric character requirement).

Deploy with a **new** `appinfo` version so Nextcloud runs the app update; re-tarring the same `2.2.5` bundle will not apply these fixes.

## [2.2.5] - 2026-05-26

### Fixed

- **Activity (NC 33+)**: Activity provider throws `UnknownActivityException` for foreign apps and unknown subjects instead of `InvalidArgumentException`, removing deprecation noise in `nextcloud.log` when the activity or notifications API polls other apps' events (e.g. Deck).

## [2.2.4] - 2026-04-25

### Fixed

- **Database (migrations)**: `helpdesk_customers.company` column and index (where missing). `hd_proj_members` `created_at` / `created_by` audit fields with backfill from legacy `added_at` / `added_by` where present.

  Deployments must use a **new** `appinfo` version (not a re-tar of the same `X.Y.Z` as already installed) so Nextcloud runs the app update and applies these migrations.

## [2.2.3] - 2026-04-25

### Release

- Version bump for the upload-only production bundle; aligns `ready4upload/ticketcheck-*-production.tar.gz` with `appinfo` / App Store release naming.

## [2.2.2] - 2026-03-27

### Added

- Public standalone repository metadata: root `LICENSE`, `SECURITY.md`, `.github/FUNDING.yml`; `composer.json` package name aligned with GitHub **`nextcloud-ticketcheck`** for distribution and SaaS-style publishing.

### Fixed

- Database API compatibility (`executeQuery` / `executeStatement` instead of deprecated `QueryBuilder::execute()`).

## [2.2.0] - 2025-03-07

### Added
- **Email threading (Reply-To)**: Configurable inbound email address and Reply-To header with plus-addressing (support+{ticketId}@domain) for ticket-related emails
- **Satisfaction survey**: Post-resolution feedback form for customers (1–5 stars + optional comment) when ticket status is done; stored in `helpdesk_ticket_surveys`
- **Canned responses**: Template selector in ticket detail comment form; insert pre-defined templates with variable substitution (ticket_number, customer_name, etc.)
- **Ticket merge**: Merge duplicate tickets; moves comments and attachments to target ticket, marks source as merged/done; new `merged_into_id` column
- **Escalation rules**: Configurable rules (age, priority, status) that auto-escalate tickets (change priority or assign); background job runs hourly
- **Inbound email webhook**: POST endpoint `/inbound-email/webhook` for SendGrid/Mailgun inbound parse; validates sender, extracts ticket ID from Reply-To or Subject, adds reply as comment; token-protected via `inbound_email_webhook_token` config

### Changed
- Migration `Version1106Date20250307130000`: added `merged_into_id` to tickets; created `helpdesk_ticket_surveys` and `helpdesk_escalation_rules` tables
- Settings UI: inbound email address, inbound email enabled, escalation rules section
- EmailService: optional Reply-To with ticket ID for ticket-related emails when inbound routing is enabled

### Fixed
- German translations for new settings messages

## [2.1.14] - 2025-10-20

### Fixed
- **CRITICAL**: Restored CSS loading functionality that was missing
- Added back `loadAppStyles()` method to properly load CSS files
- Guest users get `helpdesk-guest-unified.css` for portal styling
- Main app users get `helpdesk-main.css` for agent/admin styling
- CSS loading is scoped to helpdesk routes only to prevent interference

### Restored
- `loadAppStyles()` method in Application.php boot process
- Proper CSS file loading based on user type and route context
- Exclusive loading: portal gets portal CSS, main app gets main CSS

## [2.1.13] - 2025-10-20

### Fixed
- **CRITICAL**: Restored CSP functionality with proper scoping to helpdesk routes only
- CSPMiddleware now only applies to `/apps/ticketcheck` and `/index.php/apps/ticketcheck` paths
- Prevents CSP from affecting dashboard and other Nextcloud apps
- Guest portal and main app styling now works correctly with inline styles allowed
- All CSP-related functionality restored: CSPService, CSPMiddleware, CSPTrait

### Restored
- CSPService with proper inline style allowances for guest portal and main app
- CSPMiddleware with path-based scoping to prevent global interference
- CSPTrait for controller CSP configuration
- CSP middleware registration in Application.php

## [2.1.12] - 2025-10-20

### Fixed
- **CRITICAL**: Removed ALL custom CSP code that was causing styling issues
- Deleted CSPMiddleware, CSPService, and CSPTrait entirely
- Nextcloud's built-in CSP system is sufficient; custom CSP was breaking dashboard and other apps
- No more eval errors or font-loading issues on dashboard

### Removed
- CSPMiddleware (was interfering with other apps)
- CSPService (unnecessary, Nextcloud has built-in CSP)
- CSPTrait (unused and problematic)

## [2.1.11] - 2025-10-20

### Fixed
- Main helpdesk app (agents/admins) styling now renders correctly with inline styles allowed in CSP
- CSP scoped to helpdesk routes only; no longer affects dashboard/other apps

## [2.1.10] - 2025-10-20

### Changed
- Customer-facing ticket emails are now sent only to guest users with explicit project access
- Internal project members (non-guests) are notified on new tickets; urgent tickets are highlighted
- Internal members are notified when a guest/customer replies to a ticket

### Fixed
- Service wiring and dependencies for email/validation flows; lints clean

## [2.1.9] - 2025-01-20

### CRITICAL FIX - Version Bump
- **SECURITY**: Version bump to trigger migration execution
- Ensures critical permission fixes are applied to existing installations
- No functional changes, just triggers the migration system

## [2.1.8] - 2025-01-20

### CRITICAL FIX
- **SECURITY**: Fixed critical permission issue where enabling helpdesk locked out regular users
- Removed broken app restriction logic that incorrectly limited files/photos/calendar to only helpdesk groups
- Added migration to automatically restore app access for all affected users
- Guest isolation now properly maintained through request interceptor and middleware only

### Added
- Migration Version1102Date202501200002: Restores app access for all users
- Migration Version1001Date202501200003: Ensures helpdesk groups exist early
- EMERGENCY_FIX.sh script for immediate production fixes
- Comprehensive documentation of the fix and root cause

### Changed
- setupGuestUserSecurity() no longer modifies system-wide app enabled settings
- Guest isolation handled exclusively through boot interceptor, middleware, and quota enforcement

### Fixed
- Regular users can now access files, photos, calendar, and other apps after enabling helpdesk
- Group initialization happens before app boot to prevent race conditions

## [2.1.7] - 2025-01-20

### Added
- Comprehensive responsive design for all screen sizes
- Assigned user display in ticket detail view
- Enhanced accessibility features
- Improved mobile navigation
- Touch-friendly interface elements

### Changed
- Updated guest portal styling to match main helpdesk design
- Improved responsive breakpoints for better mobile experience
- Enhanced translation coverage
- Optimized CSS for better performance

### Fixed
- Hardcoded strings replaced with translation keys
- Mobile layout issues on small screens
- Navigation accessibility improvements
- Form validation and error handling

## [1.0.0] - 2025-01-16

### Added
- **Initial Release**: Complete helpdesk system
- **Multi-tenant Architecture**: Project-based access control
- **Guest Portal**: Secure customer access with isolated styling
- **Email Integration**: Automated notifications and background jobs
- **Knowledge Base**: Rich text editor with categorization
- **File Attachments**: Support for various file types with image previews
- **Visual Charts and Reporting**: Dashboard analytics and performance metrics
- **CSV/PDF Export**: Data export capabilities for reporting
- **SLA Monitoring**: Automated breach alerts and escalation
- **Daily Digest Emails**: Agent notifications and summaries
- **Responsive Design**: Full mobile and tablet support
- **Accessibility**: WCAG 2.1 AA compliance with high contrast and reduced motion support
- **Translations**: English and German support
- **Security**: Rate limiting and access control
- **Performance**: Optimized database queries and caching

### Features
- **Ticket Management**: Complete ticket lifecycle management
- **Project Management**: Multi-tenant project organization
- **Customer Management**: Integrated CRM functionality
- **Guest Portal**: Secure customer access portal
- **Knowledge Base**: Rich content management system
- **Email Notifications**: Automated email system
- **Dashboard**: Comprehensive analytics and reporting
- **File Handling**: Advanced attachment system
- **User Management**: Role-based access control
- **API**: RESTful API for integration

### Technical
- **Database**: MySQL/PostgreSQL support
- **PHP**: 8.1+ compatibility
- **Nextcloud**: 25+ integration
- **Security**: CSRF, XSS, SQL injection protection
- **Performance**: Optimized queries and caching
- **Responsive**: Mobile-first design approach
- **Accessibility**: WCAG 2.1 AA compliance

### Documentation
- **README**: Comprehensive documentation
- **API**: REST API documentation
- **Installation**: Step-by-step setup guide
- **Configuration**: Admin and user settings
- **Usage**: User guides for all roles
- **Development**: Developer documentation
- **Contributing**: Contribution guidelines

### License
- **AGPL-3.0-or-later**: Open source license
- **Copyright**: 2025-2026 Lara Raffel, Alexander Mäule, Hauke Klünder, and Nextcloud contributors

---

## Version History

### Version 1.0.0 (2025-01-16)
- **Initial Release**: Complete helpdesk system with all core features
- **Multi-tenant Architecture**: Project-based access control
- **Guest Portal**: Secure customer access with isolated styling
- **Email Integration**: Automated notifications and background jobs
- **Knowledge Base**: Rich text editor with categorization
- **File Attachments**: Support for various file types
- **Responsive Design**: Full mobile and tablet support
- **Accessibility**: WCAG 2.1 AA compliance
- **Translations**: English and German support
- **SLA Monitoring**: Automated breach alerts and escalation
- **Dashboard Analytics**: Visual charts and reporting
- **Export Features**: CSV/PDF export capabilities
- **Security**: Rate limiting and access control
- **Performance**: Optimized database queries and caching

---

## Development Notes

### Breaking Changes
- None in version 1.0.0

### Deprecations
- None in version 1.0.0

### Security
- All user inputs are validated and sanitized
- CSRF protection implemented
- XSS prevention through output encoding
- SQL injection prevention via prepared statements
- Rate limiting for API and form submissions
- Guest access restricted to helpdesk only

### Performance
- Database queries optimized with proper indexing
- Template caching for improved performance
- CSS and JavaScript minification
- Lazy loading for non-critical resources
- Efficient file handling and storage

### Accessibility
- WCAG 2.1 AA compliance
- High contrast mode support
- Reduced motion support
- Keyboard navigation
- Screen reader compatibility
- Touch-friendly interface elements

### Browser Support
- **Desktop**: Chrome 90+, Firefox 88+, Safari 14+, Edge 90+
- **Mobile**: iOS Safari 14+, Chrome Mobile 90+, Firefox Mobile 88+
- **Tablet**: iPad Safari 14+, Chrome Tablet 90+, Firefox Tablet 88+

### Database Support
- **MySQL**: 5.7.0 or higher
- **MariaDB**: 10.3.0 or higher
- **PostgreSQL**: 12.0 or higher

### PHP Support
- **PHP**: 8.1.0 or higher
- **Extensions**: PDO, JSON, XML, cURL, GD (optional)

### Nextcloud Support
- **Nextcloud**: 25.0.0 or higher
- **Platforms**: Linux, macOS, Windows
- **Architecture**: x86_64, ARM64

---

## Contributing

### Development Setup
1. Fork the repository
2. Clone your fork
3. Create a feature branch
4. Make your changes
5. Test thoroughly
6. Submit a pull request

### Code Standards
- **PHP**: PSR-12 coding standard
- **JavaScript**: ESLint configuration
- **CSS**: BEM methodology
- **HTML**: Semantic markup
- **Accessibility**: WCAG 2.1 AA compliance

### Testing
- **Unit Tests**: PHPUnit for backend
- **Integration Tests**: API endpoints
- **UI Tests**: Manual testing across devices
- **Accessibility Tests**: Screen reader and keyboard navigation
- **Performance Tests**: Load and stress testing

### Documentation
- **Code Comments**: Comprehensive inline documentation
- **API Documentation**: OpenAPI/Swagger specifications
- **User Guides**: Step-by-step instructions
- **Developer Docs**: Technical implementation details
- **Changelog**: Detailed change tracking

---

## Support

### Getting Help
- **Documentation**: Check README.md and inline docs
- **Issues**: Report on GitHub Issues
- **Community**: Nextcloud community forums
- **Contact**: GitHub Issues

### Reporting Issues
- **Bug Reports**: Use GitHub Issues template
- **Feature Requests**: Submit via GitHub Issues
- **Security Issues**: Contact directly via email
- **Documentation**: Submit pull requests

### Contributing
- **Code**: Submit pull requests
- **Documentation**: Improve existing docs
- **Translations**: Add new languages
- **Testing**: Report bugs and issues
- **Feedback**: Share your experience

---

**Copyright © 2025-2026 Lara Raffel, Alexander Mäule, Hauke Klünder**  
**Copyright © 2025 Nextcloud GmbH and Nextcloud contributors**  
**Licensed under AGPL-3.0-or-later**
