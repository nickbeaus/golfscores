<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

if (!isset($_GET['outing_id'])) {
    die("<div class='container mt-5 alert alert-danger'>No outing selected.</div>");
}

$outing_id = (int)$_GET['outing_id'];

// 1. Fetch Outing & Course Info
$outing_info = db_row("
    SELECT o.play_date, c.name as course_name, c.course_id, c.location
    FROM outings o
    JOIN courses c ON o.course_id = c.course_id
    WHERE o.outing_id = ?
", [$outing_id]);

if (!$outing_info) {
    die("<div class='container mt-5 alert alert-danger'>Outing not found.</div>");
}
$course_id = $outing_info['course_id'];

// 2. Fetch Holes for this Course
$holes = [];
$total_par = 0;
foreach (db_all("SELECT * FROM holes WHERE course_id = ? ORDER BY hole_number", [$course_id]) as $row) {
    $holes[$row['hole_number']] = $row;
    $total_par += $row['par'];
}
$num_holes = count($holes);

// 3. Fetch Players in this Outing
$players = db_all("
    SELECT op.outing_player_id, p.name
    FROM outing_players op
    JOIN players p ON op.player_id = p.player_id
    WHERE op.outing_id = ?
", [$outing_id]);

// 4. Fetch Scores AND Advanced Stats
$existing_scores = [];
foreach (db_all("
    SELECT s.outing_player_id, s.hole_id, s.strokes, s.putts, s.fir, s.gir
    FROM scores s
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    WHERE op.outing_id = ?
", [$outing_id]) as $row) {
    $existing_scores[$row['outing_player_id']][$row['hole_id']] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Tour Scorecard - <?= htmlspecialchars($outing_info['course_name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <style>
        .table th, .table td { vertical-align: middle; white-space: nowrap; text-align: center; }
        .text-start { text-align: left !important; }
        .summary-col { background-color: var(--bs-tertiary-bg); font-weight: bold; }

        /* PGA Tour Style Score Formatting */
        .score-box {
            display: inline-flex; align-items: center; justify-content: center;
            width: 30px; height: 30px; font-weight: bold; font-size: 1.1rem;
        }
        .birdie { border-radius: 50%; border: 2px solid #198754; }
        .eagle { border-radius: 50%; border: 1px solid #198754; box-shadow: 0 0 0 2px #198754; }
        .bogey { border: 2px solid #dc3545; }
        .double-bogey { border: 1px solid #dc3545; box-shadow: 0 0 0 2px #dc3545; }
        .albatross { border-radius: 50%; border: 2px solid #ffc107; background-color: #fff3cd; }

        .stat-card { border-left: 4px solid #0d6efd; }
    </style>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container-fluid px-4 pb-5">
    <div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h2 class="mb-0"><?= htmlspecialchars($outing_info['course_name']) ?></h2>
        <p class="text-muted mb-0">
            <?= htmlspecialchars($outing_info['location'] ?? '') ?> &bull;
            Played on <?= date('F j, Y', strtotime($outing_info['play_date'])) ?>
        </p>
    </div>
    <div class="d-flex gap-2 align-items-center">
        <a href="play_hole.php?outing_id=<?= $outing_id ?>" class="btn btn-success fw-bold text-nowrap">
            Resume Live Play ⛳
        </a>

        <a href="play_offline.php?outing_id=<?= $outing_id ?>" class="btn btn-outline-success fw-bold text-nowrap" title="Downloads this round to your phone so you can keep scoring with no signal">
            📶 Offline-Ready Play
        </a>

        <a href="scorecard.php?outing_id=<?= $outing_id ?>" class="btn btn-outline-primary text-nowrap">
            &#x270E; Edit Grid
        </a>

        <a href="export.php?type=holes&amp;outing_id=<?= $outing_id ?>" class="btn btn-outline-secondary text-nowrap" title="Download this round's hole-by-hole scores as a spreadsheet">
            ⬇ CSV
        </a>

        <form method="POST" action="delete_round.php" class="mb-0" onsubmit="return confirm('Are you sure you want to delete this entire round? This will permanently erase all scores and stats. This cannot be undone.');">
            <?= csrf_field() ?>
            <input type="hidden" name="outing_id" value="<?= $outing_id ?>">
            <button type="submit" class="btn btn-outline-danger text-nowrap" title="Delete Round">
                🗑️ Delete
            </button>
        </form>
    </div>
    </div>

    <div class="card shadow-sm border-0 mb-4">
        <div class="card-body p-0 table-responsive">
            <table class="table table-bordered mb-0">
                <thead class="table-dark">
                    <tr>
                        <th class="text-start px-3">Hole</th>
                        <?php for ($i = 1; $i <= $num_holes; $i++): ?>
                            <th><?= $i ?></th>
                            <?php if ($i == 9 && $num_holes == 18): ?><th class="summary-col bg-secondary">OUT</th><?php endif; ?>
                        <?php endfor; ?>
                        <?php if ($num_holes == 18): ?><th class="summary-col bg-secondary">IN</th><?php endif; ?>
                        <th class="summary-col bg-primary">TOT</th>
                    </tr>
                    <tr class="table-secondary text-dark">
                        <th class="text-start px-3">Par</th>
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
                    <?php
                    // Array to hold the analytics we calculate in this loop
                    $player_analytics = [];

                    foreach ($players as $player):
                        $op_id = $player['outing_player_id'];
                        $out_score = 0; $in_score = 0;
                        $holes_played = 0; $par_played = 0;

                        // Analytics counters
                        $total_putts = 0;
                        $fir_hit = 0; $fir_possible = 0;
                        $gir_hit = 0; $gir_possible = 0;
                    ?>
                        <tr>
                            <th class="text-start align-middle px-3 fs-5"><?= htmlspecialchars($player['name']) ?></th>

                            <?php for ($i = 1; $i <= $num_holes; $i++): ?>
                                <?php
                                $hole_id = $holes[$i]['hole_id'];
                                $par = $holes[$i]['par'];
                                $stats = $existing_scores[$op_id][$hole_id] ?? null;

                                $score = $stats ? $stats['strokes'] : null;
                                $shape_class = '';

                                if ($score !== null && $score !== "") {
                                    $holes_played++;
                                    $par_played += $par;
                                    if ($i <= 9) $out_score += $score; else $in_score += $score;

                                    // Visual Shapes
                                    $diff = $score - $par;
                                    if ($diff <= -3) $shape_class = 'albatross';
                                    elseif ($diff == -2) $shape_class = 'eagle';
                                    elseif ($diff == -1) $shape_class = 'birdie';
                                    elseif ($diff == 1) $shape_class = 'bogey';
                                    elseif ($diff >= 2) $shape_class = 'double-bogey';

                                    // Analytics Logic (Safe for NULLs)
                                    if ($stats['putts'] !== null) {
                                        $total_putts += $stats['putts'];
                                    }

                                    if ($stats['gir'] !== null) {
                                        $gir_possible++;
                                        if ($stats['gir'] == 1) $gir_hit++;
                                    }

                                    // FIR is ONLY possible if it's NOT a Par 3 AND data was recorded
                                    if ($par > 3 && $stats['fir'] !== null) {
                                        $fir_possible++;
                                        if ($stats['fir'] == 1) $fir_hit++;
                                    }
                                }
                                ?>

                                <td class="align-middle">
                                    <?php if ($score !== null && $score !== ""): ?>
                                        <span class="score-box <?= $shape_class ?>"><?= $score ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>

                                <?php if ($i == 9 && $num_holes == 18): ?>
                                    <td class="summary-col align-middle fs-6"><?= $out_score ?: '-' ?></td>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($num_holes == 18): ?>
                                <td class="summary-col align-middle fs-6"><?= $in_score ?: '-' ?></td>
                            <?php endif; ?>

                            <?php
                            $total = $out_score + $in_score;
                            $to_par_total = $total - $par_played;

                            $total_str = "-";
                            if ($holes_played > 0) {
                                if ($to_par_total > 0) $par_str = "<span class='text-danger text-nowrap small'>(+$to_par_total)</span>";
                                elseif ($to_par_total < 0) $par_str = "<span class='text-success text-nowrap small'>($to_par_total)</span>";
                                else $par_str = "<span class='text-secondary text-nowrap small'>(E)</span>";
                                $total_str = "$total <br> $par_str";
                            }

                            // Save analytics for this player to display below
                            $player_analytics[] = [
                                'name' => htmlspecialchars($player['name']),
                                'putts' => $total_putts,
                                'fir_hit' => $fir_hit,
                                'fir_possible' => $fir_possible,
                                'gir_hit' => $gir_hit,
                                'gir_possible' => $gir_possible,
                                'holes_played' => $holes_played
                            ];
                            ?>

                            <td class="summary-col align-middle fs-5"><?= $total_str ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <h4 class="mt-5 mb-3">Round Analytics</h4>
    <div class="row">
        <?php foreach ($player_analytics as $stat): ?>
            <?php if ($stat['holes_played'] > 0): ?>
                <div class="col-md-6 col-lg-4 mb-4">
                    <div class="card shadow-sm stat-card h-100">
                        <div class="card-header bg-body fw-bold fs-5">
                            <?= $stat['name'] ?>
                        </div>

                        <?php if ($stat['gir_possible'] == 0 && $stat['putts'] == 0): ?>
                            <div class="card-body text-center text-muted py-4">
                                <em>Basic round recorded. <br>No advanced stats tracked.</em>
                            </div>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    Total Putts
                                    <span class="badge bg-primary rounded-pill fs-6"><?= $stat['putts'] ?></span>
                                </li>

                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    Greens in Regulation (GIR)
                                    <?php
                                    $gir_pct = $stat['gir_possible'] > 0 ? round(($stat['gir_hit'] / $stat['gir_possible']) * 100) : 0;
                                    ?>
                                    <span class="fw-bold"><?= $stat['gir_hit'] ?> / <?= $stat['gir_possible'] ?> <span class="text-muted small">(<?= $gir_pct ?>%)</span></span>
                                </li>

                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    Fairways in Regulation (FIR)
                                    <?php
                                    $fir_pct = $stat['fir_possible'] > 0 ? round(($stat['fir_hit'] / $stat['fir_possible']) * 100) : 0;
                                    ?>
                                    <span class="fw-bold"><?= $stat['fir_hit'] ?> / <?= $stat['fir_possible'] ?> <span class="text-muted small">(<?= $fir_pct ?>%)</span></span>
                                </li>
                            </ul>
                        <?php endif; ?>

                    </div>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
