
<?php

// =====================================================
// 1. AUTHENTICATION AND DATABASE CONNECTION
// =====================================================

require_once __DIR__ . "/../backend/auth.php";

require_role("Donor");

require_once __DIR__ . "/../backend/db.php";

$donor_id = (int) $_SESSION["user_id"];
$donor_name = $_SESSION["user_name"] ?? "Donor";

// =====================================================
// 2. HELPER FUNCTIONS
// =====================================================

function e($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        "UTF-8"
    );
}

function redirectToPosts($query = "")
{
    header("Location: my-food-posts.php" . $query);
    exit;
}

// Allowed food categories.
// These match backend/save_donation.php.

$allowed_categories = [
    "vegetables" => "Vegetables",
    "bread"      => "Bread",
    "meals"      => "Meals",
    "fruits"     => "Fruits",
    "other"      => "Other"
];

$allowed_donation_types = [
    "Free",
    "Paid"
];

$errors = [];
$success = false;
$is_collected = false;
$reserved_quantity = 0;
$current_image = null;
$new_image_absolute = null;

// =====================================================
// 3. GENERATE CSRF TOKEN
// =====================================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

// =====================================================
// 4. GET FOOD POST ID
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $post_id = filter_input(
        INPUT_POST,
        "id",
        FILTER_VALIDATE_INT
    );

} else {

    $post_id = filter_input(
        INPUT_GET,
        "id",
        FILTER_VALIDATE_INT
    );

}

if (!$post_id || $post_id < 1) {
    http_response_code(400);
    exit("Invalid food post ID.");
}

// =====================================================
// 5. INITIALIZE FORM VALUES
// =====================================================

$form = [
    "food_name"       => "",
    "category"        => "",
    "quantity"        => "",
    "donation_type"   => "Free",
    "price"           => "0.00",
    "pickup_location" => ""
];

// =====================================================
// 6. FETCH FOOD POST
// =====================================================

$post = null;

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Start a transaction before locking the donation.
    $conn->begin_transaction();

    $sql = "SELECT
                id,
                donor_id,
                food_name,
                category,
                quantity,
                quantity_available,
                donation_type,
                price,
                pickup_location,
                status,
                image_path
            FROM donations
            WHERE id = ? AND donor_id = ?
            LIMIT 1
            FOR UPDATE";

} else {

    $sql = "SELECT
                id,
                donor_id,
                food_name,
                category,
                quantity,
                quantity_available,
                donation_type,
                price,
                pickup_location,
                status,
                image_path
            FROM donations
            WHERE id = ? AND donor_id = ?
            LIMIT 1";

}

$stmt = $conn->prepare($sql);

if (!$stmt) {

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $conn->rollback();
    }

    error_log("Edit food post query failed: " . $conn->error);

    http_response_code(500);
    exit("Unable to load the food post.");

}

$stmt->bind_param(
    "ii",
    $post_id,
    $donor_id
);

$stmt->execute();

$result = $stmt->get_result();

$post = $result->fetch_assoc();

$stmt->close();

// =====================================================
// 7. VERIFY POST OWNERSHIP
// =====================================================

if (!$post) {

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $conn->rollback();
    }

    http_response_code(404);
    exit("Food post not found or access denied.");

}

// =====================================================
// 8. CHECK DONATION STATUS AND RESERVED QUANTITY
// =====================================================

$is_collected = ($post["status"] === "Collected");

$reserved_quantity =
    (int) $post["quantity"] -
    (int) $post["quantity_available"];

// Protect against inconsistent database values.
if (
    $reserved_quantity < 0 ||
    (int) $post["quantity_available"] < 0
) {

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $conn->rollback();
    }

    error_log("Invalid donation quantities for post #" . $post_id);

    http_response_code(500);
    exit("The donation quantities are inconsistent. Please contact support.");

}

$current_image = $post["image_path"];

// Populate the form with existing database information.

