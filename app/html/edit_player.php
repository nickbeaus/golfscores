<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$message = "";

// Ensure a player_id is provided
if (!isset($_GET['player_id']) && !isset($_POST['player_id'])) {
    die("<div class='container mt-5 alert alert-danger'>No player selected.</div>");
}

$player_id = isset($_GET['player_id']) ? (int)$_GET['player_id'] : (int)$_POST['player_id'];

// --- HANDLE DELETE ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_player'])) {
    $rounds_played = (int)db_value("SELECT COUNT(*) FROM outing_players WHERE player_id = ?", [$player_id]);

    if ($rounds_played > 0) {
        $message = "<div class='alert alert-danger'>This player is in $rounds_played round(s). Delete those rounds first.</div>";
    } else {
        db_exec("DELETE FROM players WHERE player_id = ?", [$player_id]);
        header("Location: players.php?msg=deleted");
        exit;
    }
}

// --- HANDLE UPDATE ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && !isset($_POST['delete_player'])) {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');

    if (!empty($name)) {
        try {
            db_exec("UPDATE players SET name = ?, email = ? WHERE player_id = ?", [$name, $email, $player_id]);
            $message = "<div class='alert alert-success'>Player information updated!</div>";
        } catch (Throwable $e) {
            error_log("edit_player: " . $e->getMessage());
            $message = "<div class='alert alert-danger'>Error updating player.</div>";
        }
    }
}

// --- FETCH CURRENT PLAYER DATA ---
$player = db_row("SELECT * FROM players WHERE player_id = ?", [$player_id]);

if (!$player) {
    die("<div class='container mt-5 alert alert-danger'>Player not found.</div>");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Edit Player - <?= htmlspecialchars($player['name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container">
    <div class="row justify-content-center">
        <div class="col-md-6">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2>Edit Player</h2>
                <a href="players.php" class="btn btn-outline-secondary btn-sm">Back to Roster</a>
            </div>

            <?= $message; ?>

            <div class="card shadow-sm border-0">
                <div class="card-body p-4">
                    <form method="POST" action="edit_player.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="player_id" value="<?= $player_id ?>">

                        <div class="mb-3">
                            <label class="form-label fw-bold">Name</label>
                            <input type="text" name="name" class="form-control"
                                   value="<?= htmlspecialchars($player['name']) ?>" required>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-bold">Email Address</label>
                            <input type="email" name="email" class="form-control"
                                   value="<?= htmlspecialchars($player['email'] ?? '') ?>">
                        </div>

                        <button type="submit" class="btn btn-primary w-100 btn-lg">Save Changes</button>
                    </form>
                </div>
            </div>

            <form method="POST" action="edit_player.php" class="mt-4 text-end" onsubmit="return confirm('Delete this player? This cannot be undone.');">
                <?= csrf_field() ?>
                <input type="hidden" name="player_id" value="<?= $player_id ?>">
                <button type="submit" name="delete_player" value="1" class="btn btn-outline-danger btn-sm">Delete Player</button>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
