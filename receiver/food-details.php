
<?php

// =====================================================
// 1. AUTHENTICATION AND DATABASE
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];


// =============================================
// 1.5. REQUEST FOOD FEATURE
// =============================================

// Create a CSRF token.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

// Process the food request.
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'request_food') {

    $donationId = filter_input(
        INPUT_POST,
        'donation_id',
        FILTER_VALIDATE_INT
    );

    $requestedQuantity = filter_input(
        INPUT_POST,
        'quantity_requested',
        FILTER_VALIDATE_INT
    );

    $submittedToken = $_POST['csrf_token'] ?? '';
    $transactionStarted = false;

    try {

        // Validate the submitted token.
        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new RuntimeException(
                'Invalid session token. Please refresh and try again.'
            );
        }

        if (!$donationId || $donationId < 1) {
            throw new RuntimeException('Invalid food donation.');
        }

        if (!$requestedQuantity || $requestedQuantity < 1) {
            throw new RuntimeException(
                'Please enter a valid quantity.'
            );
        }

        // Lock the donation while checking availability.
        $conn->begin_transaction();
        $transactionStarted = true;

        $checkFood = $conn->prepare(
    "SELECT
        d.quantity_available,
        d.status,
        d.donor_id,
        u.role AS donor_role
     FROM donations d
     LEFT JOIN users u ON u.id = d.donor_id
     WHERE d.id = ?
     FOR UPDATE"
);

        if (!$checkFood) {
            throw new RuntimeException(
                'Could not verify food availability.'
            );
        }

        $checkFood->bind_param('i', $donationId);
        $checkFood->execute();

        $foodCheck = $checkFood->get_result()->fetch_assoc();
        $checkFood->close();

        if (!$foodCheck) {
            throw new RuntimeException('Food donation not found.');
        }

        $available = (int) $foodCheck['quantity_available'];
        // Verify that this donation belongs to a valid Donor account.
$donorId = (int) ($foodCheck['donor_id'] ?? 0);

if (
    $donorId < 1 ||
    ($foodCheck['donor_role'] ?? '') !== 'Donor'
) {
    throw new RuntimeException(
        'This donation is not linked to a valid donor account. Please contact the donor.'
    );
}

        if (
            !in_array(
                $foodCheck['status'],
                ['Available', 'Partially Reserved'],
                true
            ) ||
            $available < 1
        ) {
            throw new RuntimeException(
                'This food is no longer available.'
            );
        }

        if ($requestedQuantity > $available) {
            throw new RuntimeException(
                'Requested quantity exceeds the available quantity.'
            );
        }

        // Prevent duplicate active requests.
        $duplicateCheck = $conn->prepare(
            "SELECT id
             FROM collection_requests
             WHERE donation_id = ?
             AND receiver_id = ?
             AND status IN ('Pending', 'Approved')
             LIMIT 1"
        );

        if (!$duplicateCheck) {
            throw new RuntimeException(
                'Could not verify previous requests.'
            );
        }

        $duplicateCheck->bind_param(
            'ii',
            $donationId,
            $receiverId
        );

        $duplicateCheck->execute();

        $existingRequest = $duplicateCheck
            ->get_result()
            ->fetch_assoc();

        $duplicateCheck->close();

        if ($existingRequest) {
            throw new RuntimeException(
                'You already have a pending or approved request for this food.'
            );
        }

        // Save the request as Pending.
        // Available quantity is NOT reduced here.
        $insertRequest = $conn->prepare(
            "INSERT INTO collection_requests
             (donation_id, receiver_id, quantity_requested, status)
             VALUES (?, ?, ?, 'Pending')"
        );

        if (!$insertRequest) {
            throw new RuntimeException(
                'Could not prepare your food request.'
            );
        }

        $insertRequest->bind_param(
            'iii',
            $donationId,
            $receiverId,
            $requestedQuantity
        );

        if (!$insertRequest->execute()) {
    throw new RuntimeException(
        'Could not submit your food request.'
    );
}

// Get the newly created request ID.
$requestId = (int) $conn->insert_id;

$insertRequest->close();


// =============================================
// CREATE CHAT CONVERSATION
// =============================================

$insertConversation = $conn->prepare(
    "INSERT INTO conversations
     (request_id, donor_id, receiver_id)
     VALUES (?, ?, ?)"
);

if (!$insertConversation) {
    throw new RuntimeException(
        'Could not prepare the chat conversation.'
    );
}

$insertConversation->bind_param(
    'iii',
    $requestId,
    $donorId,
    $receiverId
);

if (!$insertConversation->execute()) {
    $insertConversation->close();

    throw new RuntimeException(
        'Could not create your chat conversation.'
    );
}

$insertConversation->close();


// Save both the request and conversation.
$conn->commit();
$transactionStarted = false;
        $transactionStarted = false;

        $_SESSION['receiver_request_flash'] = [
            'type' => 'success',
            'message' => 'Your food request was submitted successfully!'
        ];

    } catch (Throwable $exception) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        $_SESSION['receiver_request_flash'] = [
            'type' => 'error',
            'message' => $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Something went wrong. Please try again.'
        ];
    }

    // Return to the same food details page.
    $redirectId = $donationId ?: (
        filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0
    );

    header('Location: food-details.php?id=' . $redirectId);
    exit;
}



