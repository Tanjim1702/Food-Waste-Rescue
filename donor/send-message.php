
<?php

require_once __DIR__ . '/../backend/auth.php';
require_role('Donor');

require_once __DIR__ . '/../backend/db.php';

header('Content-Type: application/json; charset=utf-8');

$donorId = (int) $_SESSION['user_id'];

function donor_send_response($success, $message, $data = [])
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
    donor_send_response(false, 'Invalid request method.');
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
    donor_send_response(false, 'Security verification failed.');
}


// VALIDATE INPUT

$conversationId = filter_input(
    INPUT_POST,
    'conversation_id',
    FILTER_VALIDATE_INT
);

$messageText = trim($_POST['message_text'] ?? '');

if (!$conversationId || $conversationId < 1) {
    http_response_code(400);
    donor_send_response(false, 'Invalid conversation.');
}

if ($messageText === '') {
    http_response_code(400);
    donor_send_response(false, 'Please write a message.');
}

$messageLength = function_exists('mb_strlen')
    ? mb_strlen($messageText, 'UTF-8')
    : strlen($messageText);

if ($messageLength > 2000) {
    http_response_code(400);
    donor_send_response(false, 'Message cannot exceed 2000 characters.');
}


// VERIFY DONOR OWNERSHIP

$stmt = $conn->prepare(
    "SELECT id
     FROM conversations
     WHERE id = ?
       AND donor_id = ?
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    donor_send_response(false, 'Unable to verify conversation.');
}

$stmt->bind_param('ii', $conversationId, $donorId);
$stmt->execute();

$conversation = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$conversation) {
    http_response_code(403);
    donor_send_response(false, 'You cannot access this conversation.');
}


// SAVE MESSAGE

$stmt = $conn->prepare(
    "INSERT INTO messages
        (conversation_id, sender_id, message_text)
     VALUES (?, ?, ?)"
);

if (!$stmt) {
    http_response_code(500);
    donor_send_response(false, 'Unable to prepare message.');
}

$stmt->bind_param(
    'iis',
    $conversationId,
    $donorId,
    $messageText
);

if (!$stmt->execute()) {
    $stmt->close();

    http_response_code(500);
    donor_send_response(false, 'Message could not be sent.');
}

$messageId = (int) $conn->insert_id;

$stmt->close();


// UPDATE CONVERSATION TIME

$stmt = $conn->prepare(
    "UPDATE conversations
     SET updated_at = CURRENT_TIMESTAMP
     WHERE id = ?
       AND donor_id = ?"
);

if ($stmt) {
    $stmt->bind_param('ii', $conversationId, $donorId);
    $stmt->execute();
    $stmt->close();
}


// SUCCESS RESPONSE

donor_send_response(
    true,
    'Message sent successfully.',
    [
        'message_id' => $messageId,
        'sender_id' => $donorId,
        'message_text' => $messageText,
        'created_at' => date('Y-m-d H:i:s')
    ]
);

?>
