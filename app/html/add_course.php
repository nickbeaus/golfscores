<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$message = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $course_name = trim($_POST['course_name'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $num_holes = (isset($_POST['num_holes']) && (int)$_POST['num_holes'] === 9) ? 9 : 18;

    // Grab the new Rating and Slope values, defaulting to standard 72.0 / 113 if left blank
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

    if ($errors) {
        $message = "<div class='alert alert-danger'>" . implode("<br>", array_map('htmlspecialchars', $errors)) . "</div>";
    } else {
        // Course and holes are saved together, or not at all
        $pdo->beginTransaction();
        try {
            // Insert the new course including rating and slope
            $course_id = db_exec("INSERT INTO courses (name, location, rating, slope) VALUES (?, ?, ?, ?)", [$course_name, $location, $rating, $slope]);

            foreach ($hole_rows as $i => [$par, $yardage]) {
                db_exec("INSERT INTO holes (course_id, hole_number, par, yardage) VALUES (?, ?, ?, ?)", [$course_id, $i, $par, $yardage]);
            }

            $pdo->commit();
            $message = "<div class='alert alert-success'>Course '" . htmlspecialchars($course_name) . "' ($num_holes holes) saved successfully!</div>";
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log("add_course: " . $e->getMessage());
            $message = "<div class='alert alert-danger'>Error saving course. Nothing was saved.</div>";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Add Course - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container mt-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2>Add a New Golf Course</h2>
        <a href="courses.php" class="btn btn-outline-secondary btn-sm">Back to Courses</a>
    </div>
    <hr>

    <?= $message; ?>

    <form method="POST" action="add_course.php" class="bg-body p-4 shadow-sm rounded">
        <?= csrf_field() ?>

        <div class="row mb-3">
            <div class="col-md-6">
                <label class="form-label fw-bold">Course Name</label>
                <input type="text" name="course_name" class="form-control" required placeholder="e.g. Local Muni">
            </div>
            <div class="col-md-6">
                <label class="form-label fw-bold">Location</label>
                <input type="text" name="location" class="form-control" placeholder="e.g. Chicago, IL">
            </div>
        </div>

        <div class="row mb-4 pb-3 border-bottom">
            <div class="col-md-4">
                <label class="form-label fw-bold">Size</label>
                <select name="num_holes" id="num_holes" class="form-select" onchange="toggleHoles()">
                    <option value="18">18 Holes</option>
                    <option value="9">9 Holes</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Course Rating <span class="fw-normal text-muted small">(e.g. 71.5)</span></label>
                <input type="number" step="0.1" name="rating" class="form-control" placeholder="72.0">
            </div>
            <div class="col-md-4">
                <label class="form-label fw-bold">Slope Rating <span class="fw-normal text-muted small">(Standard is 113)</span></label>
                <input type="number" name="slope" class="form-control" placeholder="113" min="55" max="155">
            </div>
        </div>

        <h4 class="mt-4">Hole Details</h4>
        <div class="row" id="holes_container">
            <?php for ($i = 1; $i <= 18; $i++): ?>
                <div class="col-md-6 col-lg-4 mb-3" id="hole_card_<?= $i ?>">
                    <div class="card bg-body-tertiary border-0">
                        <div class="card-body p-2">
                            <h6 class="card-title text-center">Hole <?= $i ?></h6>
                            <div class="d-flex gap-2">
                                <div>
                                    <label class="form-label mb-0 small">Par</label>
                                    <input type="number" name="par[<?= $i ?>]" id="par_<?= $i ?>" class="form-control form-control-sm" value="4" required>
                                </div>
                                <div>
                                    <label class="form-label mb-0 small">Yardage</label>
                                    <input type="number" name="yardage[<?= $i ?>]" class="form-control form-control-sm">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endfor; ?>
        </div>

        <div class="mt-4">
            <button type="submit" class="btn btn-success btn-lg w-100">Save Course</button>
        </div>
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