// =====================================================
// 2. HELPER FUNCTION
// =====================================================

function food_details_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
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
$profilePicture = $receiver['profile_picture'];

$receiverInitial = strtoupper(
    substr($receiverName, 0, 1)
);


// =====================================================
// 4. GET DONATION ID
// =====================================================

$foodId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$foodId || $foodId < 1) {
    http_response_code(400);
    exit('Invalid food donation ID.');
}


// =====================================================
// 5. LOAD FOOD DETAILS
// =====================================================

$stmt = $conn->prepare(
    "SELECT
        id,
        food_name,
        category,
        quantity,
        quantity_available,
        donation_type,
        price,
        pickup_location,
        donor_name,
        image_path,
        status,
        created_at
     FROM donations
     WHERE id = ?
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to prepare food details query.');
}

$stmt->bind_param('i', $foodId);
$stmt->execute();

$food = $stmt->get_result()->fetch_assoc();

$stmt->close();


// Donation does not exist
if (!$food) {
    http_response_code(404);
    exit('Sorry, this food donation could not be found.');
}

// Check whether this receiver already has an active request.
$activeRequest = false;

$activeRequestQuery = $conn->prepare(
    "SELECT id, status
     FROM collection_requests
     WHERE donation_id = ?
     AND receiver_id = ?
     AND status IN ('Pending', 'Approved')
     LIMIT 1"
);

if ($activeRequestQuery) {
    $activeRequestQuery->bind_param(
        'ii',
        $food['id'],
        $receiverId
    );

    $activeRequestQuery->execute();

    $activeRequest = $activeRequestQuery
        ->get_result()
        ->fetch_assoc();

    $activeRequestQuery->close();
}

// Get any request confirmation message.
$requestFlash = $_SESSION['receiver_request_flash'] ?? null;
unset($_SESSION['receiver_request_flash']);


// =====================================================
// 6. CHECK FOOD AVAILABILITY
// =====================================================

$isAvailable = (
    (int) $food['quantity_available'] > 0
    &&
    in_array(
        $food['status'],
        ['Available', 'Partially Reserved'],
        true
    )
);


// =====================================================
// 7. FOOD STATUS DISPLAY
// =====================================================

if ($food['status'] === 'Collected') {

    $statusClass = 'collected';
    $statusText = 'Collected';

} elseif ($food['status'] === 'Reserved') {

    $statusClass = 'reserved';
    $statusText = 'Fully Reserved';

} elseif ($food['quantity_available'] <= 0) {

    $statusClass = 'unavailable';
    $statusText = 'Unavailable';

} elseif ($food['status'] === 'Partially Reserved') {

    $statusClass = 'partial';
    $statusText = 'Partially Reserved';

} else {

    $statusClass = 'available';
    $statusText = 'Available';
}


// =====================================================
// 8. FOOD IMAGE
// =====================================================

$foodImage = $food['image_path'] ?? '';

