
<?php
require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];

function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Detect the columns available in the users table.
$columns = [];
$columnResult = $conn->query("SHOW COLUMNS FROM users");

while ($column = $columnResult->fetch_assoc()) {
    $columns[] = $column['Field'];
}

$hasAddress = in_array('address', $columns, true);
$hasCity = in_array('city', $columns, true);
$hasProfilePicture = in_array('profile_picture', $columns, true);

// CSRF protection.
if (empty($_SESSION['receiver_profile_csrf'])) {
    $_SESSION['receiver_profile_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['receiver_profile_csrf'];

$successMessage = '';
$errorMessage = '';

// Fetch receiver information.
function getReceiver($conn, $receiverId, $hasProfilePicture) {
    $pictureField = $hasProfilePicture ? 'profile_picture' : "'' AS profile_picture";

    $stmt = $conn->prepare("
        SELECT
            id, name, email, phone, role,
            organisation_type, created_at,
            $pictureField
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $receiverId);
    $stmt->execute();

    $receiver = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $receiver;
}

$receiver = getReceiver($conn, $receiverId, $hasProfilePicture);

if (!$receiver) {
    header("Location: logout.php");
    exit;
}

// Process submitted forms.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $errorMessage = 'Security verification failed. Please refresh and try again.';
    } else {

        $action = $_POST['action'] ?? '';

        /* =====================================
           1. UPDATE PERSONAL INFORMATION
        ===================================== */

        if ($action === 'update_personal') {

            $name = trim($_POST['name'] ?? '');
            $organisationType = trim($_POST['organisation_type'] ?? '');

            if ($name === '') {
                $errorMessage = 'Please enter your name.';
            } elseif (mb_strlen($name) > 100) {
                $errorMessage = 'Name must not exceed 100 characters.';
            } elseif (mb_strlen($organisationType) > 100) {
                $errorMessage = 'Organisation type is too long.';
            } else {

                $stmt = $conn->prepare("
                    UPDATE users
                    SET name = ?, organisation_type = ?
                    WHERE id = ?
                ");

                $stmt->bind_param(
                    "ssi",
                    $name,
                    $organisationType,
                    $receiverId
                );

                if ($stmt->execute()) {
                    $successMessage = 'Personal information updated successfully.';
                } else {
                    $errorMessage = 'Could not update personal information.';
                }

                $stmt->close();
            }
        }

        /* =====================================
           2. UPDATE CONTACT INFORMATION
        ===================================== */

        elseif ($action === 'update_contact') {

            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');

            $address = trim($_POST['address'] ?? '');
            $city = trim($_POST['city'] ?? '');

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errorMessage = 'Please enter a valid email address.';
            } elseif (strlen($email) > 255) {
                $errorMessage = 'Email address is too long.';
            } elseif (strlen($phone) > 30) {
                $errorMessage = 'Phone number is too long.';
            } elseif ($hasAddress && mb_strlen($address) > 255) {
                $errorMessage = 'Address must not exceed 255 characters.';
            } elseif ($hasCity && mb_strlen($city) > 100) {
                $errorMessage = 'City must not exceed 100 characters.';
            } else {

                // Check whether another user already uses this email.
                $stmt = $conn->prepare("
                    SELECT id
                    FROM users
                    WHERE email = ? AND id != ?
                    LIMIT 1
                ");

                $stmt->bind_param("si", $email, $receiverId);
                $stmt->execute();

                $emailExists = $stmt->get_result()->num_rows > 0;
                $stmt->close();

                if ($emailExists) {
                    $errorMessage = 'This email address is already registered.';
                } else {

                    $fields = ['email = ?', 'phone = ?'];
                    $types = 'ss';
                    $values = [$email, $phone];

                    if ($hasAddress) {
                        $fields[] = 'address = ?';
                        $types .= 's';
                        $values[] = $address;
                    }

                    if ($hasCity) {
                        $fields[] = 'city = ?';
                        $types .= 's';
                        $values[] = $city;
                    }

                    $types .= 'i';
                    $values[] = $receiverId;

                    $sql = "
                        UPDATE users
                        SET " . implode(', ', $fields) . "
                        WHERE id = ?
                    ";

                    $stmt = $conn->prepare($sql);

                    // Bind a dynamically sized list of values.
                    $bindValues = [$types];

                    foreach ($values as $key => $value) {
                        $bindValues[] = &$values[$key];
                    }

                    call_user_func_array(
                        [$stmt, 'bind_param'],
                        $bindValues
                    );

                    if ($stmt->execute()) {
                        $successMessage = 'Contact information updated successfully.';
                    } else {
                        $errorMessage = 'Could not update contact information.';
                    }

                    $stmt->close();
                }
            }
        }

        /* =====================================
           3. UPLOAD PROFILE PICTURE
        ===================================== */

        elseif ($action === 'upload_profile_picture') {

            if (!$hasProfilePicture) {
                $errorMessage = 'Profile picture storage is not available in your database.';
            } elseif (
                !isset($_FILES['profile_picture']) ||
                $_FILES['profile_picture']['error'] !== UPLOAD_ERR_OK
            ) {
                $errorMessage = 'Please select a valid image to upload.';
            } else {

                $file = $_FILES['profile_picture'];

                $maxSize = 2 * 1024 * 1024;

                if ($file['size'] > $maxSize) {
                    $errorMessage = 'Image size must be 2 MB or less.';
                } else {

                    $imageInfo = @getimagesize($file['tmp_name']);
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mimeType = finfo_file($finfo, $file['tmp_name']);
                    finfo_close($finfo);

                    $allowedTypes = [
                        'image/jpeg' => 'jpg',
                        'image/png'  => 'png',
                        'image/webp' => 'webp'
                    ];

                    if (
                        !$imageInfo ||
                        !isset($allowedTypes[$mimeType])
                    ) {
                        $errorMessage = 'Only JPG, PNG, and WEBP images are allowed.';
                    } else {

                        $uploadDirectory = __DIR__ . '/../uploads/profile-pictures';

                        if (
                            !is_dir($uploadDirectory) &&
                            !mkdir($uploadDirectory, 0755, true)
                        ) {
                            $errorMessage = 'Could not create the upload directory.';
                        } else {

                            $extension = $allowedTypes[$mimeType];

                            $fileName = 'receiver_' . $receiverId . '_' .
                                bin2hex(random_bytes(8)) . '.' . $extension;

                            $destination = $uploadDirectory . '/' . $fileName;

                            $relativePath = 'uploads/profile-pictures/' . $fileName;

                            if (move_uploaded_file($file['tmp_name'], $destination)) {

                                $stmt = $conn->prepare("
                                    UPDATE users
                                    SET profile_picture = ?
                                    WHERE id = ?
                                ");

                                $stmt->bind_param(
                                    "si",
                                    $relativePath,
                                    $receiverId
                                );

                                if ($stmt->execute()) {

                                    // Delete the previous picture only if it
                                    // belongs to our managed upload directory.
                                    $oldPicture = $receiver['profile_picture'] ?? '';

                                    if (
                                        $oldPicture !== '' &&
                                        strpos($oldPicture, 'uploads/profile-pictures/') === 0
                                    ) {
                                        $oldPath = __DIR__ . '/../' . $oldPicture;

                                        if (
                                            is_file($oldPath) &&
                                            realpath(dirname($oldPath)) === realpath($uploadDirectory)
                                        ) {
                                            @unlink($oldPath);
                                        }
                                    }

                                    $successMessage = 'Profile picture updated successfully.';

                                } else {
                                    @unlink($destination);
                                    $errorMessage = 'Could not save your profile picture.';
                                }

                                $stmt->close();

                            } else {
                                $errorMessage = 'Image upload failed. Please try again.';
                            }
                        }
                    }
                }
            }
        }

        /* =====================================
           4. CHANGE PASSWORD
        ===================================== */

        elseif ($action === 'change_password') {

            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            $stmt = $conn->prepare("
                SELECT password_hash
                FROM users
                WHERE id = ?
                LIMIT 1
            ");

            $stmt->bind_param("i", $receiverId);
            $stmt->execute();

            $passwordRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (
                !$passwordRow ||
                !password_verify($currentPassword, $passwordRow['password_hash'])
            ) {
                $errorMessage = 'Your current password is incorrect.';
            } elseif (strlen($newPassword) < 8) {
                $errorMessage = 'Your new password must contain at least 8 characters.';
            } elseif ($newPassword !== $confirmPassword) {
                $errorMessage = 'The new password and confirmation do not match.';
            } else {

                $newPasswordHash = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $stmt = $conn->prepare("
                    UPDATE users
                    SET password_hash = ?
                    WHERE id = ?
                ");

                $stmt->bind_param(
                    "si",
                    $newPasswordHash,
                    $receiverId
                );

                if ($stmt->execute()) {
                    $successMessage = 'Your password has been changed successfully.';
                } else {
                    $errorMessage = 'Could not change your password.';
                }

                $stmt->close();
            }
        }

        else {
            $errorMessage = 'Invalid form action.';
        }
    }

    // Refresh the profile data after processing.
    $receiver = getReceiver($conn, $receiverId, $hasProfilePicture);
}

$profilePicture = !empty($receiver['profile_picture'])
    ? '../' . $receiver['profile_picture']
    : '';

$initial = strtoupper(substr($receiver['name'], 0, 1));
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet" href="../css/receiver-dashboard.css">
    <link rel="stylesheet" href="../css/receiver-profile.css">
</head>

<body>

<div class="receiver-container">

    <!-- SIDEBAR -->
    <aside class="receiver-sidebar">

        <a href="dashboard.php" class="receiver-brand">
            <img src="../hero-images/leaf-logo.png" alt="Food Waste Rescue Logo">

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

            <a href="request-history.php" class="receiver-nav-link">
                <i class="bi bi-clock-history"></i>
                <span>Request History</span>
            </a>
            
            <a href="chat.php">
    <i class="bi bi-chat-dots"></i>
    <span>Messages</span>
</a>

            <a href="profile.php" class="receiver-nav-link active">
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

    <!-- MAIN -->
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

                <span class="header-brand-mobile">Food Waste Rescue</span>

            </div>

            <div class="receiver-header-right">

                <div class="receiver-user">

                    <?php if ($profilePicture): ?>
                        <img src="<?= e($profilePicture) ?>"
                             alt="Profile picture"
                             class="receiver-user-avatar">
                    <?php else: ?>
                        <div class="receiver-user-fallback">
                            <?= e($initial) ?>
                        </div>
                    <?php endif; ?>

                    <div class="receiver-user-details">
                        <span>Welcome,</span>
                        <strong><?= e($receiver['name']) ?></strong>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </div>

            </div>

        </header>

        <!-- PAGE CONTENT -->
        <div class="receiver-content">

            <div class="profile-container">

                <div class="profile-heading">
                    <div>
                        <h1>My Profile</h1>
                        <p>Manage your personal information and account settings.</p>
                    </div>
                </div>

                <?php if ($successMessage): ?>
                    <div class="profile-alert success">
                        <i class="bi bi-check-circle-fill"></i>
                        <?= e($successMessage) ?>
                    </div>
                <?php endif; ?>

                <?php if ($errorMessage): ?>
                    <div class="profile-alert error">
                        <i class="bi bi-exclamation-circle-fill"></i>
                        <?= e($errorMessage) ?>
                    </div>
                <?php endif; ?>

                <!-- PROFILE OVERVIEW -->
                <section class="profile-overview">

                    <div class="profile-overview-avatar">

                        <?php if ($profilePicture): ?>
                            <img src="<?= e($profilePicture) ?>"
                                 alt="Profile picture"
                                 class="profile-avatar">
                        <?php else: ?>
                            <div class="profile-avatar-fallback">
                                <?= e($initial) ?>
                            </div>
                        <?php endif; ?>

                    </div>

                    <div class="profile-overview-info">
                        <h2><?= e($receiver['name']) ?></h2>
                        <p><?= e($receiver['email']) ?></p>

                        <span class="profile-role">
                            <i class="bi bi-person-check-fill"></i>
                            Receiver Account
                        </span>
                    </div>

                </section>

                <!-- 1. PERSONAL INFORMATION -->
                <section class="profile-section">

                    <div class="profile-section-heading">
                        <div class="section-icon">
                            <i class="bi bi-person"></i>
                        </div>

                        <div>
                            <h2>Personal Information</h2>
                            <p>Update your name and organisation details.</p>
                        </div>
                    </div>

                    <form method="POST" class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">

                        <input type="hidden" name="action"
                               value="update_personal">

                        <div class="profile-form-grid">

                            <div class="profile-field">
                                <label for="name">Full Name</label>

                                <input type="text"
                                       id="name"
                                       name="name"
                                       maxlength="100"
                                       value="<?= e($receiver['name']) ?>"
                                       required>
                            </div>

                            <div class="profile-field">
                                <label for="organisation_type">Organisation Type</label>

                                <input type="text"
                                       id="organisation_type"
                                       name="organisation_type"
                                       maxlength="100"
                                       value="<?= e($receiver['organisation_type'] ?? '') ?>"
                                       placeholder="e.g. NGO, Charity, Community Centre">
                            </div>

                        </div>

                        <button type="submit" class="profile-save-button">
                            <i class="bi bi-check2"></i>
                            Save Changes
                        </button>

                    </form>

                </section>

                <!-- 2. CONTACT INFORMATION -->
                <section class="profile-section">

                    <div class="profile-section-heading">
                        <div class="section-icon">
                            <i class="bi bi-telephone"></i>
                        </div>

                        <div>
                            <h2>Contact Information</h2>
                            <p>Keep your contact details up to date.</p>
                        </div>
                    </div>

                    <form method="POST" class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">

                        <input type="hidden" name="action"
                               value="update_contact">

                        <div class="profile-form-grid">

                            <div class="profile-field">
                                <label for="email">Email Address</label>

                                <input type="email"
                                       id="email"
                                       name="email"
                                       maxlength="255"
                                       value="<?= e($receiver['email']) ?>"
                                       required>
                            </div>

                            <div class="profile-field">
                                <label for="phone">Phone Number</label>

                                <input type="text"
                                       id="phone"
                                       name="phone"
                                       maxlength="30"
                                       value="<?= e($receiver['phone'] ?? '') ?>">
                            </div>

                            <?php if ($hasAddress): ?>
                                <div class="profile-field full-width">
                                    <label for="address">Address</label>

                                    <input type="text"
                                           id="address"
                                           name="address"
                                           maxlength="255"
                                           value="<?= e($receiver['address'] ?? '') ?>">
                                </div>
                            <?php endif; ?>

                            <?php if ($hasCity): ?>
                                <div class="profile-field">
                                    <label for="city">City</label>

                                    <input type="text"
                                           id="city"
                                           name="city"
                                           maxlength="100"
                                           value="<?= e($receiver['city'] ?? '') ?>">
                                </div>
                            <?php endif; ?>

                        </div>

                        <button type="submit" class="profile-save-button">
                            <i class="bi bi-check2"></i>
                            Update Contact Details
                        </button>

                    </form>

                </section>

                <!-- 3. PROFILE PICTURE -->
                <section class="profile-section">

                    <div class="profile-section-heading">
                        <div class="section-icon">
                            <i class="bi bi-camera"></i>
                        </div>

                        <div>
                            <h2>Profile Picture</h2>
                            <p>Upload a new picture for your account.</p>
                        </div>
                    </div>

                    <form method="POST"
                          enctype="multipart/form-data"
                          class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">

                        <input type="hidden" name="action"
                               value="upload_profile_picture">

                        <div class="profile-upload-area">

                            <div class="profile-upload-preview" id="imagePreview">

                                <?php if ($profilePicture): ?>
                                    <img src="<?= e($profilePicture) ?>"
                                         alt="Current profile picture"
                                         id="previewImage">
                                <?php else: ?>
                                    <div class="profile-avatar-fallback">
                                        <?= e($initial) ?>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <div class="profile-upload-controls">

                                

                                <input type="file"
                                       id="profile_picture"
                                       name="profile_picture"
                                       accept="image/jpeg,image/png,image/webp"
                                       required>

                                <p>JPG, PNG or WEBP. Maximum size: 2 MB.</p>

                            </div>

                        </div>

                        <button type="submit" class="profile-save-button">
                            <i class="bi bi-upload"></i>
                            Upload Profile Picture
                        </button>

                    </form>

                </section>

                <!-- 4. SECURITY -->
                <section class="profile-section">

                    <div class="profile-section-heading">
                        <div class="section-icon">
                            <i class="bi bi-shield-lock"></i>
                        </div>

                        <div>
                            <h2>Security</h2>
                            <p>Change your password securely.</p>
                        </div>
                    </div>

                    <form method="POST" class="profile-form">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">

                        <input type="hidden" name="action"
                               value="change_password">

                        <div class="profile-form-grid">

                            <div class="profile-field full-width">
                                <label for="current_password">Current Password</label>

                                <input type="password"
                                       id="current_password"
                                       name="current_password"
                                       autocomplete="current-password"
                                       required>
                            </div>

                            <div class="profile-field">
                                <label for="new_password">New Password</label>

                                <input type="password"
                                       id="new_password"
                                       name="new_password"
                                       minlength="8"
                                       autocomplete="new-password"
                                       required>
                            </div>

                            <div class="profile-field">
                                <label for="confirm_password">Confirm New Password</label>

                                <input type="password"
                                       id="confirm_password"
                                       name="confirm_password"
                                       minlength="8"
                                       autocomplete="new-password"
                                       required>
                            </div>

                        </div>

                        <p class="profile-help-text">
                            Your new password must contain at least 8 characters.
                        </p>

                        <button type="submit" class="profile-save-button">
                            <i class="bi bi-shield-check"></i>
                            Change Password
                        </button>

                    </form>

                </section>

                <!-- 5. ACCOUNT INFORMATION -->
                <section class="profile-section">

                    <div class="profile-section-heading">
                        <div class="section-icon">
                            <i class="bi bi-info-circle"></i>
                        </div>

                        <div>
                            <h2>Account Information</h2>
                            <p>Details about your Food Waste Rescue account.</p>
                        </div>
                    </div>

                    <div class="account-information-grid">

                        <div class="account-info-item">
                            <span>Account ID</span>
                            <strong>#<?= e($receiver['id']) ?></strong>
                        </div>

                        <div class="account-info-item">
                            <span>Account Role</span>
                            <strong><?= e($receiver['role']) ?></strong>
                        </div>

                        <div class="account-info-item">
                            <span>Member Since</span>
                            <strong>
                                <?= e(date('d M Y', strtotime($receiver['created_at']))) ?>
                            </strong>
                        </div>

                        <div class="account-info-item">
    <span>Organisation Type</span>
    <strong>
        <?= e($receiver['organisation_type'] ?: 'Not specified') ?>
    </strong>
</div>

                    </div>

                </section>

            </div>

            <footer class="receiver-footer">
                <p>
                    Food Waste Rescue &copy; 2026.
                    Together, let's reduce food waste.
                </p>

                <div>
                    <a href="../how-it-works.php">How It Works</a>
                    <a href="../about.php">About Us</a>
                </div>
            </footer>

        </div>

    </main>

</div>

<script>
const menuButton = document.getElementById('mobileMenuButton');
const sidebar = document.querySelector('.receiver-sidebar');

if (menuButton && sidebar) {
    menuButton.addEventListener('click', function () {
        sidebar.classList.toggle('sidebar-open');
    });
}

// Preview the selected profile picture before uploading.
const pictureInput = document.getElementById('profile_picture');

if (pictureInput) {
    pictureInput.addEventListener('change', function () {
        const file = this.files[0];

        if (!file) return;

        if (file.size > 2 * 1024 * 1024) {
            alert('Please choose an image smaller than 2 MB.');
            this.value = '';
            return;
        }

        const preview = document.getElementById('imagePreview');
        const reader = new FileReader();

        reader.onload = function (event) {
            preview.innerHTML = '';

            const image = document.createElement('img');
            image.src = event.target.result;
            image.alt = 'Selected profile picture preview';

            preview.appendChild(image);
        };

        reader.readAsDataURL(file);
    });
}
</script>

</body>
</html>
