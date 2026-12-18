
<?php

// =====================================================
// 1. AUTHENTICATION AND DATABASE
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Donor');

require_once __DIR__ . '/../backend/db.php';

$donorId = (int) $_SESSION['user_id'];
$donorName = $_SESSION['user_name'] ?? 'Donor';


// =====================================================
// 2. HELPER FUNCTIONS
// =====================================================

function e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function redirectToRequests($status = 'all')
{
    header(
        'Location: requests.php?status=' . urlencode($status)
    );
    exit;
}


// =====================================================
// 3. CSRF PROTECTION
// =====================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];


// =====================================================
// 4. REQUEST FILTER
// =====================================================

$allowedFilters = [
    'all',
    'Pending',
    'Approved',
    'Rejected',
    'Cancelled',
    'Completed'
];

$filter = $_GET['status'] ?? 'all';

if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}


// =====================================================
// 5. HANDLE REQUEST ACTIONS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    $requestId = filter_input(
        INPUT_POST,
        'request_id',
        FILTER_VALIDATE_INT
    );

    $submittedToken = $_POST['csrf_token'] ?? '';

    $returnFilter = $_POST['return_filter'] ?? 'all';

    if (!in_array($returnFilter, $allowedFilters, true)) {
        $returnFilter = 'all';
    }

    $transactionStarted = false;
    try {

        // ---------------------------------------------
        // A. VERIFY CSRF TOKEN
        // ---------------------------------------------

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new RuntimeException(
                'Your session token is invalid. Refresh the page and try again.'
            );
        }

        // ---------------------------------------------
        // B. VALIDATE REQUEST
        // ---------------------------------------------

        if (!$requestId || $requestId < 1) {
            throw new RuntimeException(
                'Invalid collection request.'
            );
        }

        if (!in_array(
            $action,
            ['approve', 'reject', 'complete'],
            true
        )) {
            throw new RuntimeException(
                'Invalid request action.'
            );
        }

        // ---------------------------------------------
        // C. FIND ASSOCIATED DONATION
        // ---------------------------------------------

        $lookup = $conn->prepare(
            "SELECT donation_id
             FROM collection_requests
             WHERE id = ?
             LIMIT 1"
        );

        if (!$lookup) {
            throw new RuntimeException(
                'Could not locate the collection request.'
            );
        }

        $lookup->bind_param('i', $requestId);
        $lookup->execute();

        $lookupResult = $lookup->get_result()->fetch_assoc();

        $lookup->close();

        if (!$lookupResult) {
            throw new RuntimeException(
                'Collection request not found.'
            );
        }

        $donationId = (int) $lookupResult['donation_id'];

        // ---------------------------------------------
        // D. START TRANSACTION
        // ---------------------------------------------

        $conn->begin_transaction();
        $transactionStarted = true;

        // ---------------------------------------------
        // E. LOCK DONATION AND VERIFY OWNERSHIP
        // ---------------------------------------------

        $lockDonation = $conn->prepare(
            "SELECT
                id,
                quantity,
                quantity_available,
                status
             FROM donations
             WHERE id = ? AND donor_id = ?
             FOR UPDATE"
        );

        if (!$lockDonation) {
            throw new RuntimeException(
                'Could not verify donation ownership.'
            );
        }

        $lockDonation->bind_param(
            'ii',
            $donationId,
            $donorId
        );

        $lockDonation->execute();

        $donation = $lockDonation
            ->get_result()
            ->fetch_assoc();

        $lockDonation->close();

        if (!$donation) {
            throw new RuntimeException(
                'You do not have permission to manage this request.'
            );
        }

        // ---------------------------------------------
        // F. LOCK COLLECTION REQUEST
        // ---------------------------------------------

        $lockRequest = $conn->prepare(
            "SELECT
                id,
                donation_id,
                receiver_id,
                quantity_requested,
                status
             FROM collection_requests
             WHERE id = ? AND donation_id = ?
             FOR UPDATE"
        );

        if (!$lockRequest) {
            throw new RuntimeException(
                'Could not verify collection request.'
            );
        }

        $lockRequest->bind_param(
            'ii',
            $requestId,
            $donationId
        );

        $lockRequest->execute();

        $request = $lockRequest
            ->get_result()
            ->fetch_assoc();

        $lockRequest->close();

        if (!$request) {
            throw new RuntimeException(
                'Collection request not found.'
            );
        }

        $requestStatus = $request['status'];

        $requestedQuantity = (int) $request['quantity_requested'];

        $availableQuantity = (int) $donation['quantity_available'];

        $totalQuantity = (int) $donation['quantity'];

        // =============================================
        // 6. APPROVE REQUEST
        // =============================================

        if ($action === 'approve') {

            if ($requestStatus !== 'Pending') {
                throw new RuntimeException(
                    'Only pending requests can be approved.'
                );
            }

            if ($requestedQuantity < 1) {
                throw new RuntimeException(
                    'The requested quantity is invalid.'
                );
            }

            if ($requestedQuantity > $availableQuantity) {
                throw new RuntimeException(
                    'Insufficient food quantity available. '
                    . 'Currently available: '
                    . $availableQuantity
                    . '.'
                );
            }

            if ($donation['status'] === 'Collected') {
                throw new RuntimeException(
                    'This donation has already been collected.'
                );
            }

            // Reserve the requested quantity.
            $newAvailable = $availableQuantity - $requestedQuantity;

            // Recalculate donation status.
            if ($newAvailable === 0) {

                $newDonationStatus = 'Reserved';

            } elseif ($newAvailable < $totalQuantity) {

                $newDonationStatus = 'Partially Reserved';

            } else {

                $newDonationStatus = 'Available';

            }

            // Update donation availability.
            $updateDonation = $conn->prepare(
                "UPDATE donations
                 SET quantity_available = ?, status = ?
                 WHERE id = ? AND donor_id = ?"
            );

            if (!$updateDonation) {
                throw new RuntimeException(
                    'Could not update donation availability.'
                );
            }

            $updateDonation->bind_param(
                'isii',
                $newAvailable,
                $newDonationStatus,
                $donationId,
                $donorId
            );

            if (!$updateDonation->execute()) {
                throw new RuntimeException(
                    'Could not reserve the requested quantity.'
                );
            }

            $updateDonation->close();

            // Update collection request.
            $updateRequest = $conn->prepare(
                "UPDATE collection_requests
                 SET status = 'Approved'
                 WHERE id = ? AND status = 'Pending'"
            );

            if (!$updateRequest) {
                throw new RuntimeException(
                    'Could not approve collection request.'
                );
            }

            $updateRequest->bind_param('i', $requestId);

            if (
                !$updateRequest->execute() ||
                $updateRequest->affected_rows !== 1
            ) {
                throw new RuntimeException(
                    'Request approval failed.'
                );
            }

            $updateRequest->close();

            $_SESSION['request_flash'] = [
                'type' => 'success',
                'message' => 'Collection request approved successfully.'
            ];
        }

        // =============================================
        // 7. REJECT REQUEST
        // =============================================

        elseif ($action === 'reject') {

            if ($requestStatus !== 'Pending') {
                throw new RuntimeException(
                    'Only pending requests can be rejected.'
                );
            }

            $updateRequest = $conn->prepare(
                "UPDATE collection_requests
                 SET status = 'Rejected'
                 WHERE id = ? AND status = 'Pending'"
            );

            if (!$updateRequest) {
                throw new RuntimeException(
                    'Could not prepare request rejection.'
                );
            }

            $updateRequest->bind_param('i', $requestId);

            if (
                !$updateRequest->execute() ||
                $updateRequest->affected_rows !== 1
            ) {
                throw new RuntimeException(
                    'Could not reject collection request.'
                );
            }

            $updateRequest->close();

            // Rejection does not change available quantity.

            $_SESSION['request_flash'] = [
                'type' => 'success',
                'message' => 'Collection request rejected.'
            ];
        }

        // =============================================
        // 8. COMPLETE COLLECTION
        // =============================================

        elseif ($action === 'complete') {

            if ($requestStatus !== 'Approved') {
                throw new RuntimeException(
                    'Only approved requests can be marked as completed.'
                );
            }

            $updateRequest = $conn->prepare(
                "UPDATE collection_requests
                 SET status = 'Completed'
                 WHERE id = ? AND status = 'Approved'"
            );

            if (!$updateRequest) {
                throw new RuntimeException(
                    'Could not prepare collection completion.'
                );
            }

            $updateRequest->bind_param('i', $requestId);

            if (
                !$updateRequest->execute() ||
                $updateRequest->affected_rows !== 1
            ) {
                throw new RuntimeException(
                    'Could not complete the collection.'
                );
            }

            $updateRequest->close();

            // Calculate total quantity actually collected.
            $completedQuery = $conn->prepare(
                "SELECT COALESCE(
                    SUM(quantity_requested), 0
                 ) AS completed_quantity
                 FROM collection_requests
                 WHERE donation_id = ?
                 AND status = 'Completed'"
            );

            if (!$completedQuery) {
                throw new RuntimeException(
                    'Could not verify completed collections.'
                );
            }

            $completedQuery->bind_param(
                'i',
                $donationId
            );

            $completedQuery->execute();

            $completedQuantity = (int) $completedQuery
                ->get_result()
                ->fetch_assoc()['completed_quantity'];

            $completedQuery->close();

            // A donation is Collected only when its
            // entire original quantity has been collected.

            if ($completedQuantity >= $totalQuantity) {

                $newDonationStatus = 'Collected';

            } elseif ($availableQuantity === 0) {

                $newDonationStatus = 'Reserved';

            } elseif ($availableQuantity < $totalQuantity) {

                $newDonationStatus = 'Partially Reserved';

            } else {

                $newDonationStatus = 'Available';

            }

            $updateDonation = $conn->prepare(
                "UPDATE donations
                 SET status = ?
                 WHERE id = ? AND donor_id = ?"
            );

            if (!$updateDonation) {
                throw new RuntimeException(
                    'Could not update donation status.'
                );
            }

            $updateDonation->bind_param(
                'sii',
                $newDonationStatus,
                $donationId,
                $donorId
            );

            if (!$updateDonation->execute()) {
                throw new RuntimeException(
                    'Could not update donation status.'
                );
            }

            $updateDonation->close();

            $_SESSION['request_flash'] = [
                'type' => 'success',
                'message' => 'Collection marked as completed successfully.'
            ];
        }

        // ---------------------------------------------
        // 9. COMMIT TRANSACTION
        // ---------------------------------------------

        $conn->commit();
        $transactionStarted = false;

    } catch (Throwable $exception) {

        // Roll back incomplete operations.
if ($transactionStarted) {
    $conn->rollback();
}
        $_SESSION['request_flash'] = [
            'type' => 'error',
            'message' => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'An unexpected error occurred. Please try again.'
        ];

        if (!$exception instanceof RuntimeException) {
            error_log(
                'Collection request operation failed: '
                . $exception->getMessage()
            );
        }
    }

    redirectToRequests($returnFilter);
}


