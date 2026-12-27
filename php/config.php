<?php
/**
 * Central runtime configuration.
 *
 * Historically DataDeer read every secret from /var/www/php/pass.ini via
 * parse_ini_file(). That file had to live on the server out-of-band and is a
 * poor fit for GitOps / Kubernetes. Configuration now comes from environment
 * variables, which Rancher Fleet injects from a Kubernetes Secret / ConfigMap.
 *
 * For backwards compatibility during the migration, if an environment variable
 * is not set we optionally fall back to the legacy pass.ini file when it still
 * exists on disk. New deployments should rely solely on the environment.
 */

/**
 * Read a configuration value from the environment, with an optional fallback to
 * the legacy pass.ini key and a default.
 *
 * @param string      $envKey  Environment variable name (e.g. DB_PASSWORD)
 * @param string|null $iniKey  Legacy pass.ini key (e.g. "mysql"), or null
 * @param string|null $default Value to use if nothing else is found
 */
function cfg(string $envKey, ?string $iniKey = null, ?string $default = null): ?string {
	$val = getenv($envKey);
	if ($val !== false && $val !== '') {
		return $val;
	}
	// $_ENV / $_SERVER can carry values that getenv() misses depending on SAPI.
	if (isset($_ENV[$envKey]) && $_ENV[$envKey] !== '') {
		return $_ENV[$envKey];
	}
	if ($iniKey !== null) {
		$iniVal = cfgLegacyIni($iniKey);
		if ($iniVal !== null && $iniVal !== '') {
			return $iniVal;
		}
	}
	return $default;
}

/**
 * Read a key from the legacy pass.ini, if the file still exists. Cached so we
 * only hit the filesystem once per request.
 */
function cfgLegacyIni(string $key): ?string {
	static $ini = null;
	if ($ini === null) {
		$path = getenv('LEGACY_PASS_INI') ?: '/var/www/php/pass.ini';
		$ini = is_readable($path) ? (parse_ini_file($path) ?: []) : [];
	}
	return $ini[$key] ?? null;
}
