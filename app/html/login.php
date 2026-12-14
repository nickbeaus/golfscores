<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/layout.php';

if (user_count($pdo) === 0) {
    header('Location: setup.php');
    exit;
}
$next = safe_next_page($_GET['next'] ?? $_POST['next'] ?? '');
if (current_user()) {
    header('Location: ' . $next);
    exit;
}
csrf_token(); // sets the form's token cookie now, before any output

$error = '';
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $result = attempt_login($pdo, $username, (string)($_POST['password'] ?? ''));
    if ($result['ok']) {
        begin_user_session($pdo, $result['user']);
        header('Location: ' . $next);
        exit;
    }
    $error = $result['error'];
}

page_start('Log In', false);
?>
<div class="card shadow-sm border-0 mx-auto" style="max-width: 420px;">
    <div class="card-body p-4">
        <h2 class="h4 mb-3">Log in</h2>
        <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>
        <form method="POST" action="login.php">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= h($next) ?>">
            <div class="mb-3">
                <label class="form-label fw-bold" for="username">Username</label>
                <input type="text" name="username" id="username" class="form-control" value="<?= h($username) ?>" autocomplete="username" autocapitalize="none" required autofocus>
            </div>
            <div class="mb-4">
                <label class="form-label fw-bold" for="password">Password</label>
                <input type="password" name="password" id="password" class="form-control" autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn btn-primary btn-lg w-100">Log In</button>
        </form>
        <p class="text-muted small mt-3 mb-0">Forgot your password? Ask an admin to set a new one.</p>
    </div>
</div>
<?php page_end();