// =====================================================
// 10. GET FLASH MESSAGE
// =====================================================

$flash = $_SESSION['request_flash'] ?? null;

unset($_SESSION['request_flash']);


// =====================================================
// 11. GET REQUEST SUMMARY
// =====================================================

$summary = [
    'total' => 0,
    'Pending' => 0,
    'Approved' => 0,
    'Rejected' => 0,
    'Cancelled' => 0,
    'Completed' => 0
];

$summarySql = "
    SELECT
        cr.status,
        COUNT(*) AS total
    FROM collection_requests cr
    INNER JOIN donations d
        ON cr.donation_id = d.id
    WHERE d.donor_id = ?
    GROUP BY cr.status
";

$summaryStmt = $conn->prepare($summarySql);

if (!$summaryStmt) {
    error_log('Request summary query failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load collection requests.');
}

$summaryStmt->bind_param('i', $donorId);
$summaryStmt->execute();

$summaryResult = $summaryStmt->get_result();

while ($row = $summaryResult->fetch_assoc()) {

    $status = $row['status'];
    $count = (int) $row['total'];

    if (isset($summary[$status])) {
        $summary[$status] = $count;
    }

    $summary['total'] += $count;
}

$summaryStmt->close();


// =====================================================
// 12. FETCH DONOR COLLECTION REQUESTS
// =====================================================

