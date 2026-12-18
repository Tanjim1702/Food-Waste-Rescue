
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

function fetch_json_response($success, $message, $data = [])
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

    fetch_json_response(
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

    fetch_json_response(
        false,
        'Security verification failed. Please refresh the page.'
    );
}


// =============================================
// 5. VALIDATE CONVERSATION AND MESSAGE ID
// =============================================

$conversationId = filter_input(
    INPUT_POST,
    'conversation_id',
    FILTER_VALIDATE_INT
);

$lastMessageId = filter_input(
    INPUT_POST,
    'last_message_id',
    FILTER_VALIDATE_INT
);

if (
    !$conversationId ||
    $conversationId < 1 ||
    $lastMessageId === false ||
    $lastMessageId === null ||
    $lastMessageId < 0
) {
    http_response_code(400);

    fetch_json_response(
        false,
        'Invalid conversation information.'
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

    fetch_json_response(
        false,
        'Unable to verify conversation.'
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

    fetch_json_response(
        false,
        'You do not have access to this conversation.'
    );
}


// =============================================
// 7. MARK DONOR MESSAGES AS READ
// =============================================

$stmt = $conn->prepare(
    "UPDATE messages
     SET is_read = 1
     WHERE conversation_id = ?
       AND sender_id != ?
       AND is_read = 0"
);

if (!$stmt) {
    http_response_code(500);

    fetch_json_response(
        false,
        'Unable to update message status.'
    );
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $receiverId
);

$stmt->execute();
$stmt->close();


// =============================================
// 8. FETCH NEW MESSAGES
// =============================================

$stmt = $conn->prepare(
    "SELECT
        id,
        sender_id,
        message_text,
        is_read,
        created_at
     FROM messages
     WHERE conversation_id = ?
       AND id > ?
     ORDER BY id ASC"
);

if (!$stmt) {
    http_response_code(500);

    fetch_json_response(
        false,
        'Unable to retrieve messages.'
    );
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $lastMessageId
);

$stmt->execute();

$result = $stmt->get_result();

$newMessages = [];

while ($row = $result->fetch_assoc()) {

    $newMessages[] = [
        'id' => (int) $row['id'],
        'sender_id' => (int) $row['sender_id'],
        'message_text' => $row['message_text'],
        'is_read' => (int) $row['is_read'],
        'created_at' => $row['created_at']
    ];
}

$stmt->close();


// =============================================
// 9. RETURN MESSAGES
// =============================================

fetch_json_response(
    true,
    'Messages retrieved successfully.',
    [
        'messages' => $newMessages
    ]
);

?>
