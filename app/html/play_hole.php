<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

if (!empty($_GET['outing_id'])) {
    $outing_id = (int)$_GET['outing_id'];
} else {
    die("<div class='container mt-5 alert alert-danger'>No outing selected.</div>");
}

// --- FETCH COURSE & OUTING ---
$outing_info = db_row("SELECT o.play_date, c.name as course_name, c.course_id FROM outings o JOIN courses c ON o.course_id = c.course_id WHERE o.outing_id = ?", [$outing_id]);

if (!$outing_info) {
    die("<div class='container mt-5 alert alert-danger'>Outing not found.</div>");
}
$course_id = $outing_info['course_id'];

$total_holes = (int)db_value("SELECT COUNT(*) FROM holes WHERE course_id = ?", [$course_id]);

// --- AUTO-DETECT NEXT HOLE ---
// We use empty() instead of !isset() to catch cases where the URL has an empty "&hole=" parameter
if (empty($_GET['hole'])) {

    // 1. Find the highest hole number scored for this outing
    $detect_res = db_row("
        SELECT MAX(h.hole_number) as max_played
        FROM scores s
        JOIN holes h ON s.hole_id = h.hole_id
        JOIN outing_players op ON s.outing_player_id = op.outing_player_id
        WHERE op.outing_id = ? AND s.strokes IS NOT NULL
    ", [$outing_id]);
    $max_played = $detect_res['max_played'] ? (int)$detect_res['max_played'] : 0;

    // 2. Calculate next hole safely
    $next_hole = $max_played + 1;
    if ($next_hole > $total_holes) $next_hole = $total_holes; // Cap it at the last hole
    if ($next_hole < 1) $next_hole = 1; // Floor it at hole 1

    header("Location: play_hole.php?outing_id=$outing_id&hole=$next_hole");
    exit;
}

$current_hole_num = (int)$_GET['hole'];
if ($current_hole_num < 1) $current_hole_num = 1; // Bulletproof floor

if ($current_hole_num > $total_holes) {
    header("Location: view_round.php?outing_id=$outing_id");
    exit;
}

// --- FETCH CURRENT HOLE DATA ---
$current_hole = db_row("SELECT * FROM holes WHERE course_id = ? AND hole_number = ?", [$course_id, $current_hole_num]);

// SAFETY NET: If the hole still can't be found, show a friendly error instead of crashing
if (!$current_hole) {
    die("<div class='container mt-5 alert alert-danger'><strong>Whoops!</strong> Hole data could not be found. The database might be missing holes for this course. <br><a href='index.php' class='btn btn-outline-danger btn-sm mt-3'>Return to Dashboard</a></div>");
}
$hole_id = (int)$current_hole['hole_id'];

// --- FETCH PLAYERS & EXISTING SCORES FOR THIS HOLE ---
$players_rows = db_all("
    SELECT op.outing_player_id, p.name, s.strokes, s.putts, s.fir, s.gir
    FROM outing_players op
    JOIN players p ON op.player_id = p.player_id
    LEFT JOIN scores s ON op.outing_player_id = s.outing_player_id AND s.hole_id = ?
    WHERE op.outing_id = ?
", [$hole_id, $outing_id]);
$players = [];
$hole_has_scores = false;
foreach ($players_rows as $row) {
    $players[] = $row;
    if ($row['strokes'] !== null) $hole_has_scores = true;
}
$valid_op_ids = array_column($players, 'outing_player_id');

// --- RUNNING TOTALS PER PLAYER (all saved holes in this round) ---
$totals_rows = db_all("
    SELECT op.outing_player_id, SUM(s.strokes) AS strokes, SUM(h.par) AS par, COUNT(s.score_id) AS holes
    FROM outing_players op
    LEFT JOIN scores s ON s.outing_player_id = op.outing_player_id
    LEFT JOIN holes h ON s.hole_id = h.hole_id
    WHERE op.outing_id = ?
    GROUP BY op.outing_player_id
", [$outing_id]);
$running = [];
foreach ($totals_rows as $row) $running[$row['outing_player_id']] = $row;

// --- WHICH HOLES HAVE SCORES (for the progress strip) ---
$scored_rows = db_all("
    SELECT DISTINCT h.hole_number
    FROM scores s
    JOIN holes h ON s.hole_id = h.hole_id
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    WHERE op.outing_id = ?
", [$outing_id]);
$scored_holes = [];
foreach ($scored_rows as $row) $scored_holes[] = (int)$row['hole_number'];

// --- HANDLE SCORE SAVING & NAVIGATION ---
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Going back only saves if the user actually entered something here (or the hole was already scored).
    // Otherwise the par defaults on an unplayed hole would be recorded as real scores.
    $touched = ($_POST['touched'] ?? '0') === '1';
    $goto_hole = isset($_POST['goto']) ? max(1, min($total_holes, (int)$_POST['goto'])) : null;
    $moving_away = isset($_POST['action_prev']) || $goto_hole !== null;
    $should_save = !$moving_away || $touched || $hole_has_scores;

    if ($should_save) {
        $pdo->beginTransaction();
        try {
            db_exec("DELETE FROM scores WHERE hole_id = ? AND outing_player_id IN (SELECT outing_player_id FROM outing_players WHERE outing_id = ?)", [$hole_id, $outing_id]);

            if (isset($_POST['strokes']) && is_array($_POST['strokes'])) {
                foreach ($_POST['strokes'] as $op_id => $strokes) {
                    $op_id = (int)$op_id;
                    $strokes = (int)$strokes;
                    // Only accept players who belong to this outing, with a sane score
                    if (!in_array($op_id, $valid_op_ids) || $strokes < 1 || $strokes > 20) continue;

                    $putts = (isset($_POST['putts'][$op_id]) && $_POST['putts'][$op_id] !== "") ? max(0, min(10, (int)$_POST['putts'][$op_id])) : NULL;
                    $fir = isset($_POST['fir'][$op_id]) ? 1 : (isset($_POST['advanced_tracked']) ? 0 : NULL);
                    $gir = isset($_POST['gir'][$op_id]) ? 1 : (isset($_POST['advanced_tracked']) ? 0 : NULL);

                    db_exec("INSERT INTO scores (outing_player_id, hole_id, strokes, putts, fir, gir) VALUES (?, ?, ?, ?, ?, ?)", [$op_id, $hole_id, $strokes, $putts, $fir, $gir]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log("play_hole: " . $e->getMessage());
            die("<div class='container mt-5 alert alert-danger'>Error saving scores. Please go back and try again.</div>");
        }
    }

    if (isset($_POST['action_next'])) {
        $next_hole = $current_hole_num + 1;
        header("Location: play_hole.php?outing_id=$outing_id&hole=$next_hole");
        exit;
    } elseif ($goto_hole !== null) {
        header("Location: play_hole.php?outing_id=$outing_id&hole=$goto_hole");
        exit;
    } elseif (isset($_POST['action_prev'])) {
        $prev_hole = max(1, $current_hole_num - 1);
        header("Location: play_hole.php?outing_id=$outing_id&hole=$prev_hole");
        exit;
    } else {
        header("Location: view_round.php?outing_id=$outing_id");
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Hole <?= $current_hole_num ?> - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <style>
        /* Mobile-First Tweaks */
        body { background-color: var(--bs-tertiary-bg); }
        .tap-btn { width: 50px; height: 50px; font-size: 1.5rem; display: flex; align-items: center; justify-content: center; border-radius: 50%; }
        .score-display { font-size: 2rem; font-weight: bold; width: 60px; text-align: center; }
        .stat-toggle { opacity: 0.4; transition: 0.2s; cursor: pointer; border: 2px solid #ccc; padding: 10px; border-radius: 10px; text-align: center; font-weight: bold;}
        .stat-toggle.active { opacity: 1; border-color: #198754; background-color: #d1e7dd; color: #0f5132;}
        /* Default values that haven't been entered or saved yet */
        .score-display.unentered { color: var(--bs-secondary-color); opacity: 0.5; }
        /* Hole progress strip */
        .hole-strip { display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; }
        .hole-dot { flex: 0 0 auto; width: 36px; height: 36px; border-radius: 50%; padding: 0; font-weight: bold; font-size: 0.9rem; }
        .running-total { min-width: 90px; }
        /* Hide default checkboxes */
        .hidden-check { display: none; }
    </style>
</head>
<body>

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container pb-5">

    <div class="card shadow-sm border-0 bg-dark text-white mb-4">
        <div class="card-body text-center py-4">
            <h5 class="text-uppercase text-muted mb-1"><?= htmlspecialchars($outing_info['course_name']) ?></h5>
            <h1 class="display-4 fw-bold mb-0">Hole <?= $current_hole_num ?></h1>
            <div class="d-flex justify-content-center gap-4 mt-2 fs-5">
                <div><span class="text-secondary">Par</span> <?= $current_hole['par'] ?></div>
                <div><span class="text-secondary">Yds</span> <?= $current_hole['yardage'] ?: '--' ?></div>
            </div>

            <div class="d-flex justify-content-center flex-wrap gap-2 mt-3">
                <?php foreach ($players as $player): ?>
                    <?php
                    $t = $running[$player['outing_player_id']] ?? ['holes' => 0];
                    if ($t['holes'] > 0) {
                        $to_par = $t['strokes'] - $t['par'];
                        $to_par_str = $to_par > 0 ? "+$to_par" : ($to_par < 0 ? "$to_par" : "E");
                        $to_par_cls = $to_par > 0 ? "text-danger-emphasis" : ($to_par < 0 ? "text-success-emphasis" : "text-secondary");
                    }
                    ?>
                    <div class="running-total bg-body text-body rounded px-2 py-1 small">
                        <div class="fw-bold text-truncate"><?= htmlspecialchars($player['name']) ?></div>
                        <?php if ($t['holes'] > 0): ?>
                            <div><?= $t['strokes'] ?> <span class="fw-bold <?= $to_par_cls ?>">(<?= $to_par_str ?>)</span></div>
                            <div class="text-muted" style="font-size: 0.75rem;">thru <?= $t['holes'] ?></div>
                        <?php else: ?>
                            <div class="text-muted">&mdash;</div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <form method="POST" action="play_hole.php?outing_id=<?= $outing_id ?>&hole=<?= $current_hole_num ?>">
        <?= csrf_field() ?>

        <input type="hidden" name="advanced_tracked" value="1">
        <input type="hidden" name="touched" id="touched" value="0">

        <div class="hole-strip mb-4" aria-label="Jump to hole">
            <?php for ($n = 1; $n <= $total_holes; $n++): ?>
                <?php
                if ($n == $current_hole_num) $dot_cls = 'btn-primary';
                elseif (in_array($n, $scored_holes)) $dot_cls = 'btn-success';
                else $dot_cls = 'btn-outline-secondary';
                ?>
                <button type="submit" name="goto" value="<?= $n ?>" class="btn hole-dot <?= $dot_cls ?>"
                        title="Hole <?= $n ?><?= in_array($n, $scored_holes) ? ' (scored)' : '' ?>"
                        <?= $n == $current_hole_num ? 'aria-current="true"' : '' ?>><?= $n ?></button>
            <?php endfor; ?>
        </div>

        <?php foreach ($players as $player): ?>
            <?php
                $op_id = $player['outing_player_id'];
                // Default to par if no score exists yet
                $strokes = $player['strokes'] ?: $current_hole['par'];
                $putts = $player['putts'] !== null ? $player['putts'] : 2; // Default 2 putts
                $fir_active = $player['fir'] == 1 ? 'active' : '';
                $gir_active = $player['gir'] == 1 ? 'active' : '';
                // Grey out the par/2-putt defaults until they're tapped or saved
                $unentered = $player['strokes'] === null ? 'unentered' : '';
            ?>
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-header bg-body fs-4 fw-bold py-3">
                    <?= htmlspecialchars($player['name']) ?>
                    <?php if ($unentered): ?>
                        <span class="badge text-bg-secondary fw-normal fs-6 ms-2 align-middle" id="unentered_badge_<?= $op_id ?>">not entered</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">

                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="mb-0 text-muted">Strokes</h5>
                        <div class="d-flex align-items-center gap-3">
                            <button type="button" class="btn btn-outline-danger tap-btn" onclick="adjustScore('strokes_<?= $op_id ?>', -1)">-</button>
                            <input type="number" name="strokes[<?= $op_id ?>]" id="strokes_<?= $op_id ?>" class="form-control-plaintext score-display <?= $unentered ?>" value="<?= $strokes ?>" readonly>
                            <button type="button" class="btn btn-outline-primary tap-btn" onclick="adjustScore('strokes_<?= $op_id ?>', 1)">+</button>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mb-4 border-top pt-4">
                        <h5 class="mb-0 text-muted">Putts</h5>
                        <div class="d-flex align-items-center gap-3">
                            <button type="button" class="btn btn-outline-danger tap-btn" onclick="adjustScore('putts_<?= $op_id ?>', -1)">-</button>
                            <input type="number" name="putts[<?= $op_id ?>]" id="putts_<?= $op_id ?>" class="form-control-plaintext score-display <?= $unentered ?>" value="<?= $putts ?>" readonly>
                            <button type="button" class="btn btn-outline-primary tap-btn" onclick="adjustScore('putts_<?= $op_id ?>', 1)">+</button>
                        </div>
                    </div>

                    <div class="row g-2 border-top pt-4">
                        <?php if ($current_hole['par'] > 3): ?>
                            <div class="col-6">
                                <label class="stat-toggle d-block <?= $fir_active ?>" id="lbl_fir_<?= $op_id ?>" onclick="toggleStat('fir_<?= $op_id ?>', 'lbl_fir_<?= $op_id ?>')">
                                    Hit Fairway (FIR)
                                    <input type="checkbox" name="fir[<?= $op_id ?>]" id="fir_<?= $op_id ?>" class="hidden-check" <?= $player['fir'] == 1 ? 'checked' : '' ?>>
                                </label>
                            </div>
                        <?php endif; ?>

                        <div class="<?= $current_hole['par'] > 3 ? 'col-6' : 'col-12' ?>">
                            <label class="stat-toggle d-block <?= $gir_active ?>" id="lbl_gir_<?= $op_id ?>" onclick="toggleStat('gir_<?= $op_id ?>', 'lbl_gir_<?= $op_id ?>')">
                                Hit Green (GIR)
                                <input type="checkbox" name="gir[<?= $op_id ?>]" id="gir_<?= $op_id ?>" class="hidden-check" <?= $player['gir'] == 1 ? 'checked' : '' ?>>
                            </label>
                        </div>
                    </div>

                </div>
            </div>
        <?php endforeach; ?>

        <div class="d-flex gap-2 sticky-bottom bg-body-tertiary p-3 border-top shadow-lg" style="margin: 0 -15px -50px -15px;">
            <?php if ($current_hole_num > 1): ?>
                <button type="submit" name="action_prev" class="btn btn-secondary btn-lg flex-grow-0 px-4">&larr;</button>
            <?php endif; ?>

            <?php if ($current_hole_num < $total_holes): ?>
                <button type="submit" name="action_next" class="btn btn-success btn-lg flex-grow-1 fw-bold">Save & Next Hole &rarr;</button>
            <?php else: ?>
                <button type="submit" name="action_finish" class="btn btn-primary btn-lg flex-grow-1 fw-bold">Finish Round ⛳</button>
            <?php endif; ?>
        </div>

    </form>
</div>

<script>
// JS to handle the big +/- buttons
function markTouched() {
    document.getElementById('touched').value = '1';
}

const HOLE_PAR = <?= (int)$current_hole['par'] ?>;

function adjustScore(inputId, amount) {
    markTouched();
    let input = document.getElementById(inputId);
    let currentValue = parseInt(input.value) || 0;
    let newValue = currentValue + amount;
    if (newValue >= 0) { // Don't allow negative strokes/putts
        input.value = newValue;
    }

    // This value is now a real entry, not a default
    input.classList.remove('unentered');
    const opId = inputId.split('_')[1];
    const badge = document.getElementById('unentered_badge_' + opId);
    if (badge) badge.remove();

    autoGir(opId);
}

// GIR = on the green in (par - 2) strokes or fewer, i.e. strokes - putts <= par - 2.
// Stops auto-setting once the player taps the GIR button themselves.
function autoGir(opId) {
    const gir = document.getElementById('gir_' + opId);
    if (!gir || gir.dataset.manual === '1') return;
    const strokes = parseInt(document.getElementById('strokes_' + opId).value) || 0;
    const putts = parseInt(document.getElementById('putts_' + opId).value) || 0;
    gir.checked = strokes > 0 && (strokes - putts) <= HOLE_PAR - 2;
    document.getElementById('lbl_gir_' + opId).classList.toggle('active', gir.checked);
}

// JS to handle the visual toggling of the FIR/GIR buttons
function toggleStat(checkboxId, labelId) {
    markTouched();
    let checkbox = document.getElementById(checkboxId);
    checkbox.dataset.manual = '1'; // user's choice wins over auto-GIR
    let label = document.getElementById(labelId);

    // The browser toggles the checkbox automatically because it's inside the <label>.
    // We just need to update the visual class with a slight delay to catch the new state.
    setTimeout(() => {
        if (checkbox.checked) {
            label.classList.add('active');
        } else {
            label.classList.remove('active');
        }
    }, 10);
}

// Keep the phone screen on during the round (needs HTTPS; silently skipped otherwise)
let wakeLock = null;
async function requestWakeLock() {
    try {
        if ('wakeLock' in navigator && document.visibilityState === 'visible') {
            wakeLock = await navigator.wakeLock.request('screen');
        }
    } catch (e) { /* battery saver or unsupported: not fatal */ }
}
document.addEventListener('visibilitychange', requestWakeLock);
requestWakeLock();
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
