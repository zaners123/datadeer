<?php
/**
 * Central database access layer (PostgreSQL via PDO).
 *
 * This replaces the old, repeated pattern:
 *
 *     $conn = mysqli_connect("localhost","website",
 *                 parse_ini_file("/var/www/php/pass.ini")["mysql"], "userdata");
 *
 * which was duplicated across ~24 files and was the source of most of the
 * site's SQL-injection surface (queries were built with sprintf + manual
 * escaping). Everything now goes through a single PDO connection using
 * prepared statements, and credentials come from the environment (see
 * config.php) so the app runs cleanly under Rancher Fleet / Kubernetes.
 *
 * MySQL "databases" (userdata, md5, search, fbla, ...) are mapped onto
 * PostgreSQL schemas inside a single database. getPDO("userdata") selects the
 * matching schema via search_path.
 */

require_once __DIR__ . '/config.php';

/**
 * Return a shared PDO connection to PostgreSQL with its search_path set to the
 * requested schema (the old MySQL database name). The connection is reused
 * across the request; only the active schema changes.
 *
 * @param string $schema Legacy database name, mapped to a Postgres schema.
 */
function getPDO(string $schema = 'userdata'): PDO {
	static $pdo = null;

	if ($pdo === null) {
		$host = cfg('DB_HOST', null, 'localhost');
		$port = cfg('DB_PORT', null, '5432');
		$name = cfg('DB_NAME', null, 'datadeer');
		$user = cfg('DB_USER', null, 'website');
		$pass = cfg('DB_PASSWORD', 'mysql', ''); // legacy ini key was "mysql"

		$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $name);
		$pdo = new PDO($dsn, $user, $pass, [
			PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES   => false,
		]);
	}

	// Map the old database name onto a schema. Whitelist the identifier because
	// it cannot be bound as a parameter in SET search_path.
	$safe = preg_replace('/[^a-zA-Z0-9_]/', '', $schema);
	if ($safe === '') {
		$safe = 'userdata';
	}
	$pdo->exec('SET search_path TO "' . $safe . '", public');

	return $pdo;
}

/**
 * Prepare + execute a parameterized statement in one call.
 *
 * @param PDO    $pdo
 * @param string $sql    SQL using positional (?) or named (:name) placeholders
 * @param array  $params Bound parameters
 */
function dbExec(PDO $pdo, string $sql, array $params = []): PDOStatement {
	$stmt = $pdo->prepare($sql);
	$stmt->execute($params);
	return $stmt;
}

/** Fetch a single row (associative array) or null. */
function dbRow(PDO $pdo, string $sql, array $params = []): ?array {
	$row = dbExec($pdo, $sql, $params)->fetch();
	return $row === false ? null : $row;
}

/** Fetch a single scalar value from the first column, or null. */
function dbValue(PDO $pdo, string $sql, array $params = []) {
	$val = dbExec($pdo, $sql, $params)->fetchColumn();
	return $val === false ? null : $val;
}
