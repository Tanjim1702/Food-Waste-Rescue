
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];
$receiverName = $_SESSION['user_name'] ?? 'Receiver';


// =============================================
// 2. HELPER FUNCTION
// =============================================

function request_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// =============================================
// 3. CSRF TOKEN
// =============================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];


// =============================================
// 4. HANDLE REQUEST CANCELLATION
// =============================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';
    $requestId = filter_input(
        INPUT_POST,
        'request_id',
        FILTER_VALIDATE_INT
    );

    $submittedToken = $_POST['csrf_token'] ?? '';
    $transactionStarted = false;

    try {

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new RuntimeException(
                'Invalid session token. Please refresh the page.'
            );
        }

        if ($action !== 'cancel') {
            throw new RuntimeException('Invalid action.');
        }

        if (!$requestId || $requestId < 1) {
            throw new RuntimeException('Invalid request.');
        }

        $conn->begin_transaction();
        $transactionStarted = true;

        // Lock the receiver's request.
        $lockRequest = $conn->prepare(
            "SELECT id, status
             FROM collection_requests
             WHERE id = ? AND receiver_id = ?
             FOR UPDATE"
        );

        if (!$lockRequest) {
            throw new RuntimeException(
                'Could not verify your request.'
            );
        }

        $lockRequest->bind_param(
            'ii',
            $requestId,
            $receiverId
        );

        $lockRequest->execute();

        $request = $lockRequest
            ->get_result()
            ->fetch_assoc();

        $lockRequest->close();

        if (!$request) {
            throw new RuntimeException(
                'Request not found.'
            );
        }

        if ($request['status'] !== 'Pending') {
            throw new RuntimeException(
                'Only pending requests can be cancelled.'
            );
        }

        // Change Pending to Cancelled.
        $cancelRequest = $conn->prepare(
            "UPDATE collection_requests
             SET status = 'Cancelled'
             WHERE id = ?
             AND receiver_id = ?
             AND status = 'Pending'"
        );

        if (!$cancelRequest) {
            throw new RuntimeException(
                'Could not prepare cancellation.'
            );
        }

        $cancelRequest->bind_param(
            'ii',
            $requestId,
            $receiverId
        );

        if (
            !$cancelRequest->execute() ||
            $cancelRequest->affected_rows !== 1
        ) {
            throw new RuntimeException(
                'Could not cancel your request.'
            );
        }

        $cancelRequest->close();

        $conn->commit();
        $transactionStarted = false;

        $_SESSION['my_requests_flash'] = [
            'type' => 'success',
            'message' => 'Your request has been cancelled.'
        ];

    } catch (Throwable $exception) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        $_SESSION['my_requests_flash'] = [
            'type' => 'error',
            'message' => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Something went wrong. Please try again.'
        ];
    }

    header('Location: my-requests.php');
    exit;
}


// =============================================
// 5. LOAD RECEIVER INFORMATION
// =============================================

$receiverQuery = $conn->prepare(
    "SELECT name, email, profile_picture
     FROM users
     WHERE id = ? AND role = 'Receiver'
     LIMIT 1"
);

if (!$receiverQuery) {
    http_response_code(500);
    exit('Unable to load receiver information.');
}

$receiverQuery->bind_param('i', $receiverId);
$receiverQuery->execute();

$receiver = $receiverQuery
    ->get_result()
    ->fetch_assoc();

$receiverQuery->close();

if (!$receiver) {
    http_response_code(404);
    exit('Receiver account not found.');
}

$receiverName = $receiver['name'];
$profilePicture = $receiver['profile_picture'];
$receiverInitial = strtoupper(
    substr($receiverName, 0, 1)
);


// =============================================
// 6. LOAD FLASH MESSAGE
// =============================================

$flash = $_SESSION['my_requests_flash'] ?? null;
unset($_SESSION['my_requests_flash']);


// =============================================
// 7. REQUEST FILTER
// =============================================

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


// =============================================
// 8. REQUEST SUMMARY
// =============================================

