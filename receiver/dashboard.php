
<?php

// =====================================================
// 1. AUTHENTICATION AND DATABASE
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];
$receiverName = $_SESSION['user_name'] ?? 'Receiver';
$receiverEmail = $_SESSION['user_email'] ?? '';
$profilePicture = null;


// =====================================================
// 2. HELPER FUNCTIONS
// =====================================================

function receiver_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// Retrieve a single count from the database.
function receiver_count($conn, $sql, $receiverId = null): int
{
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log('Receiver dashboard count query failed: ' . $conn->error);
        return 0;
    }

    if ($receiverId !== null) {
        $stmt->bind_param('i', $receiverId);
    }

    if (!$stmt->execute()) {
        error_log('Receiver dashboard count execution failed: ' . $stmt->error);
        $stmt->close();
        return 0;
    }

    $row = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return (int) ($row['total'] ?? 0);
}


// =====================================================
// 3. LOAD RECEIVER INFORMATION
// =====================================================

$stmt = $conn->prepare(
    "SELECT name, email, profile_picture
     FROM users
     WHERE id = ? AND role = 'Receiver'
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to load receiver information.');
}

$stmt->bind_param('i', $receiverId);
$stmt->execute();

$receiver = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$receiver) {
    http_response_code(404);
    exit('Receiver account not found.');
}

$receiverName = $receiver['name'];
$receiverEmail = $receiver['email'];
$profilePicture = $receiver['profile_picture'];

$receiverInitial = strtoupper(
    substr($receiverName, 0, 1)
);


// =====================================================
// 4. DASHBOARD STATISTICS
// =====================================================

// Total food listings currently available.
$availableFood = receiver_count(
    $conn,
    "SELECT COUNT(*) AS total
     FROM donations
     WHERE quantity_available > 0
     AND status IN ('Available', 'Partially Reserved')"
);

// Total requests submitted by this receiver.
$totalRequests = receiver_count(
    $conn,
    "SELECT COUNT(*) AS total
     FROM collection_requests
     WHERE receiver_id = ?",
    $receiverId
);

// Requests currently awaiting donor response.
$pendingRequests = receiver_count(
    $conn,
    "SELECT COUNT(*) AS total
     FROM collection_requests
     WHERE receiver_id = ?
     AND status = 'Pending'",
    $receiverId
);

// Successfully completed requests.
$completedRequests = receiver_count(
    $conn,
    "SELECT COUNT(*) AS total
     FROM collection_requests
     WHERE receiver_id = ?
     AND status = 'Completed'",
    $receiverId
);


// =====================================================
// 5. RECENT AVAILABLE FOOD
// =====================================================

$availableDonations = [];

$stmt = $conn->prepare(
    "SELECT
        id,
        food_name,
        category,
        quantity_available,
        donation_type,
        price,
        pickup_location,
        donor_name,
        image_path,
        created_at
     FROM donations
     WHERE quantity_available > 0
     AND status IN ('Available', 'Partially Reserved')
     ORDER BY created_at DESC
     LIMIT 6"
);

if ($stmt && $stmt->execute()) {

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $availableDonations[] = $row;
    }

    $stmt->close();

} else {

    error_log('Could not retrieve available food: ' . $conn->error);
}


// =====================================================
// 6. RECENT RECEIVER REQUESTS
// =====================================================

$recentRequests = [];

$stmt = $conn->prepare(
    "SELECT
        cr.id,
        cr.quantity_requested,
        cr.status,
        cr.requested_at,
        d.food_name,
        d.pickup_location
     FROM collection_requests cr
     INNER JOIN donations d
        ON cr.donation_id = d.id
     WHERE cr.receiver_id = ?
     ORDER BY cr.requested_at DESC
     LIMIT 5"
);

if ($stmt) {

    $stmt->bind_param('i', $receiverId);

    if ($stmt->execute()) {

        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $recentRequests[] = $row;
        }

    } else {
        error_log('Could not retrieve receiver requests: ' . $stmt->error);
    }

    $stmt->close();
}


// =====================================================
// 7. REQUEST STATUS CLASS
// =====================================================

function receiver_status_class($status): string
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

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Receiver Dashboard | Food Waste Rescue</title>

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Receiver Dashboard CSS -->
    <link rel="stylesheet"
          href="../css/receiver-dashboard.css">

