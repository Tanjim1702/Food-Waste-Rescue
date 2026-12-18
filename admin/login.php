<?php
// Admin Login | Food Waste Rescue
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';

if (($_SESSION['user_role'] ?? '') === 'Admin' && !empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$errorMessages = [
    'empty' => 'Please enter your email address and password.',
    'invalid' => 'Invalid Admin email or password.',
    'csrf' => 'Your session expired. Please try again.',
    'method' => 'Invalid request. Please use the login form.',
    'failed' => 'Something went wrong. Please try again.',
    'deactivated' => 'This Admin account has been deactivated.'
];
$error = $errorMessages[$_GET['error'] ?? ''] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $expectedToken = $_SESSION['admin_login_csrf'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
        header('Location: login.php?error=csrf');
        exit;
    }

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        header('Location: login.php?error=empty');
        exit;
    }

    $stmt = $conn->prepare(
        "SELECT id, name, email, password_hash, role, is_active
         FROM users
         WHERE email = ? AND role = 'Admin'
         LIMIT 1"
    );

    if (!$stmt) {
        error_log('Admin login prepare failed: ' . $conn->error);
        header('Location: login.php?error=failed');
        exit;
    }

    $stmt->bind_param('s', $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $admin = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    if ($admin && password_verify($password, $admin['password_hash'])) {
        if ((int)$admin['is_active'] !== 1) {
    header('Location: login.php?error=deactivated');
    exit;
}
        session_regenerate_id(true);

        $_SESSION['user_id'] = (int)$admin['id'];
        $_SESSION['user_name'] = $admin['name'];
        $_SESSION['user_email'] = $admin['email'];
        $_SESSION['user_role'] = 'Admin';

        unset($_SESSION['admin_login_csrf']);
        header('Location: dashboard.php');
        exit;
    }

    header('Location: login.php?error=invalid');
    exit;
}

if (empty($_SESSION['admin_login_csrf'])) {
    $_SESSION['admin_login_csrf'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login | Food Waste Rescue</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --forest:#176b43; --leaf:#2e8b57; --pale:#eef7ef; }
        body { min-height:100vh; margin:0; display:grid; place-items:center; padding:28px 16px;
            background:linear-gradient(135deg,#edf7ee,#f8fbf6); font-family:Arial,sans-serif; }
        .auth-card { width:100%; max-width:440px; background:#fff; border:1px solid #e2eee3;
            border-radius:22px; padding:38px; box-shadow:0 16px 45px rgba(28,83,49,.10); }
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
        h1 { color:#203b2c; font-size:1.8rem; font-weight:750; margin:7px 0; text-align:center; }
        .subtitle { color:#718078; text-align:center; margin-bottom:25px; }
        .form-label { color:#344b3b; font-weight:600; }
        .form-control { min-height:48px; border-color:#dce8dd; border-radius:10px; }
        .form-control:focus { border-color:#65a77c; box-shadow:0 0 0 .2rem rgba(46,139,87,.12); }
        .btn-admin { min-height:48px; background:var(--forest); border:0; border-radius:10px; color:white; font-weight:700; }
        .btn-admin:hover { background:#105536; color:white; }
        .back-link { display:block; text-align:center; color:#607568; text-decoration:none; margin-top:22px; }
        .back-link:hover { color:var(--forest); }
        @media(max-width:480px){ .auth-card{padding:28px 22px;} }
    </style>
</head>
<body>
<main class="auth-card">
    <a class="brand" href="../index.php">
        <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue">
                 <span>Food Waste Rescue</span></a>
    <div class="text-center">
        <div class="eyebrow">Administration portal</div>
        <h1>Admin Login</h1>
    </div>
    <p class="subtitle">Sign in to manage the Food Waste Rescue platform.</p>

    <?php if (isset($_GET['registered'])): ?>
        <div class="alert alert-success" role="alert">Admin account created successfully. You can now sign in.</div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="POST" action="login.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_login_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <div class="mb-3">
            <label class="form-label" for="email">Admin email address</label>
            <input class="form-control" type="email" id="email" name="email" maxlength="150"
                   autocomplete="username" placeholder="Enter your admin email" required>
        </div>
        <div class="mb-4">
            <label class="form-label" for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password"
                   autocomplete="current-password" placeholder="Enter your password" required>
        </div>
        <button class="btn btn-admin w-100" type="submit"><i class="bi bi-box-arrow-in-right me-2"></i>Sign in</button>
    </form>

    <a class="back-link" href="../index.php"><i class="bi bi-arrow-left me-1"></i>Back to website</a>
</main>
</body>
</html>
