
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

header('Content-Type: application/json; charset=utf-8');

$receiverId = (int) $_SESSION['user_id'];


// =============================================
// 2. HELPER FUNCTION
// =============================================

function send_json_response($success, $message, $data = [])
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $data));

    exit;
}


// =============================================
// 3. CHECK REQUEST METHOD
// =============================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);

    send_json_response(
        false,
        'Invalid request method.'
    );
}


// =============================================
// 4. VERIFY CSRF TOKEN
// =============================================

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['chat_csrf_token'] ?? '';

if (
    empty($submittedToken) ||
    empty($sessionToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    http_response_code(403);

    send_json_response(
        false,
        'Security verification failed. Please refresh the page.'
    );
}


// =============================================
// 5. GET AND VALIDATE MESSAGE
// =============================================

$conversationId = filter_input(
    INPUT_POST,
    'conversation_id',
    FILTER_VALIDATE_INT
);

$messageText = trim($_POST['message_text'] ?? '');

if (!$conversationId || $conversationId < 1) {
    http_response_code(400);

    send_json_response(
        false,
        'Invalid conversation.'
    );
}

if ($messageText === '') {
    http_response_code(400);

    send_json_response(
        false,
        'Please write a message.'
    );
}

$messageLength = function_exists('mb_strlen')
    ? mb_strlen($messageText, 'UTF-8')
    : strlen($messageText);

if ($messageLength > 2000) {
    http_response_code(400);

    send_json_response(
        false,
        'Your message cannot exceed 2000 characters.'
    );
}


// =============================================
// 6. VERIFY CONVERSATION OWNERSHIP
// =============================================

$stmt = $conn->prepare(
    "SELECT id
     FROM conversations
     WHERE id = ?
       AND receiver_id = ?
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);

    send_json_response(
        false,
        'Unable to verify the conversation.'
    );
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $receiverId
);

$stmt->execute();

$conversation = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$conversation) {
    http_response_code(403);

    send_json_response(
        false,
        'You do not have permission to send messages in this conversation.'
    );
}


// =============================================
// 7. SAVE MESSAGE
// =============================================

$stmt = $conn->prepare(
    "INSERT INTO messages
        (conversation_id, sender_id, message_text)
     VALUES (?, ?, ?)"
);

if (!$stmt) {
    http_response_code(500);

    send_json_response(
        false,
        'Unable to prepare your message.'
    );
}

$stmt->bind_param(
    'iis',
    $conversationId,
    $receiverId,
    $messageText
);

if (!$stmt->execute()) {
    $stmt->close();

    http_response_code(500);

    send_json_response(
        false,
        'Your message could not be sent.'
    );
}

$messageId = (int) $conn->insert_id;

$stmt->close();


// =============================================
// 8. UPDATE CONVERSATION TIME
// =============================================

$stmt = $conn->prepare(
    "UPDATE conversations
     SET updated_at = CURRENT_TIMESTAMP
     WHERE id = ?
       AND receiver_id = ?"
);

if ($stmt) {
    $stmt->bind_param(
        'ii',
        $conversationId,
        $receiverId
    );

    $stmt->execute();
    $stmt->close();
}


// =============================================
// 9. RETURN SUCCESS RESPONSE
// =============================================

send_json_response(
    true,
    'Message sent successfully.',
    [
        'message_id' => $messageId,
        'sender_id' => $receiverId,
        'message_text' => $messageText,
        'created_at' => date('Y-m-d H:i:s')
    ]
);

?>
