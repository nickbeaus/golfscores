<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$message = "";

// Handle the form submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $course_id = (int)($_POST['course_id'] ?? 0);
    $play_date = $_POST['play_date'] ?? '';
    // This will be an array of player IDs based on checkboxes
    $selected_players = isset($_POST['players']) && is_array($_POST['players']) ? array_unique(array_map('intval', $_POST['players'])) : [];

    $date_obj = DateTime::createFromFormat('Y-m-d', $play_date);
    if (empty($selected_players)) {
        $message = "<div class='alert alert-warning'>You must select at least one player to start an outing!</div>";
    } elseif ($course_id <= 0) {
        $message = "<div class='alert alert-warning'>Please choose a course.</div>";
    } elseif (!$date_obj || $date_obj->format('Y-m-d') !== $play_date) {
        $message = "<div class='alert alert-warning'>Please enter a valid date.</div>";
    } else {
        // Outing and its players are saved together, or not at all
        $pdo->beginTransaction();
        try {
            // 1. Insert the main outing record
            $outing_id = db_exec("INSERT INTO outings (course_id, play_date) VALUES (?, ?)", [$course_id, $play_date]);

            // 2. Insert the linked players into the outing_players table
            foreach ($selected_players as $player_id) {
                db_exec("INSERT INTO outing_players (outing_id, player_id) VALUES (?, ?)", [$outing_id, $player_id]);
            }
            $pdo->commit();

            // Show a success message with a button to the future Scorecard page
            $message = "
                <div class='alert alert-success d-flex align-items-center justify-content-between'>
                    <div><strong>Outing Created!</strong> Your group is ready to tee off.</div>
                    <div class='d-flex flex-wrap gap-2'>
                        <a href='play_hole.php?outing_id=$outing_id' class='btn btn-success'>Start Hole 1 &rarr;</a>
                        <a href='play_offline.php?outing_id=$outing_id' class='btn btn-outline-success' title='Downloads the round so you can keep scoring with no signal'>📶 Offline-Ready</a>
                    </div>
                </div>";
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log("create_outing: " . $e->getMessage());
            $message = "<div class='alert alert-danger'>Error creating outing. Nothing was saved.</div>";
        }
    }
}

// Fetch all courses to populate the dropdown
$courses_result = db_all("SELECT * FROM courses ORDER BY name ASC");

// Fetch all players to populate the checkboxes
$players_result = db_all("SELECT * FROM players ORDER BY name ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Create Outing - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container">
    <div class="d-flex justify-content-between align-items-center">
        <h2>Start a New Outing</h2>
        <div>
            <a href="courses.php" class="btn btn-outline-secondary btn-sm">Courses</a>
            <a href="players.php" class="btn btn-outline-secondary btn-sm">Players</a>
        </div>
    </div>
    <hr>

    <?= $message; ?>

    <div class="card shadow-sm border-0 mt-4 mx-auto" style="max-width: 600px;">
        <div class="card-body p-4">
            <form method="POST" action="create_outing.php">
                <?= csrf_field() ?>

                <div class="mb-4">
                    <label class="form-label fw-bold">Select Course</label>
                    <select name="course_id" class="form-select" required>
                        <option value="" disabled selected>-- Choose a Course --</option>
                        <?php foreach ($courses_result as $course): ?>
                            <option value="<?= $course['course_id'] ?>">
                                <?= htmlspecialchars($course['name']) ?>
                                <?= $course['location'] ? " (" . htmlspecialchars($course['location']) . ")" : "" ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="form-label fw-bold">Date of Play</label>
                    <input type="date" name="play_date" class="form-control" value="<?= date('Y-m-d'); ?>" required>
                </div>

                <div class="mb-4">
                    <label class="form-label fw-bold">Select Players (Your Group)</label>
                    <div class="border rounded p-3 bg-body-tertiary">
                        <?php if (count($players_result) > 0): ?>
                            <div class="row">
                                <?php foreach ($players_result as $player): ?>
                                    <div class="col-md-6 mb-2">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="players[]" value="<?= $player['player_id'] ?>" id="player_<?= $player['player_id'] ?>">
                                            <label class="form-check-label" for="player_<?= $player['player_id'] ?>">
                                                <?= htmlspecialchars($player['name']) ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="text-muted small">No players found. <a href="players.php">Add some players first!</a></div>
                        <?php endif; ?>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg w-100">Set Up Scorecard</button>
            </form>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
