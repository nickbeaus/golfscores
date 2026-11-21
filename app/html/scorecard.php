<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();
$message = "";

if (!isset($_GET['outing_id'])) die("<div class='container mt-5 alert alert-danger'>No outing selected.</div>");
$outing_id = (int)$_GET['outing_id'];

// --- 1. FETCH OUTING, HOLES, PLAYERS ---
$outing_info = db_row("SELECT o.play_date, c.name as course_name, c.course_id FROM outings o JOIN courses c ON o.course_id = c.course_id WHERE o.outing_id = ?", [$outing_id]);
if (!$outing_info) die("<div class='container mt-5 alert alert-danger'>Outing not found.</div>");
$course_id = $outing_info['course_id'];

$holes = []; $total_par = 0;
foreach (db_all("SELECT * FROM holes WHERE course_id = ? ORDER BY hole_number", [$course_id]) as $row) { $holes[$row['hole_number']] = $row; $total_par += $row['par']; }
$num_holes = count($holes);

$players = db_all("SELECT op.outing_player_id, p.name FROM outing_players op JOIN players p ON op.player_id = p.player_id WHERE op.outing_id = ?", [$outing_id]);

// Only scores for this outing's players and this course's holes are accepted
$valid_op_ids = array_column($players, 'outing_player_id');
$valid_hole_ids = array_column($holes, 'hole_id');

// --- 2. HANDLE SCORE SAVING ---
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Check if the master toggle was switched ON
    $track_advanced = isset($_POST['track_advanced']) ? true : false;

    $pdo->beginTransaction();
    try {
        db_exec("DELETE FROM scores WHERE outing_player_id IN (SELECT outing_player_id FROM outing_players WHERE outing_id = ?)", [$outing_id]);

        $skipped = 0;
        if (isset($_POST['strokes']) && is_array($_POST['strokes'])) {
            foreach ($_POST['strokes'] as $op_id => $hole_scores) {
                $op_id = (int)$op_id;
                if (!in_array($op_id, $valid_op_ids) || !is_array($hole_scores)) continue;

                foreach ($hole_scores as $hole_id => $strokes) {
                    $hole_id = (int)$hole_id;
                    if ($strokes === "" || !in_array($hole_id, $valid_hole_ids)) continue;

                    $strokes = (int)$strokes;
                    if ($strokes < 1 || $strokes > 20) { $skipped++; continue; }

                    // If toggle is ON, record the stats (un-checked boxes equal 0). If OFF, record NULL.
                    $putts = ($track_advanced && isset($_POST['putts'][$op_id][$hole_id]) && $_POST['putts'][$op_id][$hole_id] !== "") ? max(0, min(10, (int)$_POST['putts'][$op_id][$hole_id])) : NULL;
                    $fir = $track_advanced ? (isset($_POST['fir'][$op_id][$hole_id]) ? 1 : 0) : NULL;
                    $gir = $track_advanced ? (isset($_POST['gir'][$op_id][$hole_id]) ? 1 : 0) : NULL;

                    db_exec("INSERT INTO scores (outing_player_id, hole_id, strokes, putts, fir, gir) VALUES (?, ?, ?, ?, ?, ?)", [$op_id, $hole_id, $strokes, $putts, $fir, $gir]);
                }
            }
        }
        $pdo->commit();

        $message = "<div class='alert alert-success mt-3'>Scores saved successfully!</div>";
        if ($skipped > 0) {
            $message = "<div class='alert alert-warning mt-3'>Scores saved, but $skipped value(s) outside 1-20 strokes were ignored.</div>";
        }
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log("scorecard: " . $e->getMessage());
        $message = "<div class='alert alert-danger mt-3'>Error saving scores. Your previous scores were kept.</div>";
    }
}

// FETCH EXISTING SCORES
$scores_result = db_all("SELECT s.outing_player_id, s.hole_id, s.strokes, s.putts, s.fir, s.gir FROM scores s JOIN outing_players op ON s.outing_player_id = op.outing_player_id WHERE op.outing_id = ?", [$outing_id]);

$existing_scores = [];
$has_advanced_stats = false; // We use this to auto-check the toggle if stats exist