$foodImageExists = (
    !empty($foodImage)
    &&
    is_file(__DIR__ . '/../' . $foodImage)
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>
        <?= food_details_e($food['food_name']) ?>
        | Food Waste Rescue
    </title>

    <!-- Google Fonts -->

    <link rel="preconnect"
          href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">


    <!-- Bootstrap Icons -->

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">


    <!-- Existing Receiver Dashboard CSS -->

    <link rel="stylesheet"
          href="../css/receiver-dashboard.css">


    <!-- Page-specific styles -->

    <style>

        /* =========================================
           FOOD DETAILS PAGE
        ========================================= */

        .food-details-page {
            width: 100%;
            max-width: 1100px;
            margin: 0 auto;
        }

        .food-details-breadcrumb {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 22px;
            color: #829087;
            font-size: 12px;
        }

        .food-details-breadcrumb a {
            color: #16813e;
            text-decoration: none;
            font-weight: 600;
        }

        .food-details-breadcrumb i {
            font-size: 10px;
        }


        /* Main details card */

        .food-details-card {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
            padding: 25px;
            background: #ffffff;
            border: 1px solid #e1eae2;
            border-radius: 14px;
            box-shadow: 0 4px 15px rgba(15, 60, 39, .045);
        }


        /* Food image */

        .food-details-image {
            width: 100%;
            height: 390px;
            overflow: hidden;
            border-radius: 11px;
            background: #eef4ee;
        }

        .food-details-image img {
            width: 100%;
            height: 100%;
            display: block;
            object-fit: cover;
        }

        .food-details-image-placeholder {
            width: 100%;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            gap: 10px;
            color: #91a596;
        }

        .food-details-image-placeholder i {
            font-size: 55px;
        }

        .food-details-image-placeholder span {
            font-size: 12px;
        }


        /* Information section */

        .food-details-information {
            display: flex;
            flex-direction: column;
            padding: 5px 0;
        }

        .food-details-category {
            width: fit-content;
            padding: 6px 12px;
            margin-bottom: 15px;
            border-radius: 20px;
            background: #e2f5e2;
            color: #176b36;
            font-size: 11px;
            font-weight: 700;
        }

        .food-details-information h1 {
            margin-bottom: 13px;
            color: #103e2b;
            font-family: "Playfair Display", serif;
            font-size: 29px;
            line-height: 1.35;
            overflow-wrap: anywhere;
        }

        .food-details-description {
            margin-bottom: 20px;
            color: #78877e;
            font-size: 13px;
            line-height: 1.7;
        }


        /* Price */

        .food-details-price {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 20px;
        }

        .food-details-price strong {
            color: #123e2b;
            font-size: 25px;
            font-weight: 800;
        }

        .food-details-price .free-price {
            color: #16813e;
        }

        .food-details-price span {
            color: #849188;
            font-size: 11px;
        }


        /* Availability badge */

        .food-details-status {
            width: fit-content;
            padding: 7px 12px;
            margin-bottom: 20px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .food-details-status.available {
            background: #e2f5e2;
            color: #16813e;
        }

        .food-details-status.partial {
            background: #fff3d9;
            color: #a76b0d;
        }

        .food-details-status.reserved,
        .food-details-status.unavailable,
        .food-details-status.collected {
            background: #f1eeee;
            color: #777777;
        }


        /* Information rows */

        .food-details-info-list {
            padding: 15px 0;
            border-top: 1px solid #edf1ed;
            border-bottom: 1px solid #edf1ed;
            display: flex;
            flex-direction: column;
            gap: 17px;
        }

        .food-details-info-item {
            display: flex;
            align-items: flex-start;
            gap: 12px;
        }

        .food-details-info-icon {
            width: 36px;
            height: 36px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: #eaf5eb;
            color: #16813e;
            font-size: 16px;
        }

        .food-details-info-text {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .food-details-info-text span {
            color: #849188;
            font-size: 10px;
        }

        .food-details-info-text strong {
            color: #244b36;
            font-size: 12px;
            overflow-wrap: anywhere;
        }


        /* Donor information */

        .food-details-donor {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 17px 0;
        }

        .food-details-donor-avatar {
            width: 43px;
            height: 43px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #e2f5e2;
            color: #16813e;
            font-size: 17px;
        }

        .food-details-donor-info {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .food-details-donor-info span {
            color: #849188;
            font-size: 10px;
        }

        .food-details-donor-info strong {
            color: #244b36;
            font-size: 13px;
        }


        /* Buttons */

        .food-details-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 5px;
        }

        .food-details-back-button {
            min-height: 43px;
            padding: 0 17px;
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            border: 1px solid #dce8dc;
            border-radius: 7px;
            background: #ffffff;
            color: #176b36;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            transition: .2s ease;
        }

        .food-details-back-button:hover {
            background: #eaf5eb;
        }


        /* Helpful note */

        .food-details-note {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-top: 22px;
            padding: 16px;
            border: 1px solid #e1eae2;
            border-radius: 10px;
            background: #f8fbf8;
        }

        .food-details-note i {
            color: #16813e;
            font-size: 19px;
        }

        .food-details-note p {
            color: #65786b;
            font-size: 11px;
            line-height: 1.7;
        }


        /* Responsive design */

        @media (max-width: 850px) {

            .food-details-card {
                grid-template-columns: 1fr;
                gap: 20px;
            }

            .food-details-image {
                height: 320px;
            }

        }


        @media (max-width: 550px) {

            .food-details-card {
                padding: 15px;
            }

            .food-details-image {
                height: 240px;
            }

            .food-details-information h1 {
                font-size: 24px;
            }

            .food-details-price strong {
                font-size: 22px;
            }

            .food-details-breadcrumb {
                font-size: 11px;
            }

        }

    </style>

</head>


<body>


<div class="receiver-container">


    <!-- =========================================
         SIDEBAR
    ========================================== -->

    <aside class="receiver-sidebar">

        <a href="dashboard.php"
           class="receiver-brand">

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
               class="receiver-nav-link active">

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



    <!-- =========================================
         MAIN CONTENT
    ========================================== -->

    <main class="receiver-main">


        <!-- HEADER -->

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
                            src="../<?= food_details_e($profilePicture) ?>"
                            alt="Receiver profile picture"
                            class="receiver-user-avatar">

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= food_details_e($receiverInitial) ?>
                        </div>

                    <?php endif; ?>


                    <div class="receiver-user-details">

                        <span>Welcome,</span>

                        <strong>
                            <?= food_details_e($receiverName) ?>
                        </strong>

                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>



        <!-- =====================================
             FOOD DETAILS CONTENT
        ====================================== -->

        <div class="receiver-content">

            <div class="food-details-page">


                <!-- BREADCRUMB -->

                <div class="food-details-breadcrumb">

                    <a href="dashboard.php">
                        Dashboard
                    </a>

                    <i class="bi bi-chevron-right"></i>

                    <a href="browse-food.php">
                        Browse Food
                    </a>

                    <i class="bi bi-chevron-right"></i>

                    <span>Food Details</span>

                </div>



                <!-- FOOD DETAILS CARD -->

                <section class="food-details-card">


                    <!-- FOOD IMAGE -->

                    <div class="food-details-image">

                        <?php if ($foodImageExists): ?>

                            <img
                                src="../<?= food_details_e($foodImage) ?>"
                                alt="<?= food_details_e($food['food_name']) ?>">

                        <?php else: ?>

                            <div class="food-details-image-placeholder">

                                <i class="bi bi-image"></i>

                                <span>
                                    Food image not available
                                </span>

                            </div>

                        <?php endif; ?>

                    </div>



                    <!-- FOOD INFORMATION -->

                    <div class="food-details-information">


                        <!-- CATEGORY -->

                        <span class="food-details-category">

                            <?= food_details_e(
                                ucfirst($food['category'])
                            ) ?>

                        </span>



                        <!-- FOOD NAME -->

                        <h1>
                            <?= food_details_e($food['food_name']) ?>
                        </h1>


                        <p class="food-details-description">

                            Discover this food donation shared
                            by one of our generous donors.

                            Help reduce food waste by rescuing
                            available food.

                        </p>



                        <!-- PRICE -->

                        <div class="food-details-price">

                            <?php if ($food['donation_type'] === 'Paid'): ?>

                                <strong>

                                    ৳<?= number_format(
                                        (float)$food['price'],
                                        2
                                    ) ?>

                                </strong>

                                <span>Paid donation</span>

                            <?php else: ?>

                                <strong class="free-price">
                                    Free
                                </strong>

                                <span>Free donation</span>

                            <?php endif; ?>

                        </div>



                        <!-- STATUS -->

                        <span class="food-details-status <?= food_details_e($statusClass) ?>">

                            <i class="bi bi-circle-fill"></i>

                            <?= food_details_e($statusText) ?>

                        </span>



                        <!-- FOOD INFORMATION -->

                        <div class="food-details-info-list">


                            <!-- AVAILABLE QUANTITY -->

                            <div class="food-details-info-item">

                                <div class="food-details-info-icon">
                                    <i class="bi bi-box-seam"></i>
                                </div>

                                <div class="food-details-info-text">

                                    <span>Available Quantity</span>

                                    <strong>
                                        <?= (int)$food['quantity_available'] ?>
                                        units available
                                    </strong>

                                </div>

                            </div>



                            <!-- ORIGINAL QUANTITY -->

                            <div class="food-details-info-item">

                                <div class="food-details-info-icon">
                                    <i class="bi bi-boxes"></i>
                                </div>

                                <div class="food-details-info-text">

                                    <span>Original Quantity</span>

                                    <strong>
                                        <?= (int)$food['quantity'] ?>
                                        units
                                    </strong>

                                </div>

                            </div>



                            <!-- PICKUP LOCATION -->

                            <div class="food-details-info-item">

                                <div class="food-details-info-icon">
                                    <i class="bi bi-geo-alt-fill"></i>
                                </div>

                                <div class="food-details-info-text">

                                    <span>Pickup Location</span>

                                    <strong>
                                        <?= food_details_e(
                                            $food['pickup_location']
                                        ) ?>
                                    </strong>

                                </div>

                            </div>



                            <!-- DONATION DATE -->

                            <div class="food-details-info-item">

                                <div class="food-details-info-icon">
                                    <i class="bi bi-calendar-event"></i>
                                </div>

                                <div class="food-details-info-text">

                                    <span>Posted On</span>

                                    <strong>
                                        <?= date(
                                            'd M Y',
                                            strtotime($food['created_at'])
                                        ) ?>
                                    </strong>

                                </div>

                            </div>


                        </div>



                        <!-- DONOR INFORMATION -->

                        <div class="food-details-donor">

                            <div class="food-details-donor-avatar">

                                <i class="bi bi-shop"></i>

                            </div>

                            <div class="food-details-donor-info">

                                <span>Food Donated By</span>

                                <strong>
                                    <?= food_details_e(
                                        $food['donor_name']
                                    ) ?>
                                </strong>

                            </div>

                        </div>


<div class="request-food-section">

    <h3>Request This Food</h3>

    <?php if ($requestFlash): ?>
        <div class="request-message <?= htmlspecialchars($requestFlash['type']) ?>">
            <?= htmlspecialchars($requestFlash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($activeRequest): ?>

        <p>
            You already have a
            <strong>
                <?= htmlspecialchars($activeRequest['status']) ?>
            </strong>
            request for this food.
        </p>

    <?php elseif (
        (int)$food['quantity_available'] > 0 &&
        in_array(
            $food['status'],
            ['Available', 'Partially Reserved'],
            true
        )
    ): ?>

        <form method="POST" action="food-details.php?id=<?= (int)$food['id'] ?>">

            <input
                type="hidden"
                name="action"
                value="request_food"
            >

            <input
                type="hidden"
                name="donation_id"
                value="<?= (int)$food['id'] ?>"
            >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($csrfToken) ?>"
            >

            <label for="quantity_requested">
                Quantity you need
            </label>

            <input
                type="number"
                id="quantity_requested"
                name="quantity_requested"
                min="1"
                max="<?= (int)$food['quantity_available'] ?>"
                value="1"
                required
            >

            <button type="submit" class="food-details-button">
                <i class="bi bi-send"></i>
                Request Food
            </button>

        </form>

    <?php else: ?>

        <p>This food is currently unavailable.</p>

    <?php endif; ?>

</div>


                        <!-- ACTION BUTTONS -->

                        <div class="food-details-actions">

                            <a href="browse-food.php"
                               class="food-details-back-button">

                                <i class="bi bi-arrow-left"></i>

                                Back to Browse Food

                            </a>

                        </div>


                    </div>

                </section>



                <!-- HELPFUL NOTE -->

                <div class="food-details-note">

                    <i class="bi bi-info-circle-fill"></i>

                    <p>

                        <strong>Important information:</strong>

                        Please check the available quantity,
                        donation type and pickup location
                        before requesting this food.

                        Availability may change when another
                        receiver requests the donation.

                    </p>

                </div>


            </div>

        </div>

    </main>

</div>



<!-- =========================================
     MOBILE SIDEBAR JAVASCRIPT
========================================== -->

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
