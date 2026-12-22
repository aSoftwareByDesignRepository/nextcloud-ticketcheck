<?php

declare(strict_types=1);

/**
 * Mutation gauntlet for the inbound IMAP/SMTP helpdesk surface.
 *
 * Covers the security-critical seams the unit suites must pin:
 * reply-token HMAC verification, sender-bound dedupe hashing, automated-mail
 * detection, SMTP dot-stuffing + header sanitization, the retryable-vs-terminal
 * state machine (webhook + IMAP cursor + \Seen policy), checkbox truthiness,
 * and IMAP host validation.
 *
 * Usage (from app root):
 *   php tests/Mutation/run-inbound-mail-mutations.php
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

$appRoot = dirname(__DIR__, 2);
$phpFilter = 'ReplyTokenServiceTest|InboundMailClassifierTest|HelpdeskSmtpClientTest'
	. '|InboundMailSyncServiceTest|InboundEmailServicePipelineTest|InboundMailConfigServiceTest'
	. '|ImapSupportTest|InboundAttachmentIngest|MailToTextTest|TicketServiceNotificationDispatchTest'
	. '|MimeCorpusTest|MimeTreeRawTest|MimeTreeStructureTest|MimePartKindTest|MimePartDecodeTest'
	. '|RoutingMatrixContractTest|TicketMailTest|MailTransportEquivalenceTest';

function run_php_tests(string $appRoot, string $filter): int {
	$nextcloudRoot = dirname($appRoot, 2);
	$dockerRunner = $nextcloudRoot . '/docker/run-app-phpunit.sh';
	if (!is_file('/.dockerenv') && is_file($dockerRunner)) {
		passthru(escapeshellarg($dockerRunner) . ' ticketcheck --filter ' . escapeshellarg($filter), $code);
		return (int) $code;
	}
	$phpunit = $appRoot . '/vendor/bin/phpunit';
	if (!is_file($phpunit)) {
		$phpunit = 'phpunit';
	}
	passthru(
		'php -d opcache.enable_cli=0 -d opcache.enable=0 '
		. escapeshellarg($phpunit)
		. ' -c ' . escapeshellarg($appRoot . '/phpunit.xml')
		. ' --filter ' . escapeshellarg($filter),
		$code,
	);
	return (int) $code;
}

$mutations = [
	// --- ReplyTokenService ---------------------------------------------------
	'replytoken_verify_always_true' => [
		// Forged tokens must never verify.
		'file' => 'lib/Service/ReplyTokenService.php',
		'from' => 'return hash_equals($this->token($ticketId, $customerEmail), $token);',
		'to' => 'return true;',
	],
	'replytoken_drop_email_binding' => [
		// Token must bind the customer email — without it any valid token is
		// reusable for arbitrary senders against the same ticket.
		'file' => 'lib/Service/ReplyTokenService.php',
		'from' => "\$payload = self::KEY . '|' . \$ticketId . '|' . strtolower(trim(\$customerEmail));",
		'to' => "\$payload = self::KEY . '|' . \$ticketId;",
	],
	// --- InboundMailClassifier -------------------------------------------------
	'classifier_hash_drop_sender_binding' => [
		// Hash without sender lets an attacker pre-claim a victim's Message-ID.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "return hash('sha256', \$mid . '|' . \$from);",
		'to' => "return hash('sha256', \$mid);",
	],
	'classifier_automated_self_echo' => [
		// Self-mail echo detection off → notification loops feed tickets.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "if (\$ownAddress !== '' && \$from === \$ownAddress) {",
		'to' => "if (false) {",
	],
	'classifier_autosubmitted_header' => [
		// Auto-Submitted header detection off → auto-replies create tickets.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "if (preg_match('/^auto-submitted:\\s*(?!no\\b)\\S+/mi', \$raw) === 1) {",
		'to' => "if (false) {",
	],
	'classifier_filename_traversal' => [
		// basename() strip removed → '../etc/passwd' survives into storage names.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "\$name = basename(str_replace('\\\\', '/', \$name));",
		'to' => "\$name = \$name;",
	],
	'classifier_thread_tokenless_match' => [
		// A tokenless tc.ticket.* reference must never route — it would
		// carry no HMAC binding and reopen the forged-From comment hole.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "'/<\\s*tc\\.ticket\\.(\\d+)-([a-f0-9]{10})(?:\\.[^\\s<>,@]+)?\\s*@/i'",
		'to' => "'/<\\s*tc\\.ticket\\.(\\d+)(?:-([a-f0-9]{10}))?(?:\\.[^\\s<>,@]+)?\\s*@/i'",
	],
	'classifier_thread_inreplyto_not_prioritized' => [
		// References must lose to In-Reply-To (the direct parent) — else a
		// reply to notification B lands on the older thread root A.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => 'return $inReplyTo ?? $references;',
		'to' => 'return $references ?? $inReplyTo;',
	],

	// --- HelpdeskSmtpClient ----------------------------------------------------
	'smtp_dotstuff_removed' => [
		// Without dot-stuffing a leading-dot line ends DATA early / corrupts.
		'file' => 'lib/Support/HelpdeskSmtpClient.php',
		'from' => "return preg_replace('/^\\./m', '..', \$body) ?? \$body;",
		'to' => 'return $body;',
	],
	'smtp_header_strip_partial' => [
		// Keeping CRLF in the address regex re-opens header injection.
		'file' => 'lib/Support/HelpdeskSmtpClient.php',
		'from' => "return preg_replace('/[<>\\r\\n]/', '', \$email) ?? \$email;",
		'to' => "return preg_replace('/[<>]/', '', \$email) ?? \$email;",
	],

	// --- InboundMailSyncService --------------------------------------------------
	'sync_retryable_counts_terminal' => [
		// Retryable actions marked terminal → cursor skips unprocessed mail.
		'file' => 'lib/Service/InboundMailSyncService.php',
		'from' => '$terminal = $action !== InboundMessage::ACTION_ERROR_RETRYABLE;',
		'to' => '$terminal = true;',
	],
	'sync_seen_policy_off' => [
		// Marking every action \Seen hides triage mails (UNSEEN policy).
		'file' => 'lib/Service/InboundMailSyncService.php',
		'from' => 'if (in_array($action, self::seenActions(), true)) {',
		'to' => 'if (true) {',
	],

	// --- InboundEmailService -----------------------------------------------------
	'service_dup_retryable_reported_done' => [
		// A still-processing/retryable duplicate reported as done stops the
		// provider's retry and drops the mail silently.
		'file' => 'lib/Service/InboundEmailService.php',
		'from' => "			if (\$dupAction === InboundMessage::ACTION_PROCESSING\n"
			. "\t\t\t\t|| \$dupAction === InboundMessage::ACTION_ERROR_RETRYABLE) {",
		'to' => "			if (false) {",
	],
	'service_thread_fallback_skipped' => [
		// Dropping the thread fallback silently loses replies whose
		// +address or subject was mangled in transit.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "\$target = InboundMailClassifier::extractThreadTarget(\$rawHeader);",
		'to' => "\$target = null;",
	],
	'webhook_thread_freetext_header' => [
		// Injecting raw provider-field text into rawHeader lets a hostile
		// payload smuggle header lines (e.g. Auto-Submitted) past parsing.
		'file' => 'lib/Service/InboundEmailService.php',
		'from' => "\$rawHeader .= \"\\n\" . \$name . ': ' . implode(' ', \$mm[0]);",
		'to' => "\$rawHeader .= \"\\n\" . \$name . ': ' . \$payload[\$key];",
	],

	// --- InboundMailConfigService ----------------------------------------------
	'config_truthy_accepts_false_string' => [
		// Form-encoded "false" must not enable checkboxes.
		'file' => 'lib/Service/InboundMailConfigService.php',
		'from' => "return \$v === '1' || \$v === 'yes' || \$v === 'true' || \$v === 'on';",
		'to' => "return \$v !== '';",
	],

	// --- Issue #11: readable mail body -----------------------------------------
	'bodystructure_always_null' => [
		// If the S-expression is never extracted, multipart mail falls into
		// the BODY[TEXT] fallback and lands in tickets as raw MIME soup.
		'file' => 'lib/Support/ImapSyncClient.php',
		'from' => 'return self::extractBodyStructureSexp($raw);',
		'to' => 'return null;',
	],
	'sync_charset_ignored' => [
		// Dropping the declared charset re-opens the mojibake path
		// (ISO-8859-15 euro, windows-1250, KOI8-R, …).
		'file' => 'lib/Support/Mime/MimePart.php',
		'from' => "\$result = MailToText::convertCharset(\$data, \$charset);",
		'to' => "\$result = ['data' => \$data, 'converted' => false];",
	],
	'classifier_html_source_kept' => [
		// Bare strip_tags leaves <style>/<script> source as visible "code"
		// in the ticket body (the reported symptom).
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "\$body = \\OCA\\Ticketcheck\\Support\\MailToText::htmlToText(\$html);",
		'to' => "\$body = trim(html_entity_decode(strip_tags(\$html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));",
	],
	'mailtotext_scriptstyle_source_leaks' => [
		// Not dropping non-rendered subtrees leaks CSS/JS source into the
		// readable body — the exact "showing code" report.
		'file' => 'lib/Support/MailToText.php',
		'from' => "#<(script|style|head|title|template|noscript|svg)\\b[^>]*>.*?</\\1>#is",
		'to' => "#<(__nonexistent__)\\b[^>]*>.*?</\\1>#is",
	],
	'imap_fromname_dropped' => [
		// Without the decoded display name, customers get addressed/stored
		// as bare email addresses and encoded-word names reach UI raw.
		'file' => 'lib/Support/ImapLiveProbe.php',
		'from' => "\$fromName = self::extractDisplayName(\$m[1]);",
		'to' => "\$fromName = '';",
	],

	// --- Trusted relay Reply-To (issue #36) ------------------------------------
	'relay_claim_skips_proof' => [
		// A claimed relay without a passing proof is the spoofing primitive
		// the feature must never become (NN-01).
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => '$proof = self::relayProof($relay, $rawHeader, $authservId);',
		'to' => '$proof = null;',
	],
	'relay_token_skips_hash_equals' => [
		// Any token header value would authenticate.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "&& hash_equals(\$expected, trim(\$m[1]))) {",
		'to' => '&& true) {',
	],
	'relay_dmarc_ignores_authserv' => [
		// Foreign authserv-id (attacker-injected AR) would authenticate.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "if (strtolower(rtrim(\$am[1], ';')) !== \$authservId) {",
		'to' => 'if (false) {',
	],
	'relay_dmarc_any_occurrence' => [
		// Later (attacker-injected) AR occurrences would count.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "\$first = trim(\$m[1]);\n\t\t\t\tbreak;",
		'to' => '$first = trim($m[1]);',
	],
	'relay_dmarc_accepts_header_d' => [
		// DKIM signing domain would satisfy the DMARC check.
		'file' => 'lib/Service/InboundMailClassifier.php',
		'from' => "'/\\bheader\\.from\\s*=\\s*([^\\s;]+)/i'",
		'to' => "'/\\bheader\\.(?:from|d)\\s*=\\s*([^\\s;]+)/i'",
	],
	'relay_dedupe_binds_transport' => [
		// Dedupe would collapse two visitors sharing a Message-ID.
		'file' => 'lib/Service/InboundEmailService.php',
		'from' => "\$row->setMsgHash(InboundMailClassifier::msgHash(\n\t\t\t\$msg['messageId'] ?? null,\n\t\t\t\$from,",
		'to' => "\$row->setMsgHash(InboundMailClassifier::msgHash(\n\t\t\t\$msg['messageId'] ?? null,\n\t\t\t\$transportFrom,",
	],
	'relay_customer_id_linked' => [
		// The claimed Reply-To would bind to a stored customer identity.
		'file' => 'lib/Service/InboundEmailService.php',
		'from' => "\$customer = (!\$relayApplied && \$senderVerified) ? \$this->customerMapper->findByEmail(\$from) : null;",
		'to' => '$customer = $this->customerMapper->findByEmail($from);',
	],

	// --- Inbound effects ledger (ATLAS ARCH-01) --------------------------------
	'effects_create_recovery_disabled' => [
		// A retried create after a crash would duplicate the ticket.
		'file' => 'lib/Service/TicketService.php',
		'from' => "\$existing = \$this->ticketMapper->findByInboundMsgHash(\$inboundHash);\n                    if (\$existing !== null) {",
		'to' => "\$existing = \$this->ticketMapper->findByInboundMsgHash(\$inboundHash);\n                    if (false) {",
	],
	'effects_comment_recovery_disabled' => [
		// A retried comment after a crash would duplicate the comment.
		'file' => 'lib/Service/TicketService.php',
		'from' => "\$existing = \$this->commentMapper->findByInboundMsgHash(\$inboundHash);\n                                if (\$existing !== null) {",
		'to' => "\$existing = \$this->commentMapper->findByInboundMsgHash(\$inboundHash);\n                                if (false) {",
	],

	// --- ImapConnection ----------------------------------------------------------
	'imap_host_allows_ctrl_chars' => [
		// Control chars in the host bypass CRLF-injection / SSRF hardening.
		'file' => 'lib/Support/ImapConnection.php',
		'from' => "if (\$host === '' || preg_match('/[\\x00-\\x20\\x7f\\\\\\\\]/', \$host) === 1) {",
		'to' => "if (\$host === '') {",
	],

	// --- W2 typed MIME tree (FM-01/FM-03/FM-04/FM-07) --------------------------
	'mime_attachment_before_embedded' => [
		// Wave 0 order: CID-referenced inline content is body content even when
		// it carries a filename. Swapping the rules turns it into a user file.
		'file' => 'lib/Support/Mime/MimePart.php',
		'from' => "\t\tif (\$cid !== '' && \$disposition !== 'attachment') {\n\t\t\treturn MimeKind::EMBEDDED;\n\t\t}",
		'to' => "\t\tif (\$filename !== '' || \$disposition === 'attachment') {\n\t\t\treturn MimeKind::FILE;\n\t\t}",
	],
	'mime_base64_wire_factor_dropped' => [
		// Caps apply to the wire size; forgetting the 4/3 inflation lets a part
		// that is too large on the wire be fetched.
		'file' => 'lib/Service/InboundAttachmentIngestService.php',
		'from' => "? (int)ceil(\$size * 4 / 3)",
		'to' => '? $size',
	],
	'mime_second_html_wins' => [
		// Body selection must take the FIRST html leaf in document order.
		'file' => 'lib/Support/Mime/MimePart.php',
		'from' => "\t\tif (\$this->isBodyHtml() && \$html === null) {",
		'to' => "\t\tif (\$this->isBodyHtml()) {",
	],
	'mime_last_boundary_wins' => [
		// The outermost delimiter comes first; trusting a later (nested) one
		// splits the message at the wrong boundary.
		'file' => 'lib/Support/Mime/MimeTree.php',
		'from' => "\t\tforeach (\$m as \$match) {\n\t\t\tif ((\$match[2] ?? '') === '--') {\n\t\t\t\tcontinue;\n\t\t\t}\n\t\t\t\$token = trim(\$match[1]);\n\t\t\tif (\$token === '') {\n\t\t\t\tcontinue;\n\t\t\t}\n\t\t\tif (preg_match('/^--' . preg_quote(\$token, '/') . '--[ \\t]*\\r?\$/m', \$raw) === 1) {\n\t\t\t\treturn \$token;\n\t\t\t}\n\t\t}\n\n\t\treturn null;",
		'to' => "\t\t\$found = null;\n\t\tforeach (\$m as \$match) {\n\t\t\tif ((\$match[2] ?? '') === '--') {\n\t\t\t\tcontinue;\n\t\t\t}\n\t\t\t\$token = trim(\$match[1]);\n\t\t\tif (\$token === '') {\n\t\t\t\tcontinue;\n\t\t\t}\n\t\t\tif (preg_match('/^--' . preg_quote(\$token, '/') . '--[ \\t]*\\r?\$/m', \$raw) === 1) {\n\t\t\t\t\$found = \$token;\n\t\t\t}\n\t\t}\n\n\t\treturn \$found;",
	],
	'mime_forward_children_as_files' => [
		// A forward is one leaf; descending it would re-open forwarded inner
		// attachments (NH-01) and change the plan silently.
		'file' => 'lib/Support/Mime/MimePart.php',
		'from' => "\t\treturn [\$this];\n\t}",
		'to' => "\t\tif (\$this->isForward()) {\n\t\t\t\$out = [];\n\t\t\tforeach (\$this->children as \$child) {\n\t\t\t\tarray_push(\$out, ...\$child->leaves());\n\t\t\t}\n\n\t\t\treturn \$out;\n\t\t}\n\n\t\treturn [\$this];\n\t}",
	],
	// --- W3 outbound parity / routing matrix (PM-04/PM-05) -------------------
	'ticketmail_header_crlf_kept' => [
		// Header-bound strings must be single-line before any transport sees them.
		'file' => 'lib/Support/Mail/TicketMail.php',
		'from' => "return str_replace([\"\\r\", \"\\n\", \"\\0\"], '', \$value);",
		'to' => 'return $value;',
	],
	'routing_static_ignored' => [
		// Static Reply-To mode must return the bare mailbox address: providers
		// that reject +addressing would bounce every reply otherwise.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "if (\$ticketId === null || \$ticketId <= 0 || \$staticReplyTo) {",
		'to' => "if (\$ticketId === null || \$ticketId <= 0) {",
	],
	'routing_token_dropped' => [
		// Without the HMAC token the +address stops binding the customer.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "\t\tif (\$token !== '') {",
		'to' => "\t\tif (false) {",
	],
	'routing_address_skipped' => [
		// The +ticket address is the strongest inbound reference; dropping it
		// silently demotes every reply to thread/subject heuristics.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "\t\t\$target = InboundMailClassifier::extractReplyTarget(\$recipients, \$inboundAddress);",
		'to' => "\t\t\$target = null;",
	],
	'routing_subject_policy_ignored' => [
		// A bare #id from a forged From is the spoofing primitive; the subject
		// fallback must stay disabled when tokens are required.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "\t\tif (!\$requireReplyToken) {",
		'to' => "\t\tif (true) {",
	],
	'routing_sender_authz_skipped' => [
		// Only the ticket's customer may comment; skipping the check lets any
		// From with a valid/legacy reference write a customer comment.
		'file' => 'lib/Support/Mail/ReplyRouting.php',
		'from' => "\t\tif (\$customerEmail === '' || \$customerEmail !== \$from) {",
		'to' => "\t\tif (false) {",
	],
];

$failedToKill = [];
// Optional single-target filter: php run-inbound-mail-mutations.php <name>
$onlyMutation = trim((string)($argv[1] ?? ''));
foreach ($mutations as $name => $mutation) {
	if ($onlyMutation !== '' && $name !== $onlyMutation) {
		continue;
	}
	echo "\n== mutation: {$name} ==\n";
	$source = $appRoot . '/' . $mutation['file'];
	$backup = $source . '.mutation-bak';
	$original = file_get_contents($source);
	if ($original === false) {
		fwrite(STDERR, "Cannot read {$mutation['file']}\n");
		exit(1);
	}
	if (!str_contains($original, $mutation['from'])) {
		fwrite(STDERR, "Mutation anchor not found for {$name}\n");
		$failedToKill[] = $name . ' (anchor missing)';
		continue;
	}
	$mutated = str_replace($mutation['from'], $mutation['to'], $original);
	if ($mutated === $original) {
		$failedToKill[] = $name . ' (no effect)';
		continue;
	}
	// Baseline-green guard (lesson mutation_runner_baseline_red_false_kill):
	// a kill-test that is red unmutated turns nonzero exits into fake kills.
	require_once __DIR__ . '/MutationBaseline.php';
	mutationBaselineSelfCheck(__FILE__);
	file_put_contents($backup, $original);
	if (file_put_contents($source, $mutated) === false) {
		fwrite(STDERR, "Cannot write mutated {$mutation['file']}\n");
		$failedToKill[] = $name . ' (write failed)';
		@unlink($backup);
		continue;
	}
	try {
		$killed = run_php_tests($appRoot, $phpFilter) !== 0;
	} finally {
		rename($backup, $source);
	}
	if ($killed) {
		echo "killed {$name}\n";
	} else {
		$failedToKill[] = $name;
		echo "MUTATION SURVIVED: {$name}\n";
	}
}

if ($failedToKill !== []) {
	fwrite(STDERR, 'Mutations not killed: ' . implode(', ', $failedToKill) . "\n");
	exit(1);
}

echo "\nAll inbound-mail mutations killed.\n";
exit(0);
