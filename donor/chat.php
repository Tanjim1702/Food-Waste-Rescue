
<?php

// =============================================
// 1. AUTHENTICATION AND DATABASE
// =============================================

require_once __DIR__ . '/../backend/auth.php';
require_role('Donor');

require_once __DIR__ . '/../backend/db.php';

$donorId = (int) $_SESSION['user_id'];


// =============================================
// 2. CSRF TOKEN
// =============================================

if (empty($_SESSION['chat_csrf_token'])) {
    $_SESSION['chat_csrf_token'] = bin2hex(random_bytes(32));
}


// =============================================
// 3. HELPER FUNCTION
// =============================================

function donor_chat_e($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// =============================================
// 4. LOAD DONOR INFORMATION
// =============================================

$stmt = $conn->prepare(
    "SELECT name, profile_picture
     FROM users
     WHERE id = ? AND role = 'Donor'
     LIMIT 1"
);

$stmt->bind_param('i', $donorId);
$stmt->execute();

$donor = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$donor) {
    http_response_code(404);
    exit('Donor account not found.');
}

$donorName = $donor['name'];
$profilePicture = $donor['profile_picture'];


// =============================================
// 5. LOAD CONVERSATIONS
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
              AND m.sender_id = c.receiver_id
              AND m.is_read = 0
        ) AS unread_count

     FROM conversations c

     INNER JOIN users u
        ON u.id = c.receiver_id

     INNER JOIN collection_requests cr
        ON cr.id = c.request_id

     INNER JOIN donations d
        ON d.id = cr.donation_id

     WHERE c.donor_id = ?

     ORDER BY c.updated_at DESC"
);

if (!$stmt) {
    http_response_code(500);
    exit('Unable to load conversations.');
}

$stmt->bind_param('i', $donorId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $conversations[] = $row;
}

$stmt->close();


