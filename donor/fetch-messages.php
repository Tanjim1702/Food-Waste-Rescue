
<?php

require_once __DIR__ . '/../backend/auth.php';
require_role('Donor');

require_once __DIR__ . '/../backend/db.php';

header('Content-Type: application/json; charset=utf-8');

$donorId = (int) $_SESSION['user_id'];

function donor_fetch_response($success, $message, $data = [])
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $data));

    exit;
}


// CHECK METHOD

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    donor_fetch_response(false, 'Invalid request method.');
}


// CHECK CSRF

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['chat_csrf_token'] ?? '';

if (
    empty($submittedToken) ||
    empty($sessionToken) ||
    !hash_equals($sessionToken, $submittedToken)
) {
    http_response_code(403);
    donor_fetch_response(false, 'Security verification failed.');
}


// VALIDATE INPUT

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
    donor_fetch_response(false, 'Invalid conversation information.');
}


// VERIFY CONVERSATION OWNERSHIP

$stmt = $conn->prepare(
    "SELECT id
     FROM conversations
     WHERE id = ?
       AND donor_id = ?
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    donor_fetch_response(false, 'Unable to verify conversation.');
}

$stmt->bind_param('ii', $conversationId, $donorId);
$stmt->execute();

$conversation = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$conversation) {
    http_response_code(403);
    donor_fetch_response(false, 'You do not have access to this conversation.');
}


// MARK RECEIVER MESSAGES AS READ

$stmt = $conn->prepare(
    "UPDATE messages
     SET is_read = 1
     WHERE conversation_id = ?
       AND sender_id != ?
       AND is_read = 0"
);

if (!$stmt) {
    http_response_code(500);
    donor_fetch_response(false, 'Unable to update message status.');
}

$stmt->bind_param('ii', $conversationId, $donorId);
$stmt->execute();
$stmt->close();


// FETCH NEW MESSAGES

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
    donor_fetch_response(false, 'Unable to retrieve messages.');
}

$stmt->bind_param('ii', $conversationId, $lastMessageId);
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


// RETURN MESSAGES

donor_fetch_response(
    true,
    'Messages retrieved successfully.',
    [
        'messages' => $newMessages
    ]
);

?>
