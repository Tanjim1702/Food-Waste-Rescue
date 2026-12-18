<?php

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];

function history_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Load receiver information
$stmt = $conn->prepare(
    "SELECT name, email, profile_picture
     FROM users
     WHERE id = ? AND role = 'Receiver'
     LIMIT 1"
);

$stmt->bind_param('i', $receiverId);
$stmt->execute();

$receiver = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$receiver) {
    http_response_code(404);
    exit('Receiver account not found.');
}

$receiverName = $receiver['name'];
$profilePicture = $receiver['profile_picture'];
$receiverInitial = strtoupper(substr($receiverName, 0, 1));

// Allowed history filters
$allowedFilters = ['all', 'Completed', 'Rejected', 'Cancelled'];

$filter = $_GET['status'] ?? 'all';

if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'all';
}

// Get history counts
$historyCounts = [
    'Completed' => 0,
    'Rejected' => 0,
    'Cancelled' => 0
];

$stmt = $conn->prepare(
    "SELECT status, COUNT(*) AS total
     FROM collection_requests
     WHERE receiver_id = ?
     AND status IN ('Completed', 'Rejected', 'Cancelled')
     GROUP BY status"
);

$stmt->bind_param('i', $receiverId);
$stmt->execute();

$countResult = $stmt->get_result();

while ($row = $countResult->fetch_assoc()) {
    $historyCounts[$row['status']] = (int)$row['total'];
}

$stmt->close();

$totalHistory = array_sum($historyCounts);

// Load past requests
$sql = "
    SELECT
        cr.id AS request_id,
        cr.quantity_requested,
        cr.status,
        cr.requested_at,
        cr.updated_at,
        d.id AS donation_id,
        d.food_name,
        d.category,
        d.donation_type,
        d.price,
        d.pickup_location,
        d.donor_name,
        d.image_path
    FROM collection_requests cr
    INNER JOIN donations d
        ON cr.donation_id = d.id
    WHERE cr.receiver_id = ?
    AND cr.status IN ('Completed', 'Rejected', 'Cancelled')
";

$params = [$receiverId];
$types = 'i';

if ($filter !== 'all') {
    $sql .= " AND cr.status = ?";
    $params[] = $filter;
    $types .= 's';
}

$sql .= " ORDER BY cr.updated_at DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Request history query failed: ' . $conn->error);
    exit('Unable to load request history.');
}

if ($filter === 'all') {
    $stmt->bind_param('i', $receiverId);
} else {
    $stmt->bind_param('is', $receiverId, $filter);
}
$stmt->execute();

$result = $stmt->get_result();
$historyRequests = [];

while ($row = $result->fetch_assoc()) {
    $historyRequests[] = $row;
}

$stmt->close();

