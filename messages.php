<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Messages';
$baseUrl = '';
$conn = getConnection();

$currentUserId = (int)$_SESSION['user_id'];

$selectedUserId = filter_var(
    $_GET['user'] ?? 0,
    FILTER_VALIDATE_INT
);

if ($selectedUserId === false || $selectedUserId < 0) {
    $selectedUserId = 0;
}

$searchQuery = trim($_GET['search'] ?? '');

$message = '';
$error = '';

// Handle sending messages
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message'])) {

    // CSRF protection
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again.';
    } else {

        $receiverId = filter_var(
            $_POST['receiver_id'] ?? 0,
            FILTER_VALIDATE_INT
        );

        $messageText = trim($_POST['message_text'] ?? '');

        // Validate receiver
        if (
            $receiverId === false ||
            $receiverId <= 0 ||
            $receiverId === $currentUserId
        ) {
            $error = 'Invalid message recipient.';
        } elseif ($messageText === '') {
            $error = 'Message cannot be empty.';
        } elseif (strlen($messageText) > 1000) {
            $error = 'Message must not exceed 1000 characters.';
        } else {

            // Verify receiver exists
            $stmt = $conn->prepare("
                SELECT user_id
                FROM users
                WHERE user_id = ?
            ");

            $stmt->bind_param("i", $receiverId);
            $stmt->execute();

            $receiver = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$receiver) {
                $error = 'Recipient does not exist.';
            } else {

                // Insert message using a prepared statement
                $messageCode = allocateReferenceCode($conn, 'messages');
                $stmt = $conn->prepare("
                    INSERT INTO messages
                    (message_code, sender_id, receiver_id, message_text)
                    VALUES (?, ?, ?, ?)
                ");

                $stmt->bind_param(
                    "siis",
                    $messageCode,
                    $currentUserId,
                    $receiverId,
                    $messageText
                );

                if ($stmt->execute()) {
                    $stmt->close();
                    $conn->close();

                    header("Location: messages.php?user=" . $receiverId);
                    exit();
                } else {
                    $error = 'Failed to send message. Please try again.';
                    $stmt->close();
                }
            }
        }

        // Keep the conversation selected after an error
        if ($receiverId !== false && $receiverId > 0) {
            $selectedUserId = $receiverId;
        }
    }
}

