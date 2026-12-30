<?php

// Starts the session (thus reading session variables, etc).
//
// Session cookies are hardened here, before the session starts:
//  - HttpOnly    : JavaScript cannot read the session cookie (mitigates XSS theft)
//  - Secure      : only sent over HTTPS (auto-detected, incl. behind a TLS proxy)
//  - SameSite=Lax: mitigates CSRF for cross-site navigations
//  - strict mode : reject attacker-supplied session IDs (session fixation)
if (session_status() === PHP_SESSION_NONE) {
	$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
		|| (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

	ini_set('session.use_strict_mode', '1');
	ini_set('session.cookie_httponly', '1');
	ini_set('session.use_only_cookies', '1');
	if ($https) {
		ini_set('session.cookie_secure', '1');
	}

	if (PHP_VERSION_ID >= 70300) {
		session_set_cookie_params([
			'lifetime' => 0,
			'path'     => '/',
			'secure'   => $https,
			'httponly' => true,
			'samesite' => 'Lax',
		]);
	} else {
		session_set_cookie_params(0, '/; samesite=Lax', '', $https, true);
	}

	session_start();
}