</head>

<body>

<div class="receiver-container">


    <!-- ==============================================
         SIDEBAR
    =============================================== -->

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
               class="receiver-nav-link active">

                <i class="bi bi-grid-fill"></i>
                <span>Dashboard</span>

            </a>

            <a href="browse-food.php"
   class="receiver-nav-link">

    <i class="bi bi-search"></i>
    <span>Browse Food</span>

</a>

            <a href="my-requests.php"
   class="receiver-nav-link">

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


            <a href="logout.php"
               class="receiver-logout">

                <i class="bi bi-box-arrow-right"></i>
                <span>Logout</span>

            </a>

        </div>

    </aside>



    <!-- ==============================================
         MAIN CONTENT
    =============================================== -->

    <main class="receiver-main">


        <!-- TOP HEADER -->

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

                <button class="receiver-notification"
                        type="button"
                        aria-label="Notifications">

                    <i class="bi bi-bell"></i>

                </button>


                <a href="dashboard.php#profile-summary"
                   class="receiver-user">

                    <?php if (!empty($profilePicture)): ?>

                        <img
                            src="../<?= receiver_e($profilePicture) ?>"
                            alt="Receiver profile picture"
                            class="receiver-user-avatar"
                        >

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= receiver_e($receiverInitial) ?>
                        </div>

                    <?php endif; ?>


                    <div class="receiver-user-details">

                        <span>Welcome,</span>

                        <strong>
                            <?= receiver_e($receiverName) ?>
                        </strong>

                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>



        <div class="receiver-content">


            <!-- ======================================
                 WELCOME BANNER
            ======================================= -->

            <section class="receiver-welcome-banner">

                <div class="welcome-banner-content">

                    <div class="welcome-banner-icon">
                        <i class="bi bi-heart-fill"></i>
                    </div>

                    <div>

                        <p class="banner-eyebrow">
                            FOOD WASTE RESCUE
                        </p>

                        <h1>Receiver Dashboard</h1>

                        <p>
                            Find surplus food and help reduce food waste!
                        </p>

                    </div>

                </div>


                <div class="welcome-banner-message">

                    <span>Good Food</span>
                    <strong>Shouldn't Go to Waste</strong>

                </div>


                <div class="welcome-banner-decoration">
                    <i class="bi bi-basket2-fill"></i>
                </div>

            </section>



            <!-- ======================================
                 SUMMARY STATISTICS
            ======================================= -->

            <section class="receiver-statistics">


                <article class="receiver-stat-card">

                    <div class="stat-icon available-stat-icon">
                        <i class="bi bi-egg-fried"></i>
                    </div>

                    <div class="stat-information">

                        <h2>
                            <?= number_format($availableFood) ?>
                        </h2>

                        <p>Available Food</p>

                    </div>

                </article>



                <article class="receiver-stat-card">

                    <div class="stat-icon requests-stat-icon">
                        <i class="bi bi-clipboard2-check-fill"></i>
                    </div>

                    <div class="stat-information">

                        <h2>
                            <?= number_format($totalRequests) ?>
                        </h2>

                        <p>My Requests</p>

                    </div>

                </article>



                <article class="receiver-stat-card">

                    <div class="stat-icon completed-stat-icon">
                        <i class="bi bi-check-circle-fill"></i>
                    </div>

                    <div class="stat-information">

                        <h2>
                            <?= number_format($completedRequests) ?>
                        </h2>

                        <p>Completed Requests</p>

                    </div>

                </article>


            </section>



            <!-- ======================================
                 MAIN DASHBOARD GRID
            ======================================= -->

            <div class="receiver-dashboard-grid">


                <!-- LEFT COLUMN -->

                <div class="receiver-primary-column">


                    <!-- AVAILABLE FOOD -->

                    <section class="receiver-section"
                             id="available-food">


                        <div class="receiver-section-heading">

                            <div>

                                <p class="section-eyebrow">
                                    DISCOVER FOOD
                                </p>

                                <h2>
                                    <i class="bi bi-leaf-fill"></i>
                                    Available Food
                                </h2>

                                <p class="section-description">
                                    Explore recently shared food donations.
                                </p>

                            </div>


                            <a href="browse-food.php"
                               class="section-view-all">

                                Browse All
                                <i class="bi bi-arrow-right"></i>

                            </a>

                        </div>



                        <?php if (!empty($availableDonations)): ?>


                            <div class="receiver-food-grid">


                                <?php foreach ($availableDonations as $food): ?>


                                    <article class="receiver-food-card">


                                        <div class="food-card-image">

                                            <?php if (!empty($food['image_path'])): ?>

                                                <img
                                                    src="../<?= receiver_e($food['image_path']) ?>"
                                                    alt="<?= receiver_e($food['food_name']) ?>"
                                                >

                                            <?php else: ?>

                                                <div class="food-image-placeholder">

                                                    <i class="bi bi-image"></i>

                                                    <span>
                                                        No image available
                                                    </span>

                                                </div>

                                            <?php endif; ?>


                                            <?php if ((int) $food['quantity_available'] <= 5): ?>

                                                <span class="food-availability-badge urgent">
                                                    Limited Quantity
                                                </span>

                                            <?php else: ?>

                                                <span class="food-availability-badge">
                                                    Available
                                                </span>

                                            <?php endif; ?>

                                        </div>



                                        <div class="food-card-body">


                                            <div class="food-card-title-row">

                                                <h3>
                                                    <?= receiver_e($food['food_name']) ?>
                                                </h3>

                                            </div>


                                            <span class="food-category">

                                                <?= receiver_e(
                                                    ucfirst($food['category'])
                                                ) ?>

                                            </span>


                                            <div class="food-card-details">

                                                <p>
                                                    <i class="bi bi-box-seam"></i>

                                                    <?= number_format(
                                                        (int) $food['quantity_available']
                                                    ) ?>

                                                    available

                                                </p>


                                                <p>
                                                    <i class="bi bi-geo-alt-fill"></i>

                                                    <?= receiver_e(
                                                        $food['pickup_location']
                                                    ) ?>

                                                </p>


                                                <p>
                                                    <i class="bi bi-shop"></i>

                                                    <?= receiver_e(
                                                        $food['donor_name']
                                                    ) ?>

                                                </p>

                                            </div>



                                            <div class="food-card-footer">


                                                <div class="food-price">

                                                    <?php if ($food['donation_type'] === 'Paid'): ?>

                                                        <strong>
                                                            ৳<?= number_format(
                                                                (float) $food['price'],
                                                                2
                                                            ) ?>
                                                        </strong>

                                                    <?php else: ?>

                                                        <strong class="free-price">
                                                            Free
                                                        </strong>

                                                    <?php endif; ?>

                                                </div>


                                                <a
                                                    href="dashboard.php#available-food"
                                                    class="food-details-button"
                                                >

                                                    <i class="bi bi-eye"></i>
                                                    View Details

                                                </a>


                                            </div>

                                        </div>

                                    </article>


                                <?php endforeach; ?>


                            </div>


                        <?php else: ?>


                            <div class="receiver-empty-state">

                                <div class="empty-state-icon">
                                    <i class="bi bi-basket3"></i>
                                </div>

                                <h3>No Food Available Right Now</h3>

                                <p>
                                    There are currently no available food
                                    donations. Please check again later.
                                </p>

                            </div>


                        <?php endif; ?>


                    </section>



                    <!-- RECENT REQUESTS -->

                    <section class="receiver-section requests-section"
                             id="my-requests">


                        <div class="receiver-section-heading">

                            <div>

                                <p class="section-eyebrow">
                                    YOUR ACTIVITY
                                </p>

                                <h2>
                                    <i class="bi bi-clipboard-check"></i>
                                    Recent Requests
                                </h2>

                                <p class="section-description">
                                    Track the latest food requests you submitted.
                                </p>

                            </div>


                            <a href="my-requests.php"
                               class="section-view-all">

                                View All
                                <i class="bi bi-arrow-right"></i>

                            </a>

                        </div>



                        <?php if (!empty($recentRequests)): ?>


                            <div class="receiver-request-list">


                                <?php foreach ($recentRequests as $request): ?>


                                    <article class="receiver-request-item">


                                        <div class="request-food-icon">
                                            <i class="bi bi-basket2"></i>
                                        </div>


                                        <div class="request-food-information">

                                            <h3>
                                                <?= receiver_e($request['food_name']) ?>
                                            </h3>

                                            <p>
                                                <i class="bi bi-geo-alt"></i>

                                                <?= receiver_e(
                                                    $request['pickup_location']
                                                ) ?>
                                            </p>

                                            <span>
                                                Quantity:
                                                <?= number_format(
                                                    (int) $request['quantity_requested']
                                                ) ?>
                                            </span>

                                        </div>


                                        <div class="request-item-status">

                                            <span class="request-status-badge status-<?= receiver_status_class($request['status']) ?>">

                                                <?= receiver_e($request['status']) ?>

                                            </span>

                                            <small>
                                                <?= date(
                                                    'd M Y',
                                                    strtotime($request['requested_at'])
                                                ) ?>
                                            </small>

                                        </div>


                                    </article>


                                <?php endforeach; ?>


                            </div>


                        <?php else: ?>


                            <div class="receiver-empty-requests">

                                <i class="bi bi-inbox"></i>

                                <div>

                                    <h3>No Requests Yet</h3>

                                    <p>
                                        Food requests you submit will
                                        appear here.
                                    </p>

                                </div>

                            </div>


                        <?php endif; ?>


                    </section>


                </div>



                <!-- RIGHT COLUMN -->

                <aside class="receiver-secondary-column">


                    <!-- RECEIVER ACTIVITY -->

                    <section class="receiver-activity-card">

                        <div class="activity-heading">

                            <i class="bi bi-graph-up-arrow"></i>

                            <h2>Your Activity</h2>

                        </div>


                        <div class="activity-stat">

                            <div class="activity-stat-icon">
                                <i class="bi bi-hourglass-split"></i>
                            </div>

                            <div>

                                <strong>
                                    <?= number_format($pendingRequests) ?>
                                </strong>

                                <span>Pending Requests</span>

                            </div>

                        </div>


                        <div class="activity-stat">

                            <div class="activity-stat-icon">
                                <i class="bi bi-check-circle"></i>
                            </div>

                            <div>

                                <strong>
                                    <?= number_format($completedRequests) ?>
                                </strong>

                                <span>Completed Requests</span>

                            </div>

                        </div>


                        <div class="activity-stat">

                            <div class="activity-stat-icon">
                                <i class="bi bi-clipboard2-check"></i>
                            </div>

                            <div>

                                <strong>
                                    <?= number_format($totalRequests) ?>
                                </strong>

                                <span>Total Requests</span>

                            </div>

                        </div>


                    </section>



                    <!-- PROFILE SUMMARY -->

                    <section class="receiver-profile-card"
                             id="profile-summary">


                        <div class="profile-card-heading">

                            <i class="bi bi-person-circle"></i>
                            <h2>Your Account</h2>

                        </div>


                        <div class="profile-card-user">


                            <?php if (!empty($profilePicture)): ?>

                                <img
                                    src="../<?= receiver_e($profilePicture) ?>"
                                    alt="Receiver profile picture"
                                >

                            <?php else: ?>

                                <div class="profile-card-fallback">
                                    <?= receiver_e($receiverInitial) ?>
                                </div>

                            <?php endif; ?>


                            <div>

                                <strong>
                                    <?= receiver_e($receiverName) ?>
                                </strong>

                                <span>Receiver Account</span>

                            </div>

                        </div>


                        <p class="profile-card-email">
                            <i class="bi bi-envelope"></i>
                            <?= receiver_e($receiverEmail) ?>
                        </p>


                    </section>



                    <!-- MOTIVATIONAL CARD -->

                    <section class="receiver-quote-card">

                        <i class="bi bi-quote"></i>

                        <p>
                            Small actions today can create
                            a better tomorrow.
                        </p>

                        <span>
                            Together, we can reduce food waste.
                        </span>

                        <i class="bi bi-leaf-fill quote-decoration"></i>

                    </section>


                </aside>


            </div>



            <!-- FOOTER -->

            <footer class="receiver-footer">

                <p>
                    Food Waste Rescue &copy; 2026.
                    Together, let's reduce food waste.
                </p>

                <div>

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



<!-- MOBILE SIDEBAR SCRIPT -->

<script>

const menuButton = document.getElementById('mobileMenuButton');
const sidebar = document.querySelector('.receiver-sidebar');

menuButton.addEventListener('click', function () {
    sidebar.classList.toggle('sidebar-open');
});

</script>


</body>
</html>
