<?php
/**
 * user.php: manage accounts from the command line (e.g. if you're locked out).
 *
 *   php bin/user.php list
 *   php bin/user.php create <username> [admin]    asks for a password; members unless "admin"
 *   php bin/user.php reset-password <username>    asks for a new password; signs out their sessions
 *   php bin/user.php role <username> admin|member
 *   php bin/user.php delete <username>
 *   php bin/user.php unlock                       clears all failed-login lockouts
 *   php bin/user.php setup-code                   shows the first-run setup code
 *
 * In Docker:  docker compose exec web php bin/user.php <command>
 */
require __DIR__ . '/_cli.php';

/** Reads a password without echoing it when attached to a terminal; otherwise one line from stdin. */
function ask_password($prompt) {
    $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
    fwrite(STDERR, $prompt);
    if ($tty) shell_exec('stty -echo');
    $line = fgets(STDIN);
    if ($tty) { shell_exec('stty echo'); fwrite(STDERR, "\n"); }
    return rtrim((string)$line, "\r\n");
}

function new_password() {
    $password = ask_password('New password: ');
    $confirm = (function_exists('posix_isatty') && posix_isatty(STDIN)) ? ask_password('Repeat it: ') : $password;
    if ($problem = password_problem($password, $confirm)) {
        fail($problem);
    }
    return $password;
}

function find_user(PDO $pdo, $username) {
    $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE username = ?');
    $stmt->execute([$username]);
    return $stmt->fetch() ?: fail("No account named \"{$username}\". Use: php bin/user.php list");
}

$pdo = cli_db();
$command = $argv[1] ?? '';
$username = $argv[2] ?? '';

switch ($command) {
    case 'list':
        $rows = $pdo->query('SELECT username, role, created_at, last_login_at FROM users ORDER BY username')->fetchAll();
        if (!$rows) {
            echo "No accounts yet. Create one on setup.php, or: php bin/user.php create <username> admin\n";
        }
        foreach ($rows as $r) {
            printf("%-24s %-7s created %s UTC, last login %s\n", $r['username'], $r['role'], $r['created_at'], $r['last_login_at'] ? $r['last_login_at'] . ' UTC' : 'never');
        }
        break;

    case 'create':
        if ($problem = username_problem($username)) fail($problem);
        $role = ($argv[3] ?? '') === 'admin' || user_count($pdo) === 0 ? 'admin' : 'member';
        $password = new_password();
        try {
            create_user($pdo, $username, $password, $role);
        } catch (PDOException $e) {
            fail(is_duplicate_error($e) ? "An account named \"{$username}\" already exists." : $e->getMessage());
        }
        setting_set($pdo, 'setup_code', null);
        echo "Created {$role} \"{$username}\".\n";
        break;

    case 'reset-password':
        $user = find_user($pdo, $username);
        set_user_password($pdo, $user['id'], new_password());
        $pdo->prepare('DELETE FROM login_failures WHERE username = ? COLLATE NOCASE')->execute([$user['username']]);
        echo "Password changed for \"{$user['username']}\"; their other sessions are signed out.\n";
        break;

    case 'role':
        $user = find_user($pdo, $username);
        $role = $argv[3] ?? '';
        if (!in_array($role, ['admin', 'member'], true)) fail('Role must be admin or member.');
        if ($role === 'member' && $user['role'] === 'admin' && admin_count($pdo) === 1) {
            fail("\"{$user['username']}\" is the only admin. Make someone else an admin first.");
        }
        $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $user['id']]);
        echo "\"{$user['username']}\" is now {$role}.\n";
        break;

    case 'delete':
        $user = find_user($pdo, $username);
        if ($user['role'] === 'admin' && admin_count($pdo) === 1) {
            fail("\"{$user['username']}\" is the only admin. Make someone else an admin first.");
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user['id']]);
        echo "Deleted \"{$user['username']}\".\n";
        break;

    case 'unlock':
        $n = $pdo->exec('DELETE FROM login_failures');
        echo "Cleared {$n} failed login(s); lockouts are lifted.\n";
        break;

    case 'setup-code':
        if (user_count($pdo) > 0) {
            echo "Setup is already done (an account exists). Log in at " . BASE_URL . "login.php\n";
        } else {
            echo 'Setup code: ' . setup_code($pdo) . "\nOpen " . BASE_URL . "setup.php\n";
        }
        break;

    default:
        fwrite(STDERR, "Usage: php bin/user.php list | create <username> [admin] | reset-password <username> | role <username> admin|member | delete <username> | unlock | setup-code\n");
        exit(2);
}
