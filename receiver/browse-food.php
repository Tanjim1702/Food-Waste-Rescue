
<?php
require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');
require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];

function browse_e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Load receiver information
$stmt = $conn->prepare(
    "SELECT name, email, profile_picture
     FROM users
     WHERE id = ? AND role = 'Receiver'
     LIMIT 1"
);
$stmt->bind_param("i", $receiverId);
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

// Read filters
$search = trim($_GET['search'] ?? '');
$category = trim($_GET['category'] ?? '');
$type = trim($_GET['type'] ?? '');

$allowedTypes = ['Free', 'Paid'];

if (!in_array($type, $allowedTypes, true)) {
    $type = '';
}

// Load all donation categories
$categories = [
    'vegetables',
    'bread',
    'meals',
    'fruits',
    'other'
];

// Get categories currently used in the database
$categoryResult = $conn->query(
    "SELECT DISTINCT category
     FROM donations
     ORDER BY category ASC"
);

if ($categoryResult) {
    while ($row = $categoryResult->fetch_assoc()) {
        $dbCategory = strtolower(trim($row['category']));

        if (!in_array($dbCategory, $categories, true)) {
            $categories[] = $dbCategory;
        }
    }
}

sort($categories);

if ($categoryResult) {
    while ($row = $categoryResult->fetch_assoc()) {
        $categories[] = $row['category'];
    }
}

// Ignore categories that are not in the database
if ($category !== '' && !in_array($category, $categories, true)) {
    $category = '';
}

// Build food search query
$sql = "
    SELECT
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
";

$params = [];
$types = '';

if ($search !== '') {
    $sql .= "
        AND (
            food_name LIKE ?
            OR donor_name LIKE ?
            OR pickup_location LIKE ?
        )
    ";

    $keyword = '%' . $search . '%';

    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;

    $types .= 'sss';
}

if ($category !== '') {
    $sql .= " AND category = ?";
    $params[] = $category;
    $types .= 's';
}

if ($type !== '') {
    $sql .= " AND donation_type = ?";
    $params[] = $type;
    $types .= 's';
}

$sql .= " ORDER BY created_at DESC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log($conn->error);
    exit('Unable to load food listings.');
}

if (!empty($params)) {
    $bindValues = [$types];

    foreach ($params as $key => $value) {
        $bindValues[] = &$params[$key];
    }

    call_user_func_array(
        [$stmt, 'bind_param'],
        $bindValues
    );
}

$stmt->execute();

$result = $stmt->get_result();
$foods = [];

while ($row = $result->fetch_assoc()) {
    $foods[] = $row;
}

