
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
// 2. HELPERS
// =====================================================

function e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function redirectProfile($tab = 'personal')
{
    header('Location: profile.php?tab=' . urlencode($tab));
    exit;
}


// =====================================================
// 3. DETECT EXISTING USERS TABLE COLUMNS
// =====================================================

$columns = [];

$result = $conn->query("SHOW COLUMNS FROM users");

if (!$result) {
    error_log('Could not inspect users table: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load account information.');
}

while ($row = $result->fetch_assoc()) {
    $columns[] = $row['Field'];
}

$result->free();

$hasColumn = static function ($name) use ($columns) {
    return in_array($name, $columns, true);
};


// =====================================================
// 4. CSRF TOKEN
// =====================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];


// =====================================================
// 5. PROFILE FIELD MAPPING
// =====================================================

// Only use columns that actually exist.

$profileFields = [
    'name' => 'name',
    'email' => 'email',
    'phone' => 'phone',
    'organisation_type' => 'organisation_type',
    'address' => 'address',
    'city' => 'city'
];

$availableFields = [];

foreach ($profileFields as $key => $column) {
    if ($hasColumn($column)) {
        $availableFields[$key] = $column;
    }
}


// =====================================================
// 6. PASSWORD COLUMN DETECTION
// =====================================================

$passwordColumn = null;

foreach (['password', 'password_hash'] as $candidate) {
    if ($hasColumn($candidate)) {
        $passwordColumn = $candidate;
        break;
    }
}

if (!$passwordColumn) {
    error_log('No recognized password column in users table.');
}


// =====================================================
// 7. LOAD DONOR INFORMATION
// =====================================================

$selectFields = ['id'];
if ($hasColumn('profile_picture')) {
    $selectFields[] = 'profile_picture';
}

foreach ($availableFields as $column) {
    $selectFields[] = "`$column`";
}

foreach (['role', 'created_at', 'status'] as $optional) {
    if ($hasColumn($optional)) {
        $selectFields[] = "`$optional`";
    }
}

if ($passwordColumn) {
    $selectFields[] = "`$passwordColumn`";
}

$sql = "SELECT " . implode(', ', array_unique($selectFields))
     . " FROM users WHERE id = ? LIMIT 1";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('Profile query failed: ' . $conn->error);
    http_response_code(500);
    exit('Unable to load your profile.');
}

$stmt->bind_param('i', $donorId);
$stmt->execute();

$user = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$user) {
    http_response_code(404);
    exit('Donor account not found.');
}


// =====================================================
// 8. TAB CONFIGURATION
// =====================================================

$allowedTabs = [
    'personal',
    'contact',
    'security',
    'account'
];

$activeTab = $_GET['tab'] ?? 'personal';

if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'personal';
}


// =====================================================
// 9. FLASH MESSAGES
// =====================================================

$flash = $_SESSION['profile_flash'] ?? null;

unset($_SESSION['profile_flash']);


