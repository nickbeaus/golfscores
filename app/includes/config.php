<?php
/**
 * config.php
 *
 * Site settings, read from environment variables (set them in the .env file
 * next to compose.yaml). Nothing secret is stored in this file.
 * User accounts live in the database; the first admin is created on the setup page.
 */

/** Reads an environment variable, falling back to $default when it's unset or empty. */
function env($name, $default = '') {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

// --- Database (SQLite) ---
// The folder must be writable by the web server (it's the /data volume in Docker).
define('DB_PATH', env('DB_PATH', '/data/golf.sqlite'));

// --- Site ---
// Public address of the site, used in the first-run setup message. Must end with "/".
define('BASE_URL', rtrim(env('BASE_URL', 'http://localhost:8080/'), '/') . '/');
define('APP_TIMEZONE', env('APP_TIMEZONE', 'America/Chicago'));
// Requests from these addresses (comma-separated) come through a reverse proxy, so the
// real client IP and protocol are taken from its X-Forwarded-* headers. Leave empty if none.
define('TRUSTED_PROXIES', array_values(array_filter(array_map('trim', explode(',', env('TRUSTED_PROXIES', ''))))));

// --- Logins ---
// Long sessions on purpose: phones stay signed in between rounds, so offline scores can upload.
const SESSION_IDLE_TIMEOUT = 30 * 86400;      // logged out after 30 days without use
const SESSION_ABSOLUTE_TIMEOUT = 180 * 86400; // and always after 180 days
const SESSION_COOKIE = 'golf_session';
const CSRF_COOKIE = 'golf_csrf';              // form token on the login and setup pages, before logging in
const CSRF_COOKIE_LIFETIME = 2 * 3600;        // so a login form left open for 2 hours still works
const LOGIN_MAX_FAILURES = 5;                // failures allowed per IP or per username...
const LOGIN_LOCKOUT_SECONDS = 900;            // ...within this many seconds (15 minutes)
const PASSWORD_MIN_LENGTH = 10;
