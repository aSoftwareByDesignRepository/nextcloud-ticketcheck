<?php
/**
 * Seed script for e2e/inbound-mail-review.spec.js seeded-rows test
 * (MH-05/MH-06/NN-04, ticketcheck inbound-mail-review-queue spec).
 *
 * Recreates, durably in-repo, the one-off seed whose execution the
 * 2026-12-10 matrix recorded but whose script never landed in the tree
 * (independent review finding: the seeded test skipped everywhere
 * because `tc_seed_review_pdo.php` did not exist).
 *
 * Usage (inside the dev container, where the app DB lives):
 *   docker compose -f nextcloud/docker-compose.yml exec -T nextcloud \
 *     php /var/www/html/custom_apps/ticketcheck/e2e/tc_seed_review_pdo.php
 *   … tc_seed_review_pdo.php --cleanup   # delete the seed rows again
 *
 * Inserts two review-queue rows into the app inbound table (mailbox
 * 'default' = InboundMailConfigService::MAILBOX_ID):
 *   1. ignored_cap with a sender + an XSS payload subject (must render
 *      as literal text, never as an element)
 *   2. ignored_unauthorized with an empty sender (renders "Unknown sender")
 * Idempotent: prior seed rows (by msg_hash) are deleted first.
 * Credentials come from the instance config.php (dev container only) —
 * no secrets are hardcoded or logged.
 */
declare(strict_types=1);

