
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';

$adminName = $_SESSION['user_name'] ?? 'Administrator';


// =============================================
// 2. HELPER FUNCTION
// =============================================

function admin_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// =============================================
// 3. DASHBOARD STATISTICS
// =============================================

$totalUsers = 0;
$totalDonations = 0;
$pendingRequests = 0;
$completedDonations = 0;

$result = $conn->query(
    "SELECT COUNT(*) AS total FROM users"
);

if ($result) {
    $totalUsers = (int) $result->fetch_assoc()['total'];
}

$result = $conn->query(
    "SELECT COUNT(*) AS total FROM donations"
);

if ($result) {
    $totalDonations = (int) $result->fetch_assoc()['total'];
}

$result = $conn->query(
    "SELECT COUNT(*) AS total
     FROM collection_requests
     WHERE status = 'Pending'"
);

if ($result) {
    $pendingRequests = (int) $result->fetch_assoc()['total'];
}

$result = $conn->query(
    "SELECT COUNT(*) AS total
     FROM collection_requests
     WHERE status = 'Completed'"
);

if ($result) {
    $completedDonations = (int) $result->fetch_assoc()['total'];
}


// =============================================
// 4. RECENT FOOD POSTS
// =============================================

$recentFoods = [];

$result = $conn->query(
    "SELECT
        id,
        food_name,
        donor_name,
        status,
        created_at
     FROM donations
     ORDER BY created_at DESC
     LIMIT 5"
);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $recentFoods[] = $row;
    }
}


// =============================================
// 5. RECENT REQUESTS
// =============================================

$recentRequests = [];

$result = $conn->query(
    "SELECT
        cr.id,
        d.food_name,
        u.name AS receiver_name,
        cr.status,
        cr.requested_at

     FROM collection_requests cr

     INNER JOIN donations d
        ON d.id = cr.donation_id

     INNER JOIN users u
        ON u.id = cr.receiver_id

     ORDER BY cr.requested_at DESC
     LIMIT 5"
);

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $recentRequests[] = $row;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Admin Dashboard | Food Waste Rescue</title>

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

            <a href="dashboard.php"
               class="admin-nav-link active">
                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>
            </a>

            <a href="users.php" class="admin-nav-link">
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

        <!-- HEADER -->

        <header class="admin-header">

            <button class="admin-mobile-menu"
                    id="adminMobileMenu"
                    type="button"
                    aria-label="Toggle navigation">

                <i class="bi bi-list"></i>

            </button>

            <div class="admin-header-right">

                <div class="admin-user-avatar">
                    <?= admin_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">

                    <span>Welcome,</span>

                    <strong><?= admin_e($adminName) ?></strong>

                </div>

            </div>

        </header>


        <!-- DASHBOARD CONTENT -->

        <div class="admin-content">

            <div class="admin-page-heading">

                <div>
                    <h1>Dashboard</h1>

                    <p>
                        Here's what's happening in your food rescue community.
                    </p>
                </div>

            </div>


            <!-- STATISTICS -->

            <section class="admin-stat-grid">

                <div class="admin-stat-card users-card">

                    <div class="admin-stat-icon">
                        <i class="bi bi-people"></i>
                    </div>

                    <div>
                        <span>Total Users</span>
                        <h2><?= $totalUsers ?></h2>
                    </div>

                </div>


                <div class="admin-stat-card foods-card">

                    <div class="admin-stat-icon">
                        <i class="bi bi-box-seam"></i>
                    </div>

                    <div>
                        <span>Food Posts</span>
                        <h2><?= $totalDonations ?></h2>
                    </div>

                </div>


                <div class="admin-stat-card pending-card">

                    <div class="admin-stat-icon">
                        <i class="bi bi-clock-history"></i>
                    </div>

                    <div>
                        <span>Pending Requests</span>
                        <h2><?= $pendingRequests ?></h2>
                    </div>

                </div>


                <div class="admin-stat-card completed-card">

                    <div class="admin-stat-icon">
                        <i class="bi bi-check-circle"></i>
                    </div>

                    <div>
                        <span>Completed Donations</span>
                        <h2><?= $completedDonations ?></h2>
                    </div>

                </div>

            </section>


            <!-- RECENT TABLES -->

            <section class="admin-tables-grid">


                <!-- RECENT FOOD POSTS -->

                <div class="admin-panel">

                    <div class="admin-panel-header">

                        <h2>Recent Food Posts</h2>

                        <a href="food-posts.php">
                            View All
                        </a>

                    </div>


                    <div class="admin-table-wrapper">

                        <table class="admin-table">

                            <thead>
                                <tr>
                                    <th>Food Name</th>
                                    <th>Donor</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (empty($recentFoods)): ?>

                                    <tr>
                                        <td colspan="4"
                                            class="admin-empty-cell">
                                            No food posts available.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentFoods as $food): ?>

                                        <tr>

                                            <td>
                                                <?= admin_e($food['food_name']) ?>
                                            </td>

                                            <td>
                                                <?= admin_e($food['donor_name']) ?>
                                            </td>

                                            <td>
                                                <span class="status-badge <?= strtolower(str_replace(' ', '-', $food['status'])) ?>">
                                                    <?= admin_e($food['status']) ?>
                                                </span>
                                            </td>

                                            <td>
                                                <?= date(
                                                    'M d, Y',
                                                    strtotime($food['created_at'])
                                                ) ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </div>


                <!-- RECENT REQUESTS -->

                <div class="admin-panel">

                    <div class="admin-panel-header">

                        <h2>Recent Requests</h2>

                        <a href="requests.php">
                            View All
                        </a>

                    </div>


                    <div class="admin-table-wrapper">

                        <table class="admin-table">

                            <thead>
                                <tr>
                                    <th>Food</th>
                                    <th>Receiver</th>
                                    <th>Status</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (empty($recentRequests)): ?>

                                    <tr>
                                        <td colspan="3"
                                            class="admin-empty-cell">
                                            No requests available.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentRequests as $request): ?>

                                        <tr>

                                            <td>
                                                <?= admin_e($request['food_name']) ?>
                                            </td>

                                            <td>
                                                <?= admin_e($request['receiver_name']) ?>
                                            </td>

                                            <td>
                                                <span class="status-badge <?= strtolower($request['status']) ?>">
                                                    <?= admin_e($request['status']) ?>
                                                </span>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            </section>


            <!-- REPORTED POSTS NOTICE -->

            <section class="admin-report-notice">

                <div class="admin-report-icon">
                    <i class="bi bi-flag"></i>
                </div>

                <div class="admin-report-text">

                    <h3>Reported Posts</h3>

                    <p>
                        The report management feature will be connected
                        after the reports database table is created.
                    </p>

                </div>

                <span class="admin-coming-soon">
                    Coming next
                </span>

            </section>


        </div>

    </main>

</div>


<script>

const adminMobileMenu =
    document.getElementById('adminMobileMenu');

const adminSidebar =
    document.querySelector('.admin-sidebar');

if (adminMobileMenu && adminSidebar) {

    adminMobileMenu.addEventListener('click', function () {

        adminSidebar.classList.toggle('sidebar-open');

    });

}

</script>

</body>
</html>
