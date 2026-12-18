
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Receiver');

require_once __DIR__ . '/../backend/db.php';

$receiverId = (int) $_SESSION['user_id'];

// Generate chat security token
if (empty($_SESSION['chat_csrf_token'])) {
    $_SESSION['chat_csrf_token'] = bin2hex(
        random_bytes(32)
    );
}

// =============================================
// 2. HELPER FUNCTION
// =============================================

function receiver_chat_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// =============================================
// 3. LOAD RECEIVER INFORMATION
// =============================================

$stmt = $conn->prepare(
    "SELECT name, profile_picture
     FROM users
     WHERE id = ? AND role = 'Receiver'
     LIMIT 1"
);

$stmt->bind_param('i', $receiverId);
$stmt->execute();

$receiver = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$receiver) {
    http_response_code(404);
    exit('Receiver account not found.');
}

$receiverName = $receiver['name'];
$profilePicture = $receiver['profile_picture'];


// =============================================
// 4. LOAD CONVERSATION LIST
// =============================================

$conversations = [];

$stmt = $conn->prepare(
    "SELECT
        c.id,
        c.request_id,
        c.donor_id,
        c.receiver_id,
        u.name AS other_name,
        u.profile_picture AS other_picture,
        d.food_name,

        (
            SELECT m.message_text
            FROM messages m
            WHERE m.conversation_id = c.id
            ORDER BY m.id DESC
            LIMIT 1
        ) AS last_message,

        (
            SELECT m.created_at
            FROM messages m
            WHERE m.conversation_id = c.id
            ORDER BY m.id DESC
            LIMIT 1
        ) AS last_message_time,

        (
            SELECT COUNT(*)
            FROM messages m
            WHERE m.conversation_id = c.id
              AND m.sender_id = c.donor_id
              AND m.is_read = 0
        ) AS unread_count

     FROM conversations c

     INNER JOIN users u
        ON u.id = c.donor_id

     INNER JOIN collection_requests cr
        ON cr.id = c.request_id

     INNER JOIN donations d
        ON d.id = cr.donation_id

     WHERE c.receiver_id = ?

     ORDER BY
        COALESCE(c.updated_at, c.created_at) DESC"
);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to load conversations.');
}

$stmt->bind_param('i', $receiverId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $conversations[] = $row;
}

$stmt->close();


// =============================================
// 5. SELECT A CONVERSATION
// =============================================

$selectedConversationId = filter_input(
    INPUT_GET,
    'conversation',
    FILTER_VALIDATE_INT
);

$selectedConversation = null;
$messages = [];

if (!$selectedConversationId && !empty($conversations)) {
    $selectedConversationId =
        (int) $conversations[0]['id'];
}