$configPath = getenv('TC_NC_CONFIG') ?: '/var/www/html/config/config.php';
if (!is_file($configPath)) {
	fwrite(STDERR, "config.php not found at {$configPath} (set TC_NC_CONFIG) — run inside the dev container\n");
	exit(2);
}
require $configPath; // defines $CONFIG
/** @var array<string,string> $CONFIG */
$prefix = $CONFIG['dbtableprefix'] ?? 'oc_';
$pdo = new PDO(
	'mysql:host=' . ($CONFIG['dbhost'] ?? 'mariadb') . ';dbname=' . ($CONFIG['db'] ?? $CONFIG['dbname'] ?? 'nextcloud'),
	$CONFIG['dbuser'],
	(string)$CONFIG['dbpassword'],
	[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$table = $prefix . 'helpdesk_inbound_msgs';
$cleanup = in_array('--cleanup', $argv ?? [], true);

$del = $pdo->prepare("DELETE FROM {$table} WHERE msg_hash LIKE 'e2e-review-seed%'");
$del->execute();
echo 'deleted ' . $del->rowCount() . " prior seed row(s)\n";
if ($cleanup) {
	exit(0);
}

$now = date('Y-m-d H:i:s');
$ins = $pdo->prepare(
	"INSERT INTO {$table}
		(mailbox_id, uid, uidvalidity, msg_hash, message_id, from_addr, customer_addr, subject,
		 channel, action, attempts, error, received_at, created_at, updated_at)
	 VALUES
		('default', 0, 0, :hash, :msgid, :from, :customer, :subject,
		 'imap', :action, 0, :error, :received, :created, :updated)"
);
$rows = [
	[
		'hash' => 'e2e-review-seed-cap',
		'msgid' => 'e2e-seed-cap@example.invalid',
		'from' => 'e2e-sender@example.com',
		'customer' => null,
		'subject' => '<img src=x onerror=alert(1)>E2E Review Seed One',
		'action' => 'ignored_cap',
		'error' => null,
	],
	[
		'hash' => 'e2e-review-seed-unauth',
		'msgid' => 'e2e-seed-unauth@example.invalid',
		'from' => '',
		'customer' => null,
		'subject' => 'E2E Review Seed Two',
		'action' => 'ignored_unauthorized',
		'error' => null,
	],
	// Trusted relay whose proof failed: transport From + the claimed
	// Reply-To customer (hostile on purpose — must render as literal text)
	// + the machine reason code.
	[
		'hash' => 'e2e-review-seed-relay',
		'msgid' => 'e2e-seed-relay@example.invalid',
		'from' => 'form@relay.example.com',
		'customer' => '<img src=x onerror=alert(2)>claimed@example.com',
		'subject' => 'E2E Relay Auth Seed',
		'action' => 'ignored_relay_auth',
		'error' => 'token_mismatch',
	],
];
foreach ($rows as $r) {
	$ins->execute([
		':hash' => $r['hash'],
		':msgid' => $r['msgid'],
		':from' => $r['from'],
		':customer' => $r['customer'],
		':subject' => $r['subject'],
		':action' => $r['action'],
		':error' => $r['error'],
		':received' => $now,
		':created' => $now,
		':updated' => $now,
	]);
	echo 'inserted ' . $pdo->lastInsertId() . ' (' . $r['hash'] . ", {$r['action']})\n";
}

// --seed-ordered: 3 ignored_cap rows with DISTINCT received_at values
// (2026-12-01/02/03) so the e2e ordering test can assert received_at DESC
// *position* (newest first), which the equal-timestamp --seed-many rows
// cannot prove. Subjects: "E2E Order Oldest|Middle|Newest".
if (in_array('--seed-ordered', $argv ?? [], true)) {
	$ordered = [
		['hash' => 'e2e-review-seed-order-oldest', 'subject' => 'E2E Order Oldest', 'received' => '2026-12-01 10:00:00'],
		['hash' => 'e2e-review-seed-order-middle', 'subject' => 'E2E Order Middle', 'received' => '2026-12-02 10:00:00'],
		['hash' => 'e2e-review-seed-order-newest', 'subject' => 'E2E Order Newest', 'received' => '2026-12-03 10:00:00'],
	];
	foreach ($ordered as $r) {
		$ins->execute([
			':hash' => $r['hash'],
			':msgid' => $r['hash'] . '@example.invalid',
			':from' => 'e2e-order-sender@example.com',
			':customer' => null,
			':subject' => $r['subject'],
			':action' => 'ignored_cap',
			':error' => null,
			':received' => $r['received'],
			':created' => $now,
			':updated' => $now,
		]);
	}
	echo "seeded 3 ordering rows (distinct received_at)\n";
}

// --seed-clamp: 105 extra ignored_cap rows so the e2e clamp test can prove
// the server-side limit cap (limit=9999 renders exactly 100 rows, never
// more) and invalid limit/offset normalization against the real DB.
if (in_array('--seed-clamp', $argv ?? [], true)) {
	for ($i = 1; $i <= 105; $i++) {
		$nn = str_pad((string)$i, 3, '0', STR_PAD_LEFT);
		$ins->execute([
			':hash' => "e2e-review-seed-clamp-{$nn}",
			':msgid' => "e2e-seed-clamp-{$nn}@example.invalid",
			':from' => 'e2e-sender@example.com',
			':customer' => null,
			':subject' => "E2E Clamp Row {$nn}",
			':action' => 'ignored_cap',
			':error' => null,
			':received' => $now,
			':created' => $now,
			':updated' => $now,
		]);
	}
	echo "seeded 105 clamp rows\n";
}

// --seed-many: 51 extra ignored_cap rows (subjects "E2E Pagination Row NN")
// so the pagination e2e can prove the >50-row Next/Previous leg against the
// real DB. Same cleanup path (msg_hash LIKE 'e2e-review-seed%') removes them.
if (in_array('--seed-many', $argv ?? [], true)) {
	for ($i = 1; $i <= 51; $i++) {
		$nn = str_pad((string)$i, 2, '0', STR_PAD_LEFT);
		$ins->execute([
			':hash' => "e2e-review-seed-many-{$nn}",
			':msgid' => "e2e-seed-many-{$nn}@example.invalid",
			':from' => 'e2e-sender@example.com',
			':customer' => null,
			':subject' => "E2E Pagination Row {$nn}",
			':action' => 'ignored_cap',
			':error' => null,
			':received' => $now,
			':created' => $now,
			':updated' => $now,
		]);
	}
	echo "seeded 51 pagination rows\n";
}
echo "seeded — run the Playwright seeded test, then re-run with --cleanup\n";
