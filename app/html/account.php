<?php
// The logged-in user's own account: change password.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/layout.php';
require_login();

$me = current_user();
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$me['id']]);
    $new = (string)($_POST['new_password'] ?? '');
    if (!password_verify((string)($_POST['current_password'] ?? ''), (string)$stmt->fetchColumn())) {
        $message = "<div class='alert alert-danger'>Your current password isn't right.</div>";
    } elseif ($problem = password_problem($new, (string)($_POST['new_password_confirm'] ?? ''))) {
        $message = "<div class='alert alert-danger'>" . h($problem) . "</div>";
    } else {
        set_user_password($pdo, $me['id'], $new);
        refresh_user_session($pdo, $me['id']);
        $message = "<div class='alert alert-success'>Password changed. Your other devices have been signed out.</div>";
    }
}

page_start('My Account');
?>
<div class="mx-auto" style="max-width: 480px;">
    <h2>My Account</h2>
    <p class="text-muted">
        Signed in as <strong><?= h($me['username']) ?></strong> (<?= h($me['role']) ?>).
    </p>
    <?= $message ?>
    <div class="card shadow-sm border-0">
        <div class="card-body p-4">
            <h5 class="mb-3">Change password</h5>
            <form method="POST" action="account.php">
                <?= csrf_field() ?>
                <input type="text" name="username" value="<?= h($me['username']) ?>" autocomplete="username" hidden>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="current_password">Current password</label>
                    <input type="password" name="current_password" id="current_password" class="form-control" autocomplete="current-password" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="new_password">New password</label>
                    <input type="password" name="new_password" id="new_password" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                </div>
                <div class="mb-4">
                    <label class="form-label fw-bold" for="new_password_confirm">Repeat new password</label>
                    <input type="password" name="new_password_confirm" id="new_password_confirm" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                </div>
                <button type="submit" class="btn btn-primary w-100">Change Password</button>
            </form>
        </div>
    </div>
    <p class="mt-3"><a href="logout.php" class="btn btn-outline-secondary btn-sm">Log out</a></p>
</div>
<?php page_end();
