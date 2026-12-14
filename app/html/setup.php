<?php
// First-run setup: only works while no account exists. Needs the setup code from the
// container log (docker compose logs web). Creates the first admin, and optionally
// imports a "Full backup" JSON file from the old Golf Tracker.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/layout.php';
require __DIR__ . '/../includes/import.php';

if (user_count($pdo) > 0) {
    header('Location: login.php');
    exit;
}
csrf_token(); // sets the form's token cookie now, before any output

$errors = [];
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    // The setup code is a password too, so wrong guesses count toward the login lockout.
    if (login_locked_out($pdo, client_ip(), '')) {
        $errors[] = 'Too many wrong setup codes. Please wait ' . (int)(LOGIN_LOCKOUT_SECONDS / 60) . ' minutes and try again.';
    } elseif (!setup_code_matches($pdo, $_POST['setup_code'] ?? '')) {
        $pdo->prepare('INSERT INTO login_failures (ip_address, username, attempted_at) VALUES (?, ?, ?)')->execute([client_ip(), '(setup)', time()]);
        $errors[] = "That setup code isn't right. It's shown in the container log: docker compose logs web";
    }
    if ($problem = username_problem($username)) $errors[] = $problem;
    if ($problem = password_problem($password, $confirm)) $errors[] = $problem;

    $backup = null;
    $upload = $_FILES['backup'] ?? null;
    if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            $errors[] = $upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE
                ? 'The backup file is too large (the limit is ' . ini_get('upload_max_filesize') . ').'
                : 'The backup file did not upload completely. Please try again.';
        } else {
            $backup = file_get_contents($upload['tmp_name']);
        }
    }

    if (!$errors) {
        // The account and the import are saved together, or not at all.
        $pdo->beginTransaction();
        try {
            $user_id = create_user($pdo, $username, $password, 'admin');
            $summary = $backup !== null ? import_summary(import_backup($pdo, $backup)) : null;
            setting_set($pdo, 'setup_code', null);
            $pdo->commit();

            $stmt = $pdo->prepare('SELECT id, username, session_epoch FROM users WHERE id = ?');
            $stmt->execute([$user_id]);
            begin_user_session($pdo, $stmt->fetch());
            $_SESSION['flash'] = $summary !== null ? "Setup complete. Imported {$summary}." : 'Setup complete.';
            header('Location: index.php');
            exit;
        } catch (RuntimeException $e) {
            $pdo->rollBack();
            $errors[] = 'Import failed: ' . $e->getMessage() . ' Nothing was saved, so you can fix the file and try again.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('Golf Scores setup: ' . $e->getMessage());
            $errors[] = 'Setup failed because of a database error; details were written to the server log. Nothing was saved.';
        }
    }
}

page_start('First-Time Setup', false);
?>
<div class="card shadow-sm border-0 mx-auto" style="max-width: 560px;">
    <div class="card-body p-4">
        <h2 class="h4">First-time setup</h2>
        <p class="text-muted">Create the admin account. You can add more accounts afterwards under <strong>Users</strong>.</p>

        <?php if ($errors): ?>
            <div class="alert alert-danger"><?= implode('<br>', array_map('h', $errors)) ?></div>
        <?php endif; ?>

        <form method="POST" action="setup.php" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label fw-bold" for="setup_code">Setup code</label>
                <input type="text" name="setup_code" id="setup_code" class="form-control font-monospace" placeholder="XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" required>
                <div class="form-text">Printed in the container log: <code>docker compose logs web</code></div>
            </div>
            <div class="mb-3">
                <label class="form-label fw-bold" for="username">Admin username</label>
                <input type="text" name="username" id="username" class="form-control" value="<?= h($username) ?>" autocomplete="username" autocapitalize="none" required>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-sm-6">
                    <label class="form-label fw-bold" for="password">Password</label>
                    <input type="password" name="password" id="password" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                </div>
                <div class="col-sm-6">
                    <label class="form-label fw-bold" for="password_confirm">Repeat password</label>
                    <input type="password" name="password_confirm" id="password_confirm" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
                </div>
                <div class="form-text mt-1">At least <?= PASSWORD_MIN_LENGTH ?> characters.</div>
            </div>

            <div class="border rounded p-3 mb-4 bg-body-tertiary">
                <label class="form-label fw-bold" for="backup">Import existing scores <span class="fw-normal text-muted">(optional)</span></label>
                <input type="file" name="backup" id="backup" class="form-control" accept=".json,application/json">
                <div class="form-text">
                    The <strong>Full backup</strong> JSON file from the old Golf Tracker's Export page.
                    Players, courses, rounds and scores are copied in with their original ids.
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-lg w-100">Finish Setup</button>
        </form>
    </div>
</div>
<?php page_end();