$sql = "
    SELECT
        cr.id AS request_id,
        cr.donation_id,
        cr.receiver_id,
        cr.quantity_requested,
        cr.status AS request_status,
        cr.requested_at,
        cr.updated_at,

        d.food_name,
        d.category,
        d.quantity,
        d.quantity_available,
        d.donation_type,
        d.price,
        d.pickup_location,
        d.image_path,
        d.status AS donation_status,

        u.name AS receiver_name,
        u.email AS receiver_email,
        u.phone AS receiver_phone,
        u.organisation_type

    FROM collection_requests cr

    INNER JOIN donations d
        ON cr.donation_id = d.id

    INNER JOIN users u
        ON cr.receiver_id = u.id

    WHERE d.donor_id = ?
";

if ($filter !== 'all') {
    $sql .= " AND cr.status = ?";
}

$sql .= " ORDER BY cr.requested_at DESC, cr.id DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Request list query failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load collection requests.');
}

if ($filter !== 'all') {

    $stmt->bind_param(
        'is',
        $donorId,
        $filter
    );

} else {

    $stmt->bind_param(
        'i',
        $donorId
    );

}

$stmt->execute();

$result = $stmt->get_result();

$requests = [];

while ($row = $result->fetch_assoc()) {
    $requests[] = $row;
}