// =============================================
// 6. SELECT CONVERSATION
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
            ON u.id = c.receiver_id

         INNER JOIN collection_requests cr
            ON cr.id = c.request_id

         INNER JOIN donations d
            ON d.id = cr.donation_id

         WHERE c.id = ?
           AND c.donor_id = ?

         LIMIT 1"
    );

    $stmt->bind_param(
        'ii',
        $selectedConversationId,
        $donorId
    );

    $stmt->execute();

    $selectedConversation =
        $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if ($selectedConversation) {

        $stmt = $conn->prepare(
            "SELECT
                id,
                sender_id,
                message_text,
                is_read,
                created_at
             FROM messages
             WHERE conversation_id = ?
             ORDER BY id ASC"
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

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Messages | Food Waste Rescue</title>

    <link rel="stylesheet" href="../css/donor-dashboard.css">

    <link rel="stylesheet"
          href="../css/donor-chat.css">

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

</head>

<body class="donor-chat-page">

<div class="dashboard-container">

    <!-- =====================================
         SIDEBAR
    ====================================== -->

    <aside class="sidebar">

        <a href="dashboard.php" class="brand">
            <img src="../hero-images/leaf-logo.png"
                 alt="Food Waste Rescue Logo">

            <span class="brand-name">
                Food Waste<br>
                <strong>Rescue</strong>
            </span>
        </a>

        <nav class="sidebar-nav">

            <a href="dashboard.php">
                <i class="bi bi-grid"></i>
                <span>Dashboard</span>
            </a>

            <a href="my-food-posts.php">
                <i class="bi bi-basket"></i>
                <span>My Food Posts</span>
            </a>

            <a href="requests.php">
                <i class="bi bi-clipboard-check"></i>
                <span>Requests</span>
            </a>

            <a href="chat.php" class="active">
                <i class="bi bi-chat-dots"></i>
                <span>Messages</span>
            </a>

            <a href="profile.php">
                <i class="bi bi-person"></i>
                <span>My Profile</span>
            </a>
        </nav>

        <div class="sidebar-bottom">
            <div class="sidebar-note">
                <i class="bi bi-heart-fill"></i>
                <p>
                    Every meal saved is a step
                    towards a world without food waste.
                </p>
            </div>

            <a href="logout.php" class="logout-link">
                <i class="bi bi-box-arrow-right"></i>
                <span>Logout</span>
            </a>
        </div>
    </aside>


    <!-- =====================================
         MAIN CONTENT
    ====================================== -->

    <main class="main-content">

        <!-- HEADER -->

        <header class="top-header">

            <div>
                <h2>Messages</h2>
                <p>Connect with people receiving your donations.</p>
            </div>

            <div class="header-profile">

                <?php if (!empty($profilePicture)): ?>

                    <img
                        src="../<?= donor_chat_e($profilePicture) ?>"
                        alt="Profile picture"
                    >

                <?php else: ?>

                    <div class="chat-avatar">
                        <?= donor_chat_e(strtoupper(substr($donorName, 0, 1))) ?>
                    </div>

                <?php endif; ?>

                <span><?= donor_chat_e($donorName) ?></span>

            </div>

        </header>


        <!-- CHAT CONTENT -->

        <section class="receiver-content">

            <div class="chat-page-heading">
                <h2>Your Conversations</h2>

                <p>
                    Communicate with receivers about your food donations.
                </p>
            </div>


            <div class="chat-layout">

                <!-- =================================
                     CONVERSATION LIST
                ================================== -->

                <div class="chat-list-panel">

                    <div class="chat-list-header">
                        <h3>Conversations</h3>
                        <span><?= count($conversations) ?></span>
                    </div>


                    <div class="chat-conversation-list">

                        <?php if (!empty($conversations)): ?>

                            <?php foreach ($conversations as $conversation): ?>

                                <a
                                    href="chat.php?conversation=<?= (int) $conversation['id'] ?>"
                                    class="chat-conversation-item <?= (
                                        $selectedConversationId == $conversation['id']
                                    ) ? 'active' : '' ?>"
                                >

                                    <div class="chat-avatar">

                                        <?php if (!empty($conversation['other_picture'])): ?>

                                            <img
                                                src="../<?= donor_chat_e($conversation['other_picture']) ?>"
                                                alt="Receiver"
                                            >

                                        <?php else: ?>

                                            <?= donor_chat_e(
                                                strtoupper(substr($conversation['other_name'], 0, 1))
                                            ) ?>

                                        <?php endif; ?>

                                    </div>


                                    <div class="chat-conversation-info">

                                        <h4>
                                            <?= donor_chat_e($conversation['other_name']) ?>
                                        </h4>

                                        <p>
                                            <?= donor_chat_e($conversation['food_name']) ?>
                                        </p>

                                        <small>
                                            <?= !empty($conversation['last_message'])
                                                ? donor_chat_e($conversation['last_message'])
                                                : 'Start a conversation'
                                            ?>
                                        </small>

                                    </div>


                                    <?php if ((int) $conversation['unread_count'] > 0): ?>

                                        <span class="chat-unread-badge">
                                            <?= (int) $conversation['unread_count'] ?>
                                        </span>

                                    <?php endif; ?>

                                </a>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <div class="chat-empty-list">

                                <i class="bi bi-chat-square-text"></i>

                                <h4>No conversations yet</h4>

                                <p>
                                    Conversations will appear here when receivers request your donations.
                                </p>

                            </div>

                        <?php endif; ?>

                    </div>

                </div>


                <!-- =================================
                     CHAT WINDOW
                ================================== -->

                <div class="chat-window">

                    <?php if ($selectedConversation): ?>

                        <!-- CHAT HEADER -->

                        <div class="chat-window-header">

                            <div class="chat-avatar">

                                <?php if (!empty($selectedConversation['other_picture'])): ?>

                                    <img
                                        src="../<?= donor_chat_e($selectedConversation['other_picture']) ?>"
                                        alt="Receiver"
                                    >

                                <?php else: ?>

                                    <?= donor_chat_e(
                                        strtoupper(substr($selectedConversation['other_name'], 0, 1))
                                    ) ?>

                                <?php endif; ?>

                            </div>


                            <div>

                                <h3>
                                    <?= donor_chat_e($selectedConversation['other_name']) ?>
                                </h3>

                                <p>
                                    <i class="bi bi-basket"></i>

                                    <?= donor_chat_e($selectedConversation['food_name']) ?>
                                </p>

                            </div>

                        </div>


                        <!-- MESSAGE AREA -->

                        <div
                            class="chat-messages"
                            id="chatMessages"
                            data-last-message-id="<?= !empty($messages)
                                ? (int) end($messages)['id']
                                : 0 ?>"
                            data-donor-id="<?= $donorId ?>"
                        >

                            <?php if (!empty($messages)): ?>

                                <?php foreach ($messages as $message): ?>

                                    <?php
                                    $isOwnMessage =
                                        (int) $message['sender_id'] === $donorId;
                                    ?>

                                    <div class="chat-message-row <?= $isOwnMessage
                                        ? 'own-message'
                                        : 'other-message'
                                    ?>">

                                        <div class="chat-message-bubble">

                                            <p><?= nl2br(donor_chat_e($message['message_text'])) ?></p>

                                            <small>
                                                <?= date(
                                                    'h:i A',
                                                    strtotime($message['created_at'])
                                                ) ?>
                                            </small>

                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <div class="chat-empty-messages">

                                    <i class="bi bi-chat-heart"></i>

                                    <h3>Start a conversation</h3>

                                    <p>
                                        Send a message to communicate with this receiver.
                                    </p>

                                </div>

                            <?php endif; ?>

                        </div>


                        <!-- MESSAGE COMPOSER -->

                        <form id="messageForm" class="chat-composer">

                            <input
                                type="hidden"
                                name="conversation_id"
                                value="<?= (int) $selectedConversation['id'] ?>"
                            >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= donor_chat_e($_SESSION['chat_csrf_token']) ?>"
                            >

                            <textarea
                                name="message_text"
                                id="messageInput"
                                placeholder="Write your message..."
                                rows="1"
                                maxlength="2000"
                                required
                            ></textarea>

                            <button
                                type="submit"
                                id="sendMessageButton"
                            >
                                <i class="bi bi-send"></i>
                                Send
                            </button>

                        </form>

                        <div id="chatError" role="alert"></div>


                    <?php else: ?>

                        <div class="chat-no-selection">

                            <i class="bi bi-chat-heart"></i>

                            <h3>Welcome to Messages</h3>

                            <p>
                                Select a conversation to start chatting with a receiver.
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </div>

        </section>

    </main>

</div>


<!-- =====================================
     MOBILE SIDEBAR
====================================== -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    const sidebar = document.getElementById('sidebar');

    const menuButton = document.querySelector('.menu-toggle');

    if (menuButton && sidebar) {

        menuButton.addEventListener('click', function () {
            sidebar.classList.toggle('active');
        });

    }

});
</script>


