
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';


// =============================================
// 2. HELPER FUNCTION
// =============================================

function edit_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}


// =============================================
// 3. GET USER ID
// =============================================

$userId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$userId || $userId < 1) {
    header('Location: users.php');
    exit;
}


// =============================================
// 4. FETCH USER
// =============================================

$stmt = $conn->prepare("
    SELECT id, name, email, phone, role, organisation_type
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$user = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$user) {
    header('Location: users.php');
    exit;
}


// =============================================
// 5. CSRF TOKEN
// =============================================

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf_token'];


// =============================================
// 6. FORM PROCESSING
// =============================================

$errors = [];

$name = $user['name'];
$email = $user['email'];
$phone = $user['phone'];
$organisationType = $user['organisation_type'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $organisationType = trim($_POST['organisation_type'] ?? '');

    $submittedToken = $_POST['csrf_token'] ?? '';

    // Verify CSRF token.
    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    }

    // Validate name.
    if ($name === '' || strlen($name) > 150) {
        $errors[] = 'Please enter a name (maximum 150 characters).';
    }

    // Validate email.
    if (
        $email === '' ||
        strlen($email) > 150 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'Please enter a valid email address.';
    }

    // Validate phone.
    if ($phone === '' || strlen($phone) > 20) {
        $errors[] = 'Please enter a phone number (maximum 20 characters).';
    }

    // Validate organisation type.
    if (strlen($organisationType) > 60) {
        $errors[] = 'Organisation type must not exceed 60 characters.';
    }

    // Check whether another user already uses this email.
    if (empty($errors)) {

        $emailStmt = $conn->prepare("
            SELECT id
            FROM users
            WHERE email = ? AND id != ?
            LIMIT 1
        ");

        $emailStmt->bind_param("si", $email, $userId);
        $emailStmt->execute();

        $emailExists = $emailStmt->get_result()->num_rows > 0;

        $emailStmt->close();

        if ($emailExists) {
            $errors[] = 'This email address is already registered to another user.';
        }
    }

    // Update user details.
    if (empty($errors)) {

        $updateStmt = $conn->prepare("
            UPDATE users
            SET
                name = ?,
                email = ?,
                phone = ?,
                organisation_type = ?
            WHERE id = ?
        ");

        $updateStmt->bind_param(
            "ssssi",
            $name,
            $email,
            $phone,
            $organisationType,
            $userId
        );

        if ($updateStmt->execute()) {

            $updateStmt->close();

            // Update the current Admin's session if editing their own name/email.
            if ((int)$_SESSION['user_id'] === $userId) {
                $_SESSION['user_name'] = $name;
                $_SESSION['user_email'] = $email;
            }

            $_SESSION['admin_success'] = 'User information updated successfully.';

            header("Location: user-view.php?id=" . $userId);
            exit;

        } else {

            $errors[] = 'Unable to update user information. Please try again.';

            $updateStmt->close();
        }
    }
}

$adminName = $_SESSION['user_name'] ?? 'Administrator';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Edit User | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet"
          href="../css/admin-dashboard.css">

    <link rel="stylesheet"
          href="../css/admin-users.css">

</head>

<body class="admin-page">

<div class="admin-container">

    <!-- SIDEBAR -->

    <aside class="admin-sidebar">

        <a href="dashboard.php" class="admin-brand">

            <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue">

            <span>
                Food Waste
                <strong>Rescue</strong>
            </span>

        </a>

        <p class="admin-menu-caption">ADMIN MENU</p>

        <nav class="admin-navigation">

            <a href="dashboard.php" class="admin-nav-link">
                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>
            </a>

            <a href="users.php" class="admin-nav-link active">
                <i class="bi bi-people"></i>
                <span>Users</span>
            </a>

            <a href="food-posts.php" class="admin-nav-link">
                <i class="bi bi-box-seam"></i>
                <span>Food Posts</span>
            </a>

            <a href="requests.php" class="admin-nav-link">
                <i class="bi bi-list-check"></i>
                <span>Requests</span>
            </a>

            <a href="reported-posts.php" class="admin-nav-link">
                <i class="bi bi-flag"></i>
                <span>Reported Posts</span>
            </a>

            <a href="completed-donations.php" class="admin-nav-link">
                <i class="bi bi-check-circle"></i>
                <span>Completed Donations</span>
            </a>

            <a href="settings.php" class="admin-nav-link">
                <i class="bi bi-gear"></i>
                <span>Settings</span>
            </a>

        </nav>

        <div class="admin-sidebar-bottom">

            <a href="logout.php" class="admin-logout">
                <i class="bi bi-box-arrow-left"></i>
                <span>Logout</span>
            </a>

        </div>

    </aside>


    <!-- MAIN CONTENT -->

    <main class="admin-main">

        <header class="admin-header">

            <button class="admin-mobile-menu"
                    id="adminMobileMenu"
                    type="button"
                    aria-label="Toggle navigation">

                <i class="bi bi-list"></i>

            </button>

            <div class="admin-header-right">

                <div class="admin-user-avatar">
                    <?= edit_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">

                    <span>Welcome,</span>

                    <strong><?= edit_e($adminName) ?></strong>

                </div>

            </div>

        </header>


        <!-- PAGE CONTENT -->

        <div class="admin-content">

            <div class="admin-page-heading">

                <div>

                    <h1>Edit User</h1>

                    <p>
                        Update this member's personal information.
                    </p>

                </div>

                <a href="user-view.php?id=<?= (int)$userId ?>"
                   class="user-back-button">

                    <i class="bi bi-arrow-left"></i>
                    Back to Profile

                </a>

            </div>


            <section class="user-edit-panel">

                <div class="user-edit-heading">

                    <div class="user-edit-icon">
                        <i class="bi bi-person-gear"></i>
                    </div>

                    <div>

                        <h2><?= edit_e($user['name']) ?></h2>

                        <p>
                            User ID: #<?= (int)$userId ?>
                            · <?= edit_e($user['role']) ?>
                        </p>

                    </div>

                </div>


                <?php if (!empty($errors)): ?>

                    <div class="user-form-errors">

                        <strong>Please correct the following:</strong>

                        <ul>

                            <?php foreach ($errors as $error): ?>

                                <li><?= edit_e($error) ?></li>

                            <?php endforeach; ?>

                        </ul>

                    </div>

                <?php endif; ?>


                <form method="POST"
                      action="user-edit.php?id=<?= (int)$userId ?>"
                      class="user-edit-form">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= edit_e($csrfToken) ?>">


                    <div class="user-edit-field">

                        <label for="name">Full Name</label>

                        <input type="text"
                               id="name"
                               name="name"
                               maxlength="150"
                               value="<?= edit_e($name) ?>"
                               required>

                    </div>


                    <div class="user-edit-field">

                        <label for="email">Email Address</label>

                        <input type="email"
                               id="email"
                               name="email"
                               maxlength="150"
                               value="<?= edit_e($email) ?>"
                               required>

                    </div>


                    <div class="user-edit-field">

                        <label for="phone">Phone Number</label>

                        <input type="text"
                               id="phone"
                               name="phone"
                               maxlength="20"
                               value="<?= edit_e($phone) ?>"
                               required>

                    </div>


                    <div class="user-edit-field">

                        <label for="organisation_type">
                            Organisation Type
                        </label>

                        <input type="text"
                               id="organisation_type"
                               name="organisation_type"
                               maxlength="60"
                               value="<?= edit_e($organisationType) ?>"
                               placeholder="e.g. Restaurant, NGO, Individual">

                    </div>


                    <div class="user-edit-note">

                        <i class="bi bi-info-circle"></i>

                        <span>
                            The user's account role cannot be changed from this form.
                            Passwords are also not modified here.
                        </span>

                    </div>


                    <div class="user-edit-actions">

                        <a href="user-view.php?id=<?= (int)$userId ?>"
                           class="user-cancel-button">

                            Cancel

                        </a>

                        <button type="submit"
                                class="user-save-button">

                            <i class="bi bi-check2-circle"></i>
                            Save Changes

                        </button>

                    </div>

                </form>

            </section>

        </div>

    </main>

</div>


<script>

const mobileMenu = document.getElementById('adminMobileMenu');

const sidebar = document.querySelector('.admin-sidebar');

if (mobileMenu && sidebar) {

    mobileMenu.addEventListener('click', function () {

        sidebar.classList.toggle('sidebar-open');

    });

}

</script>

</body>
</html>