foreach ($scores_result as $row) {
    $existing_scores[$row['outing_player_id']][$row['hole_id']] = $row;
    if ($row['putts'] !== null || $row['fir'] !== null || $row['gir'] !== null) {
        $has_advanced_stats = true;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Scorecard - <?= htmlspecialchars($outing_info['course_name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <style>
        .table th, .table td { vertical-align: middle; white-space: nowrap; }
        .summary-col { background-color: var(--bs-tertiary-bg); font-weight: bold; }
        .input-strokes { width: 55px; text-align: center; font-weight: bold; border-color: #0d6efd; border-width: 2px;}
        .input-putts { width: 55px; text-align: center; font-size: 0.85rem; background-color: var(--bs-tertiary-bg);}
        .checkbox-container { display: flex; justify-content: center; gap: 8px; margin-top: 4px; }
        /* Score vs par tints, matching the round view's birdie/bogey colors */
        .input-strokes.sc-eagle  { background-color: var(--bs-success-border-subtle); }
        .input-strokes.sc-birdie { background-color: var(--bs-success-bg-subtle); }
        .input-strokes.sc-bogey  { background-color: var(--bs-danger-bg-subtle); }
        .input-strokes.sc-double { background-color: var(--bs-danger-border-subtle); }
        .input-strokes.sc-bad    { background-color: var(--bs-warning-bg-subtle); border-color: var(--bs-warning); }
        /* CSS to smoothly hide/show the advanced stats */
        .advanced-stat { transition: all 0.2s ease-in-out; }
        .hide-advanced .advanced-stat { display: none !important; }
    </style>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container-fluid px-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h2 class="mb-0">Scorecard: <?= htmlspecialchars($outing_info['course_name']) ?></h2>
            <p class="text-muted mb-0">Played on <?= date('F j, Y', strtotime($outing_info['play_date'])) ?></p>
        </div>
        <div>
            <a href="view_round.php?outing_id=<?= $outing_id ?>" class="btn btn-outline-primary">View Tour Card</a>
        </div>
    </div>

    <?= $message; ?>

    <form method="POST" action="scorecard.php?outing_id=<?= $outing_id ?>" id="scoreForm">
        <?= csrf_field() ?>

        <div class="card mb-3 border-0 shadow-sm">
            <div class="card-body p-3 d-flex justify-content-between align-items-center bg-body rounded">
                <strong>Data Collection Level</strong>
                <div class="form-check form-switch fs-5 mb-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="trackAdvancedToggle" name="track_advanced" value="1" <?= $has_advanced_stats ? 'checked' : '' ?> onchange="toggleAdvancedStats()">
                    <label class="form-check-label ms-2 text-muted" for="trackAdvancedToggle" style="font-size: 1rem;">Track Putts & FIR/GIR</label>
                </div>
            </div>
        </div>

        <div class="card shadow-sm border-0">
            <div class="card-body p-0 table-responsive" id="scorecardTable">
                <table class="table table-bordered mb-0 text-center">

                    <thead class="table-dark">
                        <tr>
                            <th class="text-start">Hole</th>
                            <?php for ($i = 1; $i <= $num_holes; $i++): ?>
                                <th><?= $i ?></th>
                                <?php if ($i == 9 && $num_holes == 18): ?><th class="summary-col bg-secondary">OUT</th><?php endif; ?>
                            <?php endfor; ?>
                            <?php if ($num_holes == 18): ?><th class="summary-col bg-secondary">IN</th><?php endif; ?>
                            <th class="summary-col bg-primary">TOT</th>
                        </tr>
                        <tr class="table-secondary text-dark">
                            <th class="text-start">Par</th>
                            <?php
                            $out_par = 0; $in_par = 0;
                            for ($i = 1; $i <= $num_holes; $i++) {
                                $par = $holes[$i]['par'];
                                if ($i <= 9) $out_par += $par; else $in_par += $par;
                                echo "<td>$par</td>";
                                if ($i == 9 && $num_holes == 18) echo "<td class='summary-col'>$out_par</td>";
                            }
                            if ($num_holes == 18) echo "<td class='summary-col'>$in_par</td>";
                            echo "<td class='summary-col'>" . ($out_par + $in_par) . "</td>";
                            ?>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($players as $player): ?>
                            <?php $op_id = $player['outing_player_id']; ?>
                            <tr>
                                <th class="text-start align-middle">
                                    <?= htmlspecialchars($player['name']) ?>
                                    <div class="text-muted fw-normal mt-2 advanced-stat" style="font-size: 0.8rem;">
                                        <div>Strokes</div>
                                        <div>Putts</div>
                                        <div class="mt-1">FIR / GIR</div>
                                    </div>
                                </th>

                                <?php for ($i = 1; $i <= $num_holes; $i++): ?>
                                    <?php
                                    $hole_id = $holes[$i]['hole_id'];
                                    $stats = $existing_scores[$op_id][$hole_id] ?? null;

                                    $s_val = $stats ? $stats['strokes'] : "";
                                    $p_val = $stats ? $stats['putts'] : "";
                                    $fir_checked = ($stats && $stats['fir'] === 1) ? "checked" : "";
                                    $gir_checked = ($stats && $stats['gir'] === 1) ? "checked" : "";
                                    ?>
                                    <td class="align-middle">
                                        <input type="number" name="strokes[<?= $op_id ?>][<?= $hole_id ?>]" class="form-control input-strokes mx-auto mb-1" value="<?= $s_val ?>" min="1" max="20" data-player="<?= $op_id ?>" data-hole="<?= $i ?>" data-par="<?= $holes[$i]['par'] ?>" oninput="calcScores(<?= $op_id ?>, <?= $num_holes ?>); colorScore(this)">

                                        <div class="advanced-stat">
                                            <input type="number" name="putts[<?= $op_id ?>][<?= $hole_id ?>]" class="form-control input-putts mx-auto" value="<?= $p_val ?>" min="0" max="10" placeholder="P">
                                            <div class="checkbox-container">
                                                <input class="form-check-input m-0" type="checkbox" name="fir[<?= $op_id ?>][<?= $hole_id ?>]" value="1" <?= $fir_checked ?> title="FIR">
                                                <input class="form-check-input m-0" type="checkbox" name="gir[<?= $op_id ?>][<?= $hole_id ?>]" value="1" <?= $gir_checked ?> title="GIR">
                                            </div>
                                        </div>
                                    </td>

                                    <?php if ($i == 9 && $num_holes == 18): ?>
                                        <td class="summary-col align-middle fs-5" id="out_<?= $op_id ?>">0</td>
                                    <?php endif; ?>
                                <?php endfor; ?>

                                <?php if ($num_holes == 18): ?>
                                    <td class="summary-col align-middle fs-5" id="in_<?= $op_id ?>">0</td>
                                <?php endif; ?>

                                <td class="summary-col align-middle fs-4 text-primary" id="tot_<?= $op_id ?>">0</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-footer bg-body text-end p-3">
                <button type="submit" class="btn btn-success btn-lg px-5">Save Round</button>
            </div>
        </div>
    </form>
</div>

<script>
function calcScores(playerId, numHoles) {
    let outScore = 0; let inScore = 0;
    let inputs = document.querySelectorAll(`input[name^="strokes[${playerId}]"]`);
    inputs.forEach(input => {
        let val = parseInt(input.value) || 0;
        let holeNum = parseInt(input.getAttribute('data-hole'));
        if (holeNum <= 9) outScore += val;
        else inScore += val;
    });

    if (numHoles === 18) {
        document.getElementById(`out_${playerId}`).innerText = outScore > 0 ? outScore : 0;
        document.getElementById(`in_${playerId}`).innerText = inScore > 0 ? inScore : 0;
    }
    let total = outScore + inScore;
    document.getElementById(`tot_${playerId}`).innerText = total > 0 ? total : 0;
}

// Tints a strokes box by its score relative to par, so typos stand out while typing
function colorScore(input) {
    input.classList.remove('sc-eagle', 'sc-birdie', 'sc-bogey', 'sc-double', 'sc-bad');
    if (input.value === '') return;
    const strokes = parseInt(input.value);
    if (isNaN(strokes) || strokes < 1 || strokes > 20) { input.classList.add('sc-bad'); return; }
    const diff = strokes - parseInt(input.dataset.par);
    if (diff <= -2) input.classList.add('sc-eagle');
    else if (diff === -1) input.classList.add('sc-birdie');
    else if (diff === 1) input.classList.add('sc-bogey');
    else if (diff >= 2) input.classList.add('sc-double');
}

// Handles hiding/showing the advanced stat rows based on the toggle
function toggleAdvancedStats() {
    const isChecked = document.getElementById('trackAdvancedToggle').checked;
    const tableDiv = document.getElementById('scorecardTable');
    if (isChecked) {
        tableDiv.classList.remove('hide-advanced');
    } else {
        tableDiv.classList.add('hide-advanced');
    }
}

document.addEventListener("DOMContentLoaded", () => {
    let players = <?= json_encode(array_column($players, 'outing_player_id')) ?>;
    let numHoles = <?= $num_holes ?>;
    players.forEach(pid => calcScores(pid, numHoles));
    document.querySelectorAll('.input-strokes').forEach(colorScore);
    toggleAdvancedStats(); // Set initial state
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