$form = [
    "food_name"       => $post["food_name"],
    "category"        => $post["category"],
    "quantity"        => (string) $post["quantity"],
    "donation_type"   => $post["donation_type"],
    "price"           => (string) $post["price"],
    "pickup_location" => $post["pickup_location"]
];

// =====================================================
// 9. PROCESS FORM SUBMISSION
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // -------------------------------------------------
    // A. VERIFY CSRF TOKEN
    // -------------------------------------------------

    $submitted_token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($submitted_token) ||
        !hash_equals($csrf_token, $submitted_token)
    ) {

        $errors[] = "Invalid form submission. Please refresh and try again.";

    }

    // -------------------------------------------------
    // B. PREVENT EDITING COLLECTED DONATIONS
    // -------------------------------------------------

    if ($is_collected) {

        $errors[] = "Collected donations cannot be edited.";

    }

    // -------------------------------------------------
    // C. RECEIVE FORM VALUES
    // -------------------------------------------------

    $form["food_name"] = trim(
        $_POST["food_name"] ?? ""
    );

    $form["category"] = trim(
        $_POST["category"] ?? ""
    );

    $form["quantity"] = trim(
        (string) ($_POST["quantity"] ?? "")
    );

    $form["donation_type"] = trim(
        $_POST["donation_type"] ?? ""
    );

    $form["price"] = trim(
        (string) ($_POST["price"] ?? "0")
    );

    $form["pickup_location"] = trim(
        $_POST["pickup_location"] ?? ""
    );

    // -------------------------------------------------
    // D. VALIDATE FOOD NAME
    // -------------------------------------------------

    if (
        $form["food_name"] === "" ||
        strlen($form["food_name"]) > 150
    ) {

        $errors[] = "Enter a valid food name.";

    }

    // -------------------------------------------------
    // E. VALIDATE CATEGORY
    // -------------------------------------------------

    if (
        !array_key_exists(
            $form["category"],
            $allowed_categories
        )
    ) {

        $errors[] = "Select a valid food category.";

    }

    // -------------------------------------------------
    // F. VALIDATE QUANTITY
    // -------------------------------------------------

    $new_quantity = filter_var(
        $form["quantity"],
        FILTER_VALIDATE_INT
    );

    if (
        $new_quantity === false ||
        $new_quantity === null ||
        $new_quantity < 1
    ) {

        $errors[] = "Quantity must be at least 1.";

    } elseif ($new_quantity < $reserved_quantity) {

        $errors[] =
            "Quantity cannot be lower than the "
            . $reserved_quantity
            . " units already reserved.";

    }

    // -------------------------------------------------
    // G. VALIDATE DONATION TYPE
    // -------------------------------------------------

    if (
        !in_array(
            $form["donation_type"],
            $allowed_donation_types,
            true
        )
    ) {

        $errors[] = "Select a valid donation type.";

    }

    // -------------------------------------------------
    // H. VALIDATE PRICE
    // -------------------------------------------------

    $price = 0.00;

    if (
        !preg_match(
            '/^\d{1,8}(\.\d{1,2})?$/',
            $form["price"]
        )
    ) {

        $errors[] = "Enter a valid price.";

    } else {

        $price = (float) $form["price"];

        if ($form["donation_type"] === "Paid" && $price <= 0) {

            $errors[] =
                "Paid donations must have a price greater than zero.";

        }

    }

    if ($form["donation_type"] === "Free") {

        $price = 0.00;
        $form["price"] = "0.00";

    }

    // -------------------------------------------------
    // I. VALIDATE PICKUP LOCATION
    // -------------------------------------------------

    if (
        $form["pickup_location"] === "" ||
        strlen($form["pickup_location"]) > 255
    ) {

        $errors[] = "Enter a valid pickup location.";

    }

    // =================================================
    // 10. HANDLE OPTIONAL IMAGE UPLOAD
    // =================================================

    $new_image_path = $current_image;

    if (
        isset($_FILES["food_image"]) &&
        $_FILES["food_image"]["error"] !== UPLOAD_ERR_NO_FILE
    ) {

        $image = $_FILES["food_image"];

        if ($image["error"] !== UPLOAD_ERR_OK) {

            $errors[] = "The image upload failed.";

        } elseif (!is_uploaded_file($image["tmp_name"])) {

            $errors[] = "Invalid image upload.";

        } elseif (
            $image["size"] <= 0 ||
            $image["size"] > 5 * 1024 * 1024
        ) {

            $errors[] = "Image size must not exceed 5 MB.";

        } else {

            $finfo = new finfo(FILEINFO_MIME_TYPE);

            $mime_type = $finfo->file($image["tmp_name"]);

            $allowed_image_types = [
                "image/jpeg" => "jpg",
                "image/png"  => "png",
                "image/webp" => "webp"
            ];

            if (
                !isset($allowed_image_types[$mime_type]) ||
                getimagesize($image["tmp_name"]) === false
            ) {

                $errors[] =
                    "Only valid JPG, PNG and WebP images are allowed.";

            } else {

                $upload_directory = __DIR__ . "/../images/";

                if (
                    !is_dir($upload_directory) &&
                    !mkdir($upload_directory, 0755, true)
                ) {

                    $errors[] = "Could not access the image directory.";

                } else {

                    $filename = bin2hex(random_bytes(16))
                        . "."
                        . $allowed_image_types[$mime_type];

                    $new_image_absolute =
                        $upload_directory . $filename;

                    if (
                        move_uploaded_file(
                            $image["tmp_name"],
                            $new_image_absolute
                        )
                    ) {

                        $new_image_path = "images/" . $filename;

                    } else {

                        $errors[] = "Could not save the new image.";

                        $new_image_absolute = null;

                    }

                }

            }

        }

    }

    // =================================================
    // 11. UPDATE DONATION DATABASE RECORD
    // =================================================

    if (empty($errors)) {

        $new_available_quantity =
            $new_quantity - $reserved_quantity;

        // Determine the updated donation status.

        if ($new_available_quantity === 0) {

            $new_status = "Reserved";

        } elseif ($reserved_quantity > 0) {

            $new_status = "Partially Reserved";

        } else {

            $new_status = "Available";

        }

        $sql = "UPDATE donations SET

                    food_name = ?,
                    category = ?,
                    quantity = ?,
                    quantity_available = ?,
                    donation_type = ?,
                    price = ?,
                    pickup_location = ?,
                    image_path = ?,
                    status = ?

                WHERE id = ? AND donor_id = ?";

        $stmt = $conn->prepare($sql);

        if (!$stmt) {

            $errors[] = "Could not prepare the database update.";

            error_log(
                "Donation update preparation failed: "
                . $conn->error
            );

        } else {

            $stmt->bind_param(

                "ssiisdsssii",

                $form["food_name"],
                $form["category"],
                $new_quantity,
                $new_available_quantity,
                $form["donation_type"],
                $price,
                $form["pickup_location"],
                $new_image_path,
                $new_status,
                $post_id,
                $donor_id

            );

            if ($stmt->execute()) {

                $stmt->close();

                // Commit all database changes.
                $conn->commit();

                // Delete the previous image only after
                // the database update succeeds.

                if (
                    $new_image_absolute !== null &&
                    !empty($current_image) &&
                    strpos($current_image, "images/") === 0
                ) {

                    $old_image_name = basename($current_image);

                    $old_image_absolute =
                        __DIR__
                        . "/../images/"
                        . $old_image_name;

                    if (
                        is_file($old_image_absolute) &&
                        realpath($old_image_absolute) !==
                        realpath($new_image_absolute)
                    ) {

                        unlink($old_image_absolute);

                    }

                }

                // Redirect after successful update.
                redirectToPosts("?updated=1");

            } else {

                $errors[] = "Could not update your food post.";

                error_log(
                    "Donation update failed: "
                    . $stmt->error
                );

                $stmt->close();

            }

        }

    }

    // =================================================
    // 12. CLEAN UP FAILED UPLOADS AND ROLLBACK
    // =================================================

    if (!empty($errors)) {

        if (
            $new_image_absolute !== null &&
            is_file($new_image_absolute)
        ) {

            unlink($new_image_absolute);

        }

        $conn->rollback();

    }

}

