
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

function user_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}


// =============================================
// 3. SEARCH AND ROLE FILTER
// =============================================

$search = trim($_GET['search'] ?? '');
$role = trim($_GET['role'] ?? '');

$allowedRoles = ['Donor', 'Receiver', 'Admin'];

if (!in_array($role, $allowedRoles, true)) {
    $role = '';
}


// =============================================
// 4. USER STATISTICS
// =============================================

$totalUsers = 0;
$totalDonors = 0;
$totalReceivers = 0;
$totalAdmins = 0;

$statsResult = $conn->query("
    SELECT
        COUNT(*) AS total_users,
        SUM(role = 'Donor') AS total_donors,
        SUM(role = 'Receiver') AS total_receivers,
        SUM(role = 'Admin') AS total_admins
    FROM users
");

if ($statsResult) {
    $stats = $statsResult->fetch_assoc();

    $totalUsers = (int)$stats['total_users'];
    $totalDonors = (int)$stats['total_donors'];
    $totalReceivers = (int)$stats['total_receivers'];
    $totalAdmins = (int)$stats['total_admins'];
}


// =============================================
// 5. PAGINATION
// =============================================

$limit = 10;

$page = isset($_GET['page'])
    ? max(1, (int)$_GET['page'])
    : 1;


// =============================================
// 6. BUILD SEARCH QUERY
// =============================================

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(name LIKE ? OR email LIKE ? OR phone LIKE ?)";

    $searchTerm = "%{$search}%";

    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;

    $types .= 'sss';
}

if ($role !== '') {

    $where[] = "role = ?";

    $params[] = $role;

    $types .= 's';
}

$whereSQL = !empty($where)
    ? 'WHERE ' . implode(' AND ', $where)
    : '';


// =============================================
// 7. COUNT FILTERED USERS
// =============================================

$countSQL = "SELECT COUNT(*) AS total FROM users {$whereSQL}";

$countStmt = $conn->prepare($countSQL);

if (!empty($params)) {
    $countStmt->bind_param($types, ...$params);
}

$countStmt->execute();

$totalFilteredUsers = (int)$countStmt
    ->get_result()
    ->fetch_assoc()['total'];

$countStmt->close();

$totalPages = max(1, (int)ceil($totalFilteredUsers / $limit));

$page = min($page, $totalPages);

$offset = ($page - 1) * $limit;


// =============================================
// 8. FETCH USERS
// =============================================

$users = [];

$userSQL = "
    SELECT
        id,
        name,
        email,
        phone,
        role,
        organisation_type,
        created_at,
        profile_picture
    FROM users
    {$whereSQL}
    ORDER BY created_at DESC
    LIMIT ? OFFSET ?
";

$userStmt = $conn->prepare($userSQL);

$queryTypes = $types . 'ii';
$queryParams = $params;

$queryParams[] = $limit;
$queryParams[] = $offset;

$userStmt->bind_param($queryTypes, ...$queryParams);

$userStmt->execute();

$userResult = $userStmt->get_result();

while ($row = $userResult->fetch_assoc()) {
    $users[] = $row;
}

$userStmt->close();


// =============================================
// 9. PAGINATION URL HELPER
// =============================================

