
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
                $stmt = $conn->prepare("
                    INSERT INTO messages
                    (sender_id, receiver_id, message_text)
                    VALUES (?, ?, ?)
                ");

                $stmt->bind_param(
                    "iis",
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

// Fetch all other users
$stmt = $conn->prepare("
    SELECT user_id, first_name, last_name, profile_image
    FROM users
    WHERE user_id != ?
    ORDER BY first_name
");

$stmt->bind_param("i", $currentUserId);
$stmt->execute();

$users = $stmt->get_result();
$stmt->close();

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
            <h3>Select a user</h3>

            <?php if ($users->num_rows === 0): ?>
                <p class="no-data">No other users yet.</p>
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
                                onerror="this.src='https://via.placeholder.com/40?text=U'"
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
                            onerror="this.src='https://via.placeholder.com/40?text=U'"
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
