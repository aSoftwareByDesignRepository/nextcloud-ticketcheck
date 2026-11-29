<?php

declare(strict_types=1);

/**
 * Mutation gauntlet for the project-group-membership feature (spec
 * project-group-membership-2026-11-29 §10 + §5 NN table).
 *
 * Covers the demanded mutant classes: rank-compare flips, dropped
 * customers/disabled filters, fail-open on backend exceptions,
 * off-by-one caps, reserved-set and uniform-404 seams, idempotent-upsert
 * race handling, and cache invalidation.
 *
 * Baseline unit tests must pass; then each source mutation must be killed
 * by its filtered test class — a survivor means the contract is unproven.
 *
 * Usage (Docker from nextcloud/):
 *   docker compose exec -u www-data nextcloud php /var/www/html/custom_apps/ticketcheck/tests/Mutation/run-project-groups-mutations.php
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

require_once __DIR__ . '/MutationBaseline.php';
mutationBaselineSelfCheck(__FILE__);

$appRoot = dirname(__DIR__, 2);
$appId = basename($appRoot);
$workspaceRoot = dirname($appRoot, 2);
$phpunit = is_file($appRoot . '/vendor/bin/phpunit') ? $appRoot . '/vendor/bin/phpunit' : 'phpunit';

function run_filtered_tests(string $appRoot, string $workspaceRoot, string $appId, string $phpunit, string $filter): int
{
	$inside = is_file('/var/www/html/lib/base.php');
	if ($inside) {
		$cmd = 'php -d opcache.enable_cli=0 -d opcache.enable=0 '
			. escapeshellarg($phpunit)
			. ' -c ' . escapeshellarg($appRoot . '/phpunit.xml')
			. ' --do-not-cache-result --filter ' . escapeshellarg($filter);
	} else {
		$cmd = 'docker compose -f ' . escapeshellarg($workspaceRoot . '/docker-compose.yml')
			. ' exec -u www-data -T nextcloud php -d opcache.enable_cli=0 -d opcache.enable=0 '
			. '/var/www/html/custom_apps/' . $appId . '/vendor/bin/phpunit '
			. '-c /var/www/html/custom_apps/' . $appId . '/phpunit.xml '
			. '--do-not-cache-result --filter ' . escapeshellarg($filter);
	}
	passthru($cmd, $code);
	return (int)$code;
}

$mutations = [
	// ── EffectiveProjectRoleResolver ────────────────────────────────────
	'group_leg_rank_min_wins' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "foreach (\$this->loadGroupLinkRows(\$userId) as \$row) {\n\t\t\t\$pid = (int)\$row['project_id'];\n\t\t\t\$role = (string)\$row['role'];\n\t\t\tif (!isset(\$map[\$pid]) || self::roleRank(\$role) > self::roleRank(\$map[\$pid])) {",
		'to' => "foreach (\$this->loadGroupLinkRows(\$userId) as \$row) {\n\t\t\t\$pid = (int)\$row['project_id'];\n\t\t\t\$role = (string)\$row['role'];\n\t\t\tif (!isset(\$map[\$pid]) || self::roleRank(\$role) < self::roleRank(\$map[\$pid])) {",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'customers_void_removed' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => 'if ($this->isCustomer($userId)) {',
		'to' => 'if (false && $this->isCustomer($userId)) {',
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'gids_failure_failopen' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "} catch (\\Throwable \$e) {\n\t\t\t\t\$this->userGidsCache[\$userId] = [];\n\t\t\t\t\$this->warnOnce('gids', \$userId, 'group backend failed; project-group legs denied', \$e);",
		'to' => "} catch (\\Throwable \$e) {\n\t\t\t\tthrow \$e; // mutated: backend failure 500s instead of denying group legs\n\t\t\t\t\$this->warnOnce('gids', \$userId, 'group backend failed; project-group legs denied', \$e);",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'group_map_error_rethrown' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "\$this->warnOnce('group-map', \$userId, 'project-group link map failed; group legs denied', \$e);\n\t\t\treturn [];",
		'to' => "\$this->warnOnce('group-map', \$userId, 'project-group link map failed; group legs denied', \$e);\n\t\t\tthrow \$e;",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	// Replaces ALL isMissingSchemaObject→return-[] sites (link map, link
	// rows, member rows): the upgrade-window degrade must apply everywhere.
	'missing_schema_degrade_removed' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "if (DbQueryGuard::isMissingSchemaObject(\$e)) {\n\t\t\t\treturn [];\n\t\t\t}",
		'to' => "if (DbQueryGuard::isMissingSchemaObject(\$e)) {\n\t\t\t\tthrow \$e; // mutated: missing table 500s during upgrade window\n\t\t\t}",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'expansion_customers_kept' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "if (\$uid === '' || \$this->isCustomer(\$uid) || !\$this->isEnabled(\$user)) {",
		'to' => "if (\$uid === '' || !\$this->isEnabled(\$user)) {",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'expansion_disabled_kept' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "if (\$uid === '' || \$this->isCustomer(\$uid) || !\$this->isEnabled(\$user)) {",
		'to' => "if (\$uid === '' || \$this->isCustomer(\$uid)) {",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'expansion_cap_off_by_one' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => 'if (count($members) >= self::EXPANSION_CAP) {',
		'to' => 'if (count($members) > self::EXPANSION_CAP) {',
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'expansion_via_upgrade_dropped' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "if (self::roleRank(\$link['role']) > self::roleRank(\$existing['role'])) {",
		'to' => "if (false && self::roleRank(\$link['role']) > self::roleRank(\$existing['role'])) {",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'stale_flag_not_set' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "if (\$group === null) {\n\t\t\treturn [\$gid, null, true];\n\t\t}",
		'to' => "if (\$group === null) {\n\t\t\treturn [\$gid, null, false]; // mutated: dead group looks live\n\t\t}",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],
	'role_map_invalidation_noop' => [
		'file' => 'lib/Service/EffectiveProjectRoleResolver.php',
		'from' => "public function invalidateRoleMaps(): void\n\t{\n\t\t\$this->roleMapCache = [];\n\t}",
		'to' => "public function invalidateRoleMaps(): void\n\t{\n\t\t\$this->roleMapCache = \$this->roleMapCache; // mutated: stale roles survive link mutations\n\t}",
		'filter' => 'EffectiveProjectRoleResolverTest',
	],

	// ── ProjectGroupService ─────────────────────────────────────────────
	'reserved_set_emptied' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if (in_array($groupId, self::RESERVED_GROUP_IDS, true)) {',
		'to' => 'if (in_array($groupId, [], true)) {',
		'filter' => 'ProjectGroupServiceTest',
	],
	'link_cap_off_by_one' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if ($this->groupMapper->countByProjectId($projectId) >= self::MAX_LINKS_PER_PROJECT) {',
		'to' => 'if ($this->groupMapper->countByProjectId($projectId) > self::MAX_LINKS_PER_PROJECT) {',
		'filter' => 'ProjectGroupServiceTest',
	],
	'existing_link_reinserted' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => "\$existing = \$this->groupMapper->findLink(\$projectId, \$groupId);\n\t\t\t\tif (\$existing !== null) {",
		'to' => "\$existing = \$this->groupMapper->findLink(\$projectId, \$groupId);\n\t\t\t\tif (false && \$existing !== null) {",
		'filter' => 'ProjectGroupServiceTest',
	],
	'unique_race_rethrown' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {',
		'to' => 'if (false && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {',
		'filter' => 'ProjectGroupServiceTest',
	],
	'group_exists_skipped' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => '$this->assertGroupExists($groupId);',
		'to' => '// mutated: unverifiable gids link freely',
		'filter' => 'ProjectGroupServiceTest',
	],
	'project_exists_skipped' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => '$this->assertProjectExists($projectId);',
		'to' => '// mutated: links bind to phantom projects',
		'filter' => 'ProjectGroupServiceTest',
	],
	'guest_gate_dropped' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if ($this->permissionService->isGuest()) {',
		'to' => 'if (false && $this->permissionService->isGuest()) {',
		'filter' => 'ProjectGroupServiceTest',
	],
	'admin_rank_branch_removed' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if ($actorRole === self::ROLE_ADMIN) {',
		'to' => 'if (false && $actorRole === self::ROLE_ADMIN) {',
		'filter' => 'ProjectGroupServiceTest',
	],
	'search_floor_removed' => [
		'file' => 'lib/Service/ProjectGroupService.php',
		'from' => 'if (mb_strlen($query) < 2) {',
		'to' => 'if (mb_strlen($query) < 1) {',
		'filter' => 'ProjectGroupServiceTest',
	],

	// ── PermissionService wiring ────────────────────────────────────────
	'resolver_authority_bypass' => [
		'file' => 'lib/Service/PermissionService.php',
		// PermissionService.php is space-indented — keep the anchor verbatim.
		'from' => "if (\$this->roleResolver !== null) {\n            return \$this->roleResolver->getEffectiveRole(\$projectId, \$userId);",
		'to' => "if (false && \$this->roleResolver !== null) {\n            return \$this->roleResolver->getEffectiveRole(\$projectId, \$userId);",
		'filter' => 'PermissionServiceEffectiveRoleTest',
	],
	'membership_group_legs_dropped' => [
		'file' => 'lib/Service/PermissionService.php',
		'from' => 'return $this->roleResolver->userHasAnyMembership($userId);',
		'to' => 'return false; // mutated: linked users locked out of staff UI',
		'filter' => 'PermissionServiceEffectiveRoleTest',
	],
	'admin_membership_dropped' => [
		'file' => 'lib/Service/PermissionService.php',
		'from' => 'return $this->roleResolver->userHasAdminMembership($userId);',
		'to' => 'return false; // mutated: group-derived admins lose bulk delete',
		'filter' => 'PermissionServiceEffectiveRoleTest',
	],

	// ── Controller uniform-404 + error vocabulary ───────────────────────
	'uniform_404_leaks_code' => [
		'file' => 'lib/Controller/ProjectGroupController.php',
		'from' => "'error_code' => 'project_not_found',",
		'to' => "'error_code' => 'access_denied', // mutated: gate failure leaks a distinct code",
		'filter' => 'ProjectGroupControllerTest',
	],
	'group_not_found_status_changed' => [
		'file' => 'lib/Controller/ProjectGroupController.php',
		'from' => "\$this->errorResponse('group_not_found', 404),",
		'to' => "\$this->errorResponse('group_not_found', 400),",
		'filter' => 'ProjectGroupControllerTest',
	],

	// NOT mutated (documented equivalent mutants):
	// - assertActorMayChangeLink's inner rank-vs-Admin comparison is dead
	//   defense-in-depth: the branch requires actorRole 'Admin' and no role
	//   outranks Admin — unkillable by construction.
	// - getEffectiveMembers' `$link['missing']` early-skip is an
	//   optimization only; the null-group check below yields identical
	//   results, so dropping it is an equivalent mutant.
	// - describeGroup's `$group === null` member-count path: a null group
	//   never reaches getUsers() regardless.
];

// Baseline: every filtered class must be green on the unmutated tree.
$baselineFilters = [];
foreach ($mutations as $m) {
	$baselineFilters[$m['filter']] = true;
}
foreach (array_keys($baselineFilters) as $baselineFilter) {
	echo "== baseline {$baselineFilter} ==\n";
	if (run_filtered_tests($appRoot, $workspaceRoot, $appId, $phpunit, $baselineFilter) !== 0) {
		fwrite(STDERR, "Baseline {$baselineFilter} must pass before mutation run\n");
		exit(1);
	}
}

$failedToKill = [];
foreach ($mutations as $name => $m) {
	$source = $appRoot . '/' . $m['file'];
	$backup = $source . '.mutation-bak';
	echo "\n== mutation: {$name} ==\n";
	$original = file_get_contents($source);
	if ($original === false) {
		fwrite(STDERR, "Cannot read {$m['file']}\n");
		exit(1);
	}
	if (!str_contains($original, $m['from'])) {
		fwrite(STDERR, "Mutation anchor not found for {$name}\n");
		$failedToKill[] = $name . ' (anchor missing)';
		continue;
	}
	file_put_contents($backup, $original);
	$mutated = str_replace($m['from'], $m['to'], $original);
	if ($mutated === $original) {
		fwrite(STDERR, "Mutation replace had no effect for {$name}\n");
		$failedToKill[] = $name . ' (no effect)';
		rename($backup, $source);
		continue;
	}
	file_put_contents($source, $mutated);
	$code = run_filtered_tests($appRoot, $workspaceRoot, $appId, $phpunit, $m['filter']);
	if (is_file($backup)) {
		rename($backup, $source);
	}
	if ($code === 0) {
		$failedToKill[] = $name;
		echo "MUTATION SURVIVED: {$name}\n";
	} else {
		echo "killed {$name}\n";
	}
}

if ($failedToKill !== []) {
	fwrite(STDERR, "Mutations not killed: " . implode(', ', $failedToKill) . "\n");
	exit(1);
}

echo "\nAll project-groups mutations killed.\n";
exit(0);