$stmt->close();


// =====================================================
// 13. STATUS BADGE HELPER
// =====================================================

function statusClass($status)
{
    $classes = [
        'Pending' => 'pending',
        'Approved' => 'approved',
        'Rejected' => 'rejected',
        'Cancelled' => 'cancelled',
        'Completed' => 'completed'
    ];

    return $classes[$status] ?? 'pending';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Requests | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet"
          href="../css/donor-requests.css">

    <style>

        /* =====================================
           FLASH MESSAGES
        ===================================== */

        .request-alert {
            padding: 14px 17px;
            margin-bottom: 20px;
            border-radius: 8px;
            font-size: 13px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .request-alert.success {
            background: #eff8ed;
            border: 1px solid #d3e9ce;
            color: #28783a;
        }

        .request-alert.error {
            background: #fff1ef;
            border: 1px solid #f0d0ca;
            color: #a43d32;
        }

        /* =====================================
           REQUEST CARDS
        ===================================== */

        .request-card {
            display: grid;
            grid-template-columns: 130px minmax(0, 1fr);
            gap: 20px;
            padding: 20px 0;
            border-bottom: 1px solid #edf0ec;
        }

        .request-image {
            width: 130px;
            height: 120px;
            border-radius: 8px;
            object-fit: cover;
            background: #f1f6ef;
        }

        .request-image-placeholder {
            width: 130px;
            height: 120px;
            display: grid;
            place-items: center;
            border-radius: 8px;
            background: #f1f6ef;
            color: #79a47c;
            font-size: 30px;
        }

        .request-main {
            min-width: 0;
        }

        .request-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
        }

        .request-top h3 {
            font-family: "Playfair Display", serif;
            font-size: 18px;
            color: #194623;
            margin-bottom: 5px;
        }

        .request-reference {
            color: #89938a;
            font-size: 11px;
        }

        .request-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .request-badge.pending {
            background: #fff5d9;
            color: #9b741b;
        }

        .request-badge.approved {
            background: #e7f1fa;
            color: #39749d;
        }

        .request-badge.rejected {
            background: #fff0ed;
            color: #a94a3d;
        }

        .request-badge.cancelled {
            background: #f0f1f0;
            color: #687169;
        }

        .request-badge.completed {
            background: #e6f3e5;
            color: #347d3b;
        }

        .request-details-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px 18px;
            margin-top: 16px;
        }

        .request-detail {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .request-detail span {
            color: #879188;
            font-size: 10px;
        }

        .request-detail strong {
            color: #34533a;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .request-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 9px;
            margin-top: 18px;
        }

        .request-action-form {
            display: inline-flex;
            margin: 0;
        }

        .request-action-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 9px 13px;
            border-radius: 6px;
            border: 1px solid transparent;
            font-family: "DM Sans", sans-serif;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .approve-button {
            background: #449849;
            color: #fff;
        }

        .approve-button:hover {
            background: #347e3b;
        }

        .reject-button {
            background: #fff;
            color: #b64b40;
            border-color: #edcfca;
        }

        .reject-button:hover {
            background: #fff2ef;
        }

        .complete-button {
            background: #e8f3e6;
            color: #347d3b;
            border-color: #d0e5cc;
        }

        .complete-button:hover {
            background: #dcefd9;
        }

        .request-empty {
            min-height: 270px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 25px;
        }

        .request-empty h3 {
            font-family: "Playfair Display", serif;
            color: #214c2a;
            margin: 14px 0 8px;
        }

        .request-empty p {
            max-width: 420px;
            color: #828c83;
            font-size: 13px;
            line-height: 1.7;
        }

        .request-meta {
            margin-top: 12px;
            color: #89938a;
            font-size: 10px;
        }

        .request-guidelines {
            margin-top: 20px;
        }

        @media (max-width: 700px) {

            .request-card {
                grid-template-columns: 85px minmax(0, 1fr);
                gap: 12px;
            }

            .request-image,
            .request-image-placeholder {
                width: 85px;
                height: 85px;
            }

            .request-top {
                flex-direction: column;
            }

            .request-details-grid {
                grid-template-columns: 1fr;
            }

            .request-actions {
                align-items: stretch;
            }

            .request-action-form {
                flex: 1;
            }

            .request-action-button {
                width: 100%;
            }

        }

    </style>

</head>


<body>

<div class="dashboard-container">


    <!-- =====================================
         SIDEBAR
    ====================================== -->

    <aside class="sidebar">

        <a href="dashboard.php" class="brand">

            <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue Logo">

            <span class="brand-name">
                Food Waste<br>
                <strong>Rescue</strong>
            </span>

        </a>


        <div class="sidebar-label">
            DONOR MENU
        </div>


        <nav class="sidebar-menu">

            <a href="dashboard.php" class="menu-link">
                <i class="bi bi-grid"></i>
                <span>Dashboard</span>
            </a>

            <a href="my-food-posts.php" class="menu-link">
                <i class="bi bi-egg-fried"></i>
                <span>My Food Posts</span>
            </a>

            <a href="requests.php" class="menu-link active">
                <i class="bi bi-inbox"></i>
                <span>Requests</span>
            </a>

            <a href="chat.php">
    <i class="bi bi-chat-dots"></i>
    <span>Messages</span>
</a>

            <a href="profile.php" class="menu-link">
                <i class="bi bi-person-circle"></i>
                <span>Profile</span>
            </a>

        </nav>


        <div class="sidebar-bottom">

            <div class="sidebar-note">

                <i class="bi bi-heart-fill"></i>

                <p>
                    Every meal saved is a step
                    towards a world without food waste.
                </p>

            </div>

            <a href="logout.php" class="logout-link">

                <i class="bi bi-box-arrow-right"></i>

                <span>Logout</span>

            </a>

        </div>

    </aside>


    <!-- =====================================
         MAIN CONTENT
    ====================================== -->

    <main class="main-content">


        <!-- TOP HEADER -->

        <header class="top-header">

            <div class="mobile-brand">

                <img src="../hero-images/leaf-logo.png"
                     alt="Food Waste Rescue">

                <span>Food Waste Rescue</span>

            </div>


            <div class="header-right">

                <button class="notification-button"
                        type="button"
                        aria-label="Notifications">

                    <i class="bi bi-bell"></i>

                </button>


                <div class="user-info">

                    <div class="user-icon">
                        <i class="bi bi-person-fill"></i>
                    </div>

                    <div class="user-details">

                        <strong><?= e($donorName) ?></strong>

                        <span>Donor Account</span>

                    </div>

                    <i class="bi bi-chevron-down user-chevron"></i>

                </div>

            </div>

        </header>


        <!-- PAGE CONTENT -->

        <div class="content-wrapper">


            <!-- FLASH MESSAGE -->

            <?php if ($flash): ?>

                <div class="request-alert <?= e($flash['type']) ?>"
                     role="status">

                    <i class="bi bi-info-circle-fill"></i>

                    <?= e($flash['message']) ?>

                </div>

            <?php endif; ?>


            <!-- PAGE HEADING -->

            <section class="page-heading">

                <div class="heading-text">

                    <p class="page-label">
                        DONOR WORKSPACE
                    </p>

                    <h1>
                        Collection Requests
                    </h1>

                    <p class="page-description">

                        Review and manage requests from people
                        interested in collecting your donated food.

                    </p>

                </div>

            </section>


            <!-- =================================
                 REQUEST SUMMARY
            ================================== -->

            <section class="request-summary">


                <article class="summary-card">

                    <div class="summary-info">

                        <p>Total Requests</p>

                        <h2><?= $summary['total'] ?></h2>

                        <span>All received requests</span>

                    </div>

                    <div class="summary-icon green-icon">
                        <i class="bi bi-inbox"></i>
                    </div>

                </article>


                <article class="summary-card">

                    <div class="summary-info">

                        <p>Pending</p>

                        <h2><?= $summary['Pending'] ?></h2>

                        <span>Awaiting your response</span>

                    </div>

                    <div class="summary-icon yellow-icon">
                        <i class="bi bi-clock-history"></i>
                    </div>

                </article>


                <article class="summary-card">

                    <div class="summary-info">

                        <p>Approved</p>

                        <h2><?= $summary['Approved'] ?></h2>

                        <span>Approved for collection</span>

                    </div>

                    <div class="summary-icon blue-icon">
                        <i class="bi bi-check-circle"></i>
                    </div>

                </article>


                <article class="summary-card">

                    <div class="summary-info">

                        <p>Completed</p>

                        <h2><?= $summary['Completed'] ?></h2>

                        <span>Successfully collected</span>

                    </div>

                    <div class="summary-icon purple-icon">
                        <i class="bi bi-check2-all"></i>
                    </div>

                </article>


            </section>


            <!-- =================================
                 REQUEST MANAGEMENT
            ================================== -->

            <section class="requests-section">


                <div class="section-heading">

                    <div>

                        <h2>Received Requests</h2>

                        <p>
                            View and manage collection requests
                            for your food donations.
                        </p>

                    </div>

                </div>


                <!-- FILTER BAR -->

                <div class="filter-bar">

                    <div class="filter-options">

                        <?php

                        $filters = [
                            'all' => 'All Requests',
                            'Pending' => 'Pending',
                            'Approved' => 'Approved',
                            'Rejected' => 'Rejected',
                            'Cancelled' => 'Cancelled',
                            'Completed' => 'Completed'
                        ];

                        foreach ($filters as $value => $label):

                        ?>

                            <a
                                href="requests.php?status=<?= urlencode($value) ?>"
                                class="filter-button <?= $filter === $value ? 'active' : '' ?>"
                            >

                                <?= e($label) ?>

                            </a>

                        <?php endforeach; ?>

                    </div>


                    <div class="sort-option">

                        <i class="bi bi-sort-down"></i>

                        <span>Newest First</span>

                    </div>

                </div>


                <!-- =================================
                     REQUEST LIST
                ================================== -->

                <div class="requests-container">


                    <?php if (empty($requests)): ?>


                        <div class="request-empty">

                            <div class="empty-icon">

                                <i class="bi bi-inbox"></i>

                            </div>


                            <h3>

                                <?php if ($filter === 'all'): ?>

                                    No Collection Requests Yet

                                <?php else: ?>

                                    No <?= e($filter) ?> Requests

                                <?php endif; ?>

                            </h3>


                            <p>

                                <?php if ($filter === 'all'): ?>

                                    When someone requests to collect
                                    your donated food, their request
                                    details will appear here.

                                <?php else: ?>

                                    There are currently no requests
                                    matching this status.

                                <?php endif; ?>

                            </p>


                            <a href="my-food-posts.php"
                               class="empty-state-button">

                                <i class="bi bi-egg-fried"></i>

                                View My Food Posts

                            </a>

                        </div>


                    <?php else: ?>


                        <?php foreach ($requests as $request): ?>


                            <article class="request-card">


                                <!-- FOOD IMAGE -->

                                <div>

                                    <?php if (!empty($request['image_path'])): ?>

                                        <img
                                            class="request-image"
                                            src="../<?= e($request['image_path']) ?>"
                                            alt="<?= e($request['food_name']) ?>"
                                        >

                                    <?php else: ?>

                                        <div class="request-image-placeholder">

                                            <i class="bi bi-egg-fried"></i>

                                        </div>

                                    <?php endif; ?>

                                </div>


                                <!-- REQUEST INFORMATION -->

                                <div class="request-main">


                                    <div class="request-top">

                                        <div>

                                            <h3>
                                                <?= e($request['food_name']) ?>
                                            </h3>

                                            <p class="request-reference">

                                                Request #<?= (int) $request['request_id'] ?>

                                                &nbsp; | &nbsp;

                                                Donation #<?= (int) $request['donation_id'] ?>

                                            </p>

                                        </div>


                                        <span class="request-badge <?= statusClass($request['request_status']) ?>">

                                            <?= e($request['request_status']) ?>

                                        </span>

                                    </div>


                                    <!-- DETAILS -->

                                    <div class="request-details-grid">


                                        <div class="request-detail">

                                            <span>Receiver</span>

                                            <strong>
                                                <?= e($request['receiver_name']) ?>
                                            </strong>

                                        </div>


                                        <div class="request-detail">

                                            <span>Requested Quantity</span>

                                            <strong>
                                                <?= (int) $request['quantity_requested'] ?>
                                                units
                                            </strong>

                                        </div>


                                        <div class="request-detail">

                                            <span>Receiver Email</span>

                                            <strong>
                                                <?= e($request['receiver_email']) ?>
                                            </strong>

                                        </div>


                                        <div class="request-detail">

                                            <span>Receiver Phone</span>

                                            <strong>
                                                <?= e($request['receiver_phone']) ?>
                                            </strong>

                                        </div>


                                        <div class="request-detail">

                                            <span>Pickup Location</span>

                                            <strong>
                                                <?= e($request['pickup_location']) ?>
                                            </strong>

                                        </div>


                                        <div class="request-detail">

                                            <span>Available Food Quantity</span>

                                            <strong>
                                                <?= (int) $request['quantity_available'] ?>
                                                units
                                            </strong>

                                        </div>


                                    </div>


                                    <p class="request-meta">

                                        Requested on:

                                        <?= e(date(
                                            'd M Y, h:i A',
                                            strtotime($request['requested_at'])
                                        )) ?>

                                    </p>


                                    <!-- =================================
                                         REQUEST ACTIONS
                                    ================================== -->

                                    <div class="request-actions">


                                        <?php if ($request['request_status'] === 'Pending'): ?>


                                            <!-- APPROVE -->

                                            <form
                                                method="POST"
                                                class="request-action-form"
                                                onsubmit="return confirm('Approve this collection request? The requested quantity will be reserved.');"
                                            >

                                                <input type="hidden"
                                                       name="csrf_token"
                                                       value="<?= e($csrfToken) ?>">

                                                <input type="hidden"
                                                       name="request_id"
                                                       value="<?= (int) $request['request_id'] ?>">

                                                <input type="hidden"
                                                       name="action"
                                                       value="approve">

                                                <input type="hidden"
                                                       name="return_filter"
                                                       value="<?= e($filter) ?>">

                                                <button
                                                    type="submit"
                                                    class="request-action-button approve-button"
                                                >

                                                    <i class="bi bi-check-circle"></i>

                                                    Approve

                                                </button>

                                            </form>


                                            <!-- REJECT -->

                                            <form
                                                method="POST"
                                                class="request-action-form"
                                                onsubmit="return confirm('Are you sure you want to reject this request?');"
                                            >

                                                <input type="hidden"
                                                       name="csrf_token"
                                                       value="<?= e($csrfToken) ?>">

                                                <input type="hidden"
                                                       name="request_id"
                                                       value="<?= (int) $request['request_id'] ?>">

                                                <input type="hidden"
                                                       name="action"
                                                       value="reject">

                                                <input type="hidden"
                                                       name="return_filter"
                                                       value="<?= e($filter) ?>">

                                                <button
                                                    type="submit"
                                                    class="request-action-button reject-button"
                                                >

                                                    <i class="bi bi-x-circle"></i>

                                                    Reject

                                                </button>

                                            </form>


                                        <?php elseif ($request['request_status'] === 'Approved'): ?>


                                            <!-- COMPLETE COLLECTION -->

                                            <form
                                                method="POST"
                                                class="request-action-form"
                                                onsubmit="return confirm('Confirm that this food has been physically collected by the receiver?');"
                                            >

                                                <input type="hidden"
                                                       name="csrf_token"
                                                       value="<?= e($csrfToken) ?>">

                                                <input type="hidden"
                                                       name="request_id"
                                                       value="<?= (int) $request['request_id'] ?>">

                                                <input type="hidden"
                                                       name="action"
                                                       value="complete">

                                                <input type="hidden"
                                                       name="return_filter"
                                                       value="<?= e($filter) ?>">

                                                <button
                                                    type="submit"
                                                    class="request-action-button complete-button"
                                                >

                                                    <i class="bi bi-check2-all"></i>

                                                    Mark as Collected

                                                </button>

                                            </form>


                                        <?php elseif ($request['request_status'] === 'Completed'): ?>


                                            <span class="request-badge completed">

                                                <i class="bi bi-check-circle-fill"></i>

                                                Collection Completed

                                            </span>


                                        <?php elseif ($request['request_status'] === 'Rejected'): ?>


                                            <span class="request-reference">
                                                This request was rejected.
                                            </span>


                                        <?php elseif ($request['request_status'] === 'Cancelled'): ?>


                                            <span class="request-reference">
                                                This request was cancelled.
                                            </span>


                                        <?php endif; ?>


                                    </div>


                                </div>


                            </article>


                        <?php endforeach; ?>


                    <?php endif; ?>


                </div>


            </section>


            <!-- =================================
                 REQUEST GUIDELINES
            ================================== -->

            <section class="request-guidelines">

                <div class="guideline-icon">

                    <i class="bi bi-lightbulb"></i>

                </div>


                <div class="guideline-content">

                    <h3>
                        Managing Collection Requests
                    </h3>

                    <p>

                        Approving a request reserves its requested
                        quantity from your available donation.

                        Mark a request as collected only after
                        the receiver has physically collected
                        the food.

                        Rejected requests do not reduce
                        available food quantity.

                    </p>

                </div>

            </section>


            <!-- FOOTER -->

            <footer class="dashboard-footer">

                <p>
                    Food Waste Rescue &copy; 2026.
                    Together, let's reduce food waste.
                </p>

                <div class="footer-links">

                    <a href="../how-it-works.php">
                        How It Works
                    </a>

                    <a href="../about.php">
                        About Us
                    </a>

                </div>

            </footer>


        </div>

    </main>

</div>

</body>
</html>