$summary = [
    'total' => 0,
    'Pending' => 0,
    'Approved' => 0,
    'Rejected' => 0,
    'Cancelled' => 0,
    'Completed' => 0
];

$summaryQuery = $conn->prepare(
    "SELECT status, COUNT(*) AS total
     FROM collection_requests
     WHERE receiver_id = ?
     GROUP BY status"
);

if (!$summaryQuery) {
    http_response_code(500);
    exit('Unable to load request summary.');
}

$summaryQuery->bind_param('i', $receiverId);
$summaryQuery->execute();

$summaryResult = $summaryQuery->get_result();

while ($row = $summaryResult->fetch_assoc()) {

    $status = $row['status'];
    $count = (int) $row['total'];

    if (isset($summary[$status])) {
        $summary[$status] = $count;
    }

    $summary['total'] += $count;
}

$summaryQuery->close();


// =============================================
// 9. FETCH RECEIVER REQUESTS
// =============================================

$sql = "
    SELECT
        cr.id AS request_id,
        cr.quantity_requested,
        cr.status AS request_status,
        cr.requested_at,
        cr.updated_at,

        d.id AS donation_id,
        d.food_name,
        d.category,
        d.donation_type,
        d.price,
        d.pickup_location,
        d.image_path,
        d.donor_name

    FROM collection_requests cr

    INNER JOIN donations d
        ON cr.donation_id = d.id

    WHERE cr.receiver_id = ?
";

if ($filter !== 'all') {
    $sql .= " AND cr.status = ?";
}

$sql .= " ORDER BY cr.requested_at DESC, cr.id DESC";

$requestQuery = $conn->prepare($sql);

if (!$requestQuery) {
    http_response_code(500);
    exit('Unable to load your requests.');
}

if ($filter !== 'all') {

    $requestQuery->bind_param(
        'is',
        $receiverId,
        $filter
    );

} else {

    $requestQuery->bind_param(
        'i',
        $receiverId
    );
}

$requestQuery->execute();

$requestsResult = $requestQuery->get_result();

$requests = [];

while ($row = $requestsResult->fetch_assoc()) {
    $requests[] = $row;
}

$requestQuery->close();


// =============================================
// 10. STATUS STYLE HELPER
// =============================================

function request_status_class($status): string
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

    <title>My Requests | Food Waste Rescue</title>

    <link rel="stylesheet"
          href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet"
          href="../css/receiver-dashboard.css">

    <link rel="stylesheet"
          href="../css/my-requests.css">

</head>

<body>

<div class="receiver-container">

    <!-- SIDEBAR -->

    <aside class="receiver-sidebar">

        <a href="dashboard.php" class="receiver-brand">

            <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue Logo">

            <div class="receiver-brand-name">
                Food Waste
                <strong>Rescue</strong>
            </div>

        </a>

        <p class="sidebar-caption">RECEIVER MENU</p>

        <nav class="receiver-navigation">

            <a href="dashboard.php"
               class="receiver-nav-link">

                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>

            </a>

            <a href="browse-food.php"
               class="receiver-nav-link">

                <i class="bi bi-search"></i>
                <span>Browse Food</span>

            </a>

            <a href="my-requests.php"
               class="receiver-nav-link active">

                <i class="bi bi-clipboard-check"></i>
                <span>My Requests</span>

            </a>

            <a href="request-history.php"
               class="receiver-nav-link">

                <i class="bi bi-clock-history"></i>
                <span>Request History</span>

            </a>

            <a href="chat.php">
    <i class="bi bi-chat-dots"></i>
    <span>Messages</span>
