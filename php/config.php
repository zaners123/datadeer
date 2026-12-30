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

/**
 * Resolve the real client IP address.
 *
 * Behind a reverse proxy / ingress, $_SERVER["REMOTE_ADDR"] is the proxy, not
 * the visitor, and the true address rides in the X-Forwarded-For header. That
 * header is trivially spoofable, so we only honour it when the request actually
 * arrived from a proxy we trust.
 *
 * TRUSTED_PROXIES is an optional, comma/space-separated list of trusted proxy
 * addresses or CIDR ranges (IPv4 or IPv6), supplied via the environment /
 * ConfigMap on the Kubernetes deployment, e.g. "10.42.0.0/16". When it is empty
 * (the default), the header is ignored entirely and REMOTE_ADDR is returned
 * unchanged, so a direct deployment is safe out of the box.
 *
 * When the request did come through a trusted proxy we resolve the client as:
 *   1. REAL_IP_HEADER (optional, e.g. "CF-Connecting-IP") if set and valid —
 *      a single authoritative address stamped by the edge (Cloudflare). This
 *      wins because the proxy chain may contain further untrusted hops (e.g.
 *      the CDN edge) that an X-Forwarded-For walk would otherwise return.
 *   2. otherwise the X-Forwarded-For chain, walked from the right (nearest
 *      proxy first), discarding every hop that is itself a trusted proxy and
 *      returning the first address that is not.
 */
function clientIP(): string {
	$remote = $_SERVER['REMOTE_ADDR'] ?? '';
	$trusted = cfgTrustedProxies();
	if (!$trusted || $remote === '' || !ipInRanges($remote, $trusted)) {
		// No trusted proxies configured, or the request did not come through
		// one — do not trust any forwarded header.
		return $remote;
	}
	// 1. Authoritative single-value header stamped by the trusted edge.
	$realHeader = cfg('REAL_IP_HEADER', null, '') ?? '';
	if ($realHeader !== '') {
		$key = 'HTTP_' . strtoupper(str_replace('-', '_', $realHeader));
		$v = trim($_SERVER[$key] ?? '');
		if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP) !== false) {
			return $v;
		}
	}
	// 2. Fall back to the X-Forwarded-For chain.
	$fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
	if ($fwd === '') {
		return $remote;
	}
	$hops = array_map('trim', explode(',', $fwd));
	// Walk right-to-left, skipping trusted proxies; first untrusted hop wins.
	for ($i = count($hops) - 1; $i >= 0; $i--) {
		$ip = $hops[$i];
		// XFF entries can be bracketed IPv6 or carry a :port; normalise.
		if ($ip !== '' && $ip[0] === '[') {
			$ip = substr($ip, 1, strpos($ip, ']') - 1);
		}
		if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
			continue; // ignore garbage entries
		}
		if (!ipInRanges($ip, $trusted)) {
			return $ip;
		}
	}
	// Every hop was a trusted proxy; fall back to the leftmost valid entry.
	$first = $hops[0] ?? '';
	return filter_var($first, FILTER_VALIDATE_IP) !== false ? $first : $remote;
}

/** Parse and cache the TRUSTED_PROXIES list into an array of CIDR/host strings. */
function cfgTrustedProxies(): array {
	static $list = null;
	if ($list === null) {
		$raw = cfg('TRUSTED_PROXIES', null, '') ?? '';
		$list = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
	}
	return $list;
}

/** True if $ip falls within any of the given IPs/CIDR ranges (IPv4 or IPv6). */
function ipInRanges(string $ip, array $ranges): bool {
	$bin = @inet_pton($ip);
	if ($bin === false) {
		return false;
	}
	foreach ($ranges as $range) {
		if (strpos($range, '/') === false) {
			// Bare address — exact match (after normalisation).
			$rbin = @inet_pton($range);
			if ($rbin !== false && $rbin === $bin) {
				return true;
			}
			continue;
		}
		[$subnet, $bits] = explode('/', $range, 2);
		$sbin = @inet_pton($subnet);
		$bits = (int)$bits;
		if ($sbin === false || strlen($sbin) !== strlen($bin) || $bits < 0) {
			continue; // family mismatch (v4 vs v6) or malformed
		}
		$bytes = intdiv($bits, 8);
		$rem   = $bits % 8;
		if ($bytes > 0 && strncmp($bin, $sbin, $bytes) !== 0) {
			continue;
		}
		if ($rem !== 0) {
			$mask = chr(0xff << (8 - $rem) & 0xff);
			if ((ord($bin[$bytes]) & ord($mask)) !== (ord($sbin[$bytes]) & ord($mask))) {
				continue;
			}
		}
		return true;
	}
	return false;
}
