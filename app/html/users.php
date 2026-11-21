<?php
// Admins: add accounts, set passwords, change roles, delete accounts.
// Every account sees and edits the same golf data; only admins can open this page.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/layout.php';
require_admin();

$me = current_user();
$message = '';
$ok = fn($text) => "<div class='alert alert-success'>" . h($text) . "</div>";
$bad = fn($text) => "<div class='alert alert-danger'>" . h($text) . "</div>";

/** The account a POST is about, or null. */
function posted_user(PDO $pdo) {
    $stmt = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ?');
    $stmt->execute([(int)($_POST['user_id'] ?? 0)]);
    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'member';
        if ($problem = username_problem($username) ?: password_problem($password, (string)($_POST['password_confirm'] ?? ''))) {
            $message = $bad($problem);
        } else {
            try {
                create_user($pdo, $username, $password, $role);
                $message = $ok("Added {$role} \"{$username}\". Give them the password; they can change it under My Account.");
            } catch (PDOException $e) {
                $message = is_duplicate_error($e) ? $bad("The username \"{$username}\" is already taken.") : $bad('Could not add the account.');
            }
        }
    } elseif ($user = posted_user($pdo)) {
        $last_admin = $user['role'] === 'admin' && admin_count($pdo) === 1;

        if ($action === 'password') {
            $password = (string)($_POST['password'] ?? '');
            if ($problem = password_problem($password, $password)) {
                $message = $bad($problem);
            } else {
                set_user_password($pdo, $user['id'], $password);
                $pdo->prepare('DELETE FROM login_failures WHERE username = ? COLLATE NOCASE')->execute([$user['username']]);
                if ((int)$user['id'] === (int)$me['id']) {
                    refresh_user_session($pdo, $me['id']);
                }
                $message = $ok("New password set for \"{$user['username']}\". They've been signed out everywhere.");
            }
        } elseif ($action === 'role') {
            $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'member';
            if ($role === 'member' && $last_admin) {
                $message = $bad("\"{$user['username']}\" is the only admin. Make someone else an admin first.");
            } else {
                $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $user['id']]);
                if ((int)$user['id'] === (int)$me['id'] && $role === 'member') {
                    header('Location: index.php');
                    exit;
                }
                $message = $ok("\"{$user['username']}\" is now " . ($role === 'admin' ? 'an admin' : 'a member') . '.');
            }
        } elseif ($action === 'delete') {
            if ((int)$user['id'] === (int)$me['id']) {
                $message = $bad("You can't delete your own account while you're using it.");
            } elseif ($last_admin) {
                $message = $bad("\"{$user['username']}\" is the only admin.");
            } else {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user['id']]);
                $message = $ok("Deleted \"{$user['username']}\".");
            }
        }
    }
}

$users = $pdo->query('SELECT id, username, role, created_at, last_login_at FROM users ORDER BY username COLLATE NOCASE')->fetchAll();

page_start('Users');
?>
<h2>Users</h2>
<p class="text-muted">Everyone with an account can see and edit all rounds, players and courses. Admins can also manage accounts here.</p>
<?= $message ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-primary text-white fw-bold">Add Account</div>
            <div class="card-body">
                <form method="POST" action="users.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create">
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="new_username">Username</label>
                        <input type="text" name="username" id="new_username" class="form-control" autocomplete="off" autocapitalize="none" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="new_password">Password</label>
                        <input type="password" name="password" id="new_password" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="new_password_confirm">Repeat password</label>
                        <input type="password" name="password_confirm" id="new_password_confirm" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="new_role">Role</label>
                        <select name="role" id="new_role" class="form-select">
                            <option value="member">Member: rounds, players, courses, stats</option>
                            <option value="admin">Admin: also manages accounts</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Add Account</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card shadow-sm border-0">
            <div class="card-body p-0 table-responsive">
                <table class="table table-striped mb-0 align-middle">
                    <thead class="table-dark">
                        <tr><th class="ps-3">Username</th><th>Role</th><th>Last login</th><th class="text-end pe-3">Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php $is_me = (int)$u['id'] === (int)$me['id']; ?>
                        <tr>
                            <td class="ps-3 fw-bold"><?= h($u['username']) ?><?= $is_me ? ' <span class="badge text-bg-secondary fw-normal">you</span>' : '' ?></td>
                            <td><?= $u['role'] === 'admin' ? '<span class="badge bg-primary">admin</span>' : 'member' ?></td>
                            <td class="small text-muted"><?= $u['last_login_at'] ? h(date('M j, Y g:ia', strtotime($u['last_login_at'] . ' UTC'))) : 'never' ?></td>
                            <td class="text-end pe-3">
                                <div class="d-flex flex-wrap gap-2 justify-content-end">
                                    <form method="POST" action="users.php" class="d-flex gap-1">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="password">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <input type="password" name="password" class="form-control form-control-sm" style="width: 9rem;" placeholder="New password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required aria-label="New password for <?= h($u['username']) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap">Set</button>
                                    </form>
                                    <form method="POST" action="users.php">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="role">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="role" value="<?= $u['role'] === 'admin' ? 'member' : 'admin' ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary text-nowrap"><?= $u['role'] === 'admin' ? 'Make member' : 'Make admin' ?></button>
                                    </form>
                                    <?php if (!$is_me): ?>
                                        <form method="POST" action="users.php" onsubmit="return confirm('Delete the account <?= h(addslashes($u['username'])) ?>? Their scores and players are not affected.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php page_end();
