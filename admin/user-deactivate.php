
<?php

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';


// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: users.php');
    exit;
}


// Verify CSRF token.
$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['admin_csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    $expectedToken === '' ||
    !hash_equals($expectedToken, $submittedToken)
) {
    http_response_code(403);
    exit('Invalid form submission. Please go back and try again.');
}


// Validate target user ID.
$userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

if (!$userId || $userId < 1) {
    header('Location: users.php');
    exit;
}


// Prevent an Admin from deactivating their own account.
if ((int)$_SESSION['user_id'] === $userId) {
    $_SESSION['admin_error'] = 'You cannot deactivate your own Admin account.';
    header('Location: user-view.php?id=' . $userId);
    exit;
}


try {

    $conn->begin_transaction();


    // Lock the target account while checking its status.
    $stmt = $conn->prepare("
        SELECT id, role, is_active
        FROM users
        WHERE id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $targetUser = $stmt->get_result()->fetch_assoc();

    $stmt->close();


    if (!$targetUser) {
        throw new RuntimeException('User account not found.');
    }


    if ((int)$targetUser['is_active'] === 0) {
        throw new RuntimeException('This account is already deactivated.');
    }


    // Protect the last active Admin account.
    if ($targetUser['role'] === 'Admin') {

        $adminResult = $conn->query("
    SELECT id
    FROM users
    WHERE role = 'Admin'
    AND is_active = 1
    FOR UPDATE
");

$activeAdmins = $adminResult->num_rows;

        if ($activeAdmins <= 1) {
            throw new RuntimeException(
                'The last active Admin account cannot be deactivated.'
            );
        }
    }


    // Deactivate the account without deleting its records.
    $updateStmt = $conn->prepare("
        UPDATE users
        SET is_active = 0
        WHERE id = ?
        AND is_active = 1
    ");

    $updateStmt->bind_param('i', $userId);
    $updateStmt->execute();

    if ($updateStmt->affected_rows !== 1) {
        $updateStmt->close();
        throw new RuntimeException('The account could not be deactivated.');
    }

    $updateStmt->close();


    $conn->commit();

    $_SESSION['admin_success'] =
        'The user account has been deactivated successfully.';

    header('Location: user-view.php?id=' . $userId);
    exit;


} catch (Throwable $e) {

    $conn->rollback();

    error_log('User deactivation error: ' . $e->getMessage());

    $_SESSION['admin_error'] = $e->getMessage();

    header('Location: user-view.php?id=' . $userId);
    exit;

}

?>