if ($selectedConversationId) {

    // Verify that this conversation belongs to
    // the currently logged-in Receiver.

    $stmt = $conn->prepare(
        "SELECT
            c.id,
            c.request_id,
            c.donor_id,
            c.receiver_id,
            u.name AS other_name,
            u.profile_picture AS other_picture,
            d.food_name

         FROM conversations c

         INNER JOIN users u
            ON u.id = c.donor_id

         INNER JOIN collection_requests cr
            ON cr.id = c.request_id

         INNER JOIN donations d
            ON d.id = cr.donation_id

         WHERE c.id = ?
           AND c.receiver_id = ?

         LIMIT 1"
    );

    $stmt->bind_param(
        'ii',
        $selectedConversationId,
        $receiverId
    );

    $stmt->execute();

    $selectedConversation =
        $stmt->get_result()->fetch_assoc();

    $stmt->close();


    if ($selectedConversation) {

        // Load messages belonging to this conversation.

        $stmt = $conn->prepare(
            "SELECT
                m.id,
                m.sender_id,
                m.message_text,
                m.is_read,
                m.created_at

             FROM messages m

             WHERE m.conversation_id = ?

             ORDER BY m.id ASC"
        );

        $stmt->bind_param(
            'i',
            $selectedConversationId
        );

        $stmt->execute();

        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $messages[] = $row;
        }

        $stmt->close();

    } else {

        http_response_code(403);
        exit('You do not have access to this conversation.');
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Messages | Food Waste Rescue</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <link rel="stylesheet" href="../css/receiver-dashboard.css">
    <link rel="stylesheet" href="../css/receiver-chat.css">
</head>

<body class="receiver-chat-page">

<div class="receiver-container">

    <!-- SIDEBAR -->
    <aside class="receiver-sidebar">

        <a href="../index.php" class="receiver-brand">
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

            <a href="chat.php" class="receiver-nav-link active">
                <i class="bi bi-chat-dots"></i>
                <span>Messages</span>
            </a>

            <a href="profile.php" class="receiver-nav-link">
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

        <!-- HEADER -->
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

                <a href="profile.php" class="receiver-user">

                    <?php if (!empty($profilePicture)): ?>

                        <img
                            src="../<?= receiver_chat_e($profilePicture) ?>"
                            alt="Profile picture"
                            class="receiver-user-avatar">

                    <?php else: ?>

                        <div class="receiver-user-fallback">
                            <?= receiver_chat_e(
                                strtoupper(substr($receiverName, 0, 1))
                            ) ?>
                        </div>

                    <?php endif; ?>

                    <div class="receiver-user-details">
                        <span>Welcome,</span>
                        <strong><?= receiver_chat_e($receiverName) ?></strong>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </a>

            </div>

        </header>


        <!-- CHAT CONTENT -->
        <div class="receiver-content">

            <section class="chat-page">

                <div class="chat-heading">
                    <div>
                        <h1>Messages</h1>
                        <p>Stay connected with your food donors.</p>
                    </div>

                    <div class="chat-heading-icon">
                        <i class="bi bi-chat-heart"></i>
                    </div>
                </div>


                <div class="chat-layout">

                    <!-- CONVERSATION LIST -->
                    <aside class="chat-list-panel">

                        <div class="chat-list-header">
                            <h2>Conversations</h2>

                            <span>
                                <?= count($conversations) ?>
                            </span>
                        </div>


                        <div class="chat-conversation-list">

                            <?php if (empty($conversations)): ?>

                                <div class="chat-list-empty">
                                    <i class="bi bi-chat-square-text"></i>
                                    <h3>No conversations yet</h3>
                                    <p>
                                        When you request donated food,
                                        your conversations will appear here.
                                    </p>
                                </div>

                            <?php else: ?>

                                <?php foreach ($conversations as $conversation): ?>

                                    <?php
                                    $conversationId = (int) $conversation['id'];

                                    $isSelected = (
                                        $selectedConversationId === $conversationId
                                    );

                                    $otherName = $conversation['other_name'];

                                    $otherInitial = strtoupper(
                                        substr($otherName, 0, 1)
                                    );
                                    ?>

                                    <a
                                        href="chat.php?conversation=<?= $conversationId ?>"
                                        class="chat-conversation-item <?= $isSelected ? 'selected' : '' ?>"
                                    >

                                        <div class="chat-list-avatar">

                                            <?php if (!empty($conversation['other_picture'])): ?>

                                                <img
                                                    src="../<?= receiver_chat_e($conversation['other_picture']) ?>"
                                                    alt="Donor profile">

                                            <?php else: ?>

                                                <span>
                                                    <?= receiver_chat_e($otherInitial) ?>
                                                </span>

                                            <?php endif; ?>

                                        </div>


                                        <div class="chat-conversation-info">

                                            <div class="chat-conversation-top">
                                                <strong>
                                                    <?= receiver_chat_e($otherName) ?>
                                                </strong>

                                                <?php if (!empty($conversation['last_message_time'])): ?>
                                                    <small>
                                                        <?= date(
                                                            'd M',
                                                            strtotime($conversation['last_message_time'])
                                                        ) ?>
                                                    </small>
                                                <?php endif; ?>
                                            </div>

                                            <span class="chat-food-name">
                                                <i class="bi bi-basket2"></i>
                                                <?= receiver_chat_e($conversation['food_name']) ?>
                                            </span>

                                            <div class="chat-conversation-bottom">

                                                <p>
                                                    <?= receiver_chat_e(
                                                        $conversation['last_message']
                                                        ?: 'Start your conversation'
                                                    ) ?>
                                                </p>

                                                <?php if ((int)$conversation['unread_count'] > 0): ?>
                                                    <span class="chat-unread-count">
                                                        <?= (int)$conversation['unread_count'] ?>
                                                    </span>
                                                <?php endif; ?>

                                            </div>

                                        </div>

                                    </a>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </div>

                    </aside>


                    <!-- CHAT WINDOW -->
                    <section class="chat-window">

                        <?php if ($selectedConversation): ?>

                            <!-- CHAT HEADER -->
                            <div class="chat-window-header">

                                <div class="chat-window-person">

                                    <div class="chat-list-avatar">

                                        <?php if (!empty($selectedConversation['other_picture'])): ?>

                                            <img
                                                src="../<?= receiver_chat_e($selectedConversation['other_picture']) ?>"
                                                alt="Donor profile">

                                        <?php else: ?>

                                            <span>
                                                <?= receiver_chat_e(
                                                    strtoupper(substr(
                                                        $selectedConversation['other_name'],
                                                        0,
                                                        1
                                                    ))
                                                ) ?>
                                            </span>

                                        <?php endif; ?>

                                    </div>

                                    <div>
                                        <h3>
                                            <?= receiver_chat_e(
                                                $selectedConversation['other_name']
                                            ) ?>
                                        </h3>

                                        <span>
                                            <i class="bi bi-circle-fill"></i>
                                            Donor
                                        </span>
                                    </div>

                                </div>

                                <div class="chat-header-food">
                                    <i class="bi bi-basket2"></i>

                                    <?= receiver_chat_e(
                                        $selectedConversation['food_name']
                                    ) ?>
                                </div>

                            </div>


                            <!-- MESSAGE AREA -->
                            <div class="chat-messages-area" id="chatMessages" 
                            data-last-message-id="<?= !empty($messages) ? (int) end($messages)['id'] : 0 ?>"
                            data-receiver-id="<?= (int) $receiverId ?>">

                                <?php if (empty($messages)): ?>

                                    <div class="chat-no-messages">
                                        <i class="bi bi-chat-heart"></i>

                                        <h3>Start a conversation</h3>

                                        <p>
                                            Send a message to the donor
                                            about this food request.
                                        </p>
                                    </div>

                                <?php else: ?>

                                    <?php foreach ($messages as $message): ?>

                                        <?php
                                        $isOwnMessage = (
                                            (int)$message['sender_id'] === $receiverId
                                        );
                                        ?>

                                        <div class="chat-message-row <?= $isOwnMessage ? 'own-message' : 'other-message' ?>">

                                            <div class="chat-message-bubble">

                                                <p>
                                                    <?= nl2br(
                                                        receiver_chat_e(
                                                            $message['message_text']
                                                        )
                                                    ) ?>
                                                </p>

                                                <span>
                                                    <?= date(
                                                        'h:i A',
                                                        strtotime($message['created_at'])
                                                    ) ?>

                                                    <?php if ($isOwnMessage): ?>
                                                        <i class="bi bi-check2-all"></i>
                                                    <?php endif; ?>
                                                </span>

                                            </div>

                                        </div>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </div>


                            <!-- MESSAGE COMPOSER -->
<?php if ($selectedConversation): ?>

    <form id="messageForm" class="chat-composer">

        <input
            type="hidden"
            name="conversation_id"
            value="<?= (int) $selectedConversation['id'] ?>"
        >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= receiver_chat_e($_SESSION['chat_csrf_token']) ?>"
        >

        <textarea
            name="message_text"
            id="messageInput"
            placeholder="Write your message..."
            rows="1"
            maxlength="2000"
            required
        ></textarea>

        <button type="submit" id="sendMessageButton">
            Send
        </button>

    </form>

    <div id="chatError" role="alert"></div>

<?php endif; ?>

                        <?php else: ?>

                            <div class="chat-empty-window">

                                <div>
                                    <i class="bi bi-chat-square-heart"></i>

                                    <h2>Your messages</h2>

                                    <p>
                                        Select a conversation to view
                                        your messages with a donor.
                                    </p>
                                </div>

                            </div>

                        <?php endif; ?>

                    </section>

                </div>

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


<script>
document.addEventListener('DOMContentLoaded', function () {

    const messageForm = document.getElementById('messageForm');
    const messageInput = document.getElementById('messageInput');
    const messagesContainer = document.getElementById('chatMessages');
    const sendButton = document.getElementById('sendMessageButton');
    const errorBox = document.getElementById('chatError');

    if (!messagesContainer) {
        return;
    }

    const conversationIdInput = messageForm
        ? messageForm.querySelector('[name="conversation_id"]')
        : null;

    const csrfInput = messageForm
        ? messageForm.querySelector('[name="csrf_token"]')
        : null;

    if (!conversationIdInput || !csrfInput) {
        return;
    }

    const conversationId = conversationIdInput.value;
    const csrfToken = csrfInput.value;

    let lastMessageId = parseInt(
        messagesContainer.dataset.lastMessageId || '0',
        10
    );

    let pollingInProgress = false;


    // =====================================
    // HELPER: FORMAT MESSAGE TIME
    // =====================================

    function formatMessageTime(dateString) {

        const date = new Date(
            dateString.replace(' ', 'T')
        );

        if (isNaN(date.getTime())) {
            return '';
        }

        return date.toLocaleTimeString([], {
            hour: '2-digit',
            minute: '2-digit'
        });
    }


    // =====================================
    // HELPER: DISPLAY MESSAGE
    // =====================================

    function displayMessage(message) {

        const messageRow = document.createElement('div');

        const isOwnMessage =
            Number(message.sender_id) ===
            Number(messagesContainer.dataset.receiverId);

        messageRow.className = isOwnMessage
            ? 'chat-message-row own-message'
            : 'chat-message-row other-message';

        const messageBubble = document.createElement('div');

        messageBubble.className = 'chat-message-bubble';

        const messageText = document.createElement('p');

        // textContent prevents HTML/script injection.
        messageText.textContent = message.message_text;

        const messageTime = document.createElement('small');

        messageTime.textContent =
            formatMessageTime(message.created_at);

        messageBubble.appendChild(messageText);
        messageBubble.appendChild(messageTime);

        messageRow.appendChild(messageBubble);

        messagesContainer.appendChild(messageRow);
    }


    // =====================================
    // HELPER: SCROLL TO LATEST MESSAGE
    // =====================================

    function scrollToLatestMessage() {

        messagesContainer.scrollTop =
            messagesContainer.scrollHeight;
    }

    scrollToLatestMessage();


    // =====================================
    // SEND MESSAGE
    // =====================================

    if (messageForm) {

        messageForm.addEventListener('submit', async function (event) {

            event.preventDefault();

            const message = messageInput.value.trim();

            if (!message) {
                return;
            }

            if (message.length > 2000) {
                errorBox.textContent =
                    'Message cannot exceed 2000 characters.';
                return;
            }

            errorBox.textContent = '';

            sendButton.disabled = true;
            sendButton.textContent = 'Sending...';

            try {

                const formData = new FormData(messageForm);

                const response = await fetch('send-message.php', {
                    method: 'POST',
                    body: formData
                });

                const result = await response.json();

                if (!response.ok || !result.success) {
                    throw new Error(
                        result.message || 'Unable to send message.'
                    );
                }

                displayMessage(result);

                lastMessageId = Math.max(
                    lastMessageId,
                    Number(result.message_id)
                );

                messagesContainer.dataset.lastMessageId =
                    String(lastMessageId);

                messageInput.value = '';

                scrollToLatestMessage();

            } catch (error) {

                errorBox.textContent = error.message;

            } finally {

                sendButton.disabled = false;
                sendButton.textContent = 'Send';

                messageInput.focus();
            }

        });

    }


    // =====================================
    // FETCH NEW MESSAGES
    // =====================================

    async function fetchNewMessages() {

        if (pollingInProgress) {
            return;
        }

        pollingInProgress = true;

        try {

            const formData = new FormData();

            formData.append('conversation_id', conversationId);
            formData.append('last_message_id', lastMessageId);
            formData.append('csrf_token', csrfToken);

            const response = await fetch('fetch-messages.php', {
                method: 'POST',
                body: formData
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(
                    result.message || 'Unable to retrieve messages.'
                );
            }

            if (result.messages && result.messages.length > 0) {

                result.messages.forEach(function (message) {

                    displayMessage(message);

                    lastMessageId = Math.max(
                        lastMessageId,
                        Number(message.id)
                    );

                });

                messagesContainer.dataset.lastMessageId =
                    String(lastMessageId);

                scrollToLatestMessage();
            }

        } catch (error) {

            console.error('Chat receiving error:', error);

        } finally {

            pollingInProgress = false;
        }
    }


    // =====================================
    // AUTOMATIC MESSAGE RECEIVING
    // =====================================

    fetchNewMessages();

    setInterval(fetchNewMessages, 3000);

});
</script>


</body>
</html>
