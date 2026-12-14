<?php
/**
 * auth.php
 *
 * User accounts, login sessions, lockouts and CSRF protection.
 *
 * - Accounts live in the `users` table with one-way password hashes (Argon2id).
 *   Every account sees and edits the same golf data; 'admin' accounts can also manage accounts.
 * - A session is valid for SESSION_IDLE_TIMEOUT without activity and never longer than
 *   SESSION_ABSOLUTE_TIMEOUT. Changing a password signs out that user's other sessions.
 * - Failed logins are counted per IP and per username; too many locks both out for a while.
 * - Until the first account exists, every page redirects to setup.php, which needs the
 *   one-time setup code printed in the container log.
 */

// --- Passwords ---

function password_algo() {
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

function hash_user_password($password) {
    return password_hash($password, password_algo());
}

/** Returns what's wrong with a new password, or '' if it's acceptable. */
function password_problem($password, $confirm) {
    if (strlen($password) < PASSWORD_MIN_LENGTH) {
        return 'The password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    }
    if (strlen($password) > 1024) {
        return 'The password is too long.';
    }
    if ($password !== $confirm) {
        return "The two passwords don't match.";
    }
    return '';
}

/** Returns what's wrong with a username, or '' if it's acceptable. */
function username_problem($username) {
    if (!preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $username)) {
        return 'The username must be 3 to 64 characters: letters, numbers, and . _ @ -';
    }
    return '';
}

/** Adds an account. Returns the new id, or throws on a duplicate username. */
function create_user(PDO $pdo, $username, $password, $role = 'member') {
    $pdo->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)')
        ->execute([$username, hash_user_password($password), $role === 'admin' ? 'admin' : 'member']);
    return (int)$pdo->lastInsertId();
}

/** Sets a new password and signs out every existing session of that user. */
function set_user_password(PDO $pdo, $user_id, $password) {
    $pdo->prepare('UPDATE users SET password_hash = ?, session_epoch = session_epoch + 1, password_changed_at = CURRENT_TIMESTAMP WHERE id = ?')
        ->execute([hash_user_password($password), $user_id]);
}

function user_count(PDO $pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

function admin_count(PDO $pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
}

/** True for a unique-constraint violation (e.g. a username that's taken). */
function is_duplicate_error(PDOException $e) {
    return $e->getCode() == 23000 && stripos($e->getMessage(), 'UNIQUE') !== false;
}

// --- Request helpers ---

function from_trusted_proxy() {
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', TRUSTED_PROXIES, true);
}

/** The visitor's real IP address, looking through the reverse proxy. */
function client_ip() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (from_trusted_proxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // The proxy appends the address it saw, so the last entry is the trustworthy one.
        $forwarded = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        $candidate = end($forwarded);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            $ip = $candidate;
        }
    }
    return $ip;
}

function is_https() {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return from_trusted_proxy() && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

// --- Sessions ---

function start_user_session() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(SESSION_COOKIE);
    session_set_cookie_params([
        // A lasting cookie (not "until the browser closes"), so home-screen apps on phones stay signed in.
        'lifetime' => SESSION_IDLE_TIMEOUT,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)SESSION_IDLE_TIMEOUT);
    session_start();
}

/**
 * Opens the session only if this browser already has a session cookie, and returns whether
 * one is open. Opening a session saves a file in /data/sessions (kept for 30 days), so
 * logged-out visitors, bots and health checks must never start one: only logging in does.
 */
function resume_user_session() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    if (empty($_COOKIE[SESSION_COOKIE])) {
        return false;
    }
    start_user_session();
    return true;
}

/**
 * The logged-in user's row (id, username, role, ...), or null.
 * Checks the timeouts, and that the account still exists with an unchanged password.
 */
