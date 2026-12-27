'use strict';

const { execFileSync } = require('child_process');

const MARIADB_CONTAINER = process.env.E2E_MARIADB_CONTAINER || 'nextcloud-mariadb';

/**
 * SQL against the dev stack's MariaDB (fixture plumbing only).
 *
 * Credentials are read inside the container from its generated MYSQL_* env —
 * never hardcode them in the spec. SQL travels through the SQL env var so
 * shell quoting cannot mangle it, and the password never appears in the host
 * process argv.
 */
function db(sql) {
	return execFileSync(
		'docker',
		['exec', '-e', `SQL=${sql}`, MARIADB_CONTAINER, 'sh', '-c',
			'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" --batch --skip-column-names -e "$SQL"'],
		{ encoding: 'utf8', timeout: 60_000, maxBuffer: 4 * 1024 * 1024 },
	).trim();
}

function dbRows(sql) {
	const out = db(sql);
	return out === '' ? [] : out.split('\n').map((line) => line.split('\t'));
}

/** SQL string literal for fixture-setup values read back from the database. */
function sqlString(value) {
	return `'${String(value).replace(/\\/g, '\\\\').replace(/'/g, "''")}'`;
}

module.exports = { db, dbRows, sqlString };
