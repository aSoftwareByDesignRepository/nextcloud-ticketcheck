<?php

declare(strict_types=1);

/**
 * TicketCheck transfer manifest — every appconfig key and every
 * helpdesk_-, hd_- and tc_-prefixed table classified exactly once
 * (gate: scripts/check-config-transfer-manifest.py).
 */

namespace OCA\Ticketcheck\ConfigTransfer;

final class TransferManifest extends AbstractTransferManifest
{
	private const SCHEMA_VERSION = 1;

	public function schemaVersion(): int
	{
		return self::SCHEMA_VERSION;
	}

	/** @return array<string,array> */
	public function keys(): array
	{
		return self::normaliseKeys([
			// ── access door / admin policy — app-local appconfig (no
			// platform restriction mirror → no mirrored keys; the door
			// fails closed on empty scopes, so there is no cross-key
			// invariant that would need an atomic writer) ──
			'access_restriction_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'access_allowed_user_ids' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'app_admin_user_ids' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'app_access_helpdesk_admins' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_helpdesk_agents' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_helpdesk_customers' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_helpdesk_requesters' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_requester_all_users' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_requester_project_access' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_requester_require_project' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'app_access_requester_groups' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'gid_list_json'], 'section' => 'access'],
			// CSV gid list (not JSON) — the app's own storage format;
			// transfers verbatim like every other plain key.
			'app_access_extra_groups' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			// ── agent-auth policy (Settings → AI access): who may mint
			// scoped agent tokens. Policy transfers; issued tokens and the
			// audit trail stay instance-bound (internal, below) ──
			'agent_self_mint' => ['class' => 'plain', 'security' => true, 'section' => 'agent'],
			// ── guest portal policy (Settings → access; identities/
			// sessions stay instance-local) ──
			'guest_provisioning' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'nc_guest_portal_login' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'guest_nc_fallback' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'guest_otp_ttl_min' => ['class' => 'plain', 'section' => 'access'],
			'guest_portal_sess_days' => ['class' => 'plain', 'section' => 'access'],
			// ── email + digest knobs (Settings → Email) ──
			'email_from_name' => ['class' => 'plain', 'section' => 'email'],
			'email_notifications_enabled' => ['class' => 'plain', 'section' => 'email'],
			'daily_digest_enabled' => ['class' => 'plain', 'section' => 'email'],
			'weekly_digest_enabled' => ['class' => 'plain', 'section' => 'email'],
			'ticket_assignment_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'new_ticket_in_project_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'customer_reply_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'project_member_added_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'guest_ticket_created_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'guest_ticket_updated_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'guest_ticket_status_changed_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'guest_ticket_comment_email_enabled' => ['class' => 'plain', 'section' => 'email'],
			'external_customer_mail_enabled' => ['class' => 'plain', 'section' => 'email'],
			// Numeric delivery-policy cap (0…1000), not runtime ledger state:
			// target instances should inherit the administrator's policy.
			'external_leg_global_hourly_cap' => ['class' => 'plain', 'section' => 'email'],
			'max_attachment_size' => ['class' => 'plain', 'section' => 'email'],
			'email_attachments_enabled' => ['class' => 'plain', 'section' => 'email'],
			'email_attachments_max_total_bytes' => ['class' => 'plain', 'section' => 'email'],
			// ── comment lifecycle (Settings → Comments) ──
			'comment_edit_window_minutes' => ['class' => 'plain', 'section' => 'comments'],
			// ── knowledge base toggles (Settings → Knowledge base) ──
			'kb_enabled' => ['class' => 'plain', 'section' => 'knowledge-base'],
			'kb_portal_enabled' => ['class' => 'plain', 'section' => 'knowledge-base'],
			'kb_feedback_enabled' => ['class' => 'plain', 'section' => 'knowledge-base'],
			'kb_comments_enabled' => ['class' => 'plain', 'section' => 'knowledge-base'],
			// ── ticket catalogue + SLA (Settings → Categories / SLA) ──
			'default_category' => ['class' => 'plain', 'section' => 'categories'],
			'sla_targets' => ['class' => 'plain', 'section' => 'sla'],
			'sla_timezone' => ['class' => 'plain', 'section' => 'sla'],
			'sla_business_hours_enabled' => ['class' => 'plain', 'section' => 'sla'],
			'sla_business_start' => ['class' => 'plain', 'section' => 'sla'],
			'sla_business_end' => ['class' => 'plain', 'section' => 'sla'],
			'sla_business_days' => ['class' => 'plain', 'section' => 'sla'],
			'sla_holidays' => ['class' => 'plain', 'section' => 'sla'],
			'sla_alert_cooldown_hours' => ['class' => 'plain', 'section' => 'sla'],
			// ── misc ──
			'default_locale' => ['class' => 'plain', 'section' => 'about'],
			'companion_push_enabled' => ['class' => 'plain', 'section' => 'about'],
			// ── time capture behavioural policy (Settings → Time capture).
			// These flags are product configuration, not credentials; the
			// instance-bound ProjectCheck row ids they influence are dropped
			// from transferable rows below.
			'timecapture_enabled' => ['class' => 'plain', 'section' => 'time-capture'],
			'timecapture_projectcheck_enabled' => ['class' => 'plain', 'section' => 'time-capture'],
			'timecapture_require_project' => ['class' => 'plain', 'section' => 'time-capture'],
			// ── inbound-mail behavioural policy (transfers); connection
			// parameters stay instance-bound (env below) ──
			'inbound_imap_process_backlog' => ['class' => 'plain', 'section' => 'inbound-mail'],
			// Boolean routing policy only ("require a reply token"); no token
			// or credential material is stored in this key, so plain is correct
			// despite the secret-looking name.
			'inbound_imap_require_reply_token' => ['class' => 'plain', 'section' => 'inbound-mail'],
			'inbound_imap_static_reply_to' => ['class' => 'plain', 'section' => 'inbound-mail'],
			'inbound_imap_dsgvo_ack' => ['class' => 'plain', 'section' => 'inbound-mail'],
			'inbound_imap_unknown_sender_policy' => ['class' => 'plain', 'section' => 'inbound-mail'],
			'inbound_imap_verify_policy' => ['class' => 'plain', 'section' => 'inbound-mail'],
			// ── secrets — redacted inside the encrypted container ──
			'inbound_email_webhook_signing_secret' => ['class' => 'secret', 'section' => 'email'],
			'inbound_email_webhook_token' => ['class' => 'secret', 'section' => 'email'],
			'inbound_imap_secret_enc' => ['class' => 'secret', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_secret_enc' => ['class' => 'secret', 'section' => 'inbound-mail'],
			'inbound_imap_oauth_access_enc' => ['class' => 'secret', 'section' => 'inbound-mail'],
			'inbound_imap_oauth_refresh_enc' => ['class' => 'secret', 'section' => 'inbound-mail'],
			// Relay registry embeds per-sender shared tokens (encrypted at
			// rest) — credential material, never a plaintext wire class.
			'inbound_imap_trusted_relays_json' => ['class' => 'secret', 'section' => 'inbound-mail'],
			'expo_push_access_token' => ['class' => 'secret', 'section' => 'about'],
			// Legacy guest PIN store — credential material, never leaves.
			'portal_pins' => ['class' => 'secret', 'section' => 'access'],
			// ── env — instance-bound integrations: prod sets its own
			// webhook/IMAP connection, Expo push and reply addresses ──
			'inbound_email_enabled' => ['class' => 'env', 'section' => 'email'],
			'inbound_email_address' => ['class' => 'env', 'section' => 'email'],
			'inbound_email_webhook_provider' => ['class' => 'env', 'section' => 'email'],
			'inbound_email_webhook_public_key' => ['class' => 'env', 'section' => 'email'],
			'inbound_imap_enabled' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_address' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_auth_mode' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_oauth_provider' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_host' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_port' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_username' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_folder' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_enc' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_allow_private_host' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_allow_self_signed' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_send_via_smtp' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_host' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_port' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_username' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_from' => ['class' => 'env', 'section' => 'inbound-mail'],
			'inbound_imap_smtp_enc' => ['class' => 'env', 'section' => 'inbound-mail'],
			// Routing map embeds helpdesk_projects ids — unresolvable
			// across instances even though projects transfer.
			'inbound_imap_routing_json' => ['class' => 'env', 'section' => 'inbound-mail'],
			// Receiving MX authserv-id is deployment-specific (like the
			// mailbox host), not behavioural policy.
			'inbound_imap_relay_authserv' => ['class' => 'env', 'section' => 'inbound-mail'],
			// SSRF dev escape hatch (local test stacks only) — opening
			// http:// webhook targets on a real instance via a transferred
			// config would be a security regression → never transferable.
			'agent_webhook_dev_http' => 'internal',
			// ── internal bookkeeping — never transferred ──
			'enabled' => 'internal',
			'installed_version' => 'internal',
			'guest_s5_gate' => 'internal',
			'guest_created_at' => 'internal',
			'guest_mig_dryrun_at' => 'internal',
			'helpdesk_groups_ensured' => 'internal',
			'helpdesk_requester_group_ensured' => 'internal',
			'uninstall_repair_pass' => 'internal',
			'daily_digest_last_sent_day' => 'internal',
			'weekly_digest_last_sent_week' => 'internal',
			'inbound_imap_baseline_uid' => 'internal',
			'inbound_imap_last_uid' => 'internal',
			'inbound_imap_uidvalidity' => 'internal',
			'inbound_imap_last_sync_at' => 'internal',
			'inbound_imap_last_error' => 'internal',
			'inbound_imap_error_count' => 'internal',
			'inbound_imap_auth_fail_count' => 'internal',
			'inbound_imap_probe_attempts' => 'internal',
			'inbound_imap_probe_window_start' => 'internal',
			'inbound_imap_ignored_cap_count' => 'internal',
			'inbound_imap_needs_reauth' => 'internal',
			'inbound_imap_test_passed_at' => 'internal',
			'inbound_imap_test_passed_hash' => 'internal',
			'inbound_imap_oauth_expires_at' => 'internal',
			'upgrade_backup_last_snapshot_id' => 'internal',
			'upgrade_backup_max_snapshots' => 'internal',
			'transfer_receipts' => 'internal',
			'transfer_job_state' => 'internal',
			'transfer_last_import_at' => 'internal',
			// External-leg hourly rate_cap drop counter (bucketed, observability).
			'external_leg_cap_drops' => 'internal',
			// Dynamic/prefix key families — prefixes, not keys; members are
			// dynamic and never transferred by definition:
			//   'ticketcheck/ticket/<id>'   TicketWorkflowLock per-ticket flags
			//   'ticketcheck/<job>'         background-job lock keys
			//   'upgrade_backup_*'          snapshot-restore rewrites
			//   'extmail_optout:<id>:<hash>' NH-02 per-ticket opt-out records
		]);
	}

	/** @return array<string,array> */
	public function tables(): array
	{
		return self::normaliseTables([
			// ══ catalogue — admin-managed structure ══
			'helpdesk_ticket_categories' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['cat_key']],
			'helpdesk_ticket_statuses' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['status_key']],
			'helpdesk_ticket_resources' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['res_key']],
			'helpdesk_kb_categories' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name']],
			'helpdesk_escalation_rules' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name']],
			'helpdesk_ticket_templates' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name', 'category']],
			// Assignment routing rules: project_id/category are nullable —
			// no honest natural key → seed-if-empty.
			'helpdesk_assignments' => ['class' => 'catalog', 'strategy' => 'seed-if-empty',
				'fk' => ['project_id' => 'helpdesk_projects'], 'depends_on' => ['helpdesk_projects'],
				'uid_ref' => ['assigned_user_id']],
			// Intake whitelist rows carry nullable customer/project fks —
			// seed-if-empty for the same reason.
			'helpdesk_whitelist' => ['class' => 'catalog', 'strategy' => 'seed-if-empty',
				'fk' => [
					'customer_id' => 'helpdesk_customers',
					'project_id' => 'helpdesk_projects',
				],
				'depends_on' => ['helpdesk_customers', 'helpdesk_projects']],

			// ══ customer + project book ══
			// created_by carries verbatim (provenance degrades a view,
			// never sinks a row — customercheck precedent).
			'helpdesk_customers' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name']],
			// FM-20: the shared notification mailbox is instance-bound
			// routing config (TH-07) — env_columns drop it on transfer
			// even though project rows themselves transfer.
			'helpdesk_projects' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['name', 'created_at'],
				'fk' => ['customer_id' => 'helpdesk_customers'], 'depends_on' => ['helpdesk_customers'],
				'env_columns' => ['notification_email', 'notification_delivery']],