// =====================================================
// 10. HANDLE FORM SUBMISSIONS
// =====================================================

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    $token = $_POST['csrf_token'] ?? '';

    $returnTab = $_POST['return_tab'] ?? 'personal';

    if (!in_array($returnTab, $allowedTabs, true)) {
        $returnTab = 'personal';
    }

    if (
        !is_string($token) ||
        !hash_equals($csrfToken, $token)
    ) {
        $errors[] = 'Invalid security token. Refresh the page and try again.';
    }

    // =================================================
    // A. UPDATE PERSONAL / CONTACT INFORMATION
    // =================================================

    if (
        in_array(
            $action,
            ['update_personal', 'update_contact'],
            true
        )
    ) {

        $fieldsToUpdate = [];

        if ($action === 'update_personal') {

            $fieldsToUpdate = [
                'name' => 'Full Name',
                'email' => 'Email Address',
                'organisation_type' => 'Organization Type'
            ];

        } elseif ($action === 'update_contact') {

            $fieldsToUpdate = [
                'phone' => 'Phone Number',
                'address' => 'Address',
                'city' => 'City'
            ];

        }

        $updates = [];
        $values = [];
        $types = '';

        foreach ($fieldsToUpdate as $key => $label) {

            if (!isset($availableFields[$key])) {
                continue;
            }

            $value = trim((string) ($_POST[$key] ?? ''));

            if ($key === 'name') {

                if ($value === '' || strlen($value) > 150) {
                    $errors[] = 'Name is required and must be 150 characters or fewer.';
                }

            } elseif ($key === 'email') {

                if (
                    !filter_var($value, FILTER_VALIDATE_EMAIL) ||
                    strlen($value) > 254
                ) {
                    $errors[] = 'Enter a valid email address.';
                }

            } elseif ($key === 'phone') {

                if ($value !== '' && strlen($value) > 30) {
                    $errors[] = 'Phone number is too long.';
                }

            } elseif (in_array($key, ['address', 'city'], true)) {

                if (strlen($value) > 255) {
                    $errors[] = $label . ' must be 255 characters or fewer.';
                }

            } elseif ($key === 'organisation_type') {

                if (strlen($value) > 100) {
                    $errors[] = 'Organization type is too long.';
                }

            }

            $updates[] = "`{$availableFields[$key]}` = ?";
            $values[] = $value;
            $types .= 's';

        }

        // Check whether another user already uses this email.

        if (
            !$errors &&
            $action === 'update_personal' &&
            isset($availableFields['email'])
        ) {

            $email = trim((string) ($_POST['email'] ?? ''));

            $check = $conn->prepare(
                "SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1"
            );

            if (!$check) {
                throw new RuntimeException('Could not verify email availability.');
            }

            $check->bind_param('si', $email, $donorId);
            $check->execute();

            $duplicate = $check->get_result()->fetch_assoc();

            $check->close();

            if ($duplicate) {
                $errors[] = 'This email address is already registered.';
            }

        }

        if (!$errors && $updates) {

            $sql = "UPDATE users SET "
                 . implode(', ', $updates)
                 . " WHERE id = ?";

            $values[] = $donorId;
            $types .= 'i';

            $stmt = $conn->prepare($sql);

            if (!$stmt) {
                throw new RuntimeException('Could not prepare profile update.');
            }

            $stmt->bind_param($types, ...$values);

            if (!$stmt->execute()) {
                throw new RuntimeException('Profile update failed.');
            }

            $stmt->close();

            // Refresh the session display name.

            if (
                $action === 'update_personal' &&
                isset($_POST['name'])
            ) {
                $_SESSION['user_name'] = trim($_POST['name']);
            }

            $_SESSION['profile_flash'] = [
                'type' => 'success',
                'message' => 'Profile information updated successfully.'
            ];

            redirectProfile($returnTab);
        }

    }


    // =================================================
    // B. UPLOAD PROFILE PICTURE
    // =================================================

    elseif ($action === 'upload_profile_picture') {

        if (!$hasColumn('profile_picture')) {
            $errors[] = 'Profile picture support is not configured.';
        }

        if (
            !isset($_FILES['profile_picture']) ||
            $_FILES['profile_picture']['error'] === UPLOAD_ERR_NO_FILE
        ) {
            $errors[] = 'Please select an image.';
        }

        if (!$errors) {

            $image = $_FILES['profile_picture'];

            if ($image['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Image upload failed.';
            } elseif (
                $image['size'] <= 0 ||
                $image['size'] > 5 * 1024 * 1024
            ) {
                $errors[] = 'Image must not exceed 5 MB.';
            } elseif (!is_uploaded_file($image['tmp_name'])) {
                $errors[] = 'Invalid image upload.';
            } else {

                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($image['tmp_name']);

                $allowedTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp'
                ];

                if (
                    !isset($allowedTypes[$mime]) ||
                    getimagesize($image['tmp_name']) === false
                ) {
                    $errors[] = 'Only valid JPG, PNG and WebP images are allowed.';
                } else {

                    $uploadDirectory = __DIR__ . '/../uploads/profile-pictures/';

                    if (
                        !is_dir($uploadDirectory) &&
                        !mkdir($uploadDirectory, 0755, true)
                    ) {
                        $errors[] = 'Could not create the upload directory.';
                    } else {

                        $filename = 'donor_' . $donorId . '_'
                            . bin2hex(random_bytes(12))
                            . '.' . $allowedTypes[$mime];

                        $absolutePath = $uploadDirectory . $filename;
                        $relativePath = 'uploads/profile-pictures/' . $filename;

                        if (!move_uploaded_file($image['tmp_name'], $absolutePath)) {
                            $errors[] = 'Could not save the profile picture.';
                        } else {

                            $oldPicture = $user['profile_picture'] ?? null;

                            $stmt = $conn->prepare(
                                'UPDATE users SET profile_picture = ? WHERE id = ?'
                            );

                            if (!$stmt) {
                                unlink($absolutePath);
                                throw new RuntimeException('Could not prepare profile picture update.');
                            }

                            $stmt->bind_param('si', $relativePath, $donorId);

                            if (!$stmt->execute()) {
                                $stmt->close();
                                unlink($absolutePath);
                                throw new RuntimeException('Could not update profile picture.');
                            }

                            $stmt->close();

                            // Delete the previous picture only after
                            // the new picture has been saved successfully.

                            if (
    $oldPicture &&
    strpos($oldPicture, 'uploads/profile-pictures/') === 0 &&
    basename($oldPicture) === substr(
        $oldPicture,
        strlen('uploads/profile-pictures/')
    )
) {
    $oldAbsolute = __DIR__ . '/../' . $oldPicture;

    if (is_file($oldAbsolute)) {
        unlink($oldAbsolute);
    }
}                  
                            $_SESSION['profile_flash'] = [
                                'type' => 'success',
                                'message' => 'Profile picture updated successfully.'
                            ];

                            redirectProfile($returnTab);
                        }
                    }
                }
            }
        }
    }



    // =================================================
    // C. CHANGE PASSWORD
    // =================================================

    elseif ($action === 'change_password') {

        if (!$passwordColumn) {

            $errors[] = 'Password management is unavailable because the password column could not be identified.';

        } else {

            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (
                !is_string($currentPassword) ||
                !is_string($newPassword) ||
                !is_string($confirmPassword)
            ) {
                $errors[] = 'Invalid password submission.';
            } else {

                $storedPassword = $user[$passwordColumn];

                if (!password_verify($currentPassword, $storedPassword)) {

                    $errors[] = 'Your current password is incorrect.';

                }

                if (strlen($newPassword) < 8) {

                    $errors[] = 'Your new password must contain at least 8 characters.';

                }

                if ($newPassword !== $confirmPassword) {

                    $errors[] = 'New password and confirmation do not match.';

                }

                if ($currentPassword === $newPassword) {

                    $errors[] = 'Your new password must be different from your current password.';

                }

            }

            if (!$errors) {

                $newHash = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $sql = "UPDATE users SET `$passwordColumn` = ? WHERE id = ?";

                $stmt = $conn->prepare($sql);

                if (!$stmt) {
                    throw new RuntimeException('Could not prepare password update.');
                }

                $stmt->bind_param('si', $newHash, $donorId);

                if (!$stmt->execute()) {
                    throw new RuntimeException('Password update failed.');
                }

                $stmt->close();

                $_SESSION['profile_flash'] = [
                    'type' => 'success',
                    'message' => 'Your password has been changed successfully.'
                ];

                redirectProfile('security');

            }

        }

    } else {

        $errors[] = 'Invalid profile action.';

    }

    $flash = [
        'type' => 'error',
        'message' => implode(' ', $errors)
    ];

    $activeTab = $returnTab;

    // Reload profile values after an unsuccessful operation.

    $stmt = $conn->prepare($sql = "SELECT "
        . implode(', ', array_unique($selectFields))
        . " FROM users WHERE id = ? LIMIT 1");

    if ($stmt) {
        $stmt->bind_param('i', $donorId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: $user;
        $stmt->close();
    }

}