$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Browse Food | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com"
          crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet"
          href="../css/receiver-dashboard.css">

    <style>
        .browse-heading {
            margin-bottom: 22px;
        }

        .browse-heading h1 {
            color: #073d28;
            font-family: "Playfair Display", serif;
            font-size: 29px;
            margin-bottom: 7px;
        }

        .browse-heading p {
            color: #78877e;
            font-size: 13px;
        }

        .browse-filter-panel {
            padding: 20px;
            margin-bottom: 24px;
            background: #f8fbf8;
            border: 1px solid #e2ebe3;
            border-radius: 12px;
        }

        .browse-filter-form {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
            gap: 12px;
            align-items: end;
        }

        .browse-filter-group label {
            display: block;
            margin-bottom: 7px;
            color: #123b2b;
            font-size: 12px;
            font-weight: 700;
        }

        .browse-filter-group input,
        .browse-filter-group select {
            width: 100%;
            height: 43px;
            padding: 0 12px;
            border: 1px solid #dce8dc;
            border-radius: 7px;
            background: white;
            color: #123b2b;
            font-family: inherit;
            font-size: 12px;
            outline: none;
        }

        .browse-filter-group input:focus,
        .browse-filter-group select:focus {
            border-color: #16813e;
        }

        .browse-search-button {
            height: 43px;
            padding: 0 18px;
            border: none;
            border-radius: 7px;
            background: #0b4b30;
            color: white;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .browse-search-button:hover {
            background: #16813e;
        }

        .browse-results-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 15px;
        }

        .browse-results-heading h2 {
            color: #123b2b;
            font-size: 17px;
        }

        .browse-results-heading span {
            color: #78877e;
            font-size: 12px;
        }

        .browse-empty {
            padding: 55px 20px;
            text-align: center;
            background: #f8fbf8;
            border: 1px dashed #cbdccb;
            border-radius: 12px;
        }

        .browse-empty i {
            color: #16813e;
            font-size: 42px;
        }

        .browse-empty h3 {
            margin: 12px 0 6px;
            color: #123b2b;
        }

        .browse-empty p {
            color: #78877e;
            font-size: 13px;
        }

        .browse-reset {
            display: inline-block;
            margin-top: 15px;
            color: #16813e;
            font-size: 12px;
            font-weight: 700;
        }

        @media(max-width: 950px) {
            .browse-filter-form {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media(max-width: 600px) {
            .browse-filter-form {
                grid-template-columns: 1fr;
            }

            .browse-heading h1 {
                font-size: 24px;
            }
        }
    </style>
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

            <a href="chat.php" 
            class="receiver-nav-link">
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
                            src="../<?= browse_e($profilePicture) ?>"
                            alt="Profile picture"
                            class="receiver-user-avatar">

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= browse_e($receiverInitial) ?>
                        </div>

                    <?php endif; ?>

                    <div class="receiver-user-details">
                        <span>Welcome,</span>
                        <strong><?= browse_e($receiverName) ?></strong>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>


        <div class="receiver-content">

            <section class="browse-heading">
                <h1>Browse Available Food</h1>
                <p>
                    Discover fresh food donations shared by our
                    generous donors.
                </p>
            </section>


            <!-- SEARCH AND FILTERS -->

            <section class="browse-filter-panel">

                <form method="GET"
                      action="browse-food.php"
                      class="browse-filter-form">

                    <div class="browse-filter-group">

                        <label for="search">Search food</label>

                        <input
                            type="search"
                            id="search"
                            name="search"
                            placeholder="Food name, donor or location..."
                            value="<?= browse_e($search) ?>">

                    </div>


                    <div class="browse-filter-group">

                        <label for="category">Category</label>

                        <select id="category" name="category">

                            <option value="">All categories</option>

                            <?php foreach ($categories as $item): ?>

                                <option
                                    value="<?= browse_e($item) ?>"
                                    <?= $category === $item ? 'selected' : '' ?>>

                                    <?= browse_e(ucwords(str_replace('_', ' ', $item))) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div class="browse-filter-group">

                        <label for="type">Donation type</label>

                        <select id="type" name="type">

                            <option value="">All types</option>

                            <option value="Free"
                                <?= $type === 'Free' ? 'selected' : '' ?>>
                                Free
                            </option>

                            <option value="Paid"
                                <?= $type === 'Paid' ? 'selected' : '' ?>>
                                Paid
                            </option>

                        </select>

                    </div>


                    <button type="submit"
                            class="browse-search-button">

                        <i class="bi bi-search"></i>
                        Search

                    </button>

                </form>

            </section>


            <!-- FOOD RESULTS -->

            <section>

                <div class="browse-results-heading">

                    <h2>Available Donations</h2>

                    <span>
                        <?= count($foods) ?>
                        food listing(s) found
                    </span>

                </div>


                <?php if (!empty($foods)): ?>

                    <div class="receiver-food-grid">

                        <?php foreach ($foods as $food): ?>

                            <article class="receiver-food-card">

                                <div class="food-card-image">

                                    <?php if (!empty($food['image_path'])): ?>

                                        <img
                                            src="../<?= browse_e($food['image_path']) ?>"
                                            alt="<?= browse_e($food['food_name']) ?>">

                                    <?php else: ?>

                                        <div class="food-image-placeholder">
                                            <i class="bi bi-image"></i>
                                            <span>No image available</span>
                                        </div>

                                    <?php endif; ?>

                                    <?php if ((int)$food['quantity_available'] <= 5): ?>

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
                                            <?= browse_e($food['food_name']) ?>
                                        </h3>
                                    </div>

                                    <span class="food-category">
                                        <?= browse_e(ucfirst($food['category'])) ?>
                                    </span>


                                    <div class="food-card-details">

                                        <p>
                                            <i class="bi bi-box-seam"></i>
                                            <?= (int)$food['quantity_available'] ?>
                                            available
                                        </p>

                                        <p>
                                            <i class="bi bi-geo-alt-fill"></i>
                                            <?= browse_e($food['pickup_location']) ?>
                                        </p>

                                        <p>
                                            <i class="bi bi-shop"></i>
                                            <?= browse_e($food['donor_name']) ?>
                                        </p>

                                    </div>


                                    <div class="food-card-footer">

                                        <div class="food-price">

                                            <?php if ($food['donation_type'] === 'Paid'): ?>

                                                <strong>
                                                    ৳<?= number_format(
                                                        (float)$food['price'],
                                                        2
                                                    ) ?>
                                                </strong>

                                            <?php else: ?>

                                                <strong class="free-price">
                                                    Free
                                                </strong>

                                            <?php endif; ?>

                                        </div>

                                        <span class="food-category">
                                            <?= browse_e(
                                                $food['donation_type']
                                            ) ?>
                                        </span>
                                    <a
    href="food-details.php?id=<?= (int)$food['id'] ?>"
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

                    <div class="browse-empty">

                        <i class="bi bi-search"></i>

                        <h3>No food donations found</h3>

                        <p>
                            Try changing your search or filter options.
                        </p>

                        <a href="browse-food.php" class="browse-reset">
                            Clear all filters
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