// =====================================================
// 13. DISPLAY PAGE
// =====================================================

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Edit Food Post | Food Waste Rescue</title>

    <!-- Google Fonts -->

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <!-- Bootstrap Icons -->

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Existing Donor Dashboard Styles -->

    <link rel="stylesheet"
          href="../css/donor-food-posts.css">

    <!-- Edit Page Styles -->

    <style>

        /* =====================================
           EDIT FOOD POST PAGE
        ===================================== */

        .edit-page-card {

            background: #ffffff;

            border: 1px solid #dfe9df;

            border-radius: 10px;

            padding: 28px;

            margin-top: 22px;

            box-shadow: 0 3px 12px rgba(28, 67, 35, 0.04);

        }

        .edit-card-heading {

            margin-bottom: 25px;

            padding-bottom: 18px;

            border-bottom: 1px solid #e8eee7;

        }

        .edit-card-heading h2 {

            font-family: "Playfair Display", serif;

            font-size: 23px;

            color: #153e22;

            margin-bottom: 6px;

        }

        .edit-card-heading p {

            font-size: 13px;

            color: #7c897e;

        }

        /* FORM GRID */

        .edit-form-grid {

            display: grid;

            grid-template-columns: repeat(2, minmax(0, 1fr));

            gap: 22px;

        }

        .form-group {

            display: flex;

            flex-direction: column;

            gap: 9px;

        }

        .form-group.full-width {

            grid-column: 1 / -1;

        }

        .form-group label {

            color: #24452d;

            font-size: 13px;

            font-weight: 700;

        }

        .form-group input,
        .form-group select {

            width: 100%;

            min-height: 46px;

            padding: 11px 13px;

            border: 1px solid #dce6dc;

            border-radius: 7px;

            outline: none;

            background: #ffffff;

            color: #23452b;

            font-family: "DM Sans", sans-serif;

            font-size: 13px;

            transition: border-color 0.2s ease,
                        box-shadow 0.2s ease;

        }

        .form-group input:focus,
        .form-group select:focus {

            border-color: #449849;

            box-shadow: 0 0 0 3px rgba(68, 152, 73, 0.10);

        }

        .form-group input[type="file"] {

            padding: 9px;

            background: #f8fbf7;

        }

        .field-help {

            color: #849087;

            font-size: 11px;

            line-height: 1.5;

        }

        /* IMAGE PREVIEW */

        .current-image-wrapper {

            display: flex;

            align-items: center;

            gap: 18px;

            margin-bottom: 10px;

            padding: 12px;

            background: #f7faf6;

            border: 1px solid #e5ede3;

            border-radius: 8px;

        }

        .current-image-wrapper img {

            width: 115px;

            height: 85px;

            object-fit: cover;

            border-radius: 6px;

        }

        .current-image-info {

            display: flex;

            flex-direction: column;

            gap: 5px;

        }

        .current-image-info strong {

            font-size: 12px;

            color: #25452d;

        }

        .current-image-info span {

            font-size: 11px;

            color: #849087;

        }

        /* QUANTITY INFORMATION */

        .quantity-information {

            grid-column: 1 / -1;

            display: flex;

            flex-wrap: wrap;

            gap: 12px;

            padding: 15px;

            background: #f1f8ef;

            border: 1px solid #dcebd8;

            border-radius: 8px;

        }

        .quantity-stat {

            flex: 1;

            min-width: 110px;

        }

        .quantity-stat span {

            display: block;

            margin-bottom: 5px;

            color: #748575;

            font-size: 11px;

        }

        .quantity-stat strong {

            color: #286d36;

            font-size: 17px;

        }

        /* ALERTS */

        .form-alert {

            padding: 14px 16px;

            margin-bottom: 22px;

            border-radius: 7px;

            font-size: 13px;

            line-height: 1.6;

        }

        .form-alert.error {

            background: #fff3f1;

            border: 1px solid #f0cbc5;

            color: #a53c31;

        }

        .form-alert p + p {

            margin-top: 5px;

        }

        .form-alert i {

            margin-right: 7px;

        }

        .form-alert.warning {

            background: #fff8e9;

            border: 1px solid #f1dfb5;

            color: #86601c;

        }

        /* FORM ACTIONS */

        .edit-form-actions {

            display: flex;

            align-items: center;

            justify-content: flex-end;

            gap: 12px;

            margin-top: 28px;

            padding-top: 20px;

            border-top: 1px solid #e8eee7;

        }

        .cancel-button,
        .save-button {

            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 8px;

            min-height: 43px;

            padding: 11px 19px;

            border-radius: 7px;

            font-family: "DM Sans", sans-serif;

            font-size: 13px;

            font-weight: 700;

            cursor: pointer;

            transition: 0.2s ease;

        }

        .cancel-button {

            color: #536456;

            background: #ffffff;

            border: 1px solid #dce6dc;

        }

        .cancel-button:hover {

            background: #f3f7f2;

        }

        .save-button {

            color: #ffffff;

            background: #449849;

            border: 1px solid #449849;

        }

        .save-button:hover {

            background: #337e39;

        }

        .save-button:disabled {

            opacity: 0.5;

            cursor: not-allowed;

        }

        /* FOOTER */

        .edit-page-footer {

            display: flex;

            justify-content: space-between;

            gap: 15px;

            margin-top: 24px;

            padding-top: 18px;

            border-top: 1px solid #e5ebe3;

            color: #849087;

            font-size: 11px;

        }

        .edit-page-footer a {

            color: #527c56;

            margin-left: 15px;

        }

        /* RESPONSIVE */

        @media (max-width: 768px) {

            .edit-page-card {

                padding: 19px;

            }

            .edit-form-grid {

                grid-template-columns: 1fr;

            }

            .form-group.full-width,
            .quantity-information {

                grid-column: auto;

            }

            .edit-form-actions {

                flex-direction: column-reverse;

                align-items: stretch;

            }

            .cancel-button,
            .save-button {

                width: 100%;

            }

            .edit-page-footer {

                flex-direction: column;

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


            <a href="my-food-posts.php"
               class="menu-link active">

                <i class="bi bi-egg-fried"></i>

                <span>My Food Posts</span>

            </a>


            <a href="requests.php" class="menu-link">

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


            <a href="../backend/logout.php"
               class="logout-link">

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

                        <strong>
                            <?= e($donor_name) ?>
                        </strong>

                        <span>
                            Donor Account
                        </span>

                    </div>

                    <i class="bi bi-chevron-down user-chevron"></i>

                </div>

            </div>

        </header>


        <!-- PAGE CONTENT -->

        <div class="content-wrapper">


            <!-- PAGE HEADING -->

            <section class="page-heading">

                <div class="heading-text">

                    <p class="page-label">
                        DONOR WORKSPACE
                    </p>

                    <h1>
                        Edit Food Post
                    </h1>

                    <p class="page-description">

                        Update the details of your food donation.

                    </p>

                </div>


                <a href="my-food-posts.php"
                   class="add-food-button">

                    <i class="bi bi-arrow-left"></i>

                    Back to Posts

                </a>

            </section>


            <!-- EDIT FORM CARD -->

            <section class="edit-page-card">


                <div class="edit-card-heading">

                    <h2>
                        Donation Details
                    </h2>

                    <p>

                        Update your food information and
                        keep your donation details accurate.

                    </p>

                </div>


                <!-- ERROR MESSAGES -->

                <?php if (!empty($errors)): ?>

                    <div class="form-alert error">

                        <strong>
                            <i class="bi bi-exclamation-circle"></i>
                            Please correct the following:
                        </strong>

                        <?php foreach ($errors as $error): ?>

                            <p>
                                <?= e($error) ?>
                            </p>

                        <?php endforeach; ?>

                    </div>

                <?php endif; ?>


                <!-- COLLECTED DONATION WARNING -->

                <?php if ($is_collected): ?>

                    <div class="form-alert warning">

                        <strong>
                            <i class="bi bi-lock-fill"></i>
                            Editing Disabled
                        </strong>

                        <p>
                            This donation has already been collected.
                            Its details can no longer be changed.
                        </p>

                    </div>

                <?php endif; ?>


                <!-- FORM -->

                <form method="POST"
                      enctype="multipart/form-data"
                      id="editFoodForm">


                    <!-- CSRF TOKEN -->

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= e($csrf_token) ?>">


                    <!-- POST ID -->

                    <input type="hidden"
                           name="id"
                           value="<?= (int) $post_id ?>">


                    <div class="edit-form-grid">


                        <!-- QUANTITY INFORMATION -->

                        <div class="quantity-information">

                            <div class="quantity-stat">

                                <span>
                                    Original Quantity
                                </span>

                                <strong>
                                    <?= (int) $post["quantity"] ?>
                                </strong>

                            </div>


                            <div class="quantity-stat">

                                <span>
                                    Available Quantity
                                </span>

                                <strong>
                                    <?= (int) $post["quantity_available"] ?>
                                </strong>

                            </div>


                            <div class="quantity-stat">

                                <span>
                                    Reserved Quantity
                                </span>

                                <strong>
                                    <?= (int) $reserved_quantity ?>
                                </strong>

                            </div>

                        </div>


                        <!-- FOOD NAME -->

                        <div class="form-group">

                            <label for="food_name">
                                Food Name *
                            </label>

                            <input
                                type="text"
                                id="food_name"
                                name="food_name"
                                maxlength="150"
                                value="<?= e($form["food_name"]) ?>"
                                placeholder="Example: Mixed Vegetable Rice"
                                required
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                        </div>


                        <!-- FOOD CATEGORY -->

                        <div class="form-group">

                            <label for="category">
                                Food Category *
                            </label>

                            <select
                                id="category"
                                name="category"
                                required
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                                <option value="">
                                    Select a category
                                </option>

                                <?php foreach (
                                    $allowed_categories as $value => $label
                                ): ?>

                                    <option
                                        value="<?= e($value) ?>"
                                        <?= $form["category"] === $value
                                            ? "selected"
                                            : "" ?>
                                    >

                                        <?= e($label) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>


                        <!-- QUANTITY -->

                        <div class="form-group">

                            <label for="quantity">
                                Original Quantity *
                            </label>

                            <input
                                type="number"
                                id="quantity"
                                name="quantity"
                                min="<?= max(1, $reserved_quantity) ?>"
                                step="1"
                                value="<?= e($form["quantity"]) ?>"
                                required
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                            <span class="field-help">

                                You cannot set the quantity below
                                the already reserved amount
                                (<?= (int) $reserved_quantity ?>).

                            </span>

                        </div>


                        <!-- DONATION TYPE -->

                        <div class="form-group">

                            <label for="donation_type">
                                Donation Type *
                            </label>

                            <select
                                id="donation_type"
                                name="donation_type"
                                required
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                                <option
                                    value="Free"
                                    <?= $form["donation_type"] === "Free"
                                        ? "selected"
                                        : "" ?>
                                >
                                    Free Donation
                                </option>

                                <option
                                    value="Paid"
                                    <?= $form["donation_type"] === "Paid"
                                        ? "selected"
                                        : "" ?>
                                >
                                    Paid Donation
                                </option>

                            </select>

                        </div>


                        <!-- PRICE -->

                        <div class="form-group">

                            <label for="price">
                                Price (৳)
                            </label>

                            <input
                                type="number"
                                id="price"
                                name="price"
                                min="0"
                                max="99999999.99"
                                step="0.01"
                                value="<?= e($form["price"]) ?>"
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                            <span class="field-help">

                                Free donations automatically have
                                a price of ৳0.00.

                            </span>

                        </div>


                        <!-- PICKUP LOCATION -->

                        <div class="form-group">

                            <label for="pickup_location">
                                Pickup Location *
                            </label>

                            <input
                                type="text"
                                id="pickup_location"
                                name="pickup_location"
                                maxlength="255"
                                value="<?= e($form["pickup_location"]) ?>"
                                placeholder="Example: Zindabazar, Sylhet"
                                required
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                        </div>


                        <!-- CURRENT FOOD IMAGE -->

                        <div class="form-group full-width">

                            <label>
                                Current Food Image
                            </label>


                            <?php if (!empty($current_image)): ?>

                                <div class="current-image-wrapper">

                                    <img
                                        src="../<?= e($current_image) ?>"
                                        alt="<?= e($form["food_name"]) ?>"
                                    >

                                    <div class="current-image-info">

                                        <strong>
                                            Existing donation image
                                        </strong>

                                        <span>
                                            Upload a new image below
                                            if you want to replace it.
                                        </span>

                                    </div>

                                </div>

                            <?php else: ?>

                                <p class="field-help">
                                    No image is currently attached
                                    to this donation.
                                </p>

                            <?php endif; ?>

                        </div>


                        <!-- REPLACE IMAGE -->

                        <div class="form-group full-width">

                            <label for="food_image">
                                Replace Food Image
                            </label>

                            <input
                                type="file"
                                id="food_image"
                                name="food_image"
                                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                <?= $is_collected ? "disabled" : "" ?>
                            >

                            <span class="field-help">

                                Accepted formats: JPG, PNG, WebP.
                                Maximum size: 5 MB.
                                Leave empty to keep the existing image.

                            </span>

                        </div>


                    </div>


                    <!-- FORM ACTIONS -->

                    <div class="edit-form-actions">


                        <a href="my-food-posts.php"
                           class="cancel-button">

                            <i class="bi bi-x-circle"></i>

                            Cancel

                        </a>


                        <button
                            type="submit"
                            class="save-button"
                            <?= $is_collected ? "disabled" : "" ?>
                        >

                            <i class="bi bi-check2-circle"></i>

                            Save Changes

                        </button>


                    </div>


                </form>


            </section>


            <!-- FOOTER -->

            <footer class="edit-page-footer">

                <span>
                    Food Waste Rescue © 2026.
                    Together, let's reduce food waste.
                </span>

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


<!-- =====================================
     PRICE FIELD BEHAVIOR
====================================== -->

<script>

document.addEventListener("DOMContentLoaded", function () {

    const donationType = document.getElementById("donation_type");

    const priceInput = document.getElementById("price");

    function updatePriceField() {

        if (!donationType || !priceInput) {
            return;
        }

        if (donationType.value === "Free") {

            priceInput.value = "0.00";

            priceInput.readOnly = true;

            priceInput.style.background = "#f2f6f1";

        } else {

            if (
                priceInput.value === "0.00" ||
                priceInput.value === "0"
            ) {

                priceInput.value = "";

            }

            priceInput.readOnly = false;

            priceInput.style.background = "#ffffff";

        }

    }

    if (donationType && priceInput) {

        donationType.addEventListener(
            "change",
            updatePriceField
        );

        updatePriceField();

    }

});

</script>


</body>

</html>
