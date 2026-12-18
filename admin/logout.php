
<?php

require_once __DIR__ . '/../backend/auth.php';

$_SESSION = [];

session_destroy();

header('Location: ../login.php');
exit;

?>