// Status CSS class
function history_status_class($status): string
{
    return strtolower(
        preg_replace('/[^a-z0-9]+/i', '-', $status)
    );
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Request History | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet" href="../css/receiver-dashboard.css">
    <link rel="stylesheet" href="../css/request-history.css">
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

            <a href="dashboard.php" class="receiver-nav-link">
                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>
            </a>

            <a href="browse-food.php" class="receiver-nav-link">
                <i class="bi bi-search"></i>
                <span>Browse Food</span>
            </a>

            <a href="my-requests.php" class="receiver-nav-link">
                <i class="bi bi-clipboard-check"></i>
                <span>My Requests</span>
            </a>

            <a href="request-history.php"
               class="receiver-nav-link active">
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
                            src="../<?= history_e($profilePicture) ?>"
                            alt="Profile picture"
                            class="receiver-user-avatar">

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= history_e($receiverInitial) ?>
                        </div>

                    <?php endif; ?>

                    <div class="receiver-user-details">
                        <span>Welcome,</span>
                        <strong><?= history_e($receiverName) ?></strong>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>


        <div class="receiver-content">

            <!-- PAGE HEADING -->
            <section class="history-heading">
                <div>
                    <h1>Request History</h1>
                    <p>
                        Review your completed, rejected, and
                        cancelled food requests.
                    </p>
                </div>

                <a href="my-requests.php" class="history-back-button">
                    <i class="bi bi-arrow-left"></i>
                    My Requests
                </a>
            </section>


            <!-- SUMMARY CARDS -->
            <section class="history-summary">

                <article class="history-summary-card">
                    <div class="history-summary-icon total">
                        <i class="bi bi-clock-history"></i>
                    </div>
                    <div>
                        <span>Total History</span>
                        <h2><?= $totalHistory ?></h2>
                    </div>
                </article>

                <article class="history-summary-card">
                    <div class="history-summary-icon completed">
                        <i class="bi bi-check-circle-fill"></i>
                    </div>
                    <div>
                        <span>Completed</span>
                        <h2><?= $historyCounts['Completed'] ?></h2>
                    </div>
                </article>

                <article class="history-summary-card">
                    <div class="history-summary-icon rejected">
                        <i class="bi bi-x-circle-fill"></i>
                    </div>
                    <div>
                        <span>Rejected</span>
                        <h2><?= $historyCounts['Rejected'] ?></h2>
                    </div>
                </article>

                <article class="history-summary-card">
                    <div class="history-summary-icon cancelled">
                        <i class="bi bi-slash-circle-fill"></i>
                    </div>
                    <div>
                        <span>Cancelled</span>
                        <h2><?= $historyCounts['Cancelled'] ?></h2>
                    </div>
                </article>

            </section>


            <!-- HISTORY FILTERS -->
            <section class="history-panel">

                <div class="history-panel-heading">
                    <div>
                        <h2>Past Requests</h2>
                        <p>
                            <?= count($historyRequests) ?>
                            record(s) found
                        </p>
                    </div>
                </div>

                <div class="history-filters">

                    <a href="request-history.php"
                       class="<?= $filter === 'all' ? 'active' : '' ?>">
                        All History
                    </a>

                    <a href="request-history.php?status=Completed"
                       class="<?= $filter === 'Completed' ? 'active' : '' ?>">
                        Completed
                    </a>

                    <a href="request-history.php?status=Rejected"
                       class="<?= $filter === 'Rejected' ? 'active' : '' ?>">
                        Rejected
                    </a>

                    <a href="request-history.php?status=Cancelled"
                       class="<?= $filter === 'Cancelled' ? 'active' : '' ?>">
                        Cancelled
                    </a>

                </div>


                <!-- REQUEST HISTORY LIST -->
                <?php if (!empty($historyRequests)): ?>

                    <div class="history-list">

                        <?php foreach ($historyRequests as $request): ?>

                            <article class="history-card">

                                <div class="history-food-image">

                                    <?php if (!empty($request['image_path'])): ?>

                                        <img
                                            src="../<?= history_e($request['image_path']) ?>"
                                            alt="<?= history_e($request['food_name']) ?>">

                                    <?php else: ?>

                                        <div class="history-image-placeholder">
                                            <i class="bi bi-image"></i>
                                        </div>

                                    <?php endif; ?>

                                </div>


                                <div class="history-card-content">

                                    <div class="history-card-top">

                                        <div>
                                            <h3>
                                                <?= history_e($request['food_name']) ?>
                                            </h3>

                                            <span class="history-category">
                                                <?= history_e(
                                                    ucwords(str_replace(
                                                        '_',
                                                        ' ',
                                                        $request['category']
                                                    ))
                                                ) ?>
                                            </span>
                                        </div>

                                        <span class="history-status <?= history_status_class($request['status']) ?>">
                                            <?= history_e($request['status']) ?>
                                        </span>

                                    </div>


                                    <div class="history-details">

                                        <p>
                                            <i class="bi bi-box-seam"></i>
                                            Quantity:
                                            <strong>
                                                <?= (int)$request['quantity_requested'] ?>
                                            </strong>
                                        </p>

                                        <p>
                                            <i class="bi bi-shop"></i>
                                            Donor:
                                            <strong>
                                                <?= history_e($request['donor_name'] ?: 'Not available') ?>
                                            </strong>
                                        </p>

                                        <p>
                                            <i class="bi bi-geo-alt"></i>
                                            <?= history_e($request['pickup_location']) ?>
                                        </p>

                                        <p>
                                            <i class="bi bi-calendar-event"></i>
                                            Requested:
                                            <strong>
                                                <?= date(
                                                    'd M Y, h:i A',
                                                    strtotime($request['requested_at'])
                                                ) ?>
                                            </strong>
                                        </p>

                                        <p>
                                            <i class="bi bi-calendar-check"></i>
                                            Last updated:
                                            <strong>
                                                <?= date(
                                                    'd M Y, h:i A',
                                                    strtotime($request['updated_at'])
                                                ) ?>
                                            </strong>
                                        </p>

                                    </div>


                                    <div class="history-card-footer">

                                        <span class="history-request-id">
                                            Request #<?= (int)$request['request_id'] ?>
                                        </span>

                                        <a
                                            href="food-details.php?id=<?= (int)$request['donation_id'] ?>"
                                            class="history-view-button">
                                            <i class="bi bi-eye"></i>
                                            View Food
                                        </a>

                                    </div>

                                </div>

                            </article>

                        <?php endforeach; ?>

                    </div>

                <?php else: ?>

                    <div class="history-empty">
                        <i class="bi bi-clock-history"></i>

                        <h3>No request history found</h3>

                        <p>
                            You don't have any
                            <?= $filter === 'all'
                                ? 'past requests'
                                : strtolower($filter) . ' requests'
                            ?>
                            yet.
                        </p>

                        <a href="browse-food.php">
                            Browse Available Food
                        </a>
                    </div>

                <?php endif; ?>

            </section>

        </div>

    </main>

</div>


<script>
const mobileMenuButton =
    document.getElementById('mobileMenuButton');

const receiverSidebar =
    document.querySelector('.receiver-sidebar');

if (mobileMenuButton && receiverSidebar) {
    mobileMenuButton.addEventListener('click', function () {
        receiverSidebar.classList.toggle('sidebar-open');
    });
}
</script>

</body>
</html>