
<?php
// =====================================================
// 1. AUTHENTICATION AND DATABASE
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$adminId = (int) $_SESSION['user_id'];

// =====================================================
// 2. HELPER FUNCTIONS
// =====================================================

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function validDate($date)
{
    if ($date === '') {
        return true;
    }

    $d = DateTime::createFromFormat('Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;
}

// =====================================================
// 3. SEARCH AND FILTERS
// =====================================================

$search = trim($_GET['search'] ?? '');
$categoryFilter = trim($_GET['category'] ?? '');
$startDate = trim($_GET['start_date'] ?? '');
$endDate = trim($_GET['end_date'] ?? '');

if (!validDate($startDate)) {
    $startDate = '';
}

if (!validDate($endDate)) {
    $endDate = '';
}

if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

$where = ["cr.status = 'Completed'"];

if ($search !== '') {
    $safeSearch = $conn->real_escape_string($search);

    $where[] = "(
        CAST(cr.id AS CHAR) LIKE '%$safeSearch%'
        OR d.food_name LIKE '%$safeSearch%'
        OR d.donor_name LIKE '%$safeSearch%'
        OR donor.name LIKE '%$safeSearch%'
        OR donor.email LIKE '%$safeSearch%'
        OR receiver.name LIKE '%$safeSearch%'
        OR receiver.email LIKE '%$safeSearch%'
    )";
}

if ($categoryFilter !== '') {
    $safeCategory = $conn->real_escape_string($categoryFilter);
    $where[] = "d.category = '$safeCategory'";
}

if ($startDate !== '') {
    $safeStartDate = $conn->real_escape_string($startDate);
    $where[] = "DATE(cr.updated_at) >= '$safeStartDate'";
}

if ($endDate !== '') {
    $safeEndDate = $conn->real_escape_string($endDate);
    $where[] = "DATE(cr.updated_at) <= '$safeEndDate'";
}

$whereSQL = 'WHERE ' . implode(' AND ', $where);

// =====================================================
// 4. SUMMARY STATISTICS
// =====================================================

$statsQuery = "
    SELECT
        COUNT(*) AS completed_requests,
        COUNT(DISTINCT cr.donation_id) AS unique_donations,
        COALESCE(SUM(cr.quantity_requested), 0) AS total_quantity,
        COUNT(DISTINCT cr.receiver_id) AS total_receivers

    FROM collection_requests cr

    LEFT JOIN donations d
        ON cr.donation_id = d.id

    LEFT JOIN users donor
        ON d.donor_id = donor.id

    LEFT JOIN users receiver
        ON cr.receiver_id = receiver.id

    $whereSQL
";

$statsResult = $conn->query($statsQuery);
$stats = $statsResult ? $statsResult->fetch_assoc() : [];

$completedRequests = (int)($stats['completed_requests'] ?? 0);
$uniqueDonations = (int)($stats['unique_donations'] ?? 0);
$totalQuantity = (int)($stats['total_quantity'] ?? 0);
$totalReceivers = (int)($stats['total_receivers'] ?? 0);

// =====================================================
// // =====================================================
// 5. AVAILABLE FOOD CATEGORIES
// =====================================================

$categories = [
    'vegetables',
    'bread',
    'meals',
    'fruits',
    'other'
];

// =====================================================
// 6. PAGINATION
// =====================================================

$limit = 10;

$page = max(1, (int)($_GET['page'] ?? 1));

$countQuery = "
    SELECT COUNT(*) AS total

    FROM collection_requests cr

    LEFT JOIN donations d
        ON cr.donation_id = d.id

    LEFT JOIN users donor
        ON d.donor_id = donor.id

    LEFT JOIN users receiver
        ON cr.receiver_id = receiver.id

    $whereSQL
";

$countResult = $conn->query($countQuery);

$totalRecords = $countResult
    ? (int)$countResult->fetch_assoc()['total']
    : 0;

