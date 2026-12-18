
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

function view_e($value): string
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
// 4. FETCH USER INFORMATION
// =============================================

$stmt = $conn->prepare("
    SELECT
        id,
        name,
        email,
        phone,
        role,
        organisation_type,
        created_at,
        profile_picture,
        is_active
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();
$stmt->close();

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_csrf_token'];
// =============================================
// 5. HANDLE NON-EXISTING USER
// =============================================

if (!$user) {
    header('Location: users.php');
    exit;
}


// =============================================
// 6. FETCH USER ACTIVITY COUNTS
// =============================================

$totalDonations = 0;
$totalRequests = 0;

if ($user['role'] === 'Donor') {

    $activityStmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM donations
        WHERE donor_id = ?
    ");

    $activityStmt->bind_param("i", $userId);
    $activityStmt->execute();

    $totalDonations = (int)$activityStmt
        ->get_result()
        ->fetch_assoc()['total'];

    $activityStmt->close();
}

if ($user['role'] === 'Receiver') {

    $activityStmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM collection_requests
        WHERE receiver_id = ?
    ");

    $activityStmt->bind_param("i", $userId);
    $activityStmt->execute();

    $totalRequests = (int)$activityStmt
        ->get_result()
        ->fetch_assoc()['total'];

    $activityStmt->close();
}

$adminName = $_SESSION['user_name'] ?? 'Administrator';

$initial = strtoupper(substr($user['name'], 0, 1));

$roleClass = strtolower($user['role']);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>User Profile | Food Waste Rescue</title>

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
                    <?= view_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">

                    <span>Welcome,</span>

                    <strong><?= view_e($adminName) ?></strong>

                </div>

            </div>

        </header>


        <!-- PAGE CONTENT -->

        <div class="admin-content">

            <div class="admin-page-heading">

                <div>

                    <h1>User Profile</h1>

                    <p>
                        View the details and activity of this community member.
                    </p>

                </div>

                <a href="users.php" class="user-back-button">
                    <i class="bi bi-arrow-left"></i>
                    Back to Users
                </a>

            </div>
<?php if (!empty($_SESSION['admin_success'])): ?>

    <div class="user-feedback success">
        <?= view_e($_SESSION['admin_success']) ?>
    </div>

    <?php unset($_SESSION['admin_success']); ?>

<?php endif; ?>


<?php if (!empty($_SESSION['admin_error'])): ?>

    <div class="user-feedback error">
        <?= view_e($_SESSION['admin_error']) ?>
    </div>

    <?php unset($_SESSION['admin_error']); ?>

<?php endif; ?>

            <!-- PROFILE CARD -->

            <section class="user-profile-card">

                <div class="user-profile-top">

                    <div class="user-profile-avatar">

                        <?php if (!empty($user['profile_picture'])): ?>

                            <img
                                src="../<?= view_e($user['profile_picture']) ?>"
                                alt="Profile picture">

                        <?php else: ?>

                            <?= view_e($initial) ?>

                        <?php endif; ?>

                    </div>


                    <div class="user-profile-heading">

                        <h2><?= view_e($user['name']) ?></h2>

                        <span class="user-role-badge <?= view_e($roleClass) ?>">
                            <?= view_e($user['role']) ?>
                        </span>
                        <?php if ((int)$user['is_active'] === 1): ?>

    <span class="user-status-badge active">
        <i class="bi bi-check-circle-fill"></i>
        Active Account
    </span>

<?php else: ?>

    <span class="user-status-badge inactive">
        <i class="bi bi-x-circle-fill"></i>
        Deactivated Account
    </span>

<?php endif; ?>

                        <p>User ID: #<?= (int)$user['id'] ?></p>

                    </div>


                </div>


                <div class="user-profile-divider"></div>


                <!-- PERSONAL INFORMATION -->

                <h3 class="user-details-heading">
                    <i class="bi bi-person-lines-fill"></i>
                    Personal Information
                </h3>


                <div class="user-details-grid">

                    <div class="user-detail-item">

                        <span>Full Name</span>

                        <strong><?= view_e($user['name']) ?></strong>

                    </div>


                    <div class="user-detail-item">

                        <span>Email Address</span>

                        <strong><?= view_e($user['email']) ?></strong>

                    </div>


                    <div class="user-detail-item">

                        <span>Phone Number</span>

                        <strong><?= view_e($user['phone']) ?></strong>

                    </div>


                    <div class="user-detail-item">

                        <span>Account Role</span>

                        <strong><?= view_e($user['role']) ?></strong>

                    </div>


                    <div class="user-detail-item">

                        <span>Organisation Type</span>

                        <strong>
                            <?= !empty($user['organisation_type'])
                                ? view_e($user['organisation_type'])
                                : 'Not specified' ?>
                        </strong>

                    </div>


                    <div class="user-detail-item">

                        <span>Registration Date</span>

                        <strong>
                            <?= date(
                                'F d, Y',
                                strtotime($user['created_at'])
                            ) ?>
                        </strong>

                    </div>

                </div>


                <!-- ACTIVITY -->

                <div class="user-profile-divider"></div>

                <h3 class="user-details-heading">
                    <i class="bi bi-activity"></i>
                    Account Activity
                </h3>


                <div class="user-activity-card">

                    <?php if ($user['role'] === 'Donor'): ?>

                        <div class="user-activity-icon">
                            <i class="bi bi-box-seam"></i>
                        </div>

                        <div>

                            <span>Total Food Donations</span>

                            <strong><?= $totalDonations ?></strong>

                        </div>

                    <?php elseif ($user['role'] === 'Receiver'): ?>

                        <div class="user-activity-icon">
                            <i class="bi bi-basket"></i>
                        </div>

                        <div>

                            <span>Total Collection Requests</span>

                            <strong><?= $totalRequests ?></strong>

                        </div>

                    <?php else: ?>

                        <div class="user-activity-icon">
                            <i class="bi bi-shield-check"></i>
                        </div>

                        <div>

                            <span>Account Type</span>

                            <strong>Administrator</strong>

                        </div>

                    <?php endif; ?>

                </div>


                <!-- ACTIONS -->

                <div class="user-profile-actions">

    <a href="user-edit.php?id=<?= (int)$user['id'] ?>"
       class="user-edit-button">

        <i class="bi bi-pencil-square"></i>
        Edit User

    </a>


    <?php if (
        (int)$user['is_active'] === 1 &&
        (int)$user['id'] !== (int)$_SESSION['user_id']
    ): ?>

        <form method="POST"
              action="user-deactivate.php"
              onsubmit="return confirm('Are you sure you want to deactivate this account? The user will no longer be able to log in. Their existing records will be preserved.');">

            <input type="hidden"
                   name="user_id"
                   value="<?= (int)$user['id'] ?>">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= view_e($csrfToken) ?>">

            <button type="submit" class="user-deactivate-button">

                <i class="bi bi-person-x"></i>
                Deactivate Account

            </button>

        </form>

    <?php endif; ?>

</div>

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
