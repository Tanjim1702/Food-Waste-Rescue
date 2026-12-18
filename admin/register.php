<?php
// One-time first Admin registration | Food Waste Rescue
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';

/*
 * IMPORTANT:
 * Replace this placeholder with a long, private random key before opening
 * this page in your browser. Do not share it or commit it to a public repository.
 */
const ADMIN_SETUP_KEY = 'FoOd-WaStE-rEsCuE@ZaWaD&SaYeM(2026)';

function adminRegistrationOpen(mysqli $conn): bool
{
    $result = $conn->query("SELECT COUNT(*) AS total FROM users WHERE role = 'Admin'");
    if (!$result) {
        error_log('Could not check Admin registration status: ' . $conn->error);
        return false;
    }
    $row = $result->fetch_assoc();
    return (int)$row['total'] === 0;
}

$registrationOpen = adminRegistrationOpen($conn);
$errorMessages = [
    'empty' => 'Please complete all required fields.',
    'email' => 'Please enter a valid email address.',
    'duplicate' => 'This email address is already registered.',
    'phone' => 'Please enter a valid phone number.',
    'password' => 'Use at least 8 characters, including at least one letter and one number.',
    'setup' => 'The setup key is incorrect.',
    'csrf' => 'Your session expired. Please try again.',
    'failed' => 'Admin registration could not be completed. Please try again.'
];
$error = $errorMessages[$_GET['error'] ?? ''] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$registrationOpen) {
        http_response_code(403);
        exit('Admin registration is closed. An Admin account already exists.');
    }

    $expectedToken = $_SESSION['admin_register_csrf'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
        header('Location: register.php?error=csrf');
        exit;
    }

    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $setupKey = $_POST['setup_key'] ?? '';

    if ($name === '' || $email === '' || $phone === '' || $password === '' || $setupKey === '') {
        header('Location: register.php?error=empty');
        exit;
    }
    if (!hash_equals(ADMIN_SETUP_KEY, $setupKey)) {
        header('Location: register.php?error=setup');
        exit;
    }
    if (strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        header('Location: register.php?error=email');
        exit;
    }
    if (!preg_match('/^\+?[0-9][0-9\s()-]{6,18}$/', $phone) || strlen($phone) > 20) {
        header('Location: register.php?error=phone');
        exit;
    }
    if (strlen($password) < 8 || strlen($password) > 72 ||
        !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        header('Location: register.php?error=password');
        exit;
    }

    // Serialize first-admin creation so two simultaneous requests cannot both pass the check.
    $lockResult = $conn->query("SELECT GET_LOCK('food_waste_rescue_first_admin', 10) AS lock_status");
    $lockRow = $lockResult ? $lockResult->fetch_assoc() : null;
    if (!$lockRow || (int)$lockRow['lock_status'] !== 1) {
        header('Location: register.php?error=failed');
        exit;
    }

    try {
        if (!adminRegistrationOpen($conn)) {
            header('Location: register.php?closed=1');
            exit;
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $role = 'Admin';
        $organisationType = null;

        $stmt = $conn->prepare(
            "INSERT INTO users (name, email, phone, password_hash, role, organisation_type)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            throw new RuntimeException('Admin registration prepare failed: ' . $conn->error);
        }

        $stmt->bind_param('ssssss', $name, $email, $phone, $passwordHash, $role, $organisationType);
        if (!$stmt->execute()) {
            $duplicate = ($stmt->errno === 1062);
            $stmt->close();
            if ($duplicate) {
                header('Location: register.php?error=duplicate');
                exit;
            }
            throw new RuntimeException('Admin registration insert failed: ' . $stmt->error);
        }
        $stmt->close();

        unset($_SESSION['admin_register_csrf']);
        header('Location: login.php?registered=1');
        exit;
    } catch (Throwable $e) {
        error_log($e->getMessage());
        header('Location: register.php?error=failed');
        exit;
    } finally {
        $conn->query("SELECT RELEASE_LOCK('food_waste_rescue_first_admin')");
    }
}