$totalPages = max(1, (int)ceil($totalRecords / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $limit;

// =====================================================
// 7. FETCH COMPLETED DONATIONS
// =====================================================

$completedQuery = "
    SELECT
        cr.id AS request_id,
        cr.donation_id,
        cr.receiver_id,
        cr.quantity_requested,
        cr.requested_at,
        cr.updated_at AS completed_at,

        d.food_name,
        d.category,
        d.donation_type,
        d.price,
        d.pickup_location,
        d.donor_name,
        d.image_path,
        d.status AS donation_status,

        donor.name AS donor_account_name,
        donor.email AS donor_email,
        donor.phone AS donor_phone,

        receiver.name AS receiver_name,
        receiver.email AS receiver_email,
        receiver.phone AS receiver_phone

    FROM collection_requests cr

    LEFT JOIN donations d
        ON cr.donation_id = d.id

    LEFT JOIN users donor
        ON d.donor_id = donor.id

    LEFT JOIN users receiver
        ON cr.receiver_id = receiver.id

    $whereSQL

    ORDER BY cr.updated_at DESC, cr.id DESC

    LIMIT $limit OFFSET $offset
";

$completedResult = $conn->query($completedQuery);

// =====================================================
// 8. VIEW SINGLE COMPLETED DONATION
// =====================================================

$viewRecord = null;
$viewId = (int)($_GET['view'] ?? 0);

if ($viewId > 0) {

    $stmt = $conn->prepare("
        SELECT
            cr.id AS request_id,
            cr.donation_id,
            cr.receiver_id,
            cr.quantity_requested,
            cr.requested_at,
            cr.updated_at AS completed_at,
            cr.status,

            d.food_name,
            d.category,
            d.quantity,
            d.quantity_available,
            d.donation_type,
            d.price,
            d.pickup_location,
            d.donor_name,
            d.image_path,
            d.status AS donation_status,

            donor.name AS donor_account_name,
            donor.email AS donor_email,
            donor.phone AS donor_phone,

            receiver.name AS receiver_name,
            receiver.email AS receiver_email,
            receiver.phone AS receiver_phone

        FROM collection_requests cr

        LEFT JOIN donations d
            ON cr.donation_id = d.id

        LEFT JOIN users donor
            ON d.donor_id = donor.id

        LEFT JOIN users receiver
            ON cr.receiver_id = receiver.id

        WHERE cr.id = ?
          AND cr.status = 'Completed'

        LIMIT 1
    ");

    if ($stmt) {
        $stmt->bind_param("i", $viewId);
        $stmt->execute();

        $viewRecord = $stmt->get_result()->fetch_assoc();

        $stmt->close();
    }
}

// =====================================================
// 9. PAGINATION URL HELPER
// =====================================================

function paginationUrl($pageNumber)
{
    $params = $_GET;
    unset($params['view']);

    $params['page'] = $pageNumber;

    return '?' . http_build_query($params);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Completed Donations | Admin Dashboard</title>

    <link rel="stylesheet" href="../css/admin-dashboard.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>

        .completed-page {
            padding: 25px;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .page-heading h1 {
            margin: 0 0 6px;
            color: #244c37;
            font-size: 27px;
        }

        .page-heading p {
            margin: 0;
            color: #718176;
        }

        .completed-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(150px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .completed-stat {
            background: #fff;
            border: 1px solid #e5eee7;
            border-radius: 14px;
            padding: 18px;
            box-shadow: 0 4px 15px rgba(30, 70, 45, .04);
        }

        .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #eaf4ec;
            color: #34764b;
            font-size: 19px;
            margin-bottom: 12px;
        }

        .completed-stat h3 {
            margin: 0;
            font-size: 25px;
            color: #244c37;
        }

        .completed-stat p {
            margin: 5px 0 0;
            color: #78877c;
            font-size: 13px;
        }

        .completed-panel {
            background: #fff;
            border: 1px solid #e5eee7;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 22px;
            box-shadow: 0 4px 15px rgba(30, 70, 45, .04);
        }

        .filter-form {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
        }

        .filter-form input,
        .filter-form select {
            padding: 11px 13px;
            border: 1px solid #dce7df;
            border-radius: 8px;
            outline: none;
            background: #fff;
            color: #344b3b;
        }

        .filter-form input[name="search"] {
            flex: 1;
            min-width: 200px;
        }

        .filter-form input[type="date"],
        .filter-form select {
            min-width: 145px;
        }

        .btn {
            border: none;
            padding: 10px 15px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }

        .btn-primary {
            background: #34764b;
            color: #fff;
        }

        .btn-primary:hover {
            background: #285f3c;
        }

        .btn-light {
            background: #edf4ee;
            color: #315b3e;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .completed-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        .completed-table th {
            text-align: left;
            padding: 13px 12px;
            color: #6e8073;
            background: #f5f9f5;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .completed-table td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf1ed;
            color: #405447;
            font-size: 13px;
            vertical-align: middle;
        }

        .completed-table tr:last-child td {
            border-bottom: none;
        }

        .food-title {
            font-weight: 600;
            color: #294d36;
        }

        .small-muted {
            display: block;
            color: #89968c;
            font-size: 12px;
            margin-top: 4px;
        }

        .completed-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            background: #e4f4e8;
            color: #286a3d;
            white-space: nowrap;
        }

        .food-image {
            width: 52px;
            height: 52px;
            object-fit: cover;
            border-radius: 8px;
            background: #edf3ed;
        }

        .empty-state {
            text-align: center;
            padding: 45px 15px;
            color: #829087;
        }

        .empty-state i {
            font-size: 38px;
            color: #9db5a2;
        }

        .empty-state h3 {
            color: #3d5946;
            margin-bottom: 5px;
        }

        .pagination {
            display: flex;
            justify-content: center;
            gap: 7px;
            margin-top: 22px;
            flex-wrap: wrap;
        }

        .pagination a,
        .pagination span {
            padding: 8px 12px;
            border-radius: 7px;
            background: #f0f5f0;
            color: #315b3e;
            text-decoration: none;
            font-size: 13px;
        }

        .pagination .active {
            background: #34764b;
            color: #fff;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px;
        }

        .detail-item {
            padding: 14px;
            background: #f6f9f6;
            border-radius: 9px;
        }

        .detail-item label {
            display: block;
            color: #819086;
            font-size: 12px;
            margin-bottom: 6px;
        }

        .detail-item strong {
            color: #345340;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .detail-food-image {
            width: 100%;
            max-width: 250px;
            max-height: 190px;
            object-fit: cover;
            border-radius: 10px;
            margin-bottom: 18px;
        }

        .detail-section-title {
            color: #31533c;
            margin: 25px 0 13px;
        }

        @media (max-width: 1000px) {
            .completed-stats {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 650px) {
            .completed-page {
                padding: 15px;
            }

            .completed-stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .detail-grid {
                grid-template-columns: 1fr;
            }

            .filter-form input,
            .filter-form select {
                width: 100%;
            }
        }

    </style>

</head>

<body class="admin-page">

<div class="admin-container">

    <!-- =================================================
         ADMIN SIDEBAR
    ================================================== -->

    <aside class="admin-sidebar">

        <a href="dashboard.php" class="admin-brand">
            <img src="../hero-images/leaf-logo.png" alt="Food Waste Rescue">
            <span>Food Waste <strong>Rescue</strong></span>
        </a>

        <p class="admin-menu-caption">ADMIN MENU</p>


        <nav class="admin-navigation">

            <a href="dashboard.php" class="admin-nav-link">
                <i class="bi bi-grid"></i>
                Dashboard
            </a>

            <a href="users.php" class="admin-nav-link">
                <i class="bi bi-people"></i>
                Users
            </a>

            <a href="food-posts.php" class="admin-nav-link">
                <i class="bi bi-basket"></i>
                Food Posts
            </a>

            <a href="requests.php" class="admin-nav-link">
                <i class="bi bi-clipboard-check"></i>
                Requests
            </a>

            <a href="reported-posts.php" class="admin-nav-link">
                <i class="bi bi-flag"></i>
                Reported Posts
            </a>

            <a href="completed-donations.php" class="admin-nav-link active">
                <i class="bi bi-check-circle"></i>
                Completed Donations
            </a>

            <a href="settings.php" class="admin-nav-link">
                <i class="bi bi-gear"></i>
                Settings
            </a>

        </nav>

        <div class="admin-sidebar-bottom">
            <a href="logout.php" class="admin-logout">
                <i class="bi bi-box-arrow-left"></i>
                Logout
            </a>
        </div>

    </aside>

    <!-- =================================================
         MAIN CONTENT
    ================================================== -->

    <main class="admin-main">

        <div class="completed-page">

            <?php if ($viewRecord): ?>

                <!-- =========================================
                     SINGLE COMPLETED DONATION DETAILS
                ========================================== -->

                <div class="page-heading">

                    <div>
                        <h1>Completed Donation Details</h1>
                        <p>Full record of this completed collection.</p>
                    </div>

                    <a href="completed-donations.php" class="btn btn-light">
                        <i class="bi bi-arrow-left"></i>
                        Back to Completed Donations
                    </a>

                </div>

                <div class="completed-panel">

                    <div style="margin-bottom:18px;">
                        <span class="completed-badge">
                            <i class="bi bi-check-circle"></i>
                            Completed
                        </span>
                    </div>

                    <?php if (!empty($viewRecord['image_path'])): ?>

                        <img
                            src="../<?= e(ltrim($viewRecord['image_path'], '/')) ?>"
                            alt="Food donation"
                            class="detail-food-image"
                        >

                    <?php endif; ?>

                    <h3 class="detail-section-title">Donation Information</h3>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <label>Request ID</label>
                            <strong>#<?= (int)$viewRecord['request_id'] ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Donation ID</label>
                            <strong>#<?= (int)$viewRecord['donation_id'] ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Food Name</label>
                            <strong><?= e($viewRecord['food_name'] ?? 'Unavailable') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Category</label>
                            <strong><?= e($viewRecord['category'] ?? '—') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Quantity Collected</label>
                            <strong><?= (int)$viewRecord['quantity_requested'] ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Original Donation Quantity</label>
                            <strong><?= (int)($viewRecord['quantity'] ?? 0) ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Donation Type</label>
                            <strong><?= e($viewRecord['donation_type'] ?? '—') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Price Per Unit</label>
                            <strong>
                                <?= e(number_format((float)($viewRecord['price'] ?? 0), 2)) ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Pickup Location</label>
                            <strong><?= e($viewRecord['pickup_location'] ?? '—') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Donation Status</label>
                            <strong><?= e($viewRecord['donation_status'] ?? 'Unavailable') ?></strong>
                        </div>

                    </div>

                    <h3 class="detail-section-title">Donor Information</h3>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <label>Donor Name</label>
                            <strong>
                                <?= e($viewRecord['donor_account_name'] ?: ($viewRecord['donor_name'] ?? 'Unknown')) ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Donor Email</label>
                            <strong><?= e($viewRecord['donor_email'] ?? '—') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Donor Phone</label>
                            <strong><?= e($viewRecord['donor_phone'] ?? '—') ?></strong>
                        </div>

                    </div>

                    <h3 class="detail-section-title">Receiver Information</h3>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <label>Receiver Name</label>
                            <strong><?= e($viewRecord['receiver_name'] ?? 'Unknown') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Receiver Email</label>
                            <strong><?= e($viewRecord['receiver_email'] ?? '—') ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Receiver Phone</label>
                            <strong><?= e($viewRecord['receiver_phone'] ?? '—') ?></strong>
                        </div>

                    </div>

                    <h3 class="detail-section-title">Collection Timeline</h3>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <label>Request Date</label>
                            <strong><?= e($viewRecord['requested_at']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Completion Date</label>
                            <strong><?= e($viewRecord['completed_at']) ?></strong>
                        </div>

                    </div>

                </div>

            <?php else: ?>

                <!-- =========================================
                     PAGE HEADING
                ========================================== -->

                <div class="page-heading">

                    <div>
                        <h1>Completed Donations</h1>
                        <p>Monitor successfully completed food collections.</p>
                    </div>

                </div>

                <!-- =========================================
                     SUMMARY STATISTICS
                ========================================== -->

                <div class="completed-stats">

                    <div class="completed-stat">
                        <div class="stat-icon">
                            <i class="bi bi-check-circle"></i>
                        </div>
                        <h3><?= $completedRequests ?></h3>
                        <p>Completed Requests</p>
                    </div>

                    <div class="completed-stat">
                        <div class="stat-icon">
                            <i class="bi bi-basket"></i>
                        </div>
                        <h3><?= $uniqueDonations ?></h3>
                        <p>Unique Food Posts</p>
                    </div>

                    <div class="completed-stat">
                        <div class="stat-icon">
                            <i class="bi bi-box-seam"></i>
                        </div>
                        <h3><?= $totalQuantity ?></h3>
                        <p>Total Quantity Collected</p>
                    </div>

                    <div class="completed-stat">
                        <div class="stat-icon">
                            <i class="bi bi-people"></i>
                        </div>
                        <h3><?= $totalReceivers ?></h3>
                        <p>Receivers Served</p>
                    </div>

                </div>

                <!-- =========================================
                     SEARCH AND FILTERS
                ========================================== -->

                <div class="completed-panel">

                    <form method="GET" class="filter-form">

                        <input
                            type="text"
                            name="search"
                            placeholder="Search food, donor, receiver or request ID..."
                            value="<?= e($search) ?>"
                        >

                        <select name="category">

                            <option value="">All Categories</option>

                            <?php foreach ($categories as $category): ?>

                                <option
                                    value="<?= e($category) ?>"
                                    <?= $categoryFilter === $category ? 'selected' : '' ?>
                                >
                                    <?= e(ucfirst($category)) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <input
                            type="date"
                            name="start_date"
                            aria-label="Start date"
                            value="<?= e($startDate) ?>"
                        >

                        <input
                            type="date"
                            name="end_date"
                            aria-label="End date"
                            value="<?= e($endDate) ?>"
                        >

                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-search"></i>
                            Search
                        </button>

                        <a href="completed-donations.php" class="btn btn-light">
                            Reset
                        </a>

                    </form>

                </div>

                <!-- =========================================
                     COMPLETED DONATIONS TABLE
                ========================================== -->

                <div class="completed-panel">

                    <h3 style="color:#31533c; margin-top:0;">
                        Completed Collection Records
                    </h3>

                    <div class="table-responsive">

                        <table class="completed-table">

                            <thead>
                                <tr>
                                    <th>Request ID</th>
                                    <th>Food Donation</th>
                                    <th>Donor</th>
                                    <th>Receiver</th>
                                    <th>Quantity</th>
                                    <th>Completion Date</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if ($completedResult && $completedResult->num_rows > 0): ?>

                                <?php while ($record = $completedResult->fetch_assoc()): ?>

                                    <tr>

                                        <td>
                                            #<?= (int)$record['request_id'] ?>
                                        </td>

                                        <td>

                                            <div style="display:flex; gap:10px; align-items:center;">

                                                <?php if (!empty($record['image_path'])): ?>

                                                    <img
                                                        src="../<?= e(ltrim($record['image_path'], '/')) ?>"
                                                        alt="Food"
                                                        class="food-image"
                                                    >

                                                <?php else: ?>

                                                    <div class="food-image"
                                                         style="display:flex; align-items:center; justify-content:center;">
                                                        <i class="bi bi-image"></i>
                                                    </div>

                                                <?php endif; ?>

                                                <div>

                                                    <span class="food-title">
                                                        <?= e($record['food_name'] ?? 'Post unavailable') ?>
                                                    </span>

                                                    <span class="small-muted">
                                                        <?= e($record['category'] ?? '') ?>
                                                    </span>

                                                </div>

                                            </div>

                                        </td>

                                        <td>

                                            <?= e($record['donor_account_name'] ?: ($record['donor_name'] ?? 'Unknown')) ?>

                                            <span class="small-muted">
                                                <?= e($record['donor_email'] ?? '') ?>
                                            </span>

                                        </td>

                                        <td>

                                            <?= e($record['receiver_name'] ?? 'Unknown') ?>

                                            <span class="small-muted">
                                                <?= e($record['receiver_email'] ?? '') ?>
                                            </span>

                                        </td>

                                        <td>
                                            <?= (int)$record['quantity_requested'] ?>
                                        </td>

                                        <td>
                                            <?= e(date('d M Y', strtotime($record['completed_at']))) ?>
                                            <span class="small-muted">
                                                <?= e(date('h:i A', strtotime($record['completed_at']))) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="completed-badge">
                                                <i class="bi bi-check-circle"></i>
                                                Completed
                                            </span>
                                        </td>

                                        <td>

                                            <a
                                                href="completed-donations.php?view=<?= (int)$record['request_id'] ?>"
                                                class="btn btn-light"
                                            >
                                                <i class="bi bi-eye"></i>
                                                View
                                            </a>

                                        </td>

                                    </tr>

                                <?php endwhile; ?>

                            <?php else: ?>

                                <tr>
                                    <td colspan="8">

                                        <div class="empty-state">

                                            <i class="bi bi-check-circle"></i>

                                            <h3>No Completed Donations Found</h3>

                                            <p>
                                                No completed collection records match your search or filters.
                                            </p>

                                        </div>

                                    </td>
                                </tr>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <!-- =====================================
                         PAGINATION
                    ====================================== -->

                    <?php if ($totalPages > 1): ?>

                        <div class="pagination">

                            <?php if ($page > 1): ?>

                                <a href="<?= e(paginationUrl($page - 1)) ?>">
                                    <i class="bi bi-chevron-left"></i>
                                    Previous
                                </a>

                            <?php endif; ?>

                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                                <a
                                    href="<?= e(paginationUrl($i)) ?>"
                                    class="<?= $i === $page ? 'active' : '' ?>"
                                >
                                    <?= $i ?>
                                </a>

                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>

                                <a href="<?= e(paginationUrl($page + 1)) ?>">
                                    Next
                                    <i class="bi bi-chevron-right"></i>
                                </a>

                            <?php endif; ?>

                        </div>

                    <?php endif; ?>

                </div>

            <?php endif; ?>

        </div>

    </main>

</div>

</body>
</html>
