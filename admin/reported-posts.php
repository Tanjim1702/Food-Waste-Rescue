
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
// 2. CSRF TOKEN
// =====================================================

if (empty($_SESSION['reported_posts_csrf'])) {
    $_SESSION['reported_posts_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['reported_posts_csrf'];

// =====================================================
// 3. HELPER FUNCTIONS
// =====================================================

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirectToReports($viewId = null)
{
    $url = 'reported-posts.php';

    if ($viewId) {
        $url .= '?view=' . (int)$viewId;
    }

    header('Location: ' . $url);
    exit;
}

$allowedStatuses = [
    'Pending',
    'Reviewed',
    'Action Taken',
    'Dismissed'
];

$successMessage = '';
$errorMessage = '';

// =====================================================
// 4. HANDLE ADMIN ACTIONS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postedToken = $_POST['csrf_token'] ?? '';

    if (
        empty($postedToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        $_SESSION['reported_posts_error'] =
            'Security verification failed. Please try again.';

        redirectToReports();
    }

    $action = $_POST['action'] ?? '';
    $reportId = (int)($_POST['report_id'] ?? 0);

    if ($reportId <= 0) {
        $_SESSION['reported_posts_error'] = 'Invalid report selected.';
        redirectToReports();
    }

    // -------------------------------------------------
    // A. REVIEW OR DISMISS A REPORT
    // -------------------------------------------------

    if ($action === 'save_review') {

        $newStatus = trim($_POST['status'] ?? '');
        $adminNote = trim($_POST['admin_note'] ?? '');

        if (!in_array($newStatus, ['Reviewed', 'Dismissed'], true)) {

            $_SESSION['reported_posts_error'] =
                'Please select a valid report status.';

            redirectToReports($reportId);
        }

        $stmt = $conn->prepare("
            UPDATE reported_posts
            SET status = ?,
                admin_note = ?,
                reviewed_by = ?,
                reviewed_at = NOW()
            WHERE id = ?
        ");

        if ($stmt) {
            $stmt->bind_param(
                "ssii",
                $newStatus,
                $adminNote,
                $adminId,
                $reportId
            );

            if ($stmt->execute()) {
                $_SESSION['reported_posts_success'] =
                    'Report updated successfully.';
            } else {
                $_SESSION['reported_posts_error'] =
                    'Unable to update the report.';
            }

            $stmt->close();

        } else {
            $_SESSION['reported_posts_error'] =
                'Database error while updating the report.';
        }

        redirectToReports($reportId);
    }

    // -------------------------------------------------
    // B. TAKE ACTION: DEACTIVATE FOOD POST
    // -------------------------------------------------

    elseif ($action === 'take_action') {

        $conn->begin_transaction();

        try {

            // Get the donation connected to this report.
            $stmt = $conn->prepare("
                SELECT donation_id
                FROM reported_posts
                WHERE id = ?
                FOR UPDATE
            ");

            if (!$stmt) {
                throw new Exception('Unable to find the report.');
            }

            $stmt->bind_param("i", $reportId);
            $stmt->execute();

            $result = $stmt->get_result();
            $report = $result->fetch_assoc();
            $stmt->close();

            if (!$report) {
                throw new Exception('Report not found.');
            }

            $donationId = (int)$report['donation_id'];

            // Deactivate the food post without deleting it.
            $stmt = $conn->prepare("
                UPDATE donations
                SET is_active = 0
                WHERE id = ?
            ");

            if (!$stmt) {
                throw new Exception('Unable to deactivate the food post.');
            }

            $stmt->bind_param("i", $donationId);
            $stmt->execute();
            $stmt->close();

            // Update the report status.
            $status = 'Action Taken';
            $note = trim($_POST['admin_note'] ?? '');

            $stmt = $conn->prepare("
                UPDATE reported_posts
                SET status = ?,
                    admin_note = ?,
                    reviewed_by = ?,
                    reviewed_at = NOW()
                WHERE id = ?
            ");

            if (!$stmt) {
                throw new Exception('Unable to update the report.');
            }

            $stmt->bind_param(
                "ssii",
                $status,
                $note,
                $adminId,
                $reportId
            );

            $stmt->execute();
            $stmt->close();

            $conn->commit();

            $_SESSION['reported_posts_success'] =
                'Action completed. The reported food post has been deactivated.';

        } catch (Exception $ex) {

            $conn->rollback();

            $_SESSION['reported_posts_error'] = $ex->getMessage();
        }

        redirectToReports($reportId);
    }

    // -------------------------------------------------
    // C. RESTORE A DEACTIVATED FOOD POST
    // -------------------------------------------------

    elseif ($action === 'restore_post') {

        $conn->begin_transaction();

        try {

            $stmt = $conn->prepare("
                SELECT donation_id
                FROM reported_posts
                WHERE id = ?
                FOR UPDATE
            ");

            if (!$stmt) {
                throw new Exception('Unable to find the report.');
            }

            $stmt->bind_param("i", $reportId);
            $stmt->execute();

            $report = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$report) {
                throw new Exception('Report not found.');
            }

            $donationId = (int)$report['donation_id'];

            $stmt = $conn->prepare("
                UPDATE donations
                SET is_active = 1
                WHERE id = ?
            ");

            if (!$stmt) {
                throw new Exception('Unable to restore the food post.');
            }

            $stmt->bind_param("i", $donationId);
            $stmt->execute();
            $stmt->close();

            $status = 'Reviewed';
            $note = trim($_POST['admin_note'] ?? '');

            $stmt = $conn->prepare("
                UPDATE reported_posts
                SET status = ?,
                    admin_note = ?,
                    reviewed_by = ?,
                    reviewed_at = NOW()
                WHERE id = ?
            ");

            if (!$stmt) {
                throw new Exception('Unable to update the report.');
            }

            $stmt->bind_param(
                "ssii",
                $status,
                $note,
                $adminId,
                $reportId
            );

            $stmt->execute();
            $stmt->close();

            $conn->commit();

            $_SESSION['reported_posts_success'] =
                'Food post restored successfully.';

        } catch (Exception $ex) {

            $conn->rollback();

            $_SESSION['reported_posts_error'] = $ex->getMessage();
        }

        redirectToReports($reportId);
    }

    else {
        $_SESSION['reported_posts_error'] = 'Invalid action.';
        redirectToReports();
    }
}

// =====================================================
// 5. FLASH MESSAGES
// =====================================================

if (isset($_SESSION['reported_posts_success'])) {
    $successMessage = $_SESSION['reported_posts_success'];
    unset($_SESSION['reported_posts_success']);
}

if (isset($_SESSION['reported_posts_error'])) {
    $errorMessage = $_SESSION['reported_posts_error'];
    unset($_SESSION['reported_posts_error']);
}

// =====================================================
// 6. REPORT STATISTICS
// =====================================================

$statsQuery = "
    SELECT
        COUNT(*) AS total_reports,
        SUM(status = 'Pending') AS pending_reports,
        SUM(status = 'Reviewed') AS reviewed_reports,
        SUM(status = 'Action Taken') AS action_taken,
        SUM(status = 'Dismissed') AS dismissed_reports
    FROM reported_posts
";

$statsResult = $conn->query($statsQuery);
$stats = $statsResult ? $statsResult->fetch_assoc() : [];

$totalReports = (int)($stats['total_reports'] ?? 0);
$pendingReports = (int)($stats['pending_reports'] ?? 0);
$reviewedReports = (int)($stats['reviewed_reports'] ?? 0);
$actionTaken = (int)($stats['action_taken'] ?? 0);
$dismissedReports = (int)($stats['dismissed_reports'] ?? 0);

// =====================================================
// 7. SEARCH AND FILTERS
// =====================================================

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$reasonFilter = trim($_GET['reason'] ?? '');

$where = [];

if ($search !== '') {

    $safeSearch = $conn->real_escape_string($search);

    $where[] = "(
        d.food_name LIKE '%$safeSearch%'
        OR reporter.name LIKE '%$safeSearch%'
        OR reporter.email LIKE '%$safeSearch%'
        OR rp.description LIKE '%$safeSearch%'
        OR rp.reason LIKE '%$safeSearch%'
    )";
}

if (in_array($statusFilter, $allowedStatuses, true)) {
    $safeStatus = $conn->real_escape_string($statusFilter);
    $where[] = "rp.status = '$safeStatus'";
}

if ($reasonFilter !== '') {
    $safeReason = $conn->real_escape_string($reasonFilter);
    $where[] = "rp.reason = '$safeReason'";
}

$whereSQL = '';

if (!empty($where)) {
    $whereSQL = 'WHERE ' . implode(' AND ', $where);
}

// =====================================================
// 8. PAGINATION
// =====================================================

$limit = 10;

$page = max(1, (int)($_GET['page'] ?? 1));

$countQuery = "
    SELECT COUNT(*) AS total
    FROM reported_posts rp
    LEFT JOIN donations d ON rp.donation_id = d.id
    LEFT JOIN users reporter ON rp.reporter_id = reporter.id
    $whereSQL
";

$countResult = $conn->query($countQuery);
$totalFiltered = $countResult
    ? (int)$countResult->fetch_assoc()['total']
    : 0;

$totalPages = max(1, (int)ceil($totalFiltered / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $limit;

// =====================================================
// 9. FETCH REPORTED POSTS
// =====================================================

$reportsQuery = "
    SELECT
        rp.*,
        d.food_name,
        d.category,
        d.image_path,
        d.is_active,
        reporter.name AS reporter_name,
        reporter.email AS reporter_email,
        reviewer.name AS reviewer_name

    FROM reported_posts rp

    LEFT JOIN donations d
        ON rp.donation_id = d.id

    LEFT JOIN users reporter
        ON rp.reporter_id = reporter.id

    LEFT JOIN users reviewer
        ON rp.reviewed_by = reviewer.id

    $whereSQL

    ORDER BY
        CASE rp.status
            WHEN 'Pending' THEN 1
            WHEN 'Reviewed' THEN 2
            WHEN 'Action Taken' THEN 3
            WHEN 'Dismissed' THEN 4
            ELSE 5
        END,
        rp.created_at DESC

    LIMIT $limit OFFSET $offset
";

$reportsResult = $conn->query($reportsQuery);

// =====================================================
// 10. FETCH AVAILABLE REPORT REASONS
// =====================================================

$reasons = [];

$reasonResult = $conn->query("
    SELECT DISTINCT reason
    FROM reported_posts
    ORDER BY reason ASC
");

if ($reasonResult) {
    while ($reasonRow = $reasonResult->fetch_assoc()) {
        $reasons[] = $reasonRow['reason'];
    }
}

// =====================================================
// 11. VIEW SINGLE REPORT
// =====================================================

$viewReport = null;
$viewId = (int)($_GET['view'] ?? 0);

if ($viewId > 0) {

    $stmt = $conn->prepare("
        SELECT
            rp.*,
            d.food_name,
            d.category,
            d.image_path,
            d.is_active,
            d.pickup_location,
            reporter.name AS reporter_name,
            reporter.email AS reporter_email,
            reviewer.name AS reviewer_name

        FROM reported_posts rp

        LEFT JOIN donations d
            ON rp.donation_id = d.id

        LEFT JOIN users reporter
            ON rp.reporter_id = reporter.id

        LEFT JOIN users reviewer
            ON rp.reviewed_by = reviewer.id

        WHERE rp.id = ?
        LIMIT 1
    ");

    if ($stmt) {
        $stmt->bind_param("i", $viewId);
        $stmt->execute();

        $viewReport = $stmt->get_result()->fetch_assoc();

        $stmt->close();
    }
}

// =====================================================
// 12. STATUS BADGE CLASS
// =====================================================

function reportStatusClass($status)
{
    switch ($status) {
        case 'Pending':
            return 'pending';

        case 'Reviewed':
            return 'reviewed';

        case 'Action Taken':
            return 'action-taken';

        case 'Dismissed':
            return 'dismissed';

        default:
            return '';
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reported Posts | Admin Dashboard</title>

    <link rel="stylesheet"
          href="../css/admin-dashboard.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        .reported-page {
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

        .report-stats {
            display: grid;
            grid-template-columns: repeat(5, minmax(140px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .report-stat {
            background: #fff;
            border: 1px solid #e5eee7;
            border-radius: 14px;
            padding: 18px;
            box-shadow: 0 4px 15px rgba(30, 70, 45, 0.04);
        }

        .report-stat .stat-icon {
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

        .report-stat h3 {
            margin: 0;
            font-size: 25px;
            color: #244c37;
        }

        .report-stat p {
            margin: 5px 0 0;
            color: #78877c;
            font-size: 13px;
        }

        .report-panel {
            background: #fff;
            border: 1px solid #e5eee7;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 22px;
            box-shadow: 0 4px 15px rgba(30, 70, 45, 0.04);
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

        .filter-form input {
            flex: 1;
            min-width: 200px;
        }

        .filter-form select {
            min-width: 150px;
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

        .btn-danger {
            background: #fce8e7;
            color: #a53e38;
        }

        .btn-warning {
            background: #fff3dc;
            color: #94651b;
        }

        .btn-success {
            background: #e4f4e8;
            color: #286a3d;
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .reports-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        .reports-table th {
            text-align: left;
            padding: 13px 12px;
            color: #6e8073;
            background: #f5f9f5;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .4px;
        }

        .reports-table td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf1ed;
            color: #405447;
            font-size: 13px;
            vertical-align: middle;
        }

        .reports-table tr:last-child td {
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

        .status-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .status-badge.pending {
            background: #fff2d9;
            color: #986713;
        }

        .status-badge.reviewed {
            background: #e6efff;
            color: #37639e;
        }

        .status-badge.action-taken {
            background: #fce8e7;
            color: #a43c37;
        }

        .status-badge.dismissed {
            background: #edf0ed;
            color: #657268;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .alert-success {
            background: #e8f5eb;
            color: #286a3c;
        }

        .alert-error {
            background: #fdebea;
            color: #a33d37;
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

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .detail-item {
            padding: 13px;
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

        .report-description {
            background: #f6f9f6;
            padding: 15px;
            border-radius: 9px;
            color: #46594b;
            line-height: 1.6;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .admin-form {
            margin-top: 22px;
            border-top: 1px solid #e8eee9;
            padding-top: 20px;
        }

        .admin-form label {
            display: block;
            margin: 12px 0 7px;
            color: #47604e;
            font-size: 13px;
            font-weight: 600;
        }

        .admin-form select,
        .admin-form textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #dce7df;
            border-radius: 8px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
        }

        .admin-form textarea {
            min-height: 100px;
            resize: vertical;
        }

        .form-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 15px;
        }

        .food-image {
            width: 55px;
            height: 55px;
            object-fit: cover;
            border-radius: 8px;
            background: #edf3ed;
        }

        .detail-food-image {
            width: 100%;
            max-width: 230px;
            max-height: 180px;
            object-fit: cover;
            border-radius: 10px;
            margin-bottom: 18px;
        }

        @media (max-width: 1100px) {
            .report-stats {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        @media (max-width: 650px) {
            .reported-page {
                padding: 15px;
            }

            .report-stats {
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
<!-- =================================================
     ADMIN SIDEBAR
================================================== -->

<div class="admin-container">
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

    <a href="reported-posts.php" class="admin-nav-link active">
        <i class="bi bi-flag"></i>
        Reported Posts
    </a>

    <a href="completed-donations.php" class="admin-nav-link">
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

        <div class="reported-page">

            <div class="page-heading">

                <div>
                    <h1>Reported Posts</h1>
                    <p>Review reports and manage reported food donations.</p>
                </div>

            </div>

            <!-- FLASH MESSAGES -->

            <?php if ($successMessage): ?>
                <div class="alert alert-success">
                    <i class="bi bi-check-circle"></i>
                    <?= e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage): ?>
                <div class="alert alert-error">
                    <i class="bi bi-exclamation-circle"></i>
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <!-- =================================================
                 REPORT DETAILS VIEW
            ================================================== -->

            <?php if ($viewReport): ?>

                <div class="report-panel">

                    <div class="page-heading">

                        <div>
                            <h1 style="font-size:22px;">
                                Report #<?= (int)$viewReport['id'] ?>
                            </h1>

                            <p>Review the report details and take appropriate action.</p>
                        </div>

                        <a href="reported-posts.php" class="btn btn-light">
                            <i class="bi bi-arrow-left"></i>
                            Back to Reports
                        </a>

                    </div>

                    <div style="margin-bottom:18px;">

                        <span class="status-badge <?= e(reportStatusClass($viewReport['status'])) ?>">
                            <?= e($viewReport['status']) ?>
                        </span>

                    </div>

                    <?php if (!empty($viewReport['image_path'])): ?>

                        <img
                            src="../<?= e(ltrim($viewReport['image_path'], '/')) ?>"
                            alt="Reported food"
                            class="detail-food-image"
                        >

                    <?php endif; ?>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <label>Food Post</label>
                            <strong>
                                <?= e($viewReport['food_name'] ?? 'Food post not found') ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Food Category</label>
                            <strong>
                                <?= e($viewReport['category'] ?? '—') ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Reported By</label>
                            <strong>
                                <?= e($viewReport['reporter_name'] ?? 'Unknown user') ?>
                            </strong>

                            <span class="small-muted">
                                <?= e($viewReport['reporter_email'] ?? '') ?>
                            </span>
                        </div>

                        <div class="detail-item">
                            <label>Reason</label>
                            <strong><?= e($viewReport['reason']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Report Date</label>
                            <strong><?= e($viewReport['created_at']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <label>Food Post Status</label>

                            <strong>
                                <?= ((int)($viewReport['is_active'] ?? 0) === 1)
                                    ? 'Active'
                                    : 'Inactive' ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Pickup Location</label>
                            <strong>
                                <?= e($viewReport['pickup_location'] ?? '—') ?>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <label>Reviewed By</label>
                            <strong>
                                <?= e($viewReport['reviewer_name'] ?? 'Not reviewed yet') ?>
                            </strong>
                        </div>

                    </div>

                    <h3 style="color:#31533c; margin-top:25px;">
                        Report Description
                    </h3>

                    <div class="report-description">
                        <?= e($viewReport['description'] ?: 'No additional description provided.') ?>
                    </div>

                    <h3 style="color:#31533c; margin-top:25px;">
                        Admin Note
                    </h3>

                    <div class="report-description">
                        <?= e($viewReport['admin_note'] ?: 'No Admin note added yet.') ?>
                    </div>

                    <!-- ADMIN ACTION FORM -->

                    <div class="admin-form">

                        <h3 style="color:#31533c; margin-top:0;">
                            Manage This Report
                        </h3>

                        <form method="POST" action="reported-posts.php">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($csrfToken) ?>"
                            >

                            <input
                                type="hidden"
                                name="report_id"
                                value="<?= (int)$viewReport['id'] ?>"
                            >

                            <label for="admin_note">
                                Admin Note
                            </label>

                            <textarea
                                name="admin_note"
                                id="admin_note"
                                placeholder="Write your review or moderation notes..."
                            ><?= e($viewReport['admin_note']) ?></textarea>

                            <div class="form-actions">

                                <button
    type="submit"
    name="action"
    value="save_review"
    class="btn btn-primary"
    onclick="this.form.status.value='Reviewed';"
>
    <i class="bi bi-check-circle"></i>
    Mark as Reviewed
</button>

<button
    type="submit"
    name="action"
    value="save_review"
    class="btn btn-light"
    onclick="this.form.status.value='Dismissed'; return confirm('Dismiss this report?');"
>
    <i class="bi bi-x-circle"></i>
    Dismiss Report
</button>

                                <?php if ((int)($viewReport['is_active'] ?? 0) === 1): ?>

                                    <button
                                        type="submit"
                                        name="action"
                                        value="take_action"
                                        class="btn btn-danger"
                                        onclick="return confirm('Are you sure? This will deactivate the reported food post.');"
                                    >
                                        <i class="bi bi-shield-exclamation"></i>
                                        Take Action
                                    </button>

                                <?php else: ?>

                                    <button
                                        type="submit"
                                        name="action"
                                        value="restore_post"
                                        class="btn btn-success"
                                        onclick="return confirm('Restore this food post?');"
                                    >
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                        Restore Food Post
                                    </button>

                                <?php endif; ?>

                            </div>

                            <input
                                type="hidden"
                                name="status"
                                value="Reviewed"
                            >

                        </form>

                    </div>

                </div>

            <?php else: ?>

                <!-- =================================================
                     STATISTICS
                ================================================== -->

                <div class="report-stats">

                    <div class="report-stat">
                        <div class="stat-icon">
                            <i class="bi bi-flag"></i>
                        </div>
                        <h3><?= $totalReports ?></h3>
                        <p>Total Reports</p>
                    </div>

                    <div class="report-stat">
                        <div class="stat-icon">
                            <i class="bi bi-hourglass-split"></i>
                        </div>
                        <h3><?= $pendingReports ?></h3>
                        <p>Pending</p>
                    </div>

                    <div class="report-stat">
                        <div class="stat-icon">
                            <i class="bi bi-eye"></i>
                        </div>
                        <h3><?= $reviewedReports ?></h3>
                        <p>Reviewed</p>
                    </div>

                    <div class="report-stat">
                        <div class="stat-icon">
                            <i class="bi bi-shield-check"></i>
                        </div>
                        <h3><?= $actionTaken ?></h3>
                        <p>Action Taken</p>
                    </div>

                    <div class="report-stat">
                        <div class="stat-icon">
                            <i class="bi bi-x-circle"></i>
                        </div>
                        <h3><?= $dismissedReports ?></h3>
                        <p>Dismissed</p>
                    </div>

                </div>

                <!-- =================================================
                     SEARCH AND FILTERS
                ================================================== -->

                <div class="report-panel">

                    <form method="GET" class="filter-form">

                        <input
                            type="text"
                            name="search"
                            placeholder="Search food, reporter or description..."
                            value="<?= e($search) ?>"
                        >

                        <select name="status">

                            <option value="">All Statuses</option>

                            <?php foreach ($allowedStatuses as $status): ?>

                                <option
                                    value="<?= e($status) ?>"
                                    <?= $statusFilter === $status ? 'selected' : '' ?>
                                >
                                    <?= e($status) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <select name="reason">

                            <option value="">All Reasons</option>

                            <?php foreach ($reasons as $reason): ?>

                                <option
                                    value="<?= e($reason) ?>"
                                    <?= $reasonFilter === $reason ? 'selected' : '' ?>
                                >
                                    <?= e($reason) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-search"></i>
                            Search
                        </button>

                        <a href="reported-posts.php" class="btn btn-light">
                            Reset
                        </a>

                    </form>

                </div>

                <!-- =================================================
                     REPORTS TABLE
                ================================================== -->

                <div class="report-panel">

                    <h3 style="color:#31533c; margin-top:0;">
                        Report Management
                    </h3>

                    <div class="table-responsive">

                        <table class="reports-table">

                            <thead>
                                <tr>
                                    <th>Report</th>
                                    <th>Food Post</th>
                                    <th>Reported By</th>
                                    <th>Reason</th>
                                    <th>Date</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if ($reportsResult && $reportsResult->num_rows > 0): ?>

                                <?php while ($report = $reportsResult->fetch_assoc()): ?>

                                    <tr>

                                        <td>
                                            #<?= (int)$report['id'] ?>
                                        </td>

                                        <td>

                                            <div style="display:flex; gap:10px; align-items:center;">

                                                <?php if (!empty($report['image_path'])): ?>

                                                    <img
                                                        src="../<?= e(ltrim($report['image_path'], '/')) ?>"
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
                                                        <?= e($report['food_name'] ?? 'Post unavailable') ?>
                                                    </span>

                                                    <span class="small-muted">
                                                        <?= e($report['category'] ?? '') ?>
                                                    </span>
                                                </div>

                                            </div>

                                        </td>

                                        <td>
                                            <?= e($report['reporter_name'] ?? 'Unknown') ?>
                                            <span class="small-muted">
                                                <?= e($report['reporter_email'] ?? '') ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= e($report['reason']) ?>
                                        </td>

                                        <td>
                                            <?= e(date('d M Y', strtotime($report['created_at']))) ?>
                                        </td>

                                        <td>
                                            <span class="status-badge <?= e(reportStatusClass($report['status'])) ?>">
                                                <?= e($report['status']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <a
                                                href="reported-posts.php?view=<?= (int)$report['id'] ?>"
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
                                    <td colspan="7">

                                        <div class="empty-state">

                                            <i class="bi bi-flag"></i>

                                            <h3>No Reports Found</h3>

                                            <p>
                                                There are no reports matching your search or filter.
                                            </p>

                                        </div>

                                    </td>
                                </tr>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <!-- PAGINATION -->

                    <?php if ($totalPages > 1): ?>

                        <div class="pagination">

                            <?php
                            $queryParams = [
                                'search' => $search,
                                'status' => $statusFilter,
                                'reason' => $reasonFilter
                            ];
                            ?>

                            <?php if ($page > 1): ?>

                                <?php
                                $queryParams['page'] = $page - 1;
                                ?>

                                <a href="?<?= e(http_build_query($queryParams)) ?>">
                                    <i class="bi bi-chevron-left"></i>
                                    Previous
                                </a>

                            <?php endif; ?>

                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>

                                <?php
                                $queryParams['page'] = $i;
                                ?>

                                <a
                                    href="?<?= e(http_build_query($queryParams)) ?>"
                                    class="<?= $i === $page ? 'active' : '' ?>"
                                >
                                    <?= $i ?>
                                </a>

                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>

                                <?php
                                $queryParams['page'] = $page + 1;
                                ?>

                                <a href="?<?= e(http_build_query($queryParams)) ?>">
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