if (empty($_SESSION['admin_register_csrf'])) {
    $_SESSION['admin_register_csrf'] = bin2hex(random_bytes(32));
}
$closed = isset($_GET['closed']) || !$registrationOpen;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Registration | Food Waste Rescue</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --forest:#176b43; --leaf:#2e8b57; }
        body { min-height:100vh; margin:0; display:grid; place-items:center; padding:28px 16px;
            background:linear-gradient(135deg,#edf7ee,#f8fbf6); font-family:Arial,sans-serif; }
        .auth-card { width:100%; max-width:500px; background:#fff; border:1px solid #e2eee3;
            border-radius:22px; padding:36px; box-shadow:0 16px 45px rgba(28,83,49,.10); }
        .brand {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    color: var(--forest);
    font-size: 22px;
    font-weight: 700;
    text-decoration: none;
    margin-bottom: 25px;
}

.brand img {
    width: 42px;
    height: 42px;
    object-fit: contain;
    flex-shrink: 0;
}
        .eyebrow { color:var(--leaf); font-size:.78rem; font-weight:700; letter-spacing:1.5px; text-transform:uppercase; }
        h1 { color:#203b2c; font-size:1.75rem; font-weight:750; margin:7px 0; text-align:center; }
        .subtitle { color:#718078; text-align:center; margin-bottom:23px; }
        .form-label { color:#344b3b; font-weight:600; }
        .form-control { min-height:46px; border-color:#dce8dd; border-radius:10px; }
        .form-control:focus { border-color:#65a77c; box-shadow:0 0 0 .2rem rgba(46,139,87,.12); }
        .btn-admin { min-height:48px; background:var(--forest); border:0; border-radius:10px; color:white; font-weight:700; }
        .btn-admin:hover { background:#105536; color:white; }
        .back-link { display:block; text-align:center; color:#607568; text-decoration:none; margin-top:20px; }
        @media(max-width:480px){ .auth-card{padding:27px 21px;} }
    </style>
</head>
<body>
<main class="auth-card">
    <a class="brand" href="../index.php"> 
        <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue">
                 <span>Food Waste Rescue</span></a>
    <div class="text-center">
        <div class="eyebrow">Secure setup</div>
        <h1>First Admin Registration</h1>
    </div>
    <p class="subtitle">Create the administrator account for your platform.</p>

    <?php if ($closed): ?>
        <div class="alert alert-info" role="alert">
            Admin registration is closed because an Admin account already exists.
            <a href="login.php" class="alert-link">Go to Admin Login</a>.
        </div>
    <?php else: ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if (ADMIN_SETUP_KEY === 'CHANGE-THIS-TO-A-LONG-RANDOM-PRIVATE-KEY'): ?>
            <div class="alert alert-warning" role="alert">
                Before using this page, edit <code>admin/register.php</code> and replace the placeholder setup key with your own long, private key.
            </div>
        <?php endif; ?>

        <form method="POST" action="register.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_register_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="mb-3">
                <label class="form-label" for="name">Full name</label>
                <input class="form-control" type="text" id="name" name="name" maxlength="150"
                       autocomplete="name" placeholder="Enter your full name" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="email">Admin email address</label>
                <input class="form-control" type="email" id="email" name="email" maxlength="150"
                       autocomplete="email" placeholder="Enter your email" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="phone">Phone number</label>
                <input class="form-control" type="tel" id="phone" name="phone" maxlength="20"
                       autocomplete="tel" placeholder="Enter your phone number" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password"
                       minlength="8" maxlength="72" autocomplete="new-password"
                       placeholder="At least 8 characters, letters and numbers" required>
                <div class="form-text">Use at least 8 characters, including a letter and a number.</div>
            </div>
            <div class="mb-4">
                <label class="form-label" for="setup_key">Private setup key</label>
                <input class="form-control" type="password" id="setup_key" name="setup_key"
                       autocomplete="off" placeholder="Enter the private setup key" required>
            </div>
            <button class="btn btn-admin w-100" type="submit">
                <i class="bi bi-shield-lock me-2"></i>Create Admin Account
            </button>
        </form>
    <?php endif; ?>

    <a class="back-link" href="login.php"><i class="bi bi-arrow-left me-1"></i>Go to Admin Login</a>
</main>
</body>
</html>
