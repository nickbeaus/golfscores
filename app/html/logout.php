<?php
// Signs this browser out. A plain link (not a form), so it also works from the cached offline page.
require __DIR__ . '/../includes/bootstrap.php';
end_user_session();
header('Location: login.php');