function current_user() {
    global $pdo;
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (!resume_user_session()) {
        return null;
    }
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        end_user_session(); // a leftover cookie without a login: remove its file and the cookie
        return null;
    }
    $now = time();
    if ($now - ($_SESSION['seen_at'] ?? 0) > SESSION_IDLE_TIMEOUT || $now - ($_SESSION['login_at'] ?? 0) > SESSION_ABSOLUTE_TIMEOUT) {
        end_user_session();
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, username, role, session_epoch, created_at, password_changed_at, last_login_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['session_epoch'] !== (int)($_SESSION['epoch'] ?? -1)) {
        end_user_session();
        return null;
    }
    $_SESSION['seen_at'] = $now;
    return $user = $row;
}

function is_admin() {
    $user = current_user();
    return $user !== null && $user['role'] === 'admin';
}

/** Signs this browser in as $user (a row with id + session_epoch). */
function begin_user_session(PDO $pdo, array $user) {
    start_user_session();
    session_regenerate_id(true);
    $_SESSION = [
        'user_id'    => (int)$user['id'],
        'epoch'      => (int)$user['session_epoch'],
        'login_at'   => time(),
        'seen_at'    => time(),
        'csrf_token' => bin2hex(random_bytes(32)),
    ];
    $pdo->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP, last_login_ip = ? WHERE id = ?')
        ->execute([client_ip(), $user['id']]);
}

/** After a password change: keep this browser signed in under the new epoch. */
function refresh_user_session(PDO $pdo, $user_id) {
    $stmt = $pdo->prepare('SELECT session_epoch FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $_SESSION['epoch'] = (int)$stmt->fetchColumn();
    session_regenerate_id(true);
}

function end_user_session() {
    if (!resume_user_session()) {
        return; // nothing to sign out of
    }
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
    ]);
    session_destroy();
}

// --- Logging in, with lockouts ---

/** True if this IP or this username has too many recent failures. */
function login_locked_out(PDO $pdo, $ip, $username) {
    $since = time() - LOGIN_LOCKOUT_SECONDS;
    $stmt = $pdo->prepare('SELECT
            (SELECT COUNT(*) FROM login_failures WHERE ip_address = ? AND attempted_at > ?),
            (SELECT COUNT(*) FROM login_failures WHERE username = ? COLLATE NOCASE AND attempted_at > ?)');
    $stmt->execute([$ip, $since, $username, $since]);
    [$by_ip, $by_user] = $stmt->fetch(PDO::FETCH_NUM);
    return $by_ip >= LOGIN_MAX_FAILURES || ($username !== '' && $by_user >= LOGIN_MAX_FAILURES);
}

/**
 * Checks a username/password. Returns ['ok' => true, 'user' => row] or ['ok' => false, 'error' => message].
 * Always takes about as long whether or not the username exists.
 */
function attempt_login(PDO $pdo, $username, $password) {
    $ip = client_ip();
    $pdo->prepare('DELETE FROM login_failures WHERE attempted_at < ?')->execute([time() - LOGIN_LOCKOUT_SECONDS]);

    $locked = 'Too many failed attempts. Please wait ' . (int)(LOGIN_LOCKOUT_SECONDS / 60) . ' minutes and try again.';
    if (login_locked_out($pdo, $ip, $username)) {
        return ['ok' => false, 'error' => $locked];
    }

    $stmt = $pdo->prepare('SELECT id, username, password_hash, session_epoch FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    // A fixed dummy hash keeps the timing the same for unknown usernames.
    $hash = $user['password_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$cDd0UUpwYVBPL0dITEg5ZA$lkadNNBdGiFqFeakTcX5m3kmExas6at/6Cw8qB0dAmU';

    if (password_verify($password, $hash) && $user) {
        $pdo->prepare('DELETE FROM login_failures WHERE ip_address = ? OR username = ? COLLATE NOCASE')->execute([$ip, $username]);
        if (password_needs_rehash($user['password_hash'], password_algo())) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hash_user_password($password), $user['id']]);
        }
        return ['ok' => true, 'user' => $user];
    }

    $pdo->prepare('INSERT INTO login_failures (ip_address, username, attempted_at) VALUES (?, ?, ?)')
        ->execute([$ip, mb_substr_safe($username, 64), time()]);
    error_log('Golf Scores: failed login for "' . mb_substr_safe($username, 64) . '" from ' . $ip);
    return ['ok' => false, 'error' => login_locked_out($pdo, $ip, $username) ? $locked : 'Invalid username or password.'];
}