</a>

            <a href="profile.php"
               class="receiver-nav-link">

                <i class="bi bi-person-circle"></i>
                <span>Profile</span>

            </a>

        </nav>

        <div class="receiver-sidebar-bottom">

            <div class="receiver-sidebar-message">

                <i class="bi bi-heart-fill"></i>

                <p>
                    Every rescued meal brings us closer
                    to a world without food waste.
                </p>

            </div>

            <a href="logout.php" class="receiver-logout">

                <i class="bi bi-box-arrow-right"></i>
                <span>Logout</span>

            </a>

        </div>

    </aside>


    <!-- MAIN CONTENT -->

    <main class="receiver-main">

        <header class="receiver-header">

            <div class="header-left">

                <button class="mobile-menu-button"
                        type="button"
                        id="mobileMenuButton"
                        aria-label="Toggle navigation">

                    <i class="bi bi-list"></i>

                </button>

                <span class="header-brand-mobile">
                    Food Waste Rescue
                </span>

            </div>

            <div class="receiver-header-right">

                <a href="dashboard.php#profile-summary"
                   class="receiver-user">

                    <?php if (!empty($profilePicture)): ?>

                        <img
                            src="../<?= request_e($profilePicture) ?>"
                            alt="Receiver profile picture"
                            class="receiver-user-avatar"
                        >

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= request_e($receiverInitial) ?>
                        </div>

                    <?php endif; ?>

                    <div class="receiver-user-details">

                        <span>Welcome,</span>

                        <strong>
                            <?= request_e($receiverName) ?>
                        </strong>

                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>


        <div class="receiver-content">

            <!-- PAGE INTRO -->

            <section class="my-requests-heading">

                <div>
                    <p class="requests-eyebrow">
                        RECEIVER ACCOUNT
                    </p>

                    <h1>My Requests</h1>

                    <p>
                        Track your food collection requests
                        and stay updated on their progress.
                    </p>
                </div>

                <a href="browse-food.php"
                   class="requests-browse-button">

                    <i class="bi bi-search"></i>
                    Browse Food

                </a>

            </section>


            <!-- FLASH MESSAGE -->

            <?php if ($flash): ?>

                <div class="requests-alert <?= request_e($flash['type']) ?>">

                    <i class="bi bi-info-circle"></i>

                    <?= request_e($flash['message']) ?>

                </div>

            <?php endif; ?>


            <!-- SUMMARY CARDS -->

            <section class="request-summary-grid">

                <article class="request-summary-card">

                    <div class="summary-icon total-icon">
                        <i class="bi bi-collection"></i>
                    </div>

                    <div>
                        <p>Total Requests</p>
                        <h2><?= $summary['total'] ?></h2>
                    </div>

                </article>


                <article class="request-summary-card">

                    <div class="summary-icon pending-icon">
                        <i class="bi bi-hourglass-split"></i>
                    </div>

                    <div>
                        <p>Pending</p>
                        <h2><?= $summary['Pending'] ?></h2>
                    </div>

                </article>


                <article class="request-summary-card">

                    <div class="summary-icon approved-icon">
                        <i class="bi bi-check-circle"></i>
                    </div>

                    <div>
                        <p>Approved</p>
                        <h2><?= $summary['Approved'] ?></h2>
                    </div>

                </article>


                <article class="request-summary-card">

                    <div class="summary-icon completed-icon">
                        <i class="bi bi-check2-all"></i>
                    </div>

                    <div>
                        <p>Completed</p>
                        <h2><?= $summary['Completed'] ?></h2>
                    </div>

                </article>

            </section>


            <!-- FILTERS -->

            <section class="requests-panel">

                <div class="requests-panel-header">

                    <div>
                        <h2>Your Collection Requests</h2>
                        <p>
                            <?= count($requests) ?>
                            request(s) found
                        </p>
                    </div>

                </div>


                <div class="request-filters">

                    <?php
                    $filters = [
                        'all' => 'All',
                        'Pending' => 'Pending',
                        'Approved' => 'Approved',
                        'Rejected' => 'Rejected',
                        'Cancelled' => 'Cancelled',
                        'Completed' => 'Completed'
                    ];
                    ?>

                    <?php foreach ($filters as $key => $label): ?>

                        <a
                            href="my-requests.php?status=<?= urlencode($key) ?>"
                            class="request-filter <?= $filter === $key ? 'active' : '' ?>"
                        >
                            <?= request_e($label) ?>

                            <?php if ($key === 'all'): ?>
                                <span><?= $summary['total'] ?></span>
                            <?php else: ?>
                                <span><?= $summary[$key] ?></span>
                            <?php endif; ?>

                        </a>

                    <?php endforeach; ?>

                </div>


                <!-- REQUEST LIST -->

                <?php if (empty($requests)): ?>

                    <div class="requests-empty">

                        <div class="empty-request-icon">
                            <i class="bi bi-inbox"></i>
                        </div>

                        <h3>No requests found</h3>

                        <p>
                            You haven't submitted any requests
                            in this category yet.
                        </p>

                        <a href="browse-food.php"
                           class="requests-browse-button">

                            Browse Available Food

                        </a>

                    </div>

                <?php else: ?>

                    <div class="request-list">

                        <?php foreach ($requests as $request): ?>

                            <article class="receiver-request-card">

                                <div class="request-food-icon">

                                    <?php if (!empty($request['image_path'])): ?>

                                        <img
                                            src="../<?= request_e($request['image_path']) ?>"
                                            alt="<?= request_e($request['food_name']) ?>"
                                        >

                                    <?php else: ?>

                                        <i class="bi bi- basket"></i>

                                    <?php endif; ?>

                                </div>


                                <div class="request-card-main">

                                    <div class="request-card-top">

                                        <div>

                                            <h3>
                                                <?= request_e($request['food_name']) ?>
                                            </h3>

                                            <p>
                                                Request #<?= (int)$request['request_id'] ?>
                                                ·
                                                <?= request_e(ucfirst($request['category'])) ?>
                                            </p>

                                        </div>

                                        <span class="request-status <?= request_status_class($request['request_status']) ?>">

                                            <?= request_e($request['request_status']) ?>

                                        </span>

                                    </div>


                                    <div class="request-card-details">

                                        <div>
                                            <i class="bi bi-box-seam"></i>
                                            <span>
                                                Quantity:
                                                <strong>
                                                    <?= (int)$request['quantity_requested'] ?>
                                                </strong>
                                            </span>
                                        </div>

                                        <div>
                                            <i class="bi bi-shop"></i>
                                            <span>
                                                Donor:
                                                <strong>
                                                    <?= request_e($request['donor_name']) ?>
                                                </strong>
                                            </span>
                                        </div>

                                        <div>
                                            <i class="bi bi-geo-alt"></i>
                                            <span>
                                                <?= request_e($request['pickup_location']) ?>
                                            </span>
                                        </div>

                                        <div>
                                            <i class="bi bi-calendar3"></i>
                                            <span>
                                                <?= date(
                                                    'd M Y, h:i A',
                                                    strtotime($request['requested_at'])
                                                ) ?>
                                            </span>
                                        </div>

                                    </div>


                                    <div class="request-card-footer">

                                        <a
                                            href="food-details.php?id=<?= (int)$request['donation_id'] ?>"
                                            class="request-view-food"
                                        >
                                            <i class="bi bi-eye"></i>
                                            View Food
                                        </a>


                                        <?php if ($request['request_status'] === 'Pending'): ?>

                                            <form
                                                method="POST"
                                                action="my-requests.php"
                                                onsubmit="return confirm('Are you sure you want to cancel this request?');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="cancel"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="request_id"
                                                    value="<?= (int)$request['request_id'] ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= request_e($csrfToken) ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="request-cancel-button"
                                                >
                                                    <i class="bi bi-x-circle"></i>
                                                    Cancel Request
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </div>

                                </div>

                            </article>

                        <?php endforeach; ?>

                    </div>

                <?php endif; ?>

            </section>

        </div>

    </main>

</div>


<script>

const menuButton = document.getElementById('mobileMenuButton');
const sidebar = document.querySelector('.receiver-sidebar');

menuButton.addEventListener('click', function () {
    sidebar.classList.toggle('sidebar-open');
});

</script>

</body>
</html>