			// ══ tickets ══
			// created_by mixes NC uids with markers ('inbound-email',
			// 'system', 'portal:<id>') → provenance, carried verbatim.
			// assigned_to is a real nullable uid → uid_ref_nullable.
			// merged_into_id self-FK resolves post-load (fk_late).
			// sla_*_alerted_at is per-instance job bookkeeping → env-dropped.
			'helpdesk_tickets' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_number'],
				'fk' => [
					'customer_id' => 'helpdesk_customers',
					'project_id' => 'helpdesk_projects',
				],
				'fk_late' => ['merged_into_id' => 'helpdesk_tickets'],
				'depends_on' => ['helpdesk_customers', 'helpdesk_projects'],
				'uid_ref_nullable' => ['assigned_to'],
				'env_columns' => ['sla_response_alerted_at', 'sla_resolution_alerted_at']],
			// Comments have no honest natural key (legitimate duplicates
			// exist) — spec default seed-if-empty on merge.
			// moved_from_ticket_id is nullable provenance, not identity —
			// fk_late so an untransferred source degrades to NULL (generic
			// marker) instead of skipping the row (fk would drop comments).
			'helpdesk_comments' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets'],
				'uid_ref_nullable' => ['user_id'],
				'fk_late' => ['moved_from_ticket_id' => 'helpdesk_tickets']],
			// Selective-move audit (comment-management spec §9.1). batch_id /
			// item_kind / item_id are self-contained; ticket ids re-map via
			// fk. actor_uid carries verbatim like tickets.created_by — audit
			// provenance degrades to the raw uid, never drops the row.
			'helpdesk_comment_moves' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => [
					'source_ticket_id' => 'helpdesk_tickets',
					'target_ticket_id' => 'helpdesk_tickets',
				],
				'depends_on' => ['helpdesk_tickets']],
			'helpdesk_ticket_links' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id', 'linked_ticket_id', 'link_type'],
				'fk' => [
					'ticket_id' => 'helpdesk_tickets',
					'linked_ticket_id' => 'helpdesk_tickets',
				],
				'depends_on' => ['helpdesk_tickets']],
			'helpdesk_ticket_res_map' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id', 'res_key'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets']],
			'helpdesk_ticket_surveys' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets']],
			'helpdesk_ticket_assignees' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id', 'user_id'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets'],
				'uid_ref' => ['user_id', 'added_by']],
			'helpdesk_ticket_teams' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id', 'group_id'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets']],
			'helpdesk_ticket_watchers' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['ticket_id', 'user_id'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets'],
				'uid_ref' => ['user_id']],

			// ══ knowledge base content ══
			// kb_articles.category is a varchar label/key, not an id — no fk.
			'helpdesk_kb_articles' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['title', 'category']],
			'helpdesk_kb_comments' => ['class' => 'business', 'strategy' => 'seed-if-empty',
				'fk' => ['article_id' => 'helpdesk_kb_articles'], 'depends_on' => ['helpdesk_kb_articles'],
				'uid_ref_nullable' => ['user_id']],
			'hd_kb_helpful' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['article_id', 'user_id'],
				'fk' => ['article_id' => 'helpdesk_kb_articles'], 'depends_on' => ['helpdesk_kb_articles'],
				'uid_ref' => ['user_id']],
			'hd_proj_members' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['project_id', 'user_id'],
				'fk' => ['project_id' => 'helpdesk_projects'], 'depends_on' => ['helpdesk_projects'],
				'uid_ref' => ['user_id']],
			'hd_proj_groups' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['project_id', 'group_id'],
				'fk' => ['project_id' => 'helpdesk_projects'], 'depends_on' => ['helpdesk_projects'],
				'uid_ref' => ['added_by'],
				'gid_ref' => ['group_id']],
			// Requester-intake scope links (spec requester-intake-2026-12-09).
			// Same natural key + provenance shape as hd_proj_groups, minus
			// the role column. The project's requester_intake mode rides
			// inside the helpdesk_projects upsert (all columns).
			'hd_proj_req_groups' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['project_id', 'group_id'],
				'fk' => ['project_id' => 'helpdesk_projects'], 'depends_on' => ['helpdesk_projects'],
				'uid_ref' => ['added_by'],
				'gid_ref' => ['group_id']],
			// Request templates (spec request-templates-2026-12-12 FM-07).
			// Natural key (project_id,name) is the hd_rqt_unique anchor;
			// ids are instance-bound and never trusted across instances.
			// created_by is provenance only (like tickets.created_by) and
			// carries verbatim — no uid_ref, so a fresh-instance import
			// lands the templates even when the authoring uid does not
			// exist on the target (FM-07 AC-3). Import runs the same
			// validators as the online write path and the planner applies
			// the cumulative 25-per-project cap — no invariant bypass.
			'hd_req_templates' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['project_id', 'name'],
				'fk' => ['project_id' => 'helpdesk_projects'], 'depends_on' => ['helpdesk_projects', 'helpdesk_ticket_categories'],
				'row_validator' => 'request_templates',
				'max_rows_per_group' => ['column' => 'project_id', 'limit' => 25]],

			// ══ time capture ledger ══
			// Work-time rows are user-owned business history and transfer in
			// the encrypted container like watchers/assignees. ProjectCheck
			// row ids and sync bookkeeping are instance-bound: export drops
			// them and a target recreates accounting sync from its own state.
			'tc_time_captures' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['uuid'],
				'fk' => ['ticket_id' => 'helpdesk_tickets'], 'depends_on' => ['helpdesk_tickets'],
				'uid_ref' => ['user_id'],
				'env_columns' => [
					'pc_project_id', 'pc_time_entry_id', 'sync_state', 'sync_error',
					'sync_attempts', 'sync_next_at',
				]],
			// Segments have no honest natural key: identical pause/resume
			// ranges may legitimately repeat. They merge only into an empty
			// target table, the transfer contract's seed-if-empty default.
			'tc_time_capture_segments' => ['class' => 'user-data', 'strategy' => 'seed-if-empty',
				'fk' => ['capture_id' => 'tc_time_captures'], 'depends_on' => ['tc_time_captures']],

			// ══ internal / env / log — NEVER transferred ══
			// Attachment metadata points at files under
			// <datadirectory>/helpdesk_attachments/ — NOT an appdata folder,
			// so the blob mechanism cannot carry them; a metadata-only row
			// would leave a NOT NULL file_path pointing at a file that does
			// not exist on the target (crm_deal_cl_file precedent).
			'helpdesk_attachments' => ['class' => 'internal'],
			// Guest portal subsystem — identities, sessions, OTPs, devices,
			// PIN aliases and the project-access ledger are all bound to
			// this instance's portal auth; helpdesk_guest_access addresses
			// identities through 'portal:<id>' actor strings the id remapper
			// cannot rewrite, so no guest table is transferable.
			'helpdesk_guest_identity' => ['class' => 'internal'],
			'helpdesk_guest_access' => ['class' => 'internal'],
			// Pre-rename leftover — Version1082 drops it on sight; only
			// tableExists/dropTable ever touch it. Never transferable.
			'helpdesk_guest_project_access' => ['class' => 'internal'],
			'helpdesk_guest_alias' => ['class' => 'internal'],
			'helpdesk_guest_audit' => ['class' => 'internal'],
			'helpdesk_guest_device' => ['class' => 'internal'],
			'helpdesk_guest_miglog' => ['class' => 'internal'],
			'helpdesk_guest_prefs' => ['class' => 'internal'],
			'helpdesk_portal_otp' => ['class' => 'internal'],
			'helpdesk_portal_session' => ['class' => 'internal'],
			// Inbound IMAP processing ledger + outbound mail queue —
			// per-instance sync/queue state.
			'helpdesk_inbound_msgs' => ['class' => 'internal'],
			'helpdesk_mail_outbox' => ['class' => 'internal'],
			// TimeCapture/ProjectCheck default-project links point at rows in
			// the sibling app's database. Those numeric ids have no meaning on
			// a target instance, so carrying the map would create corrupt
			// accounting references; admins re-link defaults after migration.
			'tc_ticket_pc_project' => ['class' => 'internal'],
			// Fixed-window mutation throttle counters are ephemeral abuse-
			// protection state. Exporting them would both leak request timing
			// shape and wrongly suppress/allow mutations on the target.
			'tc_rate_bucket' => ['class' => 'internal'],
			// Idempotency + license + mobile-seat rows are bound to this
			// instance's requests, vendor signature and device pairing.
			'tc_idempotency' => ['class' => 'internal'],
			'tc_license_state' => ['class' => 'internal'],
			'tc_mobile_seats' => ['class' => 'internal'],
			// Agent-auth: token rows are sha256 credential material bound to
			// this instance's users; the audit log is forensic bookkeeping.
			// A transferred token hash would mint nothing on the target and
			// would leak a live credential across instances — never carry.
			'tc_agent_tokens' => ['class' => 'internal'],
			'tc_agent_audit' => ['class' => 'internal'],
			// Webhook subscriptions carry an HMAC signing secret per row —
			// transferring them would both break deliveries on the target
			// and leak live credential material across instances.
			'tc_agent_webhooks' => ['class' => 'internal', 'secret_columns' => ['secret']],
		]);
	}
}
