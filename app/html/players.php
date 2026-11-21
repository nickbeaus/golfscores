<?php
// 1. Include the database connection
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$message = "";

// 2. Handle form submission to ADD a player
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');

    if (!empty($name)) {
        try {
            db_exec("INSERT INTO players (name, email) VALUES (?, ?)", [$name, $email]);
            $message = "<div class='alert alert-success'>Player <strong>" . htmlspecialchars($name) . "</strong> added successfully!</div>";
        } catch (Throwable $e) {
            error_log("players: " . $e->getMessage());
            $message = "<div class='alert alert-danger'>Error adding player.</div>";
        }
    }
}

if (($_GET['msg'] ?? '') === 'deleted') {
    $message = "<div class='alert alert-success'>Player deleted.</div>";
}

// 3. Query the database to GET all existing players
$result = db_all("
    SELECT p.*, COUNT(op.outing_player_id) AS rounds_played
    FROM players p
    LEFT JOIN outing_players op ON p.player_id = op.player_id
    GROUP BY p.player_id
    ORDER BY p.name ASC
");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Manage Players - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container mt-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2>Manage Players</h2>
    </div>
    <hr>

    <?= $message; ?>

    <div class="row mt-4">

        <div class="col-md-4 mb-4">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-primary text-white fw-bold">
                    Add New Player
                </div>
                <div class="card-body">
                    <form method="POST" action="players.php">
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Name</label>
                            <input type="text" name="name" class="form-control" required placeholder="e.g. Tiger Woods">
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Email (Optional)</label>
                            <input type="email" name="email" class="form-control" placeholder="e.g. tiger@example.com">
                        </div>
                        <button type="submit" class="btn btn-primary w-100">Add Player</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-8">
            <div class="card shadow-sm border-0">
                <div class="card-body p-0">
                    <table class="table table-striped table-hover mb-0 align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th class="text-center">Rounds</th>
                                <th class="text-center">Index</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($result) > 0): ?>
                                <?php foreach ($result as $row): ?>
                                    <tr>
                                        <td><?= $row['player_id'] ?></td>
                                        <td><strong><?= htmlspecialchars($row['name']) ?></strong></td>
                                        <td><?= htmlspecialchars($row['email'] ?? '') ?></td>
                                        <td class="text-center"><?= $row['rounds_played'] ?></td>
                                        <td class="text-center">
                                            <?php $hcp = calculateHandicap($row['player_id']); ?>
                                            <?php if (str_starts_with($hcp, 'N/A')): ?>
                                                <span class="text-muted small" title="<?= htmlspecialchars($hcp) ?>">N/A</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?= htmlspecialchars($hcp) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <a href="edit_player.php?player_id=<?= $row['player_id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">No players added yet. Use the form to add someone!</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