// Fetch Users (Search vs Recent Chats)
if (!empty($searchQuery)) {
    // Search for any user
    $stmt = $conn->prepare("
        SELECT user_id, first_name, last_name, profile_image 
        FROM users 
        WHERE user_id != ? AND (first_name LIKE ? OR last_name LIKE ?)
        ORDER BY first_name ASC LIMIT 20
    ");
    $likeSearch = "%{$searchQuery}%";
    $stmt->bind_param("iss", $currentUserId, $likeSearch, $likeSearch);
    $stmt->execute();
    $users = $stmt->get_result();
    $stmt->close();
} else {
    // By default, only show users you have chatted with
    $stmt = $conn->prepare("
        SELECT DISTINCT u.user_id, u.first_name, u.last_name, u.profile_image
        FROM users u
        JOIN messages m ON (u.user_id = m.sender_id OR u.user_id = m.receiver_id)
        WHERE u.user_id != ? 
        AND (m.sender_id = ? OR m.receiver_id = ?)
        ORDER BY u.first_name ASC
    ");
    $stmt->bind_param("iii", $currentUserId, $currentUserId, $currentUserId);
    $stmt->execute();
    $users = $stmt->get_result();
    $stmt->close();
}

// Fetch selected conversation
$messages = null;
$selectedUser = null;

if ($selectedUserId > 0 && $selectedUserId !== $currentUserId) {

    // Verify selected user exists
    $stmt = $conn->prepare("
        SELECT user_id, first_name, last_name, profile_image, bio, created_at
        FROM users
        WHERE user_id = ?
    ");

    $stmt->bind_param("i", $selectedUserId);
    $stmt->execute();

    $selectedUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($selectedUser) {

        // Mark messages received from this user as read
        $stmt = $conn->prepare("
            UPDATE messages
            SET is_read = 1
            WHERE sender_id = ?
              AND receiver_id = ?
        ");

        $stmt->bind_param(
            "ii",
            $selectedUserId,
            $currentUserId
        );

        $stmt->execute();
        $stmt->close();

        // Fetch conversation between the two users
        $stmt = $conn->prepare("
            SELECT m.*, u.first_name, u.last_name
            FROM messages m
            JOIN users u ON m.sender_id = u.user_id
            WHERE (m.sender_id = ? AND m.receiver_id = ?)
               OR (m.sender_id = ? AND m.receiver_id = ?)
            ORDER BY m.created_at ASC
        ");

        $stmt->bind_param(
            "iiii",
            $currentUserId,
            $selectedUserId,
            $selectedUserId,
            $currentUserId
        );

        $stmt->execute();
        $messages = $stmt->get_result();
        $stmt->close();

    } else {
        // Selected user does not exist
        $selectedUserId = 0;
    }
}

$conn->close();

include 'includes/header.php';
?>

<div class="messages-container">
    <h1>Messages</h1>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <?= sanitize($error) ?>
        </div>
    <?php endif; ?>

    <div class="messages-layout">

        <div class="users-list">
            
            <!-- New Search Bar -->
            <form method="GET" action="messages.php" style="margin-bottom: 20px; position: relative;">
                <input 
                    type="text" 
                    name="search" 
                    placeholder="Search people..." 
                    value="<?= sanitize($searchQuery) ?>"
                    style="width: 100%; padding: 10px 35px 10px 15px; background: var(--dark-bg); border: 1px solid var(--border); color: var(--text-main); border-radius: 20px;"
                >
                <button type="submit" style="position: absolute; right: 10px; top: 10px; background: none; border: none; color: var(--text-muted); cursor: pointer;">
                    <i class="fas fa-search"></i>
                </button>
            </form>

            <h3><?= !empty($searchQuery) ? 'Search Results' : 'Your Chats' ?></h3>

            <?php if ($users->num_rows === 0): ?>
                <p style="color: var(--text-muted); font-size: 0.9rem; text-align: center; margin-top: 20px;">
                    <?= !empty($searchQuery) ? 'No users found.' : 'No chats yet. Use the search bar to find someone!' ?>
                </p>
            <?php else: ?>

                <?php while ($user = $users->fetch_assoc()): ?>

                    <?php
                    $userImage = basename($user['profile_image'] ?? '');
                    ?>

                    <div class="user-item-wrapper <?= $selectedUserId === (int)$user['user_id'] ? 'active' : '' ?>">

                        <a
                            href="messages.php?user=<?= (int)$user['user_id'] ?>"
                            class="user-item-link"
                        >
                            <img
                                src="assets/<?= sanitize($userImage) ?>"
                                class="user-list-avatar"
                                alt="User profile image"
                                onerror="this.onerror=null;this.src='assets/default.png'"
                            >

                            <span>
                                <?= sanitize($user['first_name'] . ' ' . $user['last_name']) ?>
                            </span>
                        </a>

                        <a
                            href="profile.php?id=<?= (int)$user['user_id'] ?>"
                            class="view-profile-link"
                            title="View Profile"
                        >
                            <i class="fas fa-user"></i>
                        </a>

                    </div>

                <?php endwhile; ?>

            <?php endif; ?>
        </div>

        <div class="chat-area">

            <?php if ($selectedUser): ?>

                <?php
                $selectedUserImage = basename(
                    $selectedUser['profile_image'] ?? ''
                );
                ?>

                <div class="chat-header">
                    <h3>
                        <img
                            src="assets/<?= sanitize($selectedUserImage) ?>"
                            class="user-list-avatar"
                            alt="User profile image"
                            onerror="this.onerror=null;this.src='assets/default.png'"
                        >

                        <?= sanitize(
                            $selectedUser['first_name'] . ' ' .
                            $selectedUser['last_name']
                        ) ?>
                    </h3>
                </div>

                <div class="chat-messages">

                    <?php if ($messages && $messages->num_rows > 0): ?>

                        <?php while ($msg = $messages->fetch_assoc()): ?>

                            <div class="message <?= (int)$msg['sender_id'] === $currentUserId ? 'sent' : 'received' ?>">

                                <div class="message-content">

                                    <p><?= sanitize($msg['message_text']) ?></p>

                                    <span class="message-time">
                                        <?= date('g:i A', strtotime($msg['created_at'])) ?>
                                    </span>

                                </div>

                            </div>

                        <?php endwhile; ?>

                    <?php else: ?>

                        <p class="no-messages">
                            No messages yet. Start the conversation!
                        </p>

                    <?php endif; ?>

                </div>

                <form method="POST" class="chat-input-form">

                    <?= csrfField() ?>

                    <input
                        type="hidden"
                        name="receiver_id"
                        value="<?= (int)$selectedUserId ?>"
                    >

                    <input
                        type="text"
                        name="message_text"
                        placeholder="Type your message..."
                        required
                        maxlength="1000"
                        autocomplete="off"
                    >

                    <button type="submit" name="send_message">
                        <i class="fas fa-paper-plane"></i>
                    </button>

                </form>

            <?php else: ?>

                <div class="no-chat-selected">
                    <i class="fas fa-comments"></i>
                    <p>Select a user to start messaging</p>
                </div>

            <?php endif; ?>

        </div>

    </div>
</div>

<?php include 'includes/footer.php'; ?>