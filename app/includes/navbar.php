<?php
// Get the current filename to highlight the active link
$current_page = basename($_SERVER['PHP_SELF']);
$nav_user = current_user();
?>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="index.php">⛳ Golf Tracker</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link <?= in_array($current_page, ['index.php', 'view_round.php', 'play_hole.php', 'scorecard.php']) ? 'active' : '' ?>" href="index.php">Dashboard</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= ($current_page == 'courses.php' || $current_page == 'add_course.php' || $current_page == 'edit_course.php') ? 'active' : '' ?>" href="courses.php">Courses</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= ($current_page == 'players.php' || $current_page == 'edit_player.php') ? 'active' : '' ?>" href="players.php">Players</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= ($current_page == 'stats.php') ? 'active' : '' ?>" href="stats.php">Statistics</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= ($current_page == 'play_offline.php') ? 'active' : '' ?>" href="play_offline.php">Offline Rounds</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= ($current_page == 'export.php') ? 'active' : '' ?>" href="export.php">Export</a>
                </li>
                <?php if ($nav_user && $nav_user['role'] === 'admin'): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= ($current_page == 'users.php') ? 'active' : '' ?>" href="users.php">Users</a>
                    </li>
                <?php endif; ?>
            </ul>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <?php if ($nav_user): ?>
                    <a href="account.php" class="btn btn-outline-light btn-sm <?= ($current_page == 'account.php') ? 'active' : '' ?>" title="My account">👤 <?= h($nav_user['username']) ?></a>
                    <a href="logout.php" class="btn btn-outline-light btn-sm">Log out</a>
                <?php endif; ?>
                <button type="button" id="themeToggle" class="btn btn-outline-light btn-sm" title="Toggle dark mode" aria-label="Toggle dark mode" onclick="toggleTheme()">🌙</button>
                <a href="create_outing.php" class="btn btn-success btn-sm">Start New Round</a>
            </div>
        </div>
    </div>
</nav>
<script>
function syncThemeButton() {
    const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    document.getElementById('themeToggle').textContent = dark ? '☀️' : '🌙';
}
function toggleTheme() {
    const next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-bs-theme', next);
    try { localStorage.setItem('golf-theme', next); } catch (e) {}
    syncThemeButton();
    // Pages with charts re-color themselves
    if (typeof window.onThemeChange === 'function') window.onThemeChange();
}
syncThemeButton();
</script>
