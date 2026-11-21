<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Fetch all courses and count how many holes they have
$sql = "
    SELECT c.course_id, c.name, c.location, c.rating, c.slope, COUNT(h.hole_id) as total_holes, SUM(h.par) AS total_par
    FROM courses c
    LEFT JOIN holes h ON c.course_id = h.course_id
    GROUP BY c.course_id
    ORDER BY c.name ASC
";
$result = db_all($sql);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Manage Courses - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2>Manage Courses</h2>
        <a href="add_course.php" class="btn btn-success">+ Add New Course</a>
    </div>

    <?php if (($_GET['msg'] ?? '') === 'deleted'): ?>
        <div class="alert alert-success">Course deleted.</div>
    <?php endif; ?>

    <div class="card shadow-sm border-0">
        <div class="card-body p-0 table-responsive">
            <table class="table table-striped table-hover mb-0 align-middle">
                <thead class="table-dark">
                    <tr>
                        <th>Course Name</th>
                        <th>Location</th>
                        <th>Size</th>
                        <th class="text-center">Par</th>
                        <th class="text-center">Rating / Slope</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($result as $row): ?>
                        <tr>
                            <td class="fw-bold"><?= htmlspecialchars($row['name']) ?></td>
                            <td><?= htmlspecialchars($row['location'] ?? '') ?></td>
                            <td><?= $row['total_holes'] ?> Holes</td>
                            <td class="text-center"><?= $row['total_par'] ?? '-' ?></td>
                            <td class="text-center text-nowrap"><?= $row['rating'] !== null ? format_rating($row['rating']) : '-' ?> / <?= $row['slope'] ?? '-' ?></td>
                            <td class="text-end">
                                <a href="edit_course.php?course_id=<?= $row['course_id'] ?>" class="btn btn-sm btn-primary">
                                    &#x270E; Edit
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>
