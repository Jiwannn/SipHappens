<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'Messages';
$baseUrl = '';
$conn = getConnection();

$currentUserId = $_SESSION['user_id'];
$selectedUserId = intval($_GET['user'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message'])) {
    $receiverId = intval($_POST['receiver_id'] ?? 0);
    $messageText = sanitize($_POST['message_text'] ?? '');

    if ($receiverId > 0 && !empty($messageText) && $receiverId != $currentUserId) {
        $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message_text) VALUES (?, ?, ?)");
        $stmt->bind_param("iis", $currentUserId, $receiverId, $messageText);
        $stmt->execute();
        $stmt->close();
        header("Location: messages.php?user=$receiverId");
        exit();
    }
}

if ($selectedUserId > 0) {
    $stmt = $conn->prepare("UPDATE messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ?");
    $stmt->bind_param("ii", $selectedUserId, $currentUserId);
    $stmt->execute();
    $stmt->close();
}

// Fetch all other users AND their profile images
$users = $conn->query("SELECT user_id, first_name, last_name, profile_image FROM users WHERE user_id != $currentUserId ORDER BY first_name");

$messages = null;
$selectedUser = null;
if ($selectedUserId > 0) {
    $stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $selectedUserId);
    $stmt->execute();
    $selectedUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $stmt = $conn->prepare("
        SELECT m.*, u.first_name, u.last_name
        FROM messages m
        JOIN users u ON m.sender_id = u.user_id
        WHERE (m.sender_id = ? AND m.receiver_id = ?)
           OR (m.sender_id = ? AND m.receiver_id = ?)
        ORDER BY m.created_at ASC
    ");
    $stmt->bind_param("iiii", $currentUserId, $selectedUserId, $selectedUserId, $currentUserId);
    $stmt->execute();
    $messages = $stmt->get_result();
    $stmt->close();
}

$conn->close();
include 'includes/header.php';
?>

<div class="messages-container">
    <h1>Messages</h1>

    <div class="messages-layout">
        <div class="users-list">
            <h3>Select a user</h3>
            <?php if ($users->num_rows === 0): ?>
                <p class="no-data">No other users yet.</p>
            <?php else: ?>
                <?php while ($user = $users->fetch_assoc()): ?>
                <div class="user-item-wrapper <?= $selectedUserId == $user['user_id'] ? 'active' : '' ?>">
                    <a href="messages.php?user=<?= $user['user_id'] ?>" class="user-item-link">
                        <img src="assets/<?= sanitize($user['profile_image']) ?>" class="user-list-avatar" onerror="this.src='https://via.placeholder.com/40?text=U'">
                        <span><?= sanitize($user['first_name'] . ' ' . $user['last_name']) ?></span>
                    </a>
                    <a href="profile.php?id=<?= $user['user_id'] ?>" class="view-profile-link" title="View Profile">
                        <i class="fas fa-user"></i>
                    </a>
                </div>
                <?php endwhile; ?>
            <?php endif; ?>
        </div>

        <div class="chat-area">
            <?php if ($selectedUser): ?>
                <div class="chat-header">
                    <h3>
                        <img src="assets/<?= sanitize($selectedUser['profile_image']) ?>" class="user-list-avatar" onerror="this.src='https://via.placeholder.com/40?text=U'">
                        <?= sanitize($selectedUser['first_name'] . ' ' . $selectedUser['last_name']) ?>
                    </h3>
                </div>

                <div class="chat-messages">
                    <?php if ($messages && $messages->num_rows > 0): ?>
                        <?php while ($msg = $messages->fetch_assoc()): ?>
                        <div class="message <?= $msg['sender_id'] == $currentUserId ? 'sent' : 'received' ?>">
                            <div class="message-content">
                                <p><?= sanitize($msg['message_text']) ?></p>
                                <span class="message-time"><?= date('g:i A', strtotime($msg['created_at'])) ?></span>
                            </div>
                        </div>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <p class="no-messages">No messages yet. Start the conversation!</p>
                    <?php endif; ?>
                </div>

                <form method="POST" class="chat-input-form">
                    <input type="hidden" name="receiver_id" value="<?= $selectedUserId ?>">
                    <input type="text" name="message_text" placeholder="Type your message..." required autocomplete="off">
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