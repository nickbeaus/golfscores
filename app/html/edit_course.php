<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$message = "";

if (!isset($_GET['course_id']) && !isset($_POST['course_id'])) {
    die("<div class='container mt-5 alert alert-danger'>No course selected.</div>");
}

$course_id = isset($_GET['course_id']) ? (int)$_GET['course_id'] : (int)$_POST['course_id'];

// --- HANDLE COURSE DELETION ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_course'])) {
    $rounds_on_course = (int)db_value("SELECT COUNT(*) FROM outings WHERE course_id = ?", [$course_id]);

    if ($rounds_on_course > 0) {
        $message = "<div class='alert alert-danger'>This course has $rounds_on_course round(s) recorded. Delete those rounds first.</div>";
    } else {
        // Holes are removed automatically (ON DELETE CASCADE)
        db_exec("DELETE FROM courses WHERE course_id = ?", [$course_id]);
        header("Location: courses.php?msg=deleted");
        exit;
    }
}

// --- HANDLE FORM SUBMISSION (UPDATE) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && !isset($_POST['delete_course'])) {
    $course_name = trim($_POST['course_name'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $num_holes = (isset($_POST['num_holes']) && (int)$_POST['num_holes'] === 9) ? 9 : 18;

    $rating = (isset($_POST['rating']) && $_POST['rating'] !== "") ? (float)$_POST['rating'] : 72.0;
    $slope = (isset($_POST['slope']) && $_POST['slope'] !== "") ? (int)$_POST['slope'] : 113;

    // Validate every hole's par before touching the database
    $hole_rows = [];
    $errors = [];
    for ($i = 1; $i <= $num_holes; $i++) {
        $par = isset($_POST['par'][$i]) ? (int)$_POST['par'][$i] : 0;
        if ($par < 3 || $par > 6) {
            $errors[] = "Hole $i needs a par between 3 and 6.";
        }
        $yardage = !empty($_POST['yardage'][$i]) ? (int)$_POST['yardage'][$i] : NULL;
        $hole_rows[$i] = [$par, $yardage];
    }
    if ($course_name === '') {
        $errors[] = "Course name is required.";
    }
    if ($slope < 55 || $slope > 155) {
        $errors[] = "Slope must be between 55 and 155.";
    }

    // Shrinking to 9 holes is only safe if nobody has a score on holes 10-18
    if ($num_holes == 9) {
        if (db_value("SELECT COUNT(*) FROM scores s JOIN holes h ON s.hole_id = h.hole_id WHERE h.course_id = ? AND h.hole_number > 9", [$course_id]) > 0) {
            $errors[] = "Can't switch to 9 holes: scores have been recorded on holes 10-18 of this course.";
        }
    }

    if ($errors) {
        $message = "<div class='alert alert-danger'>" . implode("<br>", array_map('htmlspecialchars', $errors)) . "</div>";
    } else {
        $pdo->beginTransaction();
        try {
            // 1. Update the main course details including rating and slope
            db_exec("UPDATE courses SET name = ?, location = ?, rating = ?, slope = ? WHERE course_id = ?", [$course_name, $location, $rating, $slope, $course_id]);

            // 2. Fetch existing holes to safely UPDATE or INSERT
            $existing_holes = array_column(db_all("SELECT hole_number FROM holes WHERE course_id = ?", [$course_id]), 'hole_number');

            foreach ($hole_rows as $i => [$par, $yardage]) {
                if (in_array($i, $existing_holes)) {
                    db_exec("UPDATE holes SET par = ?, yardage = ? WHERE course_id = ? AND hole_number = ?", [$par, $yardage, $course_id, $i]);
                } else {
                    db_exec("INSERT INTO holes (course_id, hole_number, par, yardage) VALUES (?, ?, ?, ?)", [$course_id, $i, $par, $yardage]);
                }
            }

            // 3. Remove holes beyond the new size (already checked they have no scores)
            db_exec("DELETE FROM holes WHERE course_id = ? AND hole_number > ?", [$course_id, $num_holes]);

            $pdo->commit();
            $message = "<div class='alert alert-success'>Course '" . htmlspecialchars($course_name) . "' updated successfully!</div>";
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log("edit_course: " . $e->getMessage());
            $message = "<div class='alert alert-danger'>Error saving course. No changes were made.</div>";
        }
    }
}

// --- FETCH CURRENT COURSE DATA FOR THE FORM ---
$course = db_row("SELECT * FROM courses WHERE course_id = ?", [$course_id]);

if (!$course) {
    die("<div class='container mt-5 alert alert-danger'>Course not found.</div>");
}

$holes_data = [];
foreach (db_all("SELECT * FROM holes WHERE course_id = ? ORDER BY hole_number", [$course_id]) as $row) {
    $holes_data[$row['hole_number']] = $row;
}
$current_num_holes = count($holes_data) > 9 ? 18 : 9;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Edit Course - <?= htmlspecialchars($course['name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container mt-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2>Edit Course</h2>
        <a href="courses.php" class="btn btn-outline-secondary btn-sm">Back to Courses</a>
    </div>
    <hr>

    <?= $message; ?>

    <form method="POST" action="edit_course.php" class="bg-body p-4 shadow-sm rounded">
        <?= csrf_field() ?>
        <input type="hidden" name="course_id" value="<?= $course_id ?>">

        <div class="row mb-3">
            <div class="col-md-6">
                <label class="form-label fw-bold">Course Name</label>
                <input type="text" name="course_name" class="form-control" value="<?= htmlspecialchars($course['name']) ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-bold">Location</label>
                <input type="text" name="location" class="form-control" value="<?= htmlspecialchars($course['location'] ?? '') ?>">
            </div>
        </div>

        <div class="row mb-4 pb-3 border-bottom">
            <div class="col-md-4">
                <label class="form-label fw-bold">Size</label>
                <select name="num_holes" id="num_holes" class="form-select" onchange="toggleHoles()">
                    <option value="18" <?= $current_num_holes == 18 ? 'selected' : '' ?>>18 Holes</option>
                    <option value="9" <?= $current_num_holes == 9 ? 'selected' : '' ?>>9 Holes</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Course Rating <span class="fw-normal text-muted small">(e.g. 71.5)</span></label>
                <input type="number" step="0.1" name="rating" class="form-control" value="<?= format_rating($course['rating']) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Slope Rating <span class="fw-normal text-muted small">(Standard is 113)</span></label>
                <input type="number" name="slope" class="form-control" value="<?= htmlspecialchars($course['slope'] ?? '') ?>" min="55" max="155">
            </div>
        </div>

        <h4 class="mt-4">Hole Details</h4>
        <div class="row" id="holes_container">
            <?php for ($i = 1; $i <= 18; $i++): ?>
                <?php
                $par_val = isset($holes_data[$i]) ? $holes_data[$i]['par'] : 4;
                $yd_val = isset($holes_data[$i]) ? $holes_data[$i]['yardage'] : "";
                ?>
                <div class="col-md-6 col-lg-4 mb-3" id="hole_card_<?= $i ?>">
                    <div class="card bg-body-tertiary border-0">
                        <div class="card-body p-2">
                            <h6 class="card-title text-center">Hole <?= $i ?></h6>
                            <div class="d-flex gap-2">
                                <div>
                                    <label class="form-label mb-0 small">Par</label>
                                    <input type="number" name="par[<?= $i ?>]" id="par_<?= $i ?>" class="form-control form-control-sm" value="<?= $par_val ?>" required>
                                </div>
                                <div>
                                    <label class="form-label mb-0 small">Yardage</label>
                                    <input type="number" name="yardage[<?= $i ?>]" class="form-control form-control-sm" value="<?= htmlspecialchars($yd_val ?? '') ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endfor; ?>
        </div>

        <div class="mt-4">
            <button type="submit" class="btn btn-success btn-lg w-100">Save Changes</button>
        </div>
    </form>

    <form method="POST" action="edit_course.php" class="mt-4 mb-5 text-end" onsubmit="return confirm('Delete this course and all its holes? This cannot be undone.');">
        <?= csrf_field() ?>
        <input type="hidden" name="course_id" value="<?= $course_id ?>">
        <button type="submit" name="delete_course" value="1" class="btn btn-outline-danger btn-sm">Delete Course</button>
    </form>
</div>

<script>
function toggleHoles() {
    const numHoles = parseInt(document.getElementById('num_holes').value);
    for (let i = 1; i <= 18; i++) {
        const card = document.getElementById('hole_card_' + i);
        const parInput = document.getElementById('par_' + i);
        if (i <= numHoles) {
            card.style.display = 'block';
            parInput.required = true;
        } else {
            card.style.display = 'none';
            parInput.required = false;
        }
    }
}
document.addEventListener("DOMContentLoaded", toggleHoles);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
