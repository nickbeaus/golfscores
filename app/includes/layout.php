<?php
/**
 * layout.php: page frame for the account pages (login, setup, users, account),
 * matching the look of the golf pages.
 */

function page_start($title, $with_navbar = true) {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= h($title) ?> - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/head.php'; ?>
</head>
<body class="bg-body-tertiary">
<?php if ($with_navbar) { include __DIR__ . '/navbar.php'; } else { ?>
<nav class="navbar navbar-dark bg-dark mb-4"><div class="container"><span class="navbar-brand fw-bold">⛳ Golf Tracker</span></div></nav>
<?php } ?>
<div class="container pb-5">
    <?php
}

function page_end() {
    ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
    <?php
}
