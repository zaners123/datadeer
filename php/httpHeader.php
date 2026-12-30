<?php
header("Deer: Beautiful");
header("X-Frame-Options: SAMEORIGIN");
// X-XSS-Protection is deprecated and can introduce vulnerabilities in some
// browsers; a Content-Security-Policy is the modern replacement.
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: no-referrer");
header("Strict-Transport-Security: max-age=31536000; includeSubDomains");

// Content-Security-Policy. The site currently relies on some inline scripts and
// styles (e.g. owoify, randomback, inline onclick handlers), so 'unsafe-inline'
// is included for now; tightening this to nonces is tracked as follow-up work.
// External script origins actually used by the site are allow-listed.
header(
	"Content-Security-Policy: " .
	"default-src 'self'; " .
	"img-src 'self' data: https:; " .
	"style-src 'self' 'unsafe-inline'; " .
	"script-src 'self' 'unsafe-inline' https://www.google.com https://www.gstatic.com; " .
	"frame-src 'self' https://www.google.com; " .
	"object-src 'none'; " .
	"base-uri 'self'; " .
	"frame-ancestors 'self'"
);
