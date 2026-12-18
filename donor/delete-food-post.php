
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . "/../backend/auth.php";

require_role("Donor");

require_once __DIR__ . "/../backend/db.php";

$donorId = (int) $_SESSION["user_id"];

// =============================================
// 2. ACCEPT POST REQUESTS ONLY
// =============================================

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method not allowed.");
}

// =============================================
// 3. VERIFY CSRF TOKEN
// =============================================

$submittedToken = $_POST["csrf_token"] ?? "";

if (
    !is_string($submittedToken) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $submittedToken)
) {
    header("Location: my-food-posts.php?error=invalid-token");
    exit;
}

// =============================================
// 4. VALIDATE DONATION ID
// =============================================

$postId = filter_input(
    INPUT_POST,
    "id",
    FILTER_VALIDATE_INT
);

if (!$postId || $postId < 1) {
    header("Location: my-food-posts.php?error=invalid-post");
    exit;
}

// =============================================
// 5. START DATABASE TRANSACTION
// =============================================

$conn->begin_transaction();

$imagePath = null;

try {

    // =========================================
    // 6. LOCK AND VERIFY DONATION OWNERSHIP
    // =========================================

    $sql = "SELECT
                id,
                donor_id,
                quantity,
                quantity_available,
                status,
                image_path
            FROM donations
            WHERE id = ? AND donor_id = ?
            LIMIT 1
            FOR UPDATE";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException(
            "Could not verify the food post."
        );
    }

    $stmt->bind_param("ii", $postId, $donorId);

    $stmt->execute();

    $post = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$post) {
        throw new RuntimeException(
            "Food post not found or access denied."
        );
    }

    // =========================================
    // 7. CHECK DONATION STATUS
    // =========================================

    if (
        $post["status"] !== "Available" ||
        (int) $post["quantity_available"] !==
        (int) $post["quantity"]
    ) {
        throw new RuntimeException(
            "Only completely available donations can be deleted."
        );
    }

    // =========================================
    // 8. CHECK COLLECTION REQUEST HISTORY
    // =========================================

    $sql = "SELECT COUNT(*) AS total
            FROM collection_requests
            WHERE donation_id = ?";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException(
            "Could not verify collection requests."
        );
    }

    $stmt->bind_param("i", $postId);

    $stmt->execute();

    $requestCount = (int) $stmt
        ->get_result()
        ->fetch_assoc()["total"];

    $stmt->close();

    if ($requestCount > 0) {
        throw new RuntimeException(
            "This donation has collection request history and cannot be deleted."
        );
    }

    // =========================================
    // 9. SAVE IMAGE PATH FOR CLEANUP
    // =========================================

    $imagePath = $post["image_path"];

    // =========================================
    // 10. DELETE DONATION
    // =========================================

    $sql = "DELETE FROM donations
            WHERE id = ? AND donor_id = ?";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException(
            "Could not prepare the deletion."
        );
    }

    $stmt->bind_param("ii", $postId, $donorId);

    if (!$stmt->execute()) {
        throw new RuntimeException(
            "Could not delete the food post."
        );
    }

    if ($stmt->affected_rows !== 1) {
        throw new RuntimeException(
            "The food post could not be deleted."
        );
    }

    $stmt->close();

    // =========================================
    // 11. COMMIT DATABASE TRANSACTION
    // =========================================

    $conn->commit();

    // =========================================
    // 12. DELETE ASSOCIATED IMAGE SAFELY
    // =========================================

    if (!empty($imagePath)) {

        $imageRoot = realpath(
            __DIR__ . "/../images"
        );

        $imageAbsolute = realpath(
            __DIR__ . "/../" . $imagePath
        );

        // Only delete files inside the project's
        // images directory.

        if (
            $imageRoot !== false &&
            $imageAbsolute !== false &&
            is_file($imageAbsolute) &&
            strpos(
                $imageAbsolute,
                $imageRoot . DIRECTORY_SEPARATOR
            ) === 0
        ) {

            if (!unlink($imageAbsolute)) {
                error_log(
                    "Could not remove image for donation #"
                    . $postId
                );
            }

        }

    }

    // =========================================
    // 13. REDIRECT AFTER SUCCESS
    // =========================================

    header("Location: my-food-posts.php?deleted=1");
    exit;

} catch (Throwable $exception) {

    // Roll back any incomplete database changes.

    $conn->rollback();

    if ($exception instanceof RuntimeException) {

        $error = $exception->getMessage();

    } else {

        error_log(
            "Food post deletion failed: "
            . $exception->getMessage()
        );

        $error = "An unexpected error occurred. Please try again.";

    }

    $_SESSION["delete_error"] = $error;

    header("Location: my-food-posts.php?error=delete-failed");
    exit;

}
