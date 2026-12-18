
<?php
// =====================================================
// ADMIN FOOD POSTS - VIEW, EDIT, DELETE AND RESTORE
// All actions are handled in this single file.
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');
require_once __DIR__ . '/../backend/db.php';

$adminName = $_SESSION['user_name'] ?? 'Administrator';


// =====================================================
// 1. HELPERS
// =====================================================

function fp_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function fp_redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

if (empty($_SESSION['food_posts_csrf'])) {
    $_SESSION['food_posts_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['food_posts_csrf'];


// =====================================================
// 2. FLASH MESSAGES
// =====================================================

$successMessage = $_SESSION['food_posts_success'] ?? '';
$errorMessage = $_SESSION['food_posts_error'] ?? '';

unset(
    $_SESSION['food_posts_success'],
    $_SESSION['food_posts_error']
);


// =====================================================
// 3. PROCESS POST ACTIONS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Invalid form submission. Please refresh the page and try again.');
    }

    $action = $_POST['action'] ?? '';
    $postId = filter_input(INPUT_POST, 'post_id', FILTER_VALIDATE_INT);

    if (!$postId || $postId < 1) {
        $_SESSION['food_posts_error'] = 'Invalid food post ID.';
        fp_redirect('food-posts.php');
    }


    // -------------------------------------------------
    // EDIT / UPDATE FOOD POST
    // -------------------------------------------------

    if ($action === 'update') {

        $foodName = trim($_POST['food_name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $quantity = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT);
        $donationType = $_POST['donation_type'] ?? '';
        $priceInput = trim($_POST['price'] ?? '0');
        $pickupLocation = trim($_POST['pickup_location'] ?? '');
        $donorName = trim($_POST['donor_name'] ?? '');

        $errors = [];

        if ($foodName === '' || mb_strlen($foodName) > 150) {
            $errors[] = 'Enter a food name (maximum 150 characters).';
        }

        if ($category === '' || mb_strlen($category) > 50) {
            $errors[] = 'Enter a valid food category.';
        }

        if ($quantity === false || $quantity < 1) {
            $errors[] = 'Quantity must be at least 1.';
        }

        if (!in_array($donationType, ['Free', 'Paid'], true)) {
            $errors[] = 'Select a valid donation type.';
        }

        if (
            !is_numeric($priceInput) ||
            (float)$priceInput < 0 ||
            (float)$priceInput > 99999999.99
        ) {
            $errors[] = 'Enter a valid price.';
        }

        if ($donationType === 'Free') {
            $price = 0;
        } else {
            $price = (float)$priceInput;

            if ($price <= 0) {
                $errors[] = 'Paid donations must have a price greater than zero.';
            }
        }

        if ($pickupLocation === '' || mb_strlen($pickupLocation) > 255) {
            $errors[] = 'Enter a valid pickup location.';
        }

        if ($donorName === '' || mb_strlen($donorName) > 150) {
            $errors[] = 'Enter a valid donor name.';
        }


        if (empty($errors)) {

            try {

                $conn->begin_transaction();

                // Lock the donation while updating it.
                $checkStmt = $conn->prepare("
                    SELECT quantity, quantity_available
                    FROM donations
                    WHERE id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $checkStmt->bind_param('i', $postId);
                $checkStmt->execute();

                $existingPost = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();

                if (!$existingPost) {
                    throw new Exception('Food post not found.');
                }

                $oldQuantity = (int)$existingPost['quantity'];
                $oldAvailable = (int)$existingPost['quantity_available'];

                // Preserve the quantity already reserved by receivers.
                $reservedQuantity = $oldQuantity - $oldAvailable;

                if ($quantity < $reservedQuantity) {
                    throw new Exception(
                        'New quantity cannot be less than the quantity already reserved (' .
                        $reservedQuantity . ').'
                    );
                }

                $newAvailable = $quantity - $reservedQuantity;

                $updateStmt = $conn->prepare("
                    UPDATE donations
                    SET
                        food_name = ?,
                        category = ?,
                        quantity = ?,
                        quantity_available = ?,
                        donation_type = ?,
                        price = ?,
                        pickup_location = ?,
                        donor_name = ?
                    WHERE id = ?
                ");

                $updateStmt->bind_param(
                    'ssiisdssi',
                    $foodName,
                    $category,
                    $quantity,
                    $newAvailable,
                    $donationType,
                    $price,
                    $pickupLocation,
                    $donorName,
                    $postId
                );

                if (!$updateStmt->execute()) {
                    throw new Exception('Unable to update the food post.');
                }

                $updateStmt->close();

                $conn->commit();

                $_SESSION['food_posts_success'] =
                    'Food post updated successfully.';

            } catch (Throwable $e) {

                $conn->rollback();

                error_log('Food post update error: ' . $e->getMessage());

                $_SESSION['food_posts_error'] = $e->getMessage();
            }

        } else {

            $_SESSION['food_posts_error'] = implode(' ', $errors);
        }

        fp_redirect('food-posts.php?action=edit&id=' . $postId);
    }


    // -------------------------------------------------
    // DELETE / DEACTIVATE FOOD POST
    // -------------------------------------------------

    if ($action === 'delete') {

        $stmt = $conn->prepare("
            UPDATE donations
            SET is_active = 0
            WHERE id = ? AND is_active = 1
        ");

        $stmt->bind_param('i', $postId);
        $stmt->execute();

        if ($stmt->affected_rows > 0) {
            $_SESSION['food_posts_success'] =
                'Food post deactivated successfully. It can be restored later.';
        } else {
            $_SESSION['food_posts_error'] =
                'Food post was not found or is already deactivated.';
        }

        $stmt->close();

        fp_redirect('food-posts.php');
    }


    // -------------------------------------------------
    // RESTORE / ACTIVATE FOOD POST
    // -------------------------------------------------

    if ($action === 'restore') {

        $stmt = $conn->prepare("
            UPDATE donations
            SET is_active = 1
            WHERE id = ? AND is_active = 0
        ");

        $stmt->bind_param('i', $postId);
        $stmt->execute();

        if ($stmt->affected_rows > 0) {
            $_SESSION['food_posts_success'] =
                'Food post restored successfully.';
        } else {
            $_SESSION['food_posts_error'] =
                'Food post was not found or is already active.';
        }

        $stmt->close();

        fp_redirect('food-posts.php');
    }


    $_SESSION['food_posts_error'] = 'Unknown action.';
    fp_redirect('food-posts.php');
}


// =====================================================
// 4. PAGE MODE AND SELECTED POST
// =====================================================

$mode = $_GET['action'] ?? 'list';

if (!in_array($mode, ['list', 'view', 'edit'], true)) {
    $mode = 'list';
}

$selectedPost = null;

if (in_array($mode, ['view', 'edit'], true)) {

    $selectedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

    if (!$selectedId || $selectedId < 1) {
        $_SESSION['food_posts_error'] = 'Invalid food post ID.';
        fp_redirect('food-posts.php');
    }

    $stmt = $conn->prepare("
        SELECT
            d.*,
            u.name AS account_donor_name,
            u.email AS donor_email,
            u.phone AS donor_phone
        FROM donations d
        LEFT JOIN users u ON d.donor_id = u.id
        WHERE d.id = ?
        LIMIT 1
    ");

    $stmt->bind_param('i', $selectedId);
    $stmt->execute();

    $selectedPost = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$selectedPost) {
        $_SESSION['food_posts_error'] = 'Food post not found.';
        fp_redirect('food-posts.php');
    }
}


// =====================================================
// 5. LIST PAGE DATA
// =====================================================

$foodPosts = [];
$categories = [];

$totalPosts = 0;
$activePosts = 0;
$deactivatedPosts = 0;
$availablePosts = 0;
$collectedPosts = 0;

$totalFilteredPosts = 0;
$totalPages = 1;
$page = 1;
$limit = 10;
$offset = 0;

$search = '';
$categoryFilter = '';
$donationStatusFilter = '';
$postStatusFilter = '';

if ($mode === 'list') {

    $search = trim($_GET['search'] ?? '');
    $categoryFilter = trim($_GET['category'] ?? '');
    $donationStatusFilter = trim($_GET['status'] ?? '');
    $postStatusFilter = trim($_GET['post_status'] ?? '');

    $allowedStatuses = [
        'Available',
        'Partially Reserved',
        'Reserved',
        'Collected'
    ];

    if (!in_array($donationStatusFilter, $allowedStatuses, true)) {
        $donationStatusFilter = '';
    }

    if (!in_array($postStatusFilter, ['active', 'inactive'], true)) {
        $postStatusFilter = '';
    }

    // Categories

$categories = [
    'vegetables',
    'bread',
    'meals',
    'fruits',
    'other'
];

    // Statistics

    $statsResult = $conn->query("
        SELECT
            COUNT(*) AS total_posts,
            COALESCE(SUM(is_active = 1), 0) AS active_posts,
            COALESCE(SUM(is_active = 0), 0) AS deactivated_posts,
            COALESCE(SUM(status = 'Available'), 0) AS available_posts,
            COALESCE(SUM(status = 'Collected'), 0) AS collected_posts
        FROM donations
    ");

    if ($statsResult) {
        $stats = $statsResult->fetch_assoc();

        $totalPosts = (int)$stats['total_posts'];
        $activePosts = (int)$stats['active_posts'];
        $deactivatedPosts = (int)$stats['deactivated_posts'];
        $availablePosts = (int)$stats['available_posts'];
        $collectedPosts = (int)$stats['collected_posts'];
    }


    // Build filters

    $where = [];
    $params = [];
    $types = '';

    if ($search !== '') {
        $where[] = "(
            d.food_name LIKE ?
            OR COALESCE(NULLIF(d.donor_name, ''), u.name) LIKE ?
        )";

        $term = '%' . $search . '%';

        $params[] = $term;
        $params[] = $term;
        $types .= 'ss';
    }

    if ($categoryFilter !== '') {
        $where[] = 'd.category = ?';
        $params[] = $categoryFilter;
        $types .= 's';
    }

    if ($donationStatusFilter !== '') {
        $where[] = 'd.status = ?';
        $params[] = $donationStatusFilter;
        $types .= 's';
    }

    if ($postStatusFilter === 'active') {
        $where[] = 'd.is_active = 1';
    } elseif ($postStatusFilter === 'inactive') {
        $where[] = 'd.is_active = 0';
    }

    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';


    // Count filtered posts

    $countStmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM donations d
        LEFT JOIN users u ON d.donor_id = u.id
        {$whereSQL}
    ");

    if ($params) {
        $countStmt->bind_param($types, ...$params);
    }

    $countStmt->execute();

    $totalFilteredPosts = (int)$countStmt
        ->get_result()
        ->fetch_assoc()['total'];

    $countStmt->close();


    // Pagination

    $page = max(1, (int)($_GET['page'] ?? 1));

    $totalPages = max(1, (int)ceil($totalFilteredPosts / $limit));

    $page = min($page, $totalPages);

    $offset = ($page - 1) * $limit;


    // Fetch posts

    $postStmt = $conn->prepare("
        SELECT
            d.*,
            u.name AS account_donor_name
        FROM donations d
        LEFT JOIN users u ON d.donor_id = u.id
        {$whereSQL}
        ORDER BY d.created_at DESC
        LIMIT ? OFFSET ?
    ");

    $queryTypes = $types . 'ii';
    $queryParams = $params;
    $queryParams[] = $limit;
    $queryParams[] = $offset;

    $postStmt->bind_param($queryTypes, ...$queryParams);
    $postStmt->execute();

    $postResult = $postStmt->get_result();

    while ($row = $postResult->fetch_assoc()) {
        $foodPosts[] = $row;
    }

    $postStmt->close();
}


// =====================================================
// 6. PAGE TITLE
// =====================================================

$pageTitle = 'Food Posts Management';

if ($mode === 'view') {
    $pageTitle = 'View Food Post';
} elseif ($mode === 'edit') {
    $pageTitle = 'Edit Food Post';
}

$displayDonor = $selectedPost
    ? (
        !empty($selectedPost['account_donor_name'])
            ? $selectedPost['account_donor_name']
            : $selectedPost['donor_name']
    )
    : '';

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= fp_e($pageTitle) ?> | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet" href="../css/admin-dashboard.css">

    <style>
        /* =====================================
           FOOD POSTS - COMMON
        ===================================== */

        .fp-alert {
            padding: 13px 16px;
            margin-bottom: 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
        }

        .fp-alert.success {
            color: #216b3d;
            background: #eaf7ed;
            border: 1px solid #d1ebd7;
        }

        .fp-alert.error {
            color: #9a3e35;
            background: #fff0ed;
            border: 1px solid #f4d4ce;
        }

        .fp-panel {
            padding: 24px;
            background: #fff;
            border: 1px solid #e5eee5;
            border-radius: 17px;
            box-shadow: 0 6px 22px rgba(35,83,48,.045);
        }

        .fp-panel-heading {
            margin-bottom: 20px;
        }

        .fp-panel-heading h2 {
            margin: 0 0 5px;
            color: #263d2e;
            font-size: 19px;
            font-weight: 750;
        }

        .fp-panel-heading p {
            margin: 0;
            color: #829087;
            font-size: 13px;
        }


        /* =====================================
           STATISTICS
        ===================================== */

        .fp-stat-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 24px;
        }

        .fp-stat {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 18px 15px;
            background: #fff;
            border: 1px solid #e5eee5;
            border-radius: 15px;
        }

        .fp-stat-icon {
            width: 43px;
            height: 43px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 12px;
            font-size: 19px;
        }

        .fp-stat-icon.total { color: #28734a; background: #e9f5ec; }
        .fp-stat-icon.active { color: #23834e; background: #e5f6e9; }
        .fp-stat-icon.inactive { color: #a65b45; background: #fff0eb; }
        .fp-stat-icon.available { color: #477c9c; background: #eaf4fa; }
        .fp-stat-icon.collected { color: #8067a8; background: #f1ecfa; }

        .fp-stat span {
            display: block;
            color: #78877d;
            font-size: 11px;
            font-weight: 600;
        }

        .fp-stat strong {
            display: block;
            margin-top: 3px;
            color: #243c2d;
            font-size: 23px;
        }


        /* =====================================
           FILTERS
        ===================================== */

        .fp-filters {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 20px;
        }

        .fp-search {
            position: relative;
            flex: 1 1 210px;
        }

        .fp-search i {
            position: absolute;
            top: 50%;
            left: 13px;
            transform: translateY(-50%);
            color: #829087;
        }

        .fp-search input,
        .fp-filters select,
        .fp-form-control {
            width: 100%;
            min-height: 43px;
            padding: 10px 12px;
            color: #354b3b;
            background: #fff;
            border: 1px solid #dfe9e0;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 13px;
        }

        .fp-search input {
            padding-left: 37px;
        }

        .fp-search input:focus,
        .fp-filters select:focus,
        .fp-form-control:focus {
            border-color: #70a984;
            box-shadow: 0 0 0 3px rgba(46,139,87,.09);
        }

        .fp-filters select {
            flex: 0 1 155px;
        }


        /* =====================================
           BUTTONS
        ===================================== */

        .fp-btn {
            min-height: 39px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 8px 12px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: .2s ease;
            white-space: nowrap;
        }

        .fp-btn-primary {
            color: #fff;
            background: #236c43;
            border-color: #236c43;
        }

        .fp-btn-primary:hover {
            color: #fff;
            background: #185333;
        }

        .fp-btn-light {
            color: #5f7565;
            background: #f3f7f3;
            border-color: #e1eae1;
        }

        .fp-btn-light:hover {
            color: #236c43;
            background: #eaf4ec;
        }

        .fp-btn-view {
            color: #287248;
            background: #edf6ef;
            border-color: #dcecdf;
        }

        .fp-btn-edit {
            color: #386b91;
            background: #edf5fb;
            border-color: #dceaf5;
        }

        .fp-btn-delete {
            color: #a25443;
            background: #fff0eb;
            border-color: #f3ddd6;
        }

        .fp-btn-restore {
            color: #267347;
            background: #e9f6ed;
            border-color: #d5ebdb;
        }


        /* =====================================
           TABLE
        ===================================== */

        .fp-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .fp-table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
            text-align: left;
        }

        .fp-table th {
            padding: 13px 11px;
            color: #75847a;
            background: #f6f9f6;
            border-bottom: 1px solid #e7eee7;
            font-size: 10px;
            letter-spacing: .4px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .fp-table td {
            padding: 14px 11px;
            color: #45594a;
            border-bottom: 1px solid #edf1ed;
            font-size: 12px;
            vertical-align: middle;
        }

        .fp-table tr:hover td {
            background: #fbfdfb;
        }

        .fp-food-name {
            color: #304536;
            font-weight: 750;
        }

        .fp-food-id {
            display: block;
            margin-top: 4px;
            color: #89958c;
            font-size: 10px;
        }

        .fp-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .fp-active { color: #267347; background: #e9f6ed; }
        .fp-inactive { color: #a25443; background: #fff0eb; }
        .fp-available { color: #267347; background: #e9f6ed; }
        .fp-partial { color: #926c1d; background: #fff5dc; }
        .fp-reserved { color: #356d9c; background: #eaf3fb; }
        .fp-collected { color: #69529a; background: #f0ebfa; }

        .fp-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
        }

        .fp-empty {
            padding: 55px 15px !important;
            text-align: center;
            color: #829087 !important;
        }

        .fp-empty i {
            display: block;
            margin-bottom: 10px;
            font-size: 30px;
        }


        /* =====================================
           PAGINATION
        ===================================== */

        .fp-pagination {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding-top: 20px;
            color: #7d8b81;
            font-size: 12px;
        }

        .fp-pagination-links {
            display: flex;
            gap: 8px;
        }


        /* =====================================
           VIEW DETAILS
        ===================================== */

        .fp-detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .fp-detail {
            padding: 14px;
            background: #f7faf7;
            border: 1px solid #e8f0e8;
            border-radius: 11px;
        }

        .fp-detail label {
            display: block;
            margin-bottom: 6px;
            color: #839087;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .fp-detail strong {
            color: #304536;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .fp-food-image {
            display: block;
            width: 100%;
            max-width: 360px;
            max-height: 260px;
            margin-bottom: 22px;
            object-fit: cover;
            border-radius: 14px;
            border: 1px solid #e5eee5;
        }


        /* =====================================
           EDIT FORM
        ===================================== */

        .fp-edit-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .fp-form-group label {
            display: block;
            margin-bottom: 7px;
            color: #405747;
            font-size: 12px;
            font-weight: 700;
        }

        .fp-form-group.full {
            grid-column: 1 / -1;
        }

        .fp-form-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        .fp-help {
            display: block;
            margin-top: 6px;
            color: #839087;
            font-size: 11px;
        }


        /* =====================================
           RESPONSIVE
        ===================================== */

        @media (max-width: 1200px) {
            .fp-stat-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 768px) {
            .fp-stat-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .fp-panel {
                padding: 16px;
            }

            .fp-filters {
                flex-direction: column;
            }

            .fp-filters > *,
            .fp-search {
                width: 100%;
                flex: 1 1 auto;
            }

            .fp-detail-grid,
            .fp-edit-grid {
                grid-template-columns: 1fr;
            }

            .fp-form-group.full {
                grid-column: auto;
            }

            .fp-pagination {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 420px) {
            .fp-stat-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body class="admin-page">

<div class="admin-container">

    <!-- SIDEBAR -->

    <aside class="admin-sidebar">

        <a href="dashboard.php" class="admin-brand">
            <img src="../hero-images/leaf-logo.png" alt="Food Waste Rescue">
            <span>Food Waste <strong>Rescue</strong></span>
        </a>

        <p class="admin-menu-caption">ADMIN MENU</p>

        <nav class="admin-navigation">

            <a href="dashboard.php" class="admin-nav-link">
                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>
            </a>

            <a href="users.php" class="admin-nav-link">
                <i class="bi bi-people"></i>
                <span>Users</span>
            </a>

            <a href="food-posts.php" class="admin-nav-link active">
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
                    <?= fp_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">
                    <span>Welcome,</span>
                    <strong><?= fp_e($adminName) ?></strong>
                </div>

            </div>

        </header>


        <div class="admin-content">

            <div class="admin-page-heading">
                <div>
                    <h1><?= fp_e($pageTitle) ?></h1>
                    <p>Review and manage food donations shared by the community.</p>
                </div>
            </div>


            <!-- FLASH MESSAGES -->

            <?php if ($successMessage !== ''): ?>
                <div class="fp-alert success">
                    <i class="bi bi-check-circle-fill"></i>
                    <?= fp_e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="fp-alert error">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <?= fp_e($errorMessage) ?>
                </div>
            <?php endif; ?>


            <?php if ($mode === 'list'): ?>


                <!-- STATISTICS -->

                <section class="fp-stat-grid">

                    <div class="fp-stat">
                        <div class="fp-stat-icon total">
                            <i class="bi bi-box-seam"></i>
                        </div>
                        <div>
                            <span>Total Posts</span>
                            <strong><?= $totalPosts ?></strong>
                        </div>
                    </div>

                    <div class="fp-stat">
                        <div class="fp-stat-icon active">
                            <i class="bi bi-check-circle-fill"></i>
                        </div>
                        <div>
                            <span>Active Posts</span>
                            <strong><?= $activePosts ?></strong>
                        </div>
                    </div>

                    <div class="fp-stat">
                        <div class="fp-stat-icon inactive">
                            <i class="bi bi-eye-slash-fill"></i>
                        </div>
                        <div>
                            <span>Deactivated</span>
                            <strong><?= $deactivatedPosts ?></strong>
                        </div>
                    </div>

                    <div class="fp-stat">
                        <div class="fp-stat-icon available">
                            <i class="bi bi-basket-fill"></i>
                        </div>
                        <div>
                            <span>Available</span>
                            <strong><?= $availablePosts ?></strong>
                        </div>
                    </div>

                    <div class="fp-stat">
                        <div class="fp-stat-icon collected">
                            <i class="bi bi-check2-all"></i>
                        </div>
                        <div>
                            <span>Collected</span>
                            <strong><?= $collectedPosts ?></strong>
                        </div>
                    </div>

                </section>


                <!-- FOOD POSTS LIST -->

                <section class="fp-panel">

                    <div class="fp-panel-heading">
                        <h2>All Food Posts</h2>
                        <p><?= $totalFilteredPosts ?> post(s) found</p>
                    </div>


                    <!-- FILTER FORM -->

                    <form method="GET" action="food-posts.php" class="fp-filters">

                        <div class="fp-search">
                            <i class="bi bi-search"></i>
                            <input type="text"
                                   name="search"
                                   placeholder="Search food or donor..."
                                   value="<?= fp_e($search) ?>">
                        </div>


                        <select name="category">
                            <option value="">All Categories</option>

                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= fp_e($cat) ?>"
                                    <?= $categoryFilter === $cat ? 'selected' : '' ?>>
                                    <?= fp_e($cat) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>


                        <select name="status">
                            <option value="">All Donation Statuses</option>

                            <?php foreach (
                                ['Available', 'Partially Reserved', 'Reserved', 'Collected']
                                as $statusOption
                            ): ?>
                                <option value="<?= fp_e($statusOption) ?>"
                                    <?= $donationStatusFilter === $statusOption ? 'selected' : '' ?>>
                                    <?= fp_e($statusOption) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>


                        <select name="post_status">
                            <option value="">All Post Statuses</option>
                            <option value="active"
                                <?= $postStatusFilter === 'active' ? 'selected' : '' ?>>
                                Active
                            </option>
                            <option value="inactive"
                                <?= $postStatusFilter === 'inactive' ? 'selected' : '' ?>>
                                Deactivated
                            </option>
                        </select>


                        <button type="submit" class="fp-btn fp-btn-primary">
                            <i class="bi bi-funnel"></i> Filter
                        </button>

                        <a href="food-posts.php" class="fp-btn fp-btn-light">
                            Reset
                        </a>

                    </form>


                    <!-- TABLE -->

                    <div class="fp-table-wrap">

                        <table class="fp-table">

                            <thead>
                                <tr>
                                    <th>Food Post</th>
                                    <th>Donor</th>
                                    <th>Category</th>
                                    <th>Quantity</th>
                                    <th>Donation Status</th>
                                    <th>Post Status</th>
                                    <th>Posted</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if (empty($foodPosts)): ?>

                                <tr>
                                    <td colspan="8" class="fp-empty">
                                        <i class="bi bi-box-seam"></i>
                                        <strong>No food posts found.</strong>
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($foodPosts as $post): ?>

                                    <?php
                                    $donorDisplay = !empty($post['account_donor_name'])
                                        ? $post['account_donor_name']
                                        : $post['donor_name'];

                                    $active = (int)$post['is_active'] === 1;

                                    $statusClass = match ($post['status']) {
                                        'Available' => 'fp-available',
                                        'Partially Reserved' => 'fp-partial',
                                        'Reserved' => 'fp-reserved',
                                        'Collected' => 'fp-collected',
                                        default => ''
                                    };
                                    ?>

                                    <tr>

                                        <td>
                                            <span class="fp-food-name">
                                                <?= fp_e($post['food_name']) ?>
                                            </span>
                                            <span class="fp-food-id">
                                                ID: #<?= (int)$post['id'] ?>
                                            </span>
                                        </td>

                                        <td><?= fp_e($donorDisplay) ?></td>

                                        <td><?= fp_e($post['category']) ?></td>

                                        <td>
                                            <?= (int)$post['quantity'] ?>
                                            <small>
                                                (<?= (int)$post['quantity_available'] ?> available)
                                            </small>
                                        </td>

                                        <td>
                                            <span class="fp-badge <?= $statusClass ?>">
                                                <?= fp_e($post['status']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?php if ($active): ?>
                                                <span class="fp-badge fp-active">
                                                    <i class="bi bi-check-circle-fill"></i>
                                                    Active
                                                </span>
                                            <?php else: ?>
                                                <span class="fp-badge fp-inactive">
                                                    <i class="bi bi-eye-slash-fill"></i>
                                                    Deactivated
                                                </span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?= date('M d, Y', strtotime($post['created_at'])) ?>
                                        </td>

                                        <td>
                                            <div class="fp-actions">

                                                <a class="fp-btn fp-btn-view"
                                                   href="food-posts.php?action=view&id=<?= (int)$post['id'] ?>"
                                                   title="View">
                                                    <i class="bi bi-eye"></i>
                                                </a>

                                                <a class="fp-btn fp-btn-edit"
                                                   href="food-posts.php?action=edit&id=<?= (int)$post['id'] ?>"
                                                   title="Edit">
                                                    <i class="bi bi-pencil-square"></i>
                                                </a>

                                                <?php if ($active): ?>

                                                    <form method="POST"
                                                          action="food-posts.php"
                                                          onsubmit="return confirm('Deactivate this food post? It will be hidden from new food browsing, once the receiver-side visibility checks are integrated. Existing records will be preserved.');">

                                                        <input type="hidden" name="csrf_token"
                                                               value="<?= fp_e($csrfToken) ?>">

                                                        <input type="hidden" name="post_id"
                                                               value="<?= (int)$post['id'] ?>">

                                                        <input type="hidden" name="action"
                                                               value="delete">

                                                        <button type="submit"
                                                                class="fp-btn fp-btn-delete"
                                                                title="Deactivate">
                                                            <i class="bi bi-trash"></i>
                                                        </button>

                                                    </form>

                                                <?php else: ?>

                                                    <form method="POST"
                                                          action="food-posts.php"
                                                          onsubmit="return confirm('Restore this food post?');">

                                                        <input type="hidden" name="csrf_token"
                                                               value="<?= fp_e($csrfToken) ?>">

                                                        <input type="hidden" name="post_id"
                                                               value="<?= (int)$post['id'] ?>">

                                                        <input type="hidden" name="action"
                                                               value="restore">

                                                        <button type="submit"
                                                                class="fp-btn fp-btn-restore"
                                                                title="Restore">
                                                            <i class="bi bi-arrow-counterclockwise"></i>
                                                        </button>

                                                    </form>

                                                <?php endif; ?>

                                            </div>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>


                    <!-- PAGINATION -->

                    <?php if ($totalFilteredPosts > 0 && $totalPages > 1): ?>

                        <div class="fp-pagination">

                            <span>
                                Showing <?= $offset + 1 ?>
                                -
                                <?= min($offset + $limit, $totalFilteredPosts) ?>
                                of <?= $totalFilteredPosts ?>
                            </span>

                            <div class="fp-pagination-links">

                                <?php if ($page > 1): ?>
                                    <?php $previousQuery = $_GET; $previousQuery['page'] = $page - 1; ?>

                                    <a class="fp-btn fp-btn-light"
                                       href="?<?= fp_e(http_build_query($previousQuery)) ?>">
                                        <i class="bi bi-chevron-left"></i> Previous
                                    </a>
                                <?php endif; ?>

                                <?php if ($page < $totalPages): ?>
                                    <?php $nextQuery = $_GET; $nextQuery['page'] = $page + 1; ?>

                                    <a class="fp-btn fp-btn-light"
                                       href="?<?= fp_e(http_build_query($nextQuery)) ?>">
                                        Next <i class="bi bi-chevron-right"></i>
                                    </a>
                                <?php endif; ?>

                            </div>

                        </div>

                    <?php endif; ?>

                </section>


            <?php elseif ($mode === 'view'): ?>


                <!-- VIEW FOOD POST -->

                <section class="fp-panel">

                    <div class="fp-panel-heading">
                        <h2><?= fp_e($selectedPost['food_name']) ?></h2>
                        <p>Complete information about this food donation.</p>
                    </div>


                    <?php if (!empty($selectedPost['image_path'])): ?>

                        <img class="fp-food-image"
                             src="../<?= fp_e(ltrim($selectedPost['image_path'], '/')) ?>"
                             alt="<?= fp_e($selectedPost['food_name']) ?>"
                             onerror="this.style.display='none'">

                    <?php endif; ?>


                    <div class="fp-detail-grid">

                        <div class="fp-detail">
                            <label>Food Post ID</label>
                            <strong>#<?= (int)$selectedPost['id'] ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Food Name</label>
                            <strong><?= fp_e($selectedPost['food_name']) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Category</label>
                            <strong><?= fp_e($selectedPost['category']) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Donor</label>
                            <strong><?= fp_e($displayDonor) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Donor Email</label>
                            <strong>
                                <?= fp_e($selectedPost['donor_email'] ?: 'Not available') ?>
                            </strong>
                        </div>

                        <div class="fp-detail">
                            <label>Donor Phone</label>
                            <strong>
                                <?= fp_e($selectedPost['donor_phone'] ?: 'Not available') ?>
                            </strong>
                        </div>

                        <div class="fp-detail">
                            <label>Total Quantity</label>
                            <strong><?= (int)$selectedPost['quantity'] ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Available Quantity</label>
                            <strong><?= (int)$selectedPost['quantity_available'] ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Donation Type</label>
                            <strong><?= fp_e($selectedPost['donation_type']) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Price</label>
                            <strong>
                                <?= $selectedPost['donation_type'] === 'Free'
                                    ? 'Free'
                                    : '৳' . number_format((float)$selectedPost['price'], 2) ?>
                            </strong>
                        </div>

                        <div class="fp-detail">
                            <label>Pickup Location</label>
                            <strong><?= fp_e($selectedPost['pickup_location']) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Donation Status</label>
                            <strong><?= fp_e($selectedPost['status']) ?></strong>
                        </div>

                        <div class="fp-detail">
                            <label>Post Status</label>
                            <strong>
                                <?= (int)$selectedPost['is_active'] === 1
                                    ? 'Active'
                                    : 'Deactivated' ?>
                            </strong>
                        </div>

                        <div class="fp-detail">
                            <label>Created Date</label>
                            <strong>
                                <?= date('M d, Y h:i A', strtotime($selectedPost['created_at'])) ?>
                            </strong>
                        </div>

                    </div>


                    <div class="fp-form-actions">

                        <a href="food-posts.php?action=edit&id=<?= (int)$selectedPost['id'] ?>"
                           class="fp-btn fp-btn-primary">
                            <i class="bi bi-pencil-square"></i>
                            Edit Food Post
                        </a>

                        <a href="food-posts.php" class="fp-btn fp-btn-light">
                            <i class="bi bi-arrow-left"></i>
                            Back to Food Posts
                        </a>

                    </div>

                </section>


            <?php elseif ($mode === 'edit'): ?>


                <!-- EDIT FOOD POST -->

                <section class="fp-panel">

                    <div class="fp-panel-heading">
                        <h2>Edit Food Post #<?= (int)$selectedPost['id'] ?></h2>
                        <p>Update the donation information below.</p>
                    </div>


                    <form method="POST" action="food-posts.php">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= fp_e($csrfToken) ?>">

                        <input type="hidden"
                               name="action"
                               value="update">

                        <input type="hidden"
                               name="post_id"
                               value="<?= (int)$selectedPost['id'] ?>">


                        <div class="fp-edit-grid">


                            <div class="fp-form-group">

                                <label for="food_name">Food Name</label>

                                <input class="fp-form-control"
                                       type="text"
                                       id="food_name"
                                       name="food_name"
                                       maxlength="150"
                                       value="<?= fp_e($selectedPost['food_name']) ?>"
                                       required>

                            </div>


                            <div class="fp-form-group">

                                <label for="category">Category</label>

                                <input class="fp-form-control"
                                       type="text"
                                       id="category"
                                       name="category"
                                       maxlength="50"
                                       value="<?= fp_e($selectedPost['category']) ?>"
                                       required>

                            </div>


                            <div class="fp-form-group">

                                <label for="quantity">Total Quantity</label>

                                <input class="fp-form-control"
                                       type="number"
                                       id="quantity"
                                       name="quantity"
                                       min="1"
                                       value="<?= (int)$selectedPost['quantity'] ?>"
                                       required>

                                <span class="fp-help">
                                    Already reserved:
                                    <?= (int)$selectedPost['quantity'] -
                                        (int)$selectedPost['quantity_available'] ?>
                                    . The new quantity cannot be lower than this.
                                </span>

                            </div>


                            <div class="fp-form-group">

                                <label for="donation_type">Donation Type</label>

                                <select class="fp-form-control"
                                        id="donation_type"
                                        name="donation_type"
                                        required>

                                    <option value="Free"
                                        <?= $selectedPost['donation_type'] === 'Free'
                                            ? 'selected' : '' ?>>
                                        Free
                                    </option>

                                    <option value="Paid"
                                        <?= $selectedPost['donation_type'] === 'Paid'
                                            ? 'selected' : '' ?>>
                                        Paid
                                    </option>

                                </select>

                            </div>


                            <div class="fp-form-group">

                                <label for="price">Price (৳)</label>

                                <input class="fp-form-control"
                                       type="number"
                                       id="price"
                                       name="price"
                                       min="0"
                                       max="99999999.99"
                                       step="0.01"
                                       value="<?= fp_e($selectedPost['price']) ?>">

                                <span class="fp-help">
                                    Free donations will automatically have a price of zero.
                                </span>

                            </div>


                            <div class="fp-form-group">

                                <label for="donor_name">Donor Display Name</label>

                                <input class="fp-form-control"
                                       type="text"
                                       id="donor_name"
                                       name="donor_name"
                                       maxlength="150"
                                       value="<?= fp_e($selectedPost['donor_name']) ?>"
                                       required>

                            </div>


                            <div class="fp-form-group full">

                                <label for="pickup_location">Pickup Location</label>

                                <input class="fp-form-control"
                                       type="text"
                                       id="pickup_location"
                                       name="pickup_location"
                                       maxlength="255"
                                       value="<?= fp_e($selectedPost['pickup_location']) ?>"
                                       required>

                            </div>

                        </div>


                        <div class="fp-form-actions">

                            <button type="submit" class="fp-btn fp-btn-primary">
                                <i class="bi bi-check-circle"></i>
                                Save Changes
                            </button>

                            <a href="food-posts.php?action=view&id=<?= (int)$selectedPost['id'] ?>"
                               class="fp-btn fp-btn-light">
                                Cancel
                            </a>

                        </div>

                    </form>

                </section>

            <?php endif; ?>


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


// Keep price disabled for Free donations.
const donationType = document.getElementById('donation_type');
const priceInput = document.getElementById('price');

function updatePriceField() {
    if (!donationType || !priceInput) return;

    const isFree = donationType.value === 'Free';

    priceInput.disabled = isFree;

    if (isFree) {
        priceInput.value = '0.00';
    }
}

if (donationType && priceInput) {
    donationType.addEventListener('change', updatePriceField);
    updatePriceField();
}
</script>

</body>
</html>
