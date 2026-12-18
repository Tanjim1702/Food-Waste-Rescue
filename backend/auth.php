
<?php

// Start session.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database connection is needed to verify account status.
require_once __DIR__ . '/db.php';


/**
 * Require a valid, active login.
 */
function require_login($loginPage = '../login.php')
{
    global $conn;

    if (
        !isset($_SESSION['user_id']) ||
        !isset($_SESSION['user_role']) ||
        !is_numeric($_SESSION['user_id'])
    ) {
        header('Location: ' . $loginPage);
        exit;
    }

    // Check the latest account status in the database.
    $stmt = $conn->prepare("
        SELECT role, is_active
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        http_response_code(500);
        exit('Unable to verify account status.');
    }

    $userId = (int)$_SESSION['user_id'];

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $user = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    // Reject deleted, inactive, or role-mismatched accounts.
    if (
        !$user ||
        (int)$user['is_active'] !== 1 ||
        $user['role'] !== $_SESSION['user_role']
    ) {

        $_SESSION = [];

        session_destroy();

        header('Location: ' . $loginPage . '?error=deactivated');
        exit;
    }
}


/**
 * Require a specific account role.
 */
function require_role($required_role)
{
    $loginPage = ($required_role === 'Admin')
        ? 'login.php'
        : '../login.php';

    require_login($loginPage);

    if ($_SESSION['user_role'] !== $required_role) {
        http_response_code(403);

        exit(
            '403 Forbidden: You do not have permission to access this page.'
        );
    }
}

?>