function userPageUrl($pageNumber): string
{
    $query = $_GET;
    $query['page'] = $pageNumber;

    return '?' . http_build_query($query);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>User Management | Food Waste Rescue</title>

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
                    <?= user_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">

                    <span>Welcome,</span>

                    <strong><?= user_e($adminName) ?></strong>

                </div>

            </div>

        </header>


        <!-- PAGE CONTENT -->

        <div class="admin-content">


            <!-- PAGE HEADING -->

            <div class="admin-page-heading">

                <div>

                    <h1>User Management</h1>

                    <p>
                        View and manage the members of your food rescue community.
                    </p>

                </div>

            </div>


            <!-- STATISTICS -->

            <section class="user-stat-grid">

                <div class="user-stat-card">

                    <div class="user-stat-icon total">
                        <i class="bi bi-people-fill"></i>
                    </div>

                    <div>
                        <span>Total Users</span>
                        <h2><?= $totalUsers ?></h2>
                    </div>

                </div>


                <div class="user-stat-card">

                    <div class="user-stat-icon donor">
                        <i class="bi bi-hand-heart-fill"></i>
                    </div>

                    <div>
                        <span>Donors</span>
                        <h2><?= $totalDonors ?></h2>
                    </div>

                </div>


                <div class="user-stat-card">

                    <div class="user-stat-icon receiver">
                        <i class="bi bi-basket-fill"></i>
                    </div>

                    <div>
                        <span>Receivers</span>
                        <h2><?= $totalReceivers ?></h2>
                    </div>

                </div>


                <div class="user-stat-card">

                    <div class="user-stat-icon admin">
                        <i class="bi bi-shield-lock-fill"></i>
                    </div>

                    <div>
                        <span>Administrators</span>
                        <h2><?= $totalAdmins ?></h2>
                    </div>

                </div>

            </section>


            <!-- USERS PANEL -->

            <section class="user-management-panel">


                <div class="user-panel-heading">

                    <div>

                        <h2>Registered Users</h2>

                        <p>
                            <?= $totalFilteredUsers ?>
                            user(s) found
                        </p>

                    </div>

                </div>


                <!-- SEARCH AND FILTER -->

                <form method="GET"
                      action="users.php"
                      class="user-filter-form">

                    <div class="user-search-box">

                        <i class="bi bi-search"></i>

                        <input type="text"
                               name="search"
                               placeholder="Search name, email or phone..."
                               value="<?= user_e($search) ?>">

                    </div>


                    <select name="role"
                            aria-label="Filter users by role">

                        <option value="">All Roles</option>

                        <option value="Donor"
                            <?= $role === 'Donor' ? 'selected' : '' ?>>
                            Donors
                        </option>

                        <option value="Receiver"
                            <?= $role === 'Receiver' ? 'selected' : '' ?>>
                            Receivers
                        </option>

                        <option value="Admin"
                            <?= $role === 'Admin' ? 'selected' : '' ?>>
                            Administrators
                        </option>

                    </select>


                    <button type="submit" class="user-filter-button">
                        <i class="bi bi-funnel"></i>
                        Filter
                    </button>


                    <a href="users.php" class="user-reset-button">
                        Reset
                    </a>

                </form>


                <!-- USER TABLE -->

                <div class="user-table-wrapper">

                    <table class="user-table">

                        <thead>

                            <tr>

                                <th>User</th>

                                <th>Contact</th>

                                <th>Role</th>

                                <th>Organisation</th>

                                <th>Joined Date</th>
                                <th>Actions</th>

                            </tr>

                        </thead>


                        <tbody>

                            <?php if (empty($users)): ?>

                                <tr>

                                    <td colspan="6" class="user-empty-cell">

                                        <i class="bi bi-person-exclamation"></i>

                                        <strong>No users found</strong>

                                        <span>
                                            Try changing your search or filter.
                                        </span>

                                    </td>

                                </tr>

                            <?php else: ?>

                                <?php foreach ($users as $user): ?>

                                    <tr>

                                        <!-- USER -->

                                        <td>

                                            <div class="user-identity">

                                                <div class="user-table-avatar">

                                                    <?= user_e(
                                                        strtoupper(
                                                            substr($user['name'], 0, 1)
                                                        )
                                                    ) ?>

                                                </div>

                                                <div>

                                                    <strong>
                                                        <?= user_e($user['name']) ?>
                                                    </strong>

                                                    <span>
                                                        ID: #<?= (int)$user['id'] ?>
                                                    </span>

                                                </div>

                                            </div>

                                        </td>


                                        <!-- CONTACT -->

                                        <td>

                                            <div class="user-contact">

                                                <span>
                                                    <i class="bi bi-envelope"></i>
                                                    <?= user_e($user['email']) ?>
                                                </span>

                                                <span>
                                                    <i class="bi bi-telephone"></i>
                                                    <?= user_e($user['phone']) ?>
                                                </span>

                                            </div>

                                        </td>


                                        <!-- ROLE -->

                                        <td>

                                            <span class="user-role-badge <?= strtolower($user['role']) ?>">

                                                <?= user_e($user['role']) ?>

                                            </span>

                                        </td>


                                        <!-- ORGANISATION -->

                                        <td>

                                            <?= !empty($user['organisation_type'])
                                                ? user_e($user['organisation_type'])
                                                : '<span class="user-muted">Individual / Not specified</span>' ?>

                                        </td>


                                        <!-- JOINED DATE -->
                                        <td>
    <a href="user-view.php?id=<?= (int)$user['id'] ?>"
       class="user-view-button"
       title="View User">

        <i class="bi bi-eye"></i>
        View

    </a>
</td>

                                        <td>

                                            <?= date(
                                                'M d, Y',
                                                strtotime($user['created_at'])
                                            ) ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>


                <!-- PAGINATION -->

                <?php if ($totalFilteredUsers > 0 && $totalPages > 1): ?>

                    <div class="user-pagination">

                        <span>

                            Showing
                            <?= $offset + 1 ?>
                            -
                            <?= min($offset + $limit, $totalFilteredUsers) ?>
                            of
                            <?= $totalFilteredUsers ?>

                        </span>


                        <div class="pagination-buttons">

                            <?php if ($page > 1): ?>

                                <a href="<?= user_e(userPageUrl($page - 1)) ?>"
                                   class="pagination-link">

                                    <i class="bi bi-chevron-left"></i>
                                    Previous

                                </a>

                            <?php endif; ?>


                            <?php if ($page < $totalPages): ?>

                                <a href="<?= user_e(userPageUrl($page + 1)) ?>"
                                   class="pagination-link">

                                    Next
                                    <i class="bi bi-chevron-right"></i>

                                </a>

                            <?php endif; ?>

                        </div>

                    </div>

                <?php endif; ?>


            </section>

        </div>

    </main>

</div>


<!-- MOBILE SIDEBAR SCRIPT -->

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
