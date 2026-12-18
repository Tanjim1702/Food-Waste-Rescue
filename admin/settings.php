
<?php
// =====================================================
// ADMIN SETTINGS
// Profile, Password, Website Settings and Account Security
// =====================================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Admin');

require_once __DIR__ . '/../backend/db.php';

$adminId = (int)($_SESSION['user_id'] ?? 0);
$adminName = $_SESSION['user_name'] ?? 'Administrator';


// =====================================================
// 1. HELPERS AND CSRF
// =====================================================

function settings_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function settings_redirect(): void
{
    header('Location: settings.php');
    exit;
}

if (empty($_SESSION['admin_settings_csrf'])) {
    $_SESSION['admin_settings_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['admin_settings_csrf'];


// =====================================================
// 2. FLASH MESSAGES
// =====================================================

$successMessage = $_SESSION['admin_settings_success'] ?? '';
$errorMessage = $_SESSION['admin_settings_error'] ?? '';

unset(
    $_SESSION['admin_settings_success'],
    $_SESSION['admin_settings_error']
);


// =====================================================
// 3. PROCESS FORM SUBMISSIONS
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

    try {

        // -------------------------------------------------
        // UPDATE ADMIN PROFILE
        // -------------------------------------------------

        if ($action === 'update_profile') {

            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');

            if ($name === '' || mb_strlen($name) > 150) {
                throw new Exception('Enter a valid name (maximum 150 characters).');
            }

            if (
                $email === '' ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                mb_strlen($email) > 255
            ) {
                throw new Exception('Enter a valid email address.');
            }

            if (mb_strlen($phone) > 30) {
                throw new Exception('Phone number cannot exceed 30 characters.');
            }

            // Check whether another account uses this email.
            $checkStmt = $conn->prepare("
                SELECT id
                FROM users
                WHERE email = ? AND id != ?
                LIMIT 1
            ");

            $checkStmt->bind_param('si', $email, $adminId);
            $checkStmt->execute();

            $duplicateEmail = $checkStmt->get_result()->fetch_assoc();

            $checkStmt->close();

            if ($duplicateEmail) {
                throw new Exception('This email address is already being used by another account.');
            }

            $updateStmt = $conn->prepare("
                UPDATE users
                SET name = ?, email = ?, phone = ?
                WHERE id = ? AND role = 'Admin'
                LIMIT 1
            ");

            $updateStmt->bind_param(
                'sssi',
                $name,
                $email,
                $phone,
                $adminId
            );

            if (!$updateStmt->execute()) {
                throw new Exception('Unable to update your profile.');
            }

            $updateStmt->close();

            // Update the current session.
            $_SESSION['user_name'] = $name;
            $_SESSION['user_email'] = $email;

            $_SESSION['admin_settings_success'] =
                'Admin profile updated successfully.';

            settings_redirect();
        }


        // -------------------------------------------------
        // CHANGE ADMIN PASSWORD
        // -------------------------------------------------

        if ($action === 'change_password') {

            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (
                !is_string($currentPassword) ||
                !is_string($newPassword) ||
                !is_string($confirmPassword)
            ) {
                throw new Exception('Invalid password submission.');
            }

            if (
                $currentPassword === '' ||
                $newPassword === '' ||
                $confirmPassword === ''
            ) {
                throw new Exception('Please complete all password fields.');
            }

            if (strlen($newPassword) < 8) {
                throw new Exception('Your new password must contain at least 8 characters.');
            }

            if ($newPassword !== $confirmPassword) {
                throw new Exception('The new password and confirmation do not match.');
            }

            // Fetch the current password hash.
            $passwordStmt = $conn->prepare("
                SELECT password_hash
                FROM users
                WHERE id = ? AND role = 'Admin'
                LIMIT 1
            ");

            $passwordStmt->bind_param('i', $adminId);
            $passwordStmt->execute();

            $adminAccount = $passwordStmt->get_result()->fetch_assoc();

            $passwordStmt->close();

            if (!$adminAccount) {
                throw new Exception('Admin account could not be found.');
            }

            if (!password_verify($currentPassword, $adminAccount['password_hash'])) {
                throw new Exception('Your current password is incorrect.');
            }

            if (password_verify($newPassword, $adminAccount['password_hash'])) {
                throw new Exception('Your new password must be different from your current password.');
            }

            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);

            $updatePasswordStmt = $conn->prepare("
                UPDATE users
                SET password_hash = ?
                WHERE id = ? AND role = 'Admin'
                LIMIT 1
            ");

            $updatePasswordStmt->bind_param(
                'si',
                $newPasswordHash,
                $adminId
            );

            if (!$updatePasswordStmt->execute()) {
                throw new Exception('Unable to change your password.');
            }

            $updatePasswordStmt->close();

            // Regenerate the session ID after a password change.
            session_regenerate_id(true);

            $_SESSION['admin_settings_success'] =
                'Your password has been changed successfully.';

            settings_redirect();
        }


        // -------------------------------------------------
        // UPDATE WEBSITE SETTINGS
        // -------------------------------------------------

        if ($action === 'update_website') {

            $websiteName = trim($_POST['website_name'] ?? '');
            $contactEmail = trim($_POST['contact_email'] ?? '');
            $contactPhone = trim($_POST['contact_phone'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($websiteName === '' || mb_strlen($websiteName) > 150) {
                throw new Exception('Enter a website name (maximum 150 characters).');
            }

            if (
                $contactEmail !== '' &&
                (
                    !filter_var($contactEmail, FILTER_VALIDATE_EMAIL) ||
                    mb_strlen($contactEmail) > 255
                )
            ) {
                throw new Exception('Enter a valid contact email address.');
            }

            if (mb_strlen($contactPhone) > 30) {
                throw new Exception('Contact phone cannot exceed 30 characters.');
            }

            if (mb_strlen($description) > 500) {
                throw new Exception('Website description cannot exceed 500 characters.');
            }

            $settingsToSave = [
                'website_name' => $websiteName,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'description' => $description
            ];

            $conn->begin_transaction();

            try {

                $saveStmt = $conn->prepare("
                    INSERT INTO app_settings (setting_key, setting_value)
                    VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE
                        setting_value = VALUES(setting_value)
                ");

                foreach ($settingsToSave as $key => $value) {

                    $saveStmt->bind_param('ss', $key, $value);

                    if (!$saveStmt->execute()) {
                        throw new Exception('Unable to save website settings.');
                    }
                }

                $saveStmt->close();

                $conn->commit();

            } catch (Throwable $e) {

                $conn->rollback();
                throw $e;
            }

            $_SESSION['admin_settings_success'] =
                'Website settings saved successfully.';

            settings_redirect();
        }


        throw new Exception('Unknown settings action.');

    } catch (Throwable $e) {

        error_log('Admin settings error: ' . $e->getMessage());

        $_SESSION['admin_settings_error'] = $e->getMessage();

        settings_redirect();
    }
}


// =====================================================
// 4. FETCH ADMIN PROFILE
// =====================================================

$profileStmt = $conn->prepare("
    SELECT
        id,
        name,
        email,
        phone,
        role,
        is_active,
        created_at
    FROM users
    WHERE id = ? AND role = 'Admin'
    LIMIT 1
");

$profileStmt->bind_param('i', $adminId);
$profileStmt->execute();

$admin = $profileStmt->get_result()->fetch_assoc();

$profileStmt->close();

if (!$admin) {
    http_response_code(404);
    exit('Admin account not found.');
}

$adminName = $admin['name'];


// =====================================================
// 5. FETCH WEBSITE SETTINGS
// =====================================================

$websiteSettings = [
    'website_name' => 'Food Waste Rescue',
    'contact_email' => '',
    'contact_phone' => '',
    'description' => 'Connecting surplus food with people who need it.'
];

$settingsResult = $conn->query("
    SELECT setting_key, setting_value
    FROM app_settings
");

if ($settingsResult) {

    while ($row = $settingsResult->fetch_assoc()) {

        if (array_key_exists($row['setting_key'], $websiteSettings)) {
            $websiteSettings[$row['setting_key']] = $row['setting_value'] ?? '';
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Settings | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet" href="../css/admin-dashboard.css">

    <style>
        /* =====================================
           SETTINGS PAGE
        ===================================== */

        .settings-alert {
            padding: 13px 16px;
            margin-bottom: 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
        }

        .settings-alert.success {
            color: #216b3d;
            background: #eaf7ed;
            border: 1px solid #d1ebd7;
        }

        .settings-alert.error {
            color: #9a3e35;
            background: #fff0ed;
            border: 1px solid #f4d4ce;
        }

        .settings-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 22px;
        }

        .settings-card {
            padding: 25px;
            background: #fff;
            border: 1px solid #e5eee5;
            border-radius: 17px;
            box-shadow: 0 6px 22px rgba(35, 83, 48, .045);
        }

        .settings-card-heading {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            margin-bottom: 22px;
        }

        .settings-icon {
            width: 43px;
            height: 43px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            color: #28734a;
            background: #e9f5ec;
            border-radius: 12px;
            font-size: 19px;
        }

        .settings-card-heading h2 {
            margin: 0 0 5px;
            color: #263d2e;
            font-size: 18px;
            font-weight: 750;
        }

        .settings-card-heading p {
            margin: 0;
            color: #829087;
            font-size: 12px;
            line-height: 1.6;
        }

        .settings-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px;
        }

        .settings-field.full {
            grid-column: 1 / -1;
        }

        .settings-field label {
            display: block;
            margin-bottom: 7px;
            color: #405747;
            font-size: 12px;
            font-weight: 700;
        }

        .settings-field input,
        .settings-field textarea {
            width: 100%;
            min-height: 44px;
            padding: 11px 13px;
            color: #354b3b;
            background: #fff;
            border: 1px solid #dfe9e0;
            border-radius: 9px;
            outline: none;
            font-family: inherit;
            font-size: 13px;
            box-sizing: border-box;
        }

        .settings-field textarea {
            min-height: 105px;
            resize: vertical;
        }

        .settings-field input:focus,
        .settings-field textarea:focus {
            border-color: #70a984;
            box-shadow: 0 0 0 3px rgba(46, 139, 87, .09);
        }

        .settings-help {
            display: block;
            margin-top: 6px;
            color: #839087;
            font-size: 11px;
        }

        .settings-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        .settings-btn {
            min-height: 40px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 9px 15px;
            color: #fff;
            background: #236c43;
            border: 1px solid #236c43;
            border-radius: 8px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: .2s ease;
        }

        .settings-btn:hover {
            color: #fff;
            background: #185333;
        }

        .settings-btn-light {
            color: #5f7565;
            background: #f3f7f3;
            border-color: #e1eae1;
        }

        .settings-btn-light:hover {
            color: #236c43;
            background: #eaf4ec;
        }

        .settings-account-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .settings-account-item {
            padding: 15px;
            background: #f7faf7;
            border: 1px solid #e8f0e8;
            border-radius: 11px;
        }

        .settings-account-item span {
            display: block;
            margin-bottom: 7px;
            color: #839087;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .settings-account-item strong {
            color: #304536;
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .settings-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            color: #267347;
            background: #e9f6ed;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
        }

        .settings-status.inactive {
            color: #a25443;
            background: #fff0eb;
        }

        .settings-security-note {
            margin-top: 17px;
            padding: 14px;
            color: #64786a;
            background: #f4f8f4;
            border: 1px solid #e5eee5;
            border-radius: 10px;
            font-size: 12px;
            line-height: 1.7;
        }

        .settings-security-note i {
            margin-right: 5px;
            color: #28734a;
        }

        @media (max-width: 768px) {
            .settings-card {
                padding: 17px;
            }

            .settings-form-grid,
            .settings-account-grid {
                grid-template-columns: 1fr;
            }

            .settings-field.full {
                grid-column: auto;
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

            <a href="food-posts.php" class="admin-nav-link">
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

            <a href="settings.php" class="admin-nav-link active">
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
                    <?= settings_e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-user-info">
                    <span>Welcome,</span>
                    <strong><?= settings_e($adminName) ?></strong>
                </div>

            </div>

        </header>


        <div class="admin-content">

            <div class="admin-page-heading">
                <div>
                    <h1>Settings</h1>
                    <p>Manage your Admin account and website information.</p>
                </div>
            </div>


            <!-- FLASH MESSAGES -->

            <?php if ($successMessage !== ''): ?>
                <div class="settings-alert success">
                    <i class="bi bi-check-circle-fill"></i>
                    <?= settings_e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="settings-alert error">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <?= settings_e($errorMessage) ?>
                </div>
            <?php endif; ?>


            <div class="settings-layout">


                <!-- =================================
                     1. ADMIN PROFILE
                ================================== -->

                <section class="settings-card">

                    <div class="settings-card-heading">

                        <div class="settings-icon">
                            <i class="bi bi-person-circle"></i>
                        </div>

                        <div>
                            <h2>Admin Profile</h2>
                            <p>Update your personal account information.</p>
                        </div>

                    </div>


                    <form method="POST" action="settings.php">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= settings_e($csrfToken) ?>">

                        <input type="hidden"
                               name="action"
                               value="update_profile">


                        <div class="settings-form-grid">

                            <div class="settings-field">

                                <label for="name">Full Name</label>

                                <input type="text"
                                       id="name"
                                       name="name"
                                       maxlength="150"
                                       value="<?= settings_e($admin['name']) ?>"
                                       required>

                            </div>


                            <div class="settings-field">

                                <label for="email">Email Address</label>

                                <input type="email"
                                       id="email"
                                       name="email"
                                       maxlength="255"
                                       value="<?= settings_e($admin['email']) ?>"
                                       required>

                            </div>


                            <div class="settings-field">

                                <label for="phone">Phone Number</label>

                                <input type="text"
                                       id="phone"
                                       name="phone"
                                       maxlength="30"
                                       value="<?= settings_e($admin['phone'] ?? '') ?>"
                                       placeholder="Enter your phone number">

                            </div>

                        </div>


                        <div class="settings-actions">

                            <button type="submit" class="settings-btn">
                                <i class="bi bi-check-circle"></i>
                                Save Profile
                            </button>

                        </div>

                    </form>

                </section>



                <!-- =================================
                     2. CHANGE PASSWORD
                ================================== -->

                <section class="settings-card">

                    <div class="settings-card-heading">

                        <div class="settings-icon">
                            <i class="bi bi-shield-lock"></i>
                        </div>

                        <div>
                            <h2>Change Password</h2>
                            <p>Protect your Admin account with a strong password.</p>
                        </div>

                    </div>


                    <form method="POST"
                          action="settings.php"
                          autocomplete="off">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= settings_e($csrfToken) ?>">

                        <input type="hidden"
                               name="action"
                               value="change_password">


                        <div class="settings-form-grid">

                            <div class="settings-field full">

                                <label for="current_password">Current Password</label>

                                <input type="password"
                                       id="current_password"
                                       name="current_password"
                                       autocomplete="current-password"
                                       required>

                            </div>


                            <div class="settings-field">

                                <label for="new_password">New Password</label>

                                <input type="password"
                                       id="new_password"
                                       name="new_password"
                                       minlength="8"
                                       autocomplete="new-password"
                                       required>

                                <span class="settings-help">
                                    Use at least 8 characters.
                                </span>

                            </div>


                            <div class="settings-field">

                                <label for="confirm_password">Confirm New Password</label>

                                <input type="password"
                                       id="confirm_password"
                                       name="confirm_password"
                                       minlength="8"
                                       autocomplete="new-password"
                                       required>

                            </div>

                        </div>


                        <div class="settings-actions">

                            <button type="submit" class="settings-btn">
                                <i class="bi bi-key"></i>
                                Change Password
                            </button>

                        </div>

                    </form>

                </section>



                <!-- =================================
                     3. WEBSITE SETTINGS
                ================================== -->

                <section class="settings-card">

                    <div class="settings-card-heading">

                        <div class="settings-icon">
                            <i class="bi bi-globe"></i>
                        </div>

                        <div>
                            <h2>Website Settings</h2>
                            <p>Manage the basic contact and identity information of the website.</p>
                        </div>

                    </div>


                    <form method="POST" action="settings.php">

                        <input type="hidden"
                               name="csrf_token"
                               value="<?= settings_e($csrfToken) ?>">

                        <input type="hidden"
                               name="action"
                               value="update_website">


                        <div class="settings-form-grid">

                            <div class="settings-field">

                                <label for="website_name">Website Name</label>

                                <input type="text"
                                       id="website_name"
                                       name="website_name"
                                       maxlength="150"
                                       value="<?= settings_e($websiteSettings['website_name']) ?>"
                                       required>

                            </div>


                            <div class="settings-field">

                                <label for="contact_email">Contact Email</label>

                                <input type="email"
                                       id="contact_email"
                                       name="contact_email"
                                       maxlength="255"
                                       value="<?= settings_e($websiteSettings['contact_email']) ?>"
                                       placeholder="contact@example.com">

                            </div>


                            <div class="settings-field">

                                <label for="contact_phone">Contact Phone</label>

                                <input type="text"
                                       id="contact_phone"
                                       name="contact_phone"
                                       maxlength="30"
                                       value="<?= settings_e($websiteSettings['contact_phone']) ?>"
                                       placeholder="Enter contact phone">

                            </div>


                            <div class="settings-field full">

                                <label for="description">Website Description</label>

                                <textarea id="description"
                                          name="description"
                                          maxlength="500"
                                          placeholder="Write a short description of your website..."><?= settings_e($websiteSettings['description']) ?></textarea>

                                <span class="settings-help">
                                    Maximum 500 characters.
                                </span>

                            </div>

                        </div>


                        <div class="settings-actions">

                            <button type="submit" class="settings-btn">
                                <i class="bi bi-save"></i>
                                Save Website Settings
                            </button>

                        </div>

                    </form>

                </section>



                <!-- =================================
                     4. ACCOUNT SECURITY
                ================================== -->

                <section class="settings-card">

                    <div class="settings-card-heading">

                        <div class="settings-icon">
                            <i class="bi bi-shield-check"></i>
                        </div>

                        <div>
                            <h2>Account Security</h2>
                            <p>Review your Admin account status and registration information.</p>
                        </div>

                    </div>


                    <div class="settings-account-grid">

                        <div class="settings-account-item">

                            <span>Account ID</span>

                            <strong>#<?= (int)$admin['id'] ?></strong>

                        </div>


                        <div class="settings-account-item">

                            <span>Account Role</span>

                            <strong><?= settings_e($admin['role']) ?></strong>

                        </div>


                        <div class="settings-account-item">

                            <span>Account Status</span>

                            <strong>

                                <?php if ((int)$admin['is_active'] === 1): ?>

                                    <span class="settings-status">
                                        <i class="bi bi-check-circle-fill"></i>
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span class="settings-status inactive">
                                        <i class="bi bi-x-circle-fill"></i>
                                        Deactivated
                                    </span>

                                <?php endif; ?>

                            </strong>

                        </div>


                        <div class="settings-account-item">

                            <span>Registration Date</span>

                            <strong>
                                <?= date('M d, Y', strtotime($admin['created_at'])) ?>
                            </strong>

                        </div>


                        <div class="settings-account-item">

                            <span>Registered Email</span>

                            <strong><?= settings_e($admin['email']) ?></strong>

                        </div>


                        <div class="settings-account-item">

                            <span>Account Type</span>

                            <strong>Administrator Account</strong>

                        </div>

                    </div>


                    <div class="settings-security-note">

                        <i class="bi bi-info-circle-fill"></i>

                        Your Admin role and account activation status cannot be
                        changed from this page. Only an authorized account
                        management process can manage those permissions.

                    </div>


                    <div class="settings-actions">

                        <a href="logout.php" class="settings-btn settings-btn-light">
                            <i class="bi bi-box-arrow-left"></i>
                            Log Out
                        </a>

                    </div>

                </section>


            </div>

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


// Check that the new password and confirmation match.
const passwordForm = document.querySelector(
    'form input[name="action"][value="change_password"]'
)?.closest('form');

if (passwordForm) {

    passwordForm.addEventListener('submit', function (event) {

        const newPassword = document.getElementById('new_password').value;
        const confirmPassword = document.getElementById('confirm_password').value;

        if (newPassword !== confirmPassword) {
            event.preventDefault();
            alert('The new password and confirmation do not match.');
        }

    });

}
</script>

</body>
</html>