/** First $n characters of a UTF-8 string (mbstring may not be installed). */
function mb_substr_safe($text, $n) {
    preg_match('/^.{0,' . (int)$n . '}/us', (string)$text, $m);
    return $m[0] ?? '';
}

// --- First-run setup code ---

/** The one-time code needed on setup.php, created if missing. Only meaningful while no account exists. */
function setup_code(PDO $pdo) {
    $code = setting_get($pdo, 'setup_code');
    if ($code === null) {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $code = implode('-', str_split($code, 4));
        setting_set($pdo, 'setup_code', $code);
    }
    return $code;
}

function setup_code_matches(PDO $pdo, $entered) {
    $code = setting_get($pdo, 'setup_code');
    $normalize = fn($c) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$c));
    return $code !== null && hash_equals($normalize($code), $normalize($entered));
}

// --- CSRF ---

/**
 * The CSRF token for forms and JSON requests. Logged in, it's kept in the session.
 * Logged out (the login and setup pages), it's kept in a short-lived cookie instead, so
 * showing the login form doesn't create a session file. Pages with a logged-out form
 * must call this before any output, so the cookie can still be set.
 */
function csrf_token() {
    if (current_user()) {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
    static $token = null;
    if ($token === null) {
        $token = logged_out_csrf_cookie();
        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            setcookie(CSRF_COOKIE, $token, [
                'expires'  => time() + CSRF_COOKIE_LIFETIME,
                'path'     => '/',
                'secure'   => is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
    return $token;
}

/** The logged-out CSRF cookie's token, if this browser sent a well-formed one. */
function logged_out_csrf_cookie() {
    $token = $_COOKIE[CSRF_COOKIE] ?? '';
    return is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) ? $token : null;
}

/** Hidden form field carrying the CSRF token. Add to every POST form. */
function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

/** Stops the request if a POST doesn't carry this session's CSRF token (form field, or X-CSRF-Token header for JSON). */
function verify_csrf($json = false) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $sent = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = current_user() ? ($_SESSION['csrf_token'] ?? '') : (logged_out_csrf_cookie() ?? '');
    if (!is_string($sent) || $expected === '' || !hash_equals($expected, $sent)) {
        http_response_code(403);
        if ($json) {
            exit(json_encode(['ok' => false, 'error' => 'csrf']));
        }
        exit("<div class='container mt-5 alert alert-danger'>Your session expired or the request was invalid. Please go back, reload the page and try again.</div>");
    }
}

/**
 * Call at the top of every page that needs a login: sends to setup or login if needed,
 * and checks CSRF on POSTs. With $json, answers 401/503 JSON instead of redirecting
 * (for the offline scoring endpoints, which phones call in the background).
 */
function require_login($json = false) {
    global $pdo;
    header('Cache-Control: no-store');
    if (user_count($pdo) === 0) {
        if ($json) {
            http_response_code(503);
            exit(json_encode(['ok' => false, 'error' => 'setup']));
        }
        header('Location: setup.php');
        exit();
    }
    if (!current_user()) {
        if ($json) {
            http_response_code(401);
            exit(json_encode(['ok' => false, 'error' => 'login']));
        }
        $back = basename($_SERVER['SCRIPT_NAME']) . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
        header('Location: login.php' . ($_SERVER['REQUEST_METHOD'] === 'GET' ? '?next=' . rawurlencode($back) : ''));
        exit();
    }
    verify_csrf($json);
}

/** Like require_login(), but only for admin accounts. */
function require_admin() {
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        exit("<div class='container mt-5 alert alert-danger'>Only admins can open this page. <a href='index.php'>Back to the dashboard</a></div>");
    }
}

/** A same-site page to return to after login (only plain local .php pages are allowed). */
function safe_next_page($next) {
    return (is_string($next) && preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_=&%.-]*)?$/', $next)) ? $next : 'index.php';
}
