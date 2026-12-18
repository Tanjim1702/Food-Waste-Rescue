
<?php

// =====================================================
// ADMIN REQUEST MANAGEMENT
// View, search, filter, approve, reject and complete
// Everything is handled inside this one file.
// =====================================================


// =====================================================
// 1. AUTHENTICATION AND DATABASE
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';

$adminName = $_SESSION['user_name'] ?? 'Administrator';


// =====================================================
// 2. HELPER FUNCTIONS
// =====================================================

function request_e($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function request_redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}


// =====================================================
// 3. CSRF TOKEN
// =====================================================

if (empty($_SESSION['admin_requests_csrf'])) {
    $_SESSION['admin_requests_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_requests_csrf'];


// =====================================================
// 4. PROCESS ADMIN ACTIONS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Invalid form submission. Please refresh and try again.');
    }

    $action = $_POST['action'] ?? '';

    $requestId = filter_input(
        INPUT_POST,
        'request_id',
        FILTER_VALIDATE_INT
    );

    if (!$requestId || $requestId < 1) {
        $_SESSION['admin_requests_error'] = 'Invalid request ID.';
        request_redirect('requests.php');
    }


    // -------------------------------------------------
    // APPROVE OR REJECT A PENDING REQUEST
    // -------------------------------------------------

    if (in_array($action, ['approve', 'reject'], true)) {

        $transactionStarted = false;

        try {

            $conn->begin_transaction();
            $transactionStarted = true;


            // Lock the request first.

            $requestStmt = $conn->prepare("
                SELECT
                    id,
                    donation_id,
                    receiver_id,
                    quantity_requested,
                    status
                FROM collection_requests
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $requestStmt->bind_param('i', $requestId);
            $requestStmt->execute();

            $request = $requestStmt->get_result()->fetch_assoc();

            $requestStmt->close();


            if (!$request) {
                throw new RuntimeException('Request not found.');
            }

            if ($request['status'] !== 'Pending') {
                throw new RuntimeException(
                    'Only Pending requests can be approved or rejected.'
                );
            }


            // REJECT REQUEST

            if ($action === 'reject') {

                $updateStmt = $conn->prepare("
                    UPDATE collection_requests
                    SET status = 'Rejected'
                    WHERE id = ? AND status = 'Pending'
                ");

                $updateStmt->bind_param('i', $requestId);
                $updateStmt->execute();

                if ($updateStmt->affected_rows !== 1) {
                    throw new RuntimeException(
                        'Unable to reject this request.'
                    );
                }

                $updateStmt->close();

                $conn->commit();
                $transactionStarted = false;

                $_SESSION['admin_requests_success'] =
                    'Request rejected successfully.';

                request_redirect('requests.php');
            }


            // APPROVE REQUEST

            $donationId = (int)$request['donation_id'];
            $requestedQuantity = (int)$request['quantity_requested'];


            // Lock the related donation.

            $donationStmt = $conn->prepare("
                SELECT
                    id,
                    quantity,
                    quantity_available,
                    status
                FROM donations
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $donationStmt->bind_param('i', $donationId);
            $donationStmt->execute();

            $donation = $donationStmt->get_result()->fetch_assoc();

            $donationStmt->close();


            if (!$donation) {
                throw new RuntimeException(
                    'The related food donation could not be found.'
                );
            }

            $available = (int)$donation['quantity_available'];

            if ($requestedQuantity < 1 || $requestedQuantity > $available) {
                throw new RuntimeException(
                    'Not enough food is available to approve this request.'
                );
            }

            if (!in_array(
                $donation['status'],
                ['Available', 'Partially Reserved'],
                true
            )) {
                throw new RuntimeException(
                    'This donation is no longer available for approval.'
                );
            }


            // Reduce available quantity.

            $newAvailable = $available - $requestedQuantity;

            $newDonationStatus = $newAvailable === 0
                ? 'Reserved'
                : (
                    $newAvailable < (int)$donation['quantity']
                        ? 'Partially Reserved'
                        : 'Available'
                );


            $updateDonation = $conn->prepare("
                UPDATE donations
                SET
                    quantity_available = ?,
                    status = ?
                WHERE id = ?
            ");

            $updateDonation->bind_param(
                'isi',
                $newAvailable,
                $newDonationStatus,
                $donationId
            );

            if (!$updateDonation->execute()) {
                throw new RuntimeException(
                    'Unable to update food availability.'
                );
            }

            $updateDonation->close();


            // Update request status.

            $updateRequest = $conn->prepare("
                UPDATE collection_requests
                SET status = 'Approved'
                WHERE id = ? AND status = 'Pending'
            ");

            $updateRequest->bind_param('i', $requestId);
            $updateRequest->execute();

            if ($updateRequest->affected_rows !== 1) {
                throw new RuntimeException(
                    'Unable to approve this request.'
                );
            }

            $updateRequest->close();


            $conn->commit();
            $transactionStarted = false;

            $_SESSION['admin_requests_success'] =
                'Request approved successfully. Food availability has been updated.';

            request_redirect('requests.php');


        } catch (Throwable $e) {

            if ($transactionStarted) {
                $conn->rollback();
            }

            error_log('Admin request action error: ' . $e->getMessage());

            $_SESSION['admin_requests_error'] =
                $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Something went wrong while processing the request.';

            request_redirect('requests.php');
        }
    }


    // -------------------------------------------------
    // MARK AN APPROVED REQUEST AS COMPLETED
    // -------------------------------------------------

    if ($action === 'complete') {

        $transactionStarted = false;

        try {

            $conn->begin_transaction();
            $transactionStarted = true;


            // Lock request.

            $requestStmt = $conn->prepare("
                SELECT id, donation_id, status
                FROM collection_requests
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $requestStmt->bind_param('i', $requestId);
            $requestStmt->execute();

            $request = $requestStmt->get_result()->fetch_assoc();

            $requestStmt->close();


            if (!$request) {
                throw new RuntimeException('Request not found.');
            }

            if ($request['status'] !== 'Approved') {
                throw new RuntimeException(
                    'Only Approved requests can be marked Completed.'
                );
            }


            $donationId = (int)$request['donation_id'];


            // Lock donation.

            $donationStmt = $conn->prepare("
                SELECT quantity, quantity_available
                FROM donations
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $donationStmt->bind_param('i', $donationId);
            $donationStmt->execute();

            $donation = $donationStmt->get_result()->fetch_assoc();

            $donationStmt->close();


            if (!$donation) {
                throw new RuntimeException(
                    'The related food donation could not be found.'
                );
            }


            // Complete request.

            $updateRequest = $conn->prepare("
                UPDATE collection_requests
                SET status = 'Completed'
                WHERE id = ? AND status = 'Approved'
            ");

            $updateRequest->bind_param('i', $requestId);
            $updateRequest->execute();

            if ($updateRequest->affected_rows !== 1) {
                throw new RuntimeException(
                    'Unable to complete this request.'
                );
            }

            $updateRequest->close();


            // Check whether other approved requests remain
            // for the same donation.

            $approvedStmt = $conn->prepare("
                SELECT COUNT(*) AS total
                FROM collection_requests
                WHERE donation_id = ?
                AND status = 'Approved'
            ");

            $approvedStmt->bind_param('i', $donationId);
            $approvedStmt->execute();

            $approvedCount = (int)$approvedStmt
                ->get_result()
                ->fetch_assoc()['total'];

            $approvedStmt->close();


            // Refresh donation status.

            $quantity = (int)$donation['quantity'];
            $available = (int)$donation['quantity_available'];

            if ($available === 0) {

                $newDonationStatus = $approvedCount > 0
                    ? 'Reserved'
                    : 'Collected';

            } elseif ($available < $quantity) {

                $newDonationStatus = 'Partially Reserved';

            } else {

                $newDonationStatus = 'Available';
            }


            $refreshDonation = $conn->prepare("
                UPDATE donations
                SET status = ?
                WHERE id = ?
            ");

            $refreshDonation->bind_param(
                'si',
                $newDonationStatus,
                $donationId
            );

            $refreshDonation->execute();
            $refreshDonation->close();


            $conn->commit();
            $transactionStarted = false;

            $_SESSION['admin_requests_success'] =
                'Request marked as Completed successfully.';

            request_redirect('requests.php');


        } catch (Throwable $e) {

            if ($transactionStarted) {
                $conn->rollback();
            }

            error_log('Admin request completion error: ' . $e->getMessage());

            $_SESSION['admin_requests_error'] =
                $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Something went wrong while completing the request.';

            request_redirect('requests.php');
        }
    }


    $_SESSION['admin_requests_error'] = 'Unknown request action.';
    request_redirect('requests.php');
}


// =====================================================
// 5. FLASH MESSAGES
// =====================================================

$successMessage = $_SESSION['admin_requests_success'] ?? '';
$errorMessage = $_SESSION['admin_requests_error'] ?? '';

unset(
    $_SESSION['admin_requests_success'],
    $_SESSION['admin_requests_error']
);


// =====================================================
// 6. SEARCH AND FILTERS
// =====================================================

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

$allowedStatuses = [
    'Pending',
    'Approved',
    'Rejected',
    'Cancelled',
    'Completed'
];

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}


// Validate date filters.

if (
    $dateFrom !== '' &&
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)
) {
    $dateFrom = '';
}

if (
    $dateTo !== '' &&
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)
) {
    $dateTo = '';
}

if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $dateFrom = '';
    $dateTo = '';
}


// =====================================================
// 7. REQUEST STATISTICS
// =====================================================

$totalRequests = 0;
$pendingRequests = 0;
$approvedRequests = 0;
$rejectedRequests = 0;
$cancelledRequests = 0;
$completedRequests = 0;

$statsResult = $conn->query("
    SELECT
        COUNT(*) AS total_requests,
        SUM(status = 'Pending') AS pending_requests,
        SUM(status = 'Approved') AS approved_requests,
        SUM(status = 'Rejected') AS rejected_requests,
        SUM(status = 'Cancelled') AS cancelled_requests,
        SUM(status = 'Completed') AS completed_requests
    FROM collection_requests
");

if ($statsResult) {

    $stats = $statsResult->fetch_assoc();

    $totalRequests = (int)$stats['total_requests'];
    $pendingRequests = (int)$stats['pending_requests'];
    $approvedRequests = (int)$stats['approved_requests'];
    $rejectedRequests = (int)$stats['rejected_requests'];
    $cancelledRequests = (int)$stats['cancelled_requests'];
    $completedRequests = (int)$stats['completed_requests'];
}


// =====================================================
// 8. BUILD FILTER QUERY
// =====================================================

$where = [];
$params = [];
$types = '';

if ($search !== '') {

    $where[] = "(
        CAST(cr.id AS CHAR) LIKE ?
        OR d.food_name LIKE ?
        OR r.name LIKE ?
        OR r.email LIKE ?
        OR COALESCE(d.donor_name, u.name, '') LIKE ?
        OR COALESCE(u.name, '') LIKE ?
        OR COALESCE(u.email, '') LIKE ?
    )";

    $term = '%' . $search . '%';

    for ($i = 0; $i < 7; $i++) {
        $params[] = $term;
    }

    $types .= 'sssssss';
}

if ($statusFilter !== '') {

    $where[] = 'cr.status = ?';

    $params[] = $statusFilter;
    $types .= 's';
}

if ($dateFrom !== '') {

    $where[] = 'DATE(cr.requested_at) >= ?';

    $params[] = $dateFrom;
    $types .= 's';
}

if ($dateTo !== '') {

    $where[] = 'DATE(cr.requested_at) <= ?';

    $params[] = $dateTo;
    $types .= 's';
}

$whereSQL = !empty($where)
    ? 'WHERE ' . implode(' AND ', $where)
    : '';


// =====================================================
// 9. PAGINATION
// =====================================================

$limit = 10;

$page = max(1, (int)($_GET['page'] ?? 1));

$countSQL = "
    SELECT COUNT(*) AS total
    FROM collection_requests cr
    LEFT JOIN donations d ON cr.donation_id = d.id
    LEFT JOIN users r ON cr.receiver_id = r.id
    LEFT JOIN users u ON d.donor_id = u.id
    {$whereSQL}
";

$countStmt = $conn->prepare($countSQL);

if (!$countStmt) {
    http_response_code(500);
    exit('Unable to prepare request count query.');
}

if (!empty($params)) {
    $countStmt->bind_param($types, ...$params);
}

$countStmt->execute();

$totalFilteredRequests = (int)$countStmt
    ->get_result()
    ->fetch_assoc()['total'];

$countStmt->close();

$totalPages = max(
    1,
    (int)ceil($totalFilteredRequests / $limit)
);

$page = min($page, $totalPages);

$offset = ($page - 1) * $limit;


// =====================================================
// 10. FETCH REQUESTS
// =====================================================

$requests = [];

$listSQL = "
    SELECT
        cr.id,
        cr.donation_id,
        cr.receiver_id,
        cr.quantity_requested,
        cr.status,
        cr.requested_at,
        cr.updated_at,

        d.food_name,
        d.category,
        d.quantity,
        d.quantity_available,
        d.donation_type,
        d.price,
        d.pickup_location,
        d.donor_name,
        d.donor_id,

        r.name AS receiver_name,
        r.email AS receiver_email,
        r.phone AS receiver_phone,

        u.name AS donor_account_name,
        u.email AS donor_email,
        u.phone AS donor_phone

    FROM collection_requests cr

    LEFT JOIN donations d ON cr.donation_id = d.id
    LEFT JOIN users r ON cr.receiver_id = r.id
    LEFT JOIN users u ON d.donor_id = u.id

    {$whereSQL}

    ORDER BY
        CASE cr.status
            WHEN 'Pending' THEN 1
            WHEN 'Approved' THEN 2
            WHEN 'Completed' THEN 3
            WHEN 'Rejected' THEN 4
            WHEN 'Cancelled' THEN 5
            ELSE 6
        END,
        cr.requested_at DESC

    LIMIT ? OFFSET ?
";

$listStmt = $conn->prepare($listSQL);

if (!$listStmt) {
    http_response_code(500);
    exit('Unable to prepare requests query.');
}

$queryTypes = $types . 'ii';

$queryParams = $params;
$queryParams[] = $limit;
$queryParams[] = $offset;

$listStmt->bind_param($queryTypes, ...$queryParams);

$listStmt->execute();

$listResult = $listStmt->get_result();

while ($row = $listResult->fetch_assoc()) {
    $requests[] = $row;
}

$listStmt->close();


// =====================================================
// 11. VIEW REQUEST DETAILS
// =====================================================

$viewRequest = null;
$viewMessageCount = 0;
$viewConversation = null;

$viewId = filter_input(
    INPUT_GET,
    'view',
    FILTER_VALIDATE_INT
);

if ($viewId && $viewId > 0) {

    $viewStmt = $conn->prepare("
        SELECT
            cr.*,

            d.food_name,
            d.category,
            d.quantity,
            d.quantity_available,
            d.donation_type,
            d.price,
            d.pickup_location,
            d.donor_name,
            d.donor_id,
            d.status AS donation_status,

            r.name AS receiver_name,
            r.email AS receiver_email,
            r.phone AS receiver_phone,
            r.is_active AS receiver_active,

            u.name AS donor_account_name,
            u.email AS donor_email,
            u.phone AS donor_phone,
            u.is_active AS donor_active

        FROM collection_requests cr

        LEFT JOIN donations d ON cr.donation_id = d.id
        LEFT JOIN users r ON cr.receiver_id = r.id
        LEFT JOIN users u ON d.donor_id = u.id

        WHERE cr.id = ?
        LIMIT 1
    ");

    $viewStmt->bind_param('i', $viewId);
    $viewStmt->execute();

    $viewRequest = $viewStmt->get_result()->fetch_assoc();

    $viewStmt->close();


    if ($viewRequest) {

        $conversationStmt = $conn->prepare("
            SELECT id
            FROM conversations
            WHERE request_id = ?
            LIMIT 1
        ");

        $conversationStmt->bind_param('i', $viewId);
        $conversationStmt->execute();

        $viewConversation = $conversationStmt
            ->get_result()
            ->fetch_assoc();

        $conversationStmt->close();


        if ($viewConversation) {

            $conversationId = (int)$viewConversation['id'];

            $messageStmt = $conn->prepare("
                SELECT COUNT(*) AS total
                FROM messages
                WHERE conversation_id = ?
            ");

            $messageStmt->bind_param('i', $conversationId);
            $messageStmt->execute();

            $viewMessageCount = (int)$messageStmt
                ->get_result()
                ->fetch_assoc()['total'];

            $messageStmt->close();
        }
    }
}


// =====================================================
// 12. PAGE MODE
// =====================================================

$viewMode = $viewId && $viewRequest;

$pageTitle = $viewMode
    ? 'Request Details'
    : 'Requests Management';


// =====================================================
// 13. STATUS CLASS HELPER
// =====================================================

function request_status_class(string $status): string
{
    return match ($status) {
        'Pending' => 'pending',
        'Approved' => 'approved',
        'Rejected' => 'rejected',
        'Cancelled' => 'cancelled',
        'Completed' => 'completed',
        default => 'pending'
    };
}


// =====================================================
// 14. DONOR DISPLAY NAME
// =====================================================

function request_donor_name(array $request): string
{
    if (!empty($request['donor_account_name'])) {
        return $request['donor_account_name'];
    }

    return $request['donor_name'] ?? 'Unknown donor';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title><?= request_e($pageTitle) ?> | Food Waste Rescue</title>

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


    <style>

        /* =====================================
           COMMON
        ===================================== */

        .rq-alert {
            padding: 13px 16px;
            margin-bottom: 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
        }

        .rq-alert.success {
            color: #216b3d;
            background: #eaf7ed;
            border: 1px solid #d1ebd7;
        }

        .rq-alert.error {
            color: #9a3e35;
            background: #fff0ed;
            border: 1px solid #f4d4ce;
        }

        .rq-panel {
            padding: 24px;
            background: #fff;
            border: 1px solid #e5eee5;
            border-radius: 17px;
            box-shadow: 0 6px 22px rgba(35,83,48,.045);
        }

        .rq-panel-heading {
            margin-bottom: 20px;
        }

        .rq-panel-heading h2 {
            margin: 0 0 5px;
            color: #263d2e;
            font-size: 19px;
            font-weight: 750;
        }

        .rq-panel-heading p {
            margin: 0;
            color: #829087;
            font-size: 13px;
        }


        /* =====================================
           STATISTICS
        ===================================== */

        .rq-stat-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 24px;
        }

        .rq-stat {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 18px;
            background: #fff;
            border: 1px solid #e5eee5;
            border-radius: 15px;
        }

        .rq-stat-icon {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 12px;
            font-size: 19px;
        }

        .rq-stat-icon.total { color: #28734a; background: #e9f5ec; }
        .rq-stat-icon.pending { color: #a36c17; background: #fff5df; }
        .rq-stat-icon.approved { color: #23834e; background: #e5f6e9; }
        .rq-stat-icon.rejected { color: #a25443; background: #fff0eb; }
        .rq-stat-icon.cancelled { color: #8b6870; background: #f7edf0; }
        .rq-stat-icon.completed { color: #69529a; background: #f0ebfa; }

        .rq-stat span {
            display: block;
            color: #78877d;
            font-size: 11px;
            font-weight: 600;
        }

        .rq-stat strong {
            display: block;
            margin-top: 3px;
            color: #243c2d;
            font-size: 23px;
        }


        /* =====================================
           FILTERS
        ===================================== */

        .rq-filters {
            display: grid;
            grid-template-columns: minmax(190px, 1.5fr) repeat(3, minmax(130px, 1fr)) auto auto;
            gap: 10px;
            margin-bottom: 20px;
        }

        .rq-input,
        .rq-select {
            width: 100%;
            min-height: 43px;
            padding: 10px 12px;
            color: #354b3b;
            background: #fff;
            border: 1px solid #dfe9e0;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 12px;
        }

        .rq-input:focus,
        .rq-select:focus {
            border-color: #70a984;
            box-shadow: 0 0 0 3px rgba(46,139,87,.09);
        }


        /* =====================================
           BUTTONS
        ===================================== */

        .rq-btn {
            min-height: 37px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 8px 11px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
            transition: .2s ease;
        }

        .rq-btn-primary {
            color: #fff;
            background: #236c43;
            border-color: #236c43;
        }

        .rq-btn-primary:hover {
            color: #fff;
            background: #185333;
        }

        .rq-btn-light {
            color: #5f7565;
            background: #f3f7f3;
            border-color: #e1eae1;
        }

        .rq-btn-view {
            color: #287248;
            background: #edf6ef;
            border-color: #dcecdf;
        }

        .rq-btn-approve {
            color: #267347;
            background: #e9f6ed;
            border-color: #d5ebdb;
        }

        .rq-btn-reject {
            color: #a25443;
            background: #fff0eb;
            border-color: #f3ddd6;
        }

        .rq-btn-complete {
            color: #69529a;
            background: #f0ebfa;
            border-color: #e3daf5;
        }


        /* =====================================
           STATUS BADGES
        ===================================== */

        .rq-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 750;
            white-space: nowrap;
        }

        .rq-badge.pending { color: #946615; background: #fff4dc; }
        .rq-badge.approved { color: #267347; background: #e9f6ed; }
        .rq-badge.rejected { color: #a25443; background: #fff0eb; }
        .rq-badge.cancelled { color: #86616b; background: #f7edf0; }
        .rq-badge.completed { color: #69529a; background: #f0ebfa; }


        /* =====================================
           TABLE
        ===================================== */

        .rq-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .rq-table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
            text-align: left;
        }

        .rq-table th {
            padding: 13px 11px;
            color: #75847a;
            background: #f6f9f6;
            border-bottom: 1px solid #e7eee7;
            font-size: 10px;
            letter-spacing: .4px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .rq-table td {
            padding: 14px 11px;
            color: #45594a;
            border-bottom: 1px solid #edf1ed;
            font-size: 12px;
            vertical-align: middle;
        }

        .rq-table tr:hover td {
            background: #fbfdfb;
        }

        .rq-main-text {
            display: block;
            color: #304536;
            font-weight: 750;
        }

        .rq-sub-text {
            display: block;
            margin-top: 4px;
            color: #89958c;
            font-size: 10px;
        }

        .rq-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 5px;
        }

        .rq-actions form {
            margin: 0;
        }

        .rq-empty {
            padding: 55px 15px !important;
            text-align: center;
            color: #829087 !important;
        }

        .rq-empty i {
            display: block;
            margin-bottom: 10px;
            font-size: 30px;
        }


        /* =====================================
           PAGINATION
        ===================================== */

        .rq-pagination {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding-top: 20px;
            color: #7d8b81;
            font-size: 12px;
        }

        .rq-pagination-links {
            display: flex;
            gap: 8px;
        }


        /* =====================================
           DETAIL VIEW
        ===================================== */

        .rq-detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px;
        }

        .rq-detail {
            padding: 15px;
            background: #f7faf7;
            border: 1px solid #e8f0e8;
            border-radius: 11px;
        }

        .rq-detail label {
            display: block;
            margin-bottom: 6px;
            color: #839087;
            font-size: 10px;
            font-weight: 750;
            text-transform: uppercase;
        }

        .rq-detail strong {
            color: #304536;
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .rq-detail-section {
            margin-top: 25px;
        }

        .rq-detail-section h3 {
            margin: 0 0 13px;
            color: #304536;
            font-size: 15px;
            font-weight: 750;
        }

        .rq-detail-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 9px;
            margin-top: 22px;
        }


        /* =====================================
           RESPONSIVE
        ===================================== */

        @media (max-width: 1100px) {
            .rq-filters {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 768px) {
            .rq-stat-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .rq-panel {
                padding: 16px;
            }

            .rq-filters {
                grid-template-columns: 1fr 1fr;
            }

            .rq-detail-grid {
                grid-template-columns: 1fr;
            }

            .rq-pagination {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 430px) {
            .rq-stat-grid,
            .rq-filters {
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

            <a href="users.php" class="admin-nav-link">
                <i class="bi bi-people"></i>
                <span>Users</span>
            </a>

            <a href="food-posts.php" class="admin-nav-link">
                <i class="bi bi-box-seam"></i>
                <span>Food Posts</span>
            </a>

            <a href="requests.php" class="admin-nav-link active">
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
                    <?= request_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">

                    <span>Welcome,</span>

                    <strong><?= request_e($adminName) ?></strong>

                </div>

            </div>

        </header>



        <!-- PAGE CONTENT -->

        <div class="admin-content">


            <!-- PAGE HEADING -->

            <div class="admin-page-heading">

                <div>

                    <h1><?= request_e($pageTitle) ?></h1>

                    <p>
                        Monitor food collection requests and manage their progress.
                    </p>

                </div>

            </div>



            <!-- FLASH MESSAGES -->

            <?php if ($successMessage !== ''): ?>

                <div class="rq-alert success">
                    <i class="bi bi-check-circle-fill"></i>
                    <?= request_e($successMessage) ?>
                </div>

            <?php endif; ?>


            <?php if ($errorMessage !== ''): ?>

                <div class="rq-alert error">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <?= request_e($errorMessage) ?>
                </div>

            <?php endif; ?>



            <?php if (!$viewMode): ?>


                <!-- STATISTICS -->

                <section class="rq-stat-grid">


                    <div class="rq-stat">

                        <div class="rq-stat-icon total">
                            <i class="bi bi-list-check"></i>
                        </div>

                        <div>
                            <span>Total Requests</span>
                            <strong><?= $totalRequests ?></strong>
                        </div>

                    </div>


                    <div class="rq-stat">

                        <div class="rq-stat-icon pending">
                            <i class="bi bi-hourglass-split"></i>
                        </div>

                        <div>
                            <span>Pending</span>
                            <strong><?= $pendingRequests ?></strong>
                        </div>

                    </div>


                    <div class="rq-stat">

                        <div class="rq-stat-icon approved">
                            <i class="bi bi-check-circle-fill"></i>
                        </div>

                        <div>
                            <span>Approved</span>
                            <strong><?= $approvedRequests ?></strong>
                        </div>

                    </div>


                    <div class="rq-stat">

                        <div class="rq-stat-icon rejected">
                            <i class="bi bi-x-circle-fill"></i>
                        </div>

                        <div>
                            <span>Rejected</span>
                            <strong><?= $rejectedRequests ?></strong>
                        </div>

                    </div>


                    <div class="rq-stat">

                        <div class="rq-stat-icon cancelled">
                            <i class="bi bi-slash-circle-fill"></i>
                        </div>

                        <div>
                            <span>Cancelled</span>
                            <strong><?= $cancelledRequests ?></strong>
                        </div>

                    </div>


                    <div class="rq-stat">

                        <div class="rq-stat-icon completed">
                            <i class="bi bi-check2-all"></i>
                        </div>

                        <div>
                            <span>Completed</span>
                            <strong><?= $completedRequests ?></strong>
                        </div>

                    </div>


                </section>



                <!-- REQUESTS TABLE -->

                <section class="rq-panel">


                    <div class="rq-panel-heading">

                        <h2>All Collection Requests</h2>

                        <p>
                            <?= $totalFilteredRequests ?> request(s) found
                        </p>

                    </div>



                    <!-- FILTER FORM -->

                    <form method="GET"
                          action="requests.php"
                          class="rq-filters">


                        <input type="text"
                               name="search"
                               class="rq-input"
                               placeholder="Search request, food or user..."
                               value="<?= request_e($search) ?>">


                        <select name="status" class="rq-select">

                            <option value="">All Statuses</option>

                            <?php foreach ($allowedStatuses as $status): ?>

                                <option value="<?= request_e($status) ?>"
                                    <?= $statusFilter === $status ? 'selected' : '' ?>>

                                    <?= request_e($status) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>


                        <input type="date"
                               name="date_from"
                               class="rq-input"
                               value="<?= request_e($dateFrom) ?>"
                               aria-label="From date">


                        <input type="date"
                               name="date_to"
                               class="rq-input"
                               value="<?= request_e($dateTo) ?>"
                               aria-label="To date">


                        <button type="submit" class="rq-btn rq-btn-primary">

                            <i class="bi bi-funnel"></i>
                            Filter

                        </button>


                        <a href="requests.php" class="rq-btn rq-btn-light">
                            Reset
                        </a>


                    </form>



                    <!-- REQUESTS TABLE -->

                    <div class="rq-table-wrap">

                        <table class="rq-table">


                            <thead>

                                <tr>

                                    <th>Request</th>

                                    <th>Food</th>

                                    <th>Receiver</th>

                                    <th>Donor</th>

                                    <th>Quantity</th>

                                    <th>Status</th>

                                    <th>Requested</th>

                                    <th>Actions</th>

                                </tr>

                            </thead>



                            <tbody>


                                <?php if (empty($requests)): ?>


                                    <tr>

                                        <td colspan="8" class="rq-empty">

                                            <i class="bi bi-inbox"></i>

                                            <strong>No requests found.</strong>

                                            <span>
                                                Try changing your search or filters.
                                            </span>

                                        </td>

                                    </tr>


                                <?php else: ?>


                                    <?php foreach ($requests as $request): ?>


                                        <tr>


                                            <td>

                                                <span class="rq-main-text">
                                                    #<?= (int)$request['id'] ?>
                                                </span>

                                                <span class="rq-sub-text">
                                                    Food ID: #<?= (int)$request['donation_id'] ?>
                                                </span>

                                            </td>


                                            <td>

                                                <span class="rq-main-text">
                                                    <?= request_e($request['food_name'] ?? 'Food unavailable') ?>
                                                </span>

                                                <span class="rq-sub-text">
                                                    <?= request_e($request['category'] ?? '') ?>
                                                </span>

                                            </td>


                                            <td>

                                                <span class="rq-main-text">
                                                    <?= request_e($request['receiver_name'] ?? 'Unknown receiver') ?>
                                                </span>

                                                <span class="rq-sub-text">
                                                    <?= request_e($request['receiver_email'] ?? '') ?>
                                                </span>

                                            </td>


                                            <td>

                                                <span class="rq-main-text">
                                                    <?= request_e(request_donor_name($request)) ?>
                                                </span>

                                                <span class="rq-sub-text">
                                                    <?= request_e($request['donor_email'] ?? '') ?>
                                                </span>

                                            </td>


                                            <td>

                                                <span class="rq-main-text">
                                                    <?= (int)$request['quantity_requested'] ?>
                                                </span>

                                                <span class="rq-sub-text">
                                                    <?= (int)($request['quantity_available'] ?? 0) ?>
                                                    available now
                                                </span>

                                            </td>


                                            <td>

                                                <span class="rq-badge <?= request_status_class($request['status']) ?>">

                                                    <?= request_e($request['status']) ?>

                                                </span>

                                            </td>


                                            <td>

                                                <?= date(
                                                    'M d, Y',
                                                    strtotime($request['requested_at'])
                                                ) ?>

                                                <span class="rq-sub-text">
                                                    <?= date(
                                                        'h:i A',
                                                        strtotime($request['requested_at'])
                                                    ) ?>
                                                </span>

                                            </td>


                                            <td>

                                                <div class="rq-actions">


                                                    <a href="requests.php?view=<?= (int)$request['id'] ?>"
                                                       class="rq-btn rq-btn-view"
                                                       title="View request">

                                                        <i class="bi bi-eye"></i>

                                                    </a>



                                                    <?php if ($request['status'] === 'Pending'): ?>


                                                        <form method="POST"
                                                              action="requests.php"
                                                              onsubmit="return confirm('Approve this request? The requested quantity will be reserved from the donation.');">

                                                            <input type="hidden"
                                                                   name="csrf_token"
                                                                   value="<?= request_e($csrfToken) ?>">

                                                            <input type="hidden"
                                                                   name="request_id"
                                                                   value="<?= (int)$request['id'] ?>">

                                                            <input type="hidden"
                                                                   name="action"
                                                                   value="approve">


                                                            <button type="submit"
                                                                    class="rq-btn rq-btn-approve"
                                                                    title="Approve">

                                                                <i class="bi bi-check-lg"></i>

                                                            </button>

                                                        </form>



                                                        <form method="POST"
                                                              action="requests.php"
                                                              onsubmit="return confirm('Reject this request?');">

                                                            <input type="hidden"
                                                                   name="csrf_token"
                                                                   value="<?= request_e($csrfToken) ?>">

                                                            <input type="hidden"
                                                                   name="request_id"
                                                                   value="<?= (int)$request['id'] ?>">

                                                            <input type="hidden"
                                                                   name="action"
                                                                   value="reject">


                                                            <button type="submit"
                                                                    class="rq-btn rq-btn-reject"
                                                                    title="Reject">

                                                                <i class="bi bi-x-lg"></i>

                                                            </button>

                                                        </form>


                                                    <?php elseif ($request['status'] === 'Approved'): ?>


                                                        <form method="POST"
                                                              action="requests.php"
                                                              onsubmit="return confirm('Mark this request as completed? Only do this after the food has actually been collected.');">

                                                            <input type="hidden"
                                                                   name="csrf_token"
                                                                   value="<?= request_e($csrfToken) ?>">

                                                            <input type="hidden"
                                                                   name="request_id"
                                                                   value="<?= (int)$request['id'] ?>">

                                                            <input type="hidden"
                                                                   name="action"
                                                                   value="complete">


                                                            <button type="submit"
                                                                    class="rq-btn rq-btn-complete"
                                                                    title="Mark completed">

                                                                <i class="bi bi-check2-all"></i>
                                                                Complete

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

                    <?php if ($totalFilteredRequests > 0 && $totalPages > 1): ?>


                        <div class="rq-pagination">


                            <span>

                                Showing
                                <?= $offset + 1 ?>
                                -
                                <?= min($offset + $limit, $totalFilteredRequests) ?>
                                of
                                <?= $totalFilteredRequests ?>

                            </span>


                            <div class="rq-pagination-links">


                                <?php if ($page > 1): ?>

                                    <?php
                                    $previousQuery = $_GET;
                                    $previousQuery['page'] = $page - 1;
                                    ?>

                                    <a class="rq-btn rq-btn-light"
                                       href="?<?= request_e(http_build_query($previousQuery)) ?>">

                                        <i class="bi bi-chevron-left"></i>
                                        Previous

                                    </a>

                                <?php endif; ?>


                                <?php if ($page < $totalPages): ?>

                                    <?php
                                    $nextQuery = $_GET;
                                    $nextQuery['page'] = $page + 1;
                                    ?>

                                    <a class="rq-btn rq-btn-light"
                                       href="?<?= request_e(http_build_query($nextQuery)) ?>">

                                        Next
                                        <i class="bi bi-chevron-right"></i>

                                    </a>

                                <?php endif; ?>


                            </div>


                        </div>


                    <?php endif; ?>


                </section>



            <?php else: ?>


                <!-- =================================
                     REQUEST DETAILS
                ================================== -->

                <section class="rq-panel">


                    <div class="rq-panel-heading">

                        <h2>
                            Request #<?= (int)$viewRequest['id'] ?>
                        </h2>

                        <p>
                            Full information about this collection request.
                        </p>

                    </div>



                    <div class="rq-detail-grid">


                        <div class="rq-detail">

                            <label>Request ID</label>

                            <strong>
                                #<?= (int)$viewRequest['id'] ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Request Status</label>

                            <strong>

                                <span class="rq-badge <?= request_status_class($viewRequest['status']) ?>">

                                    <?= request_e($viewRequest['status']) ?>

                                </span>

                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Food Name</label>

                            <strong>
                                <?= request_e($viewRequest['food_name'] ?? 'Food unavailable') ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Food Category</label>

                            <strong>
                                <?= request_e($viewRequest['category'] ?? 'Not available') ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Requested Quantity</label>

                            <strong>
                                <?= (int)$viewRequest['quantity_requested'] ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Food Total Quantity</label>

                            <strong>
                                <?= (int)($viewRequest['quantity'] ?? 0) ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Available Quantity</label>

                            <strong>
                                <?= (int)($viewRequest['quantity_available'] ?? 0) ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Donation Status</label>

                            <strong>
                                <?= request_e($viewRequest['donation_status'] ?? 'Not available') ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Donation Type</label>

                            <strong>
                                <?= request_e($viewRequest['donation_type'] ?? 'Not available') ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Price</label>

                            <strong>

                                <?php if (($viewRequest['donation_type'] ?? '') === 'Free'): ?>

                                    Free

                                <?php else: ?>

                                    ৳<?= number_format((float)($viewRequest['price'] ?? 0), 2) ?>

                                <?php endif; ?>

                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Pickup Location</label>

                            <strong>
                                <?= request_e($viewRequest['pickup_location'] ?? 'Not available') ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Requested Date</label>

                            <strong>
                                <?= date(
                                    'M d, Y h:i A',
                                    strtotime($viewRequest['requested_at'])
                                ) ?>
                            </strong>

                        </div>


                        <div class="rq-detail">

                            <label>Last Updated</label>

                            <strong>
                                <?= date(
                                    'M d, Y h:i A',
                                    strtotime($viewRequest['updated_at'])
                                ) ?>
                            </strong>

                        </div>


                    </div>



                    <!-- RECEIVER INFORMATION -->

                    <div class="rq-detail-section">

                        <h3>
                            <i class="bi bi-person-circle"></i>
                            Receiver Information
                        </h3>


                        <div class="rq-detail-grid">


                            <div class="rq-detail">

                                <label>Receiver Name</label>

                                <strong>
                                    <?= request_e($viewRequest['receiver_name'] ?? 'Unknown receiver') ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Receiver Email</label>

                                <strong>
                                    <?= request_e($viewRequest['receiver_email'] ?? 'Not available') ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Receiver Phone</label>

                                <strong>
                                    <?= request_e($viewRequest['receiver_phone'] ?? 'Not available') ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Receiver Account</label>

                                <strong>
                                    <?= (int)($viewRequest['receiver_active'] ?? 0) === 1
                                        ? 'Active'
                                        : 'Deactivated' ?>
                                </strong>

                            </div>


                        </div>

                    </div>



                    <!-- DONOR INFORMATION -->

                    <div class="rq-detail-section">

                        <h3>
                            <i class="bi bi-shop"></i>
                            Donor Information
                        </h3>


                        <div class="rq-detail-grid">


                            <div class="rq-detail">

                                <label>Donor Name</label>

                                <strong>
                                    <?= request_e(
                                        !empty($viewRequest['donor_account_name'])
                                            ? $viewRequest['donor_account_name']
                                            : ($viewRequest['donor_name'] ?? 'Unknown donor')
                                    ) ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Donor Email</label>

                                <strong>
                                    <?= request_e($viewRequest['donor_email'] ?? 'Not available') ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Donor Phone</label>

                                <strong>
                                    <?= request_e($viewRequest['donor_phone'] ?? 'Not available') ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Donor Account</label>

                                <strong>
                                    <?= isset($viewRequest['donor_active'])
                                        ? ((int)$viewRequest['donor_active'] === 1
                                            ? 'Active'
                                            : 'Deactivated')
                                        : 'No linked donor account' ?>
                                </strong>

                            </div>


                        </div>

                    </div>



                    <!-- CHAT INFORMATION -->

                    <div class="rq-detail-section">

                        <h3>
                            <i class="bi bi-chat-dots"></i>
                            Conversation Information
                        </h3>


                        <div class="rq-detail-grid">


                            <div class="rq-detail">

                                <label>Conversation</label>

                                <strong>
                                    <?= $viewConversation
                                        ? 'Conversation #' . (int)$viewConversation['id']
                                        : 'No conversation found' ?>
                                </strong>

                            </div>


                            <div class="rq-detail">

                                <label>Total Messages</label>

                                <strong>
                                    <?= $viewMessageCount ?>
                                </strong>

                            </div>


                        </div>

                    </div>



                    <!-- ACTION BUTTONS -->

                    <div class="rq-detail-actions">


                        <?php if ($viewRequest['status'] === 'Pending'): ?>


                            <form method="POST"
                                  action="requests.php"
                                  onsubmit="return confirm('Approve this request?');">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= request_e($csrfToken) ?>">

                                <input type="hidden"
                                       name="request_id"
                                       value="<?= (int)$viewRequest['id'] ?>">

                                <input type="hidden"
                                       name="action"
                                       value="approve">


                                <button type="submit" class="rq-btn rq-btn-approve">

                                    <i class="bi bi-check-lg"></i>
                                    Approve Request

                                </button>

                            </form>



                            <form method="POST"
                                  action="requests.php"
                                  onsubmit="return confirm('Reject this request?');">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= request_e($csrfToken) ?>">

                                <input type="hidden"
                                       name="request_id"
                                       value="<?= (int)$viewRequest['id'] ?>">

                                <input type="hidden"
                                       name="action"
                                       value="reject">


                                <button type="submit" class="rq-btn rq-btn-reject">

                                    <i class="bi bi-x-lg"></i>
                                    Reject Request

                                </button>

                            </form>


                        <?php elseif ($viewRequest['status'] === 'Approved'): ?>


                            <form method="POST"
                                  action="requests.php"
                                  onsubmit="return confirm('Mark this request as completed?');">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= request_e($csrfToken) ?>">

                                <input type="hidden"
                                       name="request_id"
                                       value="<?= (int)$viewRequest['id'] ?>">

                                <input type="hidden"
                                       name="action"
                                       value="complete">


                                <button type="submit" class="rq-btn rq-btn-complete">

                                    <i class="bi bi-check2-all"></i>
                                    Mark Completed

                                </button>

                            </form>


                        <?php endif; ?>


                        <a href="requests.php" class="rq-btn rq-btn-light">

                            <i class="bi bi-arrow-left"></i>
                            Back to Requests

                        </a>


                    </div>


                </section>


            <?php endif; ?>


        </div>

    </main>

</div>



<!-- MOBILE SIDEBAR -->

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
