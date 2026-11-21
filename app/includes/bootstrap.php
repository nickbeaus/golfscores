<?php
/**
 * bootstrap.php
 *
 * Shared setup included by every page: settings, security headers, the database
 * connection ($pdo), login sessions/CSRF, golf helpers and small utilities.
 * Pages that need a login call require_login() right after including this.
 *
 *   require __DIR__ . '/../includes/bootstrap.php';
 *   require_login();
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

date_default_timezone_set(APP_TIMEZONE);

// Never show PHP errors to visitors; they go to the Apache error log instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

try {
    $pdo = db_connect();
    // The schema is created/updated by bin/migrate.php when the container starts.
    if (db_schema_version($pdo) === 0) {
        throw new RuntimeException('The database has no tables yet (bin/migrate.php has not run).');
    }
} catch (Throwable $e) {
    error_log('Golf Scores DB connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('The site is temporarily unavailable. Please try again later.');
}

/** Escapes a value for HTML output. */
function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Course rating for display, always with one decimal (SQLite returns 72.0 as 72). */
function format_rating($rating) {
    return $rating === null || $rating === '' ? '' : number_format((float)$rating, 1, '.', '');
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/golf.php';