// =====================================================
// 11. DISPLAY HELPERS
// =====================================================

$displayName = $user['name'] ?? $donorName;

$displayEmail = $user['email'] ?? '';

$displayPhone = $user['phone'] ?? '';

$displayOrganization = $user['organisation_type'] ?? '';

$initial = strtoupper(substr($displayName, 0, 1));

$registrationDate = null;

if (!empty($user['created_at'])) {
    $registrationDate = date(
        'd F Y',
        strtotime($user['created_at'])
    );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

<!-- Shared Donor Dashboard Layout -->
<link rel="stylesheet" href="../css/donor-dashboard.css">

<!-- Profile Page Styling -->
<link rel="stylesheet" href="../css/donor-profile.css">

<!-- Profile Picture Styling -->
<link rel="stylesheet" href="../css/donor-avatar.css">

    <style>

        .profile-layout {
            display: grid;
            grid-template-columns: 240px minmax(0, 1fr);
            gap: 22px;
            align-items: start;
        }

        .profile-navigation,
        .profile-panel,
        .profile-overview {
            background: #fff;
            border: 1px solid #e2eae0;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(28,66,35,.035);
        }

        .profile-navigation {
            padding: 18px 12px;
        }

        .profile-overview {
            padding: 20px;
            margin-bottom: 18px;
            display: flex;
            align-items: center;
            gap: 15px;
        }

       
.profile-avatar {
    width: 65px;
    height: 65px;
    min-width: 65px;
    min-height: 65px;
    flex: 0 0 65px;
    border-radius: 50%;
    overflow: hidden;
    background: #e9f3e6;
    color: #347f3d;
    display: flex;
    align-items: center;
    justify-content: center;
    font: 700 25px 'Playfair Display', serif;
}

.profile-avatar img {
    display: block;
    width: 65px;
    height: 65px;
    max-width: 65px;
    max-height: 65px;
    min-width: 65px;
    min-height: 65px;
    flex: 0 0 65px;
    object-fit: cover;
    object-position: center;
    border-radius: 50%;
}


        .profile-overview h2 {
            font: 700 19px 'Playfair Display', serif;
            color: #194623;
        }

        .profile-overview p {
            font-size: 12px;
            color: #829083;
            margin-top: 4px;
        }

        .profile-nav-label {
            padding: 5px 12px 12px;
            color: #94a094;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1px;
        }

        .profile-tab {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 12px;
            border-radius: 7px;
            border: 0;
            background: transparent;
            color: #637565;
            text-align: left;
            text-decoration: none;
            font: 600 12px 'DM Sans', sans-serif;
            margin-bottom: 5px;
            cursor: pointer;
        }

        .profile-tab i {
            font-size: 16px;
        }

        .profile-tab:hover,
        .profile-tab.active {
            background: #edf6e9;
            color: #347f3d;
        }

        .profile-panel {
            padding: 27px;
            min-width: 0;
        }

        .profile-section {
            display: none;
        }

        .profile-section.active {
            display: block;
        }

        .profile-section h2 {
            font: 700 22px 'Playfair Display', serif;
            color: #194623;
            margin-bottom: 7px;
        }

        .profile-description {
            font-size: 12px;
            color: #819084;
            line-height: 1.7;
            margin-bottom: 25px;
        }

        .profile-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 19px;
        }

        .profile-field {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .profile-field.full {
            grid-column: 1 / -1;
        }

        .profile-field label {
            font-size: 12px;
            font-weight: 700;
            color: #294c31;
        }

        .profile-field input,
        .profile-field select {
            width: 100%;
            min-height: 44px;
            padding: 11px 13px;
            border: 1px solid #dce6da;
            border-radius: 7px;
            background: #fff;
            color: #23432a;
            font: 13px 'DM Sans', sans-serif;
            outline: none;
        }

        .profile-field input:focus,
        .profile-field select:focus {
            border-color: #449849;
            box-shadow: 0 0 0 3px rgba(68,152,73,.12);
        }

        .profile-field input[readonly] {
            background: #f5f7f4;
            color: #758276;
        }

        .profile-field small {
            color: #879388;
            font-size: 10px;
        }

        .profile-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 26px;
            padding-top: 20px;
            border-top: 1px solid #e8eee6;
        }

        .profile-save {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 0;
            border-radius: 7px;
            background: #449849;
            color: #fff;
            padding: 11px 18px;
            font: 700 12px 'DM Sans', sans-serif;
            cursor: pointer;
        }

        .profile-save:hover {
            background: #347f3d;
        }

        .profile-alert {
            padding: 13px 15px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 12px;
        }

        .profile-alert.success {
            background: #eff8ed;
            border: 1px solid #d3e9ce;
            color: #28783a;
        }

        .profile-alert.error {
            background: #fff1ef;
            border: 1px solid #f0d0ca;
            color: #a43d32;
        }

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 43px;
        }

        .password-toggle {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #849084;
            cursor: pointer;
            font-size: 16px;
        }

        .account-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .account-item {
            padding: 17px;
            border: 1px solid #e6ece4;
            border-radius: 8px;
            background: #fafcf9;
        }

        .account-item span {
            display: block;
            color: #849084;
            font-size: 10px;
            margin-bottom: 8px;
        }

        .account-item strong {
            color: #315638;
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .security-note {
            margin-top: 20px;
            padding: 14px;
            background: #f2f8ef;
            color: #557459;
            border-radius: 7px;
            font-size: 11px;
            line-height: 1.7;
        }

        @media(max-width: 850px) {
            .profile-layout {
                grid-template-columns: 1fr;
            }

            .profile-navigation {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 5px;
            }

            .profile-nav-label {
                grid-column: 1 / -1;
            }
        }

        @media(max-width: 550px) {
            .profile-panel {
                padding: 19px;
            }

            .profile-form-grid,
            .account-grid {
                grid-template-columns: 1fr;
            }

            .profile-field.full {
                grid-column: auto;
            }

            .profile-navigation {
                grid-template-columns: 1fr 1fr;
            }

            .profile-tab {
                font-size: 11px;
                padding: 10px 8px;
            }
        }

    </style>

</head>

<body>

<div class="dashboard-container">


    <!-- SIDEBAR -->

    <aside class="sidebar">

        <a href="dashboard.php" class="brand">

            <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue Logo">

            <span class="brand-name">
                Food Waste<br>
                <strong>Rescue</strong>
            </span>

        </a>

        <div class="sidebar-label">DONOR MENU</div>

        <nav class="sidebar-menu">

            <a href="dashboard.php" class="menu-link">
                <i class="bi bi-grid"></i>
                <span>Dashboard</span>
            </a>

            <a href="my-food-posts.php" class="menu-link">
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

            <a href="profile.php" class="menu-link active">
                <i class="bi bi-person-circle"></i>
                <span>Profile</span>
            </a>

        </nav>

        <div class="sidebar-bottom">

            <div class="sidebar-note">
                <i class="bi bi-heart-fill"></i>
                <p>
                    Every meal saved is a step towards
                    a world without food waste.
                </p>
            </div>

            <a href="logout.php" class="logout-link">
                <i class="bi bi-box-arrow-right"></i>
                <span>Logout</span>
            </a>

        </div>

    </aside>


    <!-- MAIN CONTENT -->

    <main class="main-content">


        <!-- HEADER -->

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
                        <strong><?= e($displayName) ?></strong>
                        <span>Donor Account</span>
                    </div>

                    <i class="bi bi-chevron-down user-chevron"></i>

                </div>

            </div>

        </header>


        <div class="content-wrapper">


            <!-- PAGE HEADING -->

            <section class="page-heading">

                <div class="heading-text">

                    <p class="page-label">DONOR WORKSPACE</p>

                    <h1>My Profile</h1>

                    <p class="page-description">
                        Manage your personal information,
                        contact details and account security.
                    </p>

                </div>

            </section>


            <!-- FLASH MESSAGE -->

            <?php if ($flash): ?>

                <div class="profile-alert <?= e($flash['type']) ?>"
                     role="status">

                    <i class="bi bi-info-circle-fill"></i>

                    <?= e($flash['message']) ?>

                </div>

            <?php endif; ?>


           <!-- PROFILE OVERVIEW -->

<div class="profile-overview">

    <div class="profile-avatar">
        <?php if (!empty($user['profile_picture'])): ?>
            <img
                src="../<?= e($user['profile_picture']) ?>"
                alt="Donor profile picture"
            >
        <?php else: ?>
            <?= e($initial) ?>
        <?php endif; ?>
    </div>

    <div class="profile-overview-info">
        <h2><?= e($displayName) ?></h2>

        <p>
            <?= e($displayEmail) ?>
            &nbsp; · &nbsp;
            Donor Account
        </p>
    </div>

</div>

<!-- PROFILE PICTURE UPLOAD -->

<form
    action="profile.php?tab=personal"
    method="POST"
    enctype="multipart/form-data"
    class="profile-picture-form"
>
    <input type="hidden"
           name="csrf_token"
           value="<?= e($csrfToken) ?>">

    <input type="hidden"
           name="action"
           value="upload_profile_picture">

    <input type="hidden"
           name="return_tab"
           value="personal">

    <label for="profile_picture">Choose a profile picture</label>

    <input
        type="file"
        name="profile_picture"
        id="profile_picture"
        accept="image/jpeg,image/png,image/webp"
        required
    >

    <button type="submit" class="profile-save">
        <i class="bi bi-camera"></i>
        Upload Picture
    </button>

    <small>JPG, PNG or WebP. Maximum size: 5 MB.</small>
</form>


            <!-- PROFILE LAYOUT -->

            <div class="profile-layout">


                <!-- TAB NAVIGATION -->

                <nav class="profile-navigation">

                    <div class="profile-nav-label">
                        ACCOUNT SETTINGS
                    </div>

                    <a href="?tab=personal"
                       class="profile-tab <?= $activeTab === 'personal' ? 'active' : '' ?>">

                        <i class="bi bi-person"></i>
                        Personal Information

                    </a>

                    <a href="?tab=contact"
                       class="profile-tab <?= $activeTab === 'contact' ? 'active' : '' ?>">

                        <i class="bi bi-geo-alt"></i>
                        Contact Information

                    </a>

                    <a href="?tab=security"
                       class="profile-tab <?= $activeTab === 'security' ? 'active' : '' ?>">

                        <i class="bi bi-shield-lock"></i>
                        Account Security

                    </a>

                    <a href="?tab=account"
                       class="profile-tab <?= $activeTab === 'account' ? 'active' : '' ?>">

                        <i class="bi bi-gear"></i>
                        Account Information

                    </a>

                </nav>


                <!-- TAB CONTENT -->

                <div class="profile-panel">


                    <!-- =================================
                         TAB 1: PERSONAL INFORMATION
                    ================================== -->

                    <section class="profile-section <?= $activeTab === 'personal' ? 'active' : '' ?>">

                        <h2>Personal Information</h2>

                        <p class="profile-description">
                            Update your basic identity information
                            and organization details.
                        </p>

                        <form method="POST">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= e($csrfToken) ?>">

                            <input type="hidden"
                                   name="action"
                                   value="update_personal">

                            <input type="hidden"
                                   name="return_tab"
                                   value="personal">

                            <div class="profile-form-grid">


                                <?php if (isset($availableFields['name'])): ?>

                                    <div class="profile-field">

                                        <label for="name">
                                            Full Name
                                        </label>

                                        <input
                                            type="text"
                                            id="name"
                                            name="name"
                                            maxlength="150"
                                            value="<?= e($user['name'] ?? '') ?>"
                                            required
                                        >

                                    </div>

                                <?php endif; ?>


                                <?php if (isset($availableFields['email'])): ?>

                                    <div class="profile-field">

                                        <label for="email">
                                            Email Address
                                        </label>

                                        <input
                                            type="email"
                                            id="email"
                                            name="email"
                                            maxlength="254"
                                            value="<?= e($user['email'] ?? '') ?>"
                                            required
                                        >

                                    </div>

                                <?php endif; ?>


                                <?php if (isset($availableFields['organisation_type'])): ?>

                                    <div class="profile-field full">

                                        <label for="organisation_type">
                                            Organization Type
                                        </label>

                                        <input
                                            type="text"
                                            id="organisation_type"
                                            name="organisation_type"
                                            maxlength="100"
                                            value="<?= e($user['organisation_type'] ?? '') ?>"
                                        >

                                        <small>
                                            Enter your organization type if applicable.
                                        </small>

                                    </div>

                                <?php endif; ?>


                            </div>


                            <div class="profile-actions">

                                <button type="submit"
                                        class="profile-save">

                                    <i class="bi bi-check2-circle"></i>

                                    Save Changes

                                </button>

                            </div>

                        </form>

                    </section>


                    <!-- =================================
                         TAB 2: CONTACT INFORMATION
                    ================================== -->

                    <section class="profile-section <?= $activeTab === 'contact' ? 'active' : '' ?>">

                        <h2>Contact Information</h2>

                        <p class="profile-description">
                            Keep your contact information updated
                            so receivers can coordinate food collection.
                        </p>

                        <form method="POST">

                            <input type="hidden"
                                   name="csrf_token"
                                   value="<?= e($csrfToken) ?>">

                            <input type="hidden"
                                   name="action"
                                   value="update_contact">

                            <input type="hidden"
                                   name="return_tab"
                                   value="contact">

                            <div class="profile-form-grid">


                                <?php if (isset($availableFields['phone'])): ?>

                                    <div class="profile-field">

                                        <label for="phone">
                                            Phone Number
                                        </label>

                                        <input
                                            type="tel"
                                            id="phone"
                                            name="phone"
                                            maxlength="30"
                                            value="<?= e($user['phone'] ?? '') ?>"
                                        >

                                    </div>

                                <?php endif; ?>


                                <?php if (isset($availableFields['city'])): ?>

                                    <div class="profile-field">

                                        <label for="city">
                                            City
                                        </label>

                                        <input
                                            type="text"
                                            id="city"
                                            name="city"
                                            maxlength="255"
                                            value="<?= e($user['city'] ?? '') ?>"
                                        >

                                    </div>

                                <?php endif; ?>


                                <?php if (isset($availableFields['address'])): ?>

                                    <div class="profile-field full">

                                        <label for="address">
                                            Address
                                        </label>

                                        <input
                                            type="text"
                                            id="address"
                                            name="address"
                                            maxlength="255"
                                            value="<?= e($user['address'] ?? '') ?>"
                                        >

                                    </div>

                                <?php endif; ?>


                            </div>


                            <div class="profile-actions">

                                <button type="submit"
                                        class="profile-save">

                                    <i class="bi bi-check2-circle"></i>

                                    Save Changes

                                </button>

                            </div>

                        </form>

                    </section>


                    <!-- =================================
                         TAB 3: ACCOUNT SECURITY
                    ================================== -->

                    <section class="profile-section <?= $activeTab === 'security' ? 'active' : '' ?>">

                        <h2>Account Security</h2>

                        <p class="profile-description">
                            Change your password regularly
                            to keep your account protected.
                        </p>


                        <?php if ($passwordColumn): ?>


                            <form method="POST">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= e($csrfToken) ?>">

                                <input type="hidden"
                                       name="action"
                                       value="change_password">

                                <input type="hidden"
                                       name="return_tab"
                                       value="security">


                                <div class="profile-form-grid">


                                    <div class="profile-field full">

                                        <label for="current_password">
                                            Current Password
                                        </label>

                                        <div class="password-wrapper">

                                            <input
                                                type="password"
                                                id="current_password"
                                                name="current_password"
                                                autocomplete="current-password"
                                                required
                                            >

                                            <button
                                                type="button"
                                                class="password-toggle"
                                                onclick="togglePassword('current_password', this)"
                                                aria-label="Show password"
                                            >
                                                <i class="bi bi-eye"></i>
                                            </button>

                                        </div>

                                    </div>


                                    <div class="profile-field">

                                        <label for="new_password">
                                            New Password
                                        </label>

                                        <div class="password-wrapper">

                                            <input
                                                type="password"
                                                id="new_password"
                                                name="new_password"
                                                minlength="8"
                                                autocomplete="new-password"
                                                required
                                            >

                                            <button
                                                type="button"
                                                class="password-toggle"
                                                onclick="togglePassword('new_password', this)"
                                                aria-label="Show password"
                                            >
                                                <i class="bi bi-eye"></i>
                                            </button>

                                        </div>

                                        <small>At least 8 characters.</small>

                                    </div>


                                    <div class="profile-field">

                                        <label for="confirm_password">
                                            Confirm New Password
                                        </label>

                                        <div class="password-wrapper">

                                            <input
                                                type="password"
                                                id="confirm_password"
                                                name="confirm_password"
                                                minlength="8"
                                                autocomplete="new-password"
                                                required
                                            >

                                            <button
                                                type="button"
                                                class="password-toggle"
                                                onclick="togglePassword('confirm_password', this)"
                                                aria-label="Show password"
                                            >
                                                <i class="bi bi-eye"></i>
                                            </button>

                                        </div>

                                    </div>


                                </div>


                                <div class="profile-actions">

                                    <button type="submit"
                                            class="profile-save">

                                        <i class="bi bi-shield-check"></i>

                                        Change Password

                                    </button>

                                </div>

                            </form>


                            <div class="security-note">

                                <i class="bi bi-info-circle"></i>

                                Your password is securely hashed
                                before it is saved. Never share
                                your password with anyone.

                            </div>


                        <?php else: ?>


                            <div class="profile-alert error">

                                Password management could not be
                                configured because the password
                                column was not recognized.

                                Check your users table schema.

                            </div>


                        <?php endif; ?>


                    </section>


                    <!-- =================================
                         TAB 4: ACCOUNT INFORMATION
                    ================================== -->

                    <section class="profile-section <?= $activeTab === 'account' ? 'active' : '' ?>">

                        <h2>Account Information</h2>

                        <p class="profile-description">
                            View the registration and account
                            details associated with your donor account.
                        </p>


                        <div class="account-grid">


                            <div class="account-item">

                                <span>Account Name</span>

                                <strong><?= e($displayName) ?></strong>

                            </div>


                            <div class="account-item">

                                <span>Account Email</span>

                                <strong><?= e($displayEmail) ?></strong>

                            </div>


                            <div class="account-item">

                                <span>Account Type</span>

                                <strong><?= e($user['role'] ?? 'Donor') ?></strong>

                            </div>


                            <div class="account-item">

                                <span>Registration Date</span>

                                <strong>
                                    <?= e($registrationDate ?? 'Not available') ?>
                                </strong>

                            </div>


                            <div class="account-item">

                                <span>Account Status</span>

                                <strong>
                                    <?= e($user['status'] ?? 'Not specified') ?>
                                </strong>

                            </div>


                            <div class="account-item">

                                <span>Account ID</span>

                                <strong>#<?= $donorId ?></strong>

                            </div>


                        </div>


                        <div class="security-note">

                            <i class="bi bi-shield-check"></i>

                            Your account information is associated
                            with your registered donor account.

                        </div>


                        <div class="profile-actions">

                            <a href="logout.php"
                               class="logout-button"
                               style="text-decoration:none;background:#b94b40;">

                                <i class="bi bi-box-arrow-right"></i>

                                Logout

                            </a>

                        </div>


                    </section>


                </div>

            </div>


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


<script>

function togglePassword(id, button) {

    const input = document.getElementById(id);

    const icon = button.querySelector('i');

    if (input.type === 'password') {

        input.type = 'text';

        icon.classList.remove('bi-eye');
        icon.classList.add('bi-eye-slash');

        button.setAttribute('aria-label', 'Hide password');

    } else {

        input.type = 'password';

        icon.classList.remove('bi-eye-slash');
        icon.classList.add('bi-eye');

        button.setAttribute('aria-label', 'Show password');

    }

}

</script>

</body>
</html>