<!-- =====================================
     SEND AND RECEIVE MESSAGES
====================================== -->

<script>
document.addEventListener('DOMContentLoaded', function () {

    const messageForm = document.getElementById('messageForm');
    const messageInput = document.getElementById('messageInput');
    const messagesContainer = document.getElementById('chatMessages');
    const sendButton = document.getElementById('sendMessageButton');
    const errorBox = document.getElementById('chatError');

    if (!messagesContainer || !messageForm) {
        return;
    }

    const conversationId = messageForm.querySelector(
        '[name="conversation_id"]'
    ).value;

    const csrfToken = messageForm.querySelector(
        '[name="csrf_token"]'
    ).value;

    let lastMessageId = parseInt(
        messagesContainer.dataset.lastMessageId || '0',
        10
    );

    let pollingInProgress = false;


    // FORMAT MESSAGE TIME

    function formatMessageTime(dateString) {

        const date = new Date(dateString.replace(' ', 'T'));

        if (isNaN(date.getTime())) {
            return '';
        }

        return date.toLocaleTimeString([], {
            hour: '2-digit',
            minute: '2-digit'
        });

    }


    // DISPLAY MESSAGE

    function displayMessage(message) {

        const messageRow = document.createElement('div');

        const isOwnMessage =
            Number(message.sender_id) ===
            Number(messagesContainer.dataset.donorId);

        messageRow.className = isOwnMessage
            ? 'chat-message-row own-message'
            : 'chat-message-row other-message';

        const bubble = document.createElement('div');

        bubble.className = 'chat-message-bubble';

        const text = document.createElement('p');

        text.textContent = message.message_text;

        const time = document.createElement('small');

        time.textContent = formatMessageTime(message.created_at);

        bubble.appendChild(text);
        bubble.appendChild(time);

        messageRow.appendChild(bubble);

        messagesContainer.appendChild(messageRow);

    }


    // SCROLL TO LATEST MESSAGE

    function scrollToLatestMessage() {

        messagesContainer.scrollTop =
            messagesContainer.scrollHeight;

    }

    scrollToLatestMessage();


    // SEND MESSAGE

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
            messageInput.focus();

        }

    });


    // FETCH NEW MESSAGES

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


    fetchNewMessages();

    setInterval(fetchNewMessages, 3000);

});
</script>

</body>
</html>
