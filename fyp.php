<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'For You Page';
$baseUrl = '';
$conn = getConnection();

$message = $_SESSION['fyp_message'] ?? '';
$error = $_SESSION['fyp_error'] ?? '';
unset($_SESSION['fyp_message'], $_SESSION['fyp_error']);

// 1. Handle New Post Upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_post'])) {
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission.';
    } else {
        $caption = trim($_POST['caption'] ?? '');
        $imageName = null;
        $uploadPath = null;

        $hasImage = isset($_FILES['post_image']) &&
                    $_FILES['post_image']['error'] !== UPLOAD_ERR_NO_FILE;

        // A post must contain text, an image, or both.
        if ($caption === '' && !$hasImage) {
            $error = 'Please write something or select an image.';
        }

        // Handle optional image upload.
        if ($error === '' && $hasImage) {
            if ($_FILES['post_image']['error'] !== UPLOAD_ERR_OK) {
                $error = 'There was a problem uploading the image.';
            } else {
                $fileType = detectImageMimeType($_FILES['post_image']['tmp_name']);

                $allowed = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/gif' => 'gif'
                ];

                if (!isset($allowed[$fileType])) {
                    $error = 'Invalid file type. Only JPG, PNG, and GIF are allowed.';
                } elseif ($_FILES['post_image']['size'] > 5 * 1024 * 1024) {
                    $error = 'Image must not exceed 5 MB.';
                } elseif (getimagesize($_FILES['post_image']['tmp_name']) === false) {
                    $error = 'The uploaded file is not a valid image.';
                } else {
                    $ext = $allowed[$fileType];

                    $imageName = 'post_' . $_SESSION['user_id'] . '_' .
                                 bin2hex(random_bytes(8)) . '.' . $ext;

                    $uploadPath = __DIR__ . '/assets/' . $imageName;

                    if (!move_uploaded_file(
                        $_FILES['post_image']['tmp_name'],
                        $uploadPath
                    )) {
                        $error = 'Failed to upload image.';
                        $imageName = null;
                    }
                }
            }
        }

        // Save the post if validation passed.
        if ($error === '') {
            $postCode = allocateReferenceCode($conn, 'posts');
            $stmt = $conn->prepare(
                "INSERT INTO posts (post_code, user_id, image_url, caption)
                 VALUES (?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "siss",
                $postCode,
                $_SESSION['user_id'],
                $imageName,
                $caption
            );

            if ($stmt->execute()) {
                $_SESSION['fyp_message'] = 'Post created successfully!';
            } else {
                // Remove the uploaded image if the database insert fails.
                if ($imageName !== null &&
                    $uploadPath !== null &&
                    file_exists($uploadPath)) {
                    unlink($uploadPath);
                }

                $error = 'Failed to create post.';
            }

            $stmt->close();
        }
    }

    if ($error !== '') {
        $_SESSION['fyp_error'] = $error;
    }

    $conn->close();
    header('Location: fyp.php');
    exit();
}

function emitFypJson(mysqli $conn, array $payload, int $statusCode = 200): void {
    $conn->close();
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload);
    exit();
}

$isAjax = isAjaxRequest();
$currentUserId = (int)$_SESSION['user_id'];

// Mark clicked FYP notification (or all notifications) as read before rendering header bell
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['read_fyp_notif'])) {
    if ($_GET['read_fyp_notif'] === 'all') {
        markAllUserNotificationsAsRead($currentUserId);
    } else {
        $fypNotifId = filter_var($_GET['read_fyp_notif'], FILTER_VALIDATE_INT);
        if ($fypNotifId && $fypNotifId > 0) {
            markFypNotificationsAsRead($currentUserId, (int)$fypNotifId);
        }
    }
}

$highlightPostId = filter_var($_GET['highlight_post'] ?? 0, FILTER_VALIDATE_INT);
$highlightCommentId = filter_var($_GET['highlight_comment'] ?? 0, FILTER_VALIDATE_INT);

// 2. Handle Post Likes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['react'])) {
    if (!verifyCsrfToken()) {
        if ($isAjax) {
            emitFypJson($conn, ['status' => 'error', 'message' => 'Invalid security token. Please refresh the page.'], 403);
        }
        header('Location: fyp.php');
        exit();
    }

    $postId = filter_var($_POST['post_id'] ?? 0, FILTER_VALIDATE_INT);
    $liked = false;
    $reactionCount = 0;

    if ($postId && $postId > 0) {
        $postCheck = $conn->prepare("SELECT user_id FROM posts WHERE post_id = ?");
        $postCheck->bind_param("i", $postId);
        $postCheck->execute();
        $postRow = $postCheck->get_result()->fetch_assoc();
        $postCheck->close();

        if (!$postRow) {
            if ($isAjax) {
                emitFypJson($conn, ['status' => 'error', 'message' => 'Post not found.'], 404);
            }
            header('Location: fyp.php');
            exit();
        }
        $postOwnerId = (int)$postRow['user_id'];

        $check = $conn->prepare("SELECT reaction_id FROM post_reactions WHERE post_id = ? AND user_id = ?");
        $check->bind_param("ii", $postId, $currentUserId);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $del = $conn->prepare("DELETE FROM post_reactions WHERE post_id = ? AND user_id = ?");
            $del->bind_param("ii", $postId, $currentUserId);
            $del->execute();
            $del->close();
            $liked = false;
        } else {
            $reactCode = allocateReferenceCode($conn, 'post_reactions');
            $ins = $conn->prepare("INSERT INTO post_reactions (post_reaction_code, post_id, user_id, reaction_type) VALUES (?, ?, ?, 'heart')");
            $ins->bind_param("sii", $reactCode, $postId, $currentUserId);
            $ins->execute();
            $ins->close();
            $liked = true;
            createFypNotification($conn, $postOwnerId, $currentUserId, (int)$postId, null, 'post_like');
        }

        $cnt = $conn->prepare("SELECT COUNT(*) AS n FROM post_reactions WHERE post_id = ?");
        $cnt->bind_param("i", $postId);
        $cnt->execute();
        $reactionCount = (int)$cnt->get_result()->fetch_assoc()['n'];
        $cnt->close();
    } elseif ($isAjax) {
        emitFypJson($conn, ['status' => 'error', 'message' => 'Invalid post.'], 400);
    }

    if ($isAjax) {
        emitFypJson($conn, [
            'status' => 'success',
            'post_id' => (int)$postId,
            'liked' => $liked,
            'reaction_count' => $reactionCount
        ]);
    }

    header('Location: fyp.php');
    exit();
}

// 3. Handle New Comment / Reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_comment'])) {
    if (!verifyCsrfToken()) {
        if ($isAjax) {
            emitFypJson($conn, ['status' => 'error', 'message' => 'Invalid security token. Please refresh the page.'], 403);
        }
        header('Location: fyp.php');
        exit();
    }

    $postId = filter_var($_POST['post_id'] ?? 0, FILTER_VALIDATE_INT);
    $parentId = !empty($_POST['parent_id']) ? filter_var($_POST['parent_id'], FILTER_VALIDATE_INT) : null;
    $commentText = trim($_POST['comment_text'] ?? '');

    if (!$postId || $postId <= 0 || $commentText === '') {
        if ($isAjax) {
            emitFypJson($conn, ['status' => 'error', 'message' => 'Please enter a comment before submitting.'], 400);
        }
        header('Location: fyp.php');
        exit();
    }

    $textLen = function_exists('mb_strlen') ? mb_strlen($commentText, 'UTF-8') : strlen($commentText);
    if ($textLen > 300) {
        $commentText = function_exists('mb_substr') ? mb_substr($commentText, 0, 300, 'UTF-8') : substr($commentText, 0, 300);
    }

    $postCheck = $conn->prepare("SELECT user_id FROM posts WHERE post_id = ?");
    $postCheck->bind_param("i", $postId);
    $postCheck->execute();
    $postRow = $postCheck->get_result()->fetch_assoc();
    $postCheck->close();

    if (!$postRow) {
        if ($isAjax) {
            emitFypJson($conn, ['status' => 'error', 'message' => 'Post not found.'], 404);
        }
        header('Location: fyp.php');
        exit();
    }
    $postOwnerId = (int)$postRow['user_id'];
    $parentCommentOwnerId = 0;

    if ($parentId !== null) {
        if (!$parentId || $parentId <= 0) {
            $parentId = null;
        } else {
            $parentCheck = $conn->prepare("SELECT user_id FROM post_comments WHERE comment_id = ? AND post_id = ?");
            $parentCheck->bind_param("ii", $parentId, $postId);
            $parentCheck->execute();
            $parentRow = $parentCheck->get_result()->fetch_assoc();
            $parentCheck->close();
            if (!$parentRow) {
                if ($isAjax) {
                    emitFypJson($conn, ['status' => 'error', 'message' => 'Parent comment not found.'], 404);
                }
                header('Location: fyp.php');
                exit();
            }
            $parentCommentOwnerId = (int)$parentRow['user_id'];
        }
    }

    $commentCode = allocateReferenceCode($conn, 'post_comments');
    $stmt = $conn->prepare("INSERT INTO post_comments (comment_code, post_id, parent_id, user_id, comment_text) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("siiis", $commentCode, $postId, $parentId, $currentUserId, $commentText);
    $stmt->execute();
    $newCommentId = (int)$stmt->insert_id;
    $stmt->close();

    $userStmt = $conn->prepare("SELECT first_name, last_name, profile_image FROM users WHERE user_id = ?");
    $userStmt->bind_param("i", $currentUserId);
    $userStmt->execute();
    $authorRow = $userStmt->get_result()->fetch_assoc() ?: ['first_name' => 'User', 'last_name' => '', 'profile_image' => ''];
    $userStmt->close();
    $actorName = trim($authorRow['first_name'] . ' ' . $authorRow['last_name']);

    if ($parentId !== null) {
        createFypNotification($conn, $parentCommentOwnerId, $currentUserId, (int)$postId, $newCommentId, 'comment_reply', $actorName);
        if ($postOwnerId !== $parentCommentOwnerId) {
            createFypNotification($conn, $postOwnerId, $currentUserId, (int)$postId, $newCommentId, 'post_comment', $actorName);
        }
    } else {
        createFypNotification($conn, $postOwnerId, $currentUserId, (int)$postId, $newCommentId, 'post_comment', $actorName);
    }

    if ($isAjax) {
        $cntStmt = $conn->prepare("SELECT COUNT(*) AS n FROM post_comments WHERE post_id = ?");
        $cntStmt->bind_param("i", $postId);
        $cntStmt->execute();
        $commentCount = (int)$cntStmt->get_result()->fetch_assoc()['n'];
        $cntStmt->close();

        emitFypJson($conn, [
            'status' => 'success',
            'post_id' => (int)$postId,
            'parent_id' => $parentId ? (int)$parentId : null,
            'comment_id' => $newCommentId,
            'comment_count' => $commentCount,
            'author_name' => $actorName,
            'author_first_name' => (string)$authorRow['first_name'],
            'user_id' => $currentUserId,
            'avatar_url' => getUserAvatar($authorRow['profile_image'] ?? ''),
            'comment_text' => $commentText,
            'csrf_token' => csrfToken()
        ]);
    }

    header('Location: fyp.php');
    exit();
}

// 4. Handle Comment Likes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['react_comment'])) {
    if (!verifyCsrfToken()) {
        if ($isAjax) {
            emitFypJson($conn, ['status' => 'error', 'message' => 'Invalid security token. Please refresh the page.'], 403);
        }
        header('Location: fyp.php');
        exit();
    }

    $commentId = filter_var($_POST['comment_id'] ?? 0, FILTER_VALIDATE_INT);
    $liked = false;
    $commentLikes = 0;

    if ($commentId && $commentId > 0) {
        $commentCheck = $conn->prepare("SELECT comment_id FROM post_comments WHERE comment_id = ?");
        $commentCheck->bind_param("i", $commentId);
        $commentCheck->execute();
        $commentExists = $commentCheck->get_result()->num_rows > 0;
        $commentCheck->close();

        if (!$commentExists) {
            if ($isAjax) {
                emitFypJson($conn, ['status' => 'error', 'message' => 'Comment not found.'], 404);
            }
            header('Location: fyp.php');
            exit();
        }

        $check = $conn->prepare("SELECT reaction_id FROM comment_reactions WHERE comment_id = ? AND user_id = ?");
        $check->bind_param("ii", $commentId, $currentUserId);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $del = $conn->prepare("DELETE FROM comment_reactions WHERE comment_id = ? AND user_id = ?");
            $del->bind_param("ii", $commentId, $currentUserId);
            $del->execute();
            $del->close();
            $liked = false;
        } else {
            $commentReactCode = allocateReferenceCode($conn, 'comment_reactions');
            $ins = $conn->prepare("INSERT INTO comment_reactions (comment_reaction_code, comment_id, user_id) VALUES (?, ?, ?)");
            $ins->bind_param("sii", $commentReactCode, $commentId, $currentUserId);
            $ins->execute();
            $ins->close();
            $liked = true;
        }

        $cnt = $conn->prepare("SELECT COUNT(*) AS n FROM comment_reactions WHERE comment_id = ?");
        $cnt->bind_param("i", $commentId);
        $cnt->execute();
        $commentLikes = (int)$cnt->get_result()->fetch_assoc()['n'];
        $cnt->close();
    } elseif ($isAjax) {
        emitFypJson($conn, ['status' => 'error', 'message' => 'Invalid comment.'], 400);
    }

    if ($isAjax) {
        emitFypJson($conn, [
            'status' => 'success',
            'comment_id' => (int)$commentId,
            'liked' => $liked,
            'comment_likes' => $commentLikes
        ]);
    }

    header('Location: fyp.php');
    exit();
}

// 5. Fetch Posts
$postsStmt = $conn->prepare("
    SELECT p.*, u.first_name, u.last_name, u.profile_image,
           (
               SELECT COUNT(*)
               FROM post_reactions r
               WHERE r.post_id = p.post_id
           ) AS reaction_count,
           (
               SELECT COUNT(*)
               FROM post_reactions r
               WHERE r.post_id = p.post_id
               AND r.user_id = ?
           ) AS user_reacted,
           (
               SELECT COUNT(*)
               FROM post_comments pc
               WHERE pc.post_id = p.post_id
           ) AS comment_count
    FROM posts p
    JOIN users u ON p.user_id = u.user_id
    ORDER BY p.created_at DESC
");
$postsStmt->bind_param("i", $currentUserId);
$postsStmt->execute();
$postsQuery = $postsStmt->get_result();

include 'includes/header.php';
?>

<style>
    .fb-feed-container {
        max-width: 680px;
        margin: 40px auto;
        padding: 0 15px;
    }

    .fb-composer {
        background: var(--card-bg);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 15px;
        margin-bottom: 25px;
        cursor: pointer;
        transition: background 0.2s;
    }

    .fb-composer:hover {
        background: #252525;
    }

    .fb-composer-top {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 15px;
    }

    .fb-composer-top img {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        object-fit: cover;
    }

    .fb-composer-fake-input {
        background: var(--dark-bg);
        border: 1px solid var(--border);
        border-radius: 20px;
        padding: 10px 15px;
        color: var(--text-muted);
        flex: 1;
        font-size: 0.95rem;
    }

    /* Fixed composer bottom layout */
    .fb-composer-bottom {
        display: flex;
        justify-content: center;
        align-items: center;
        border-top: 1px solid var(--border);
        padding-top: 15px;
        flex-wrap: wrap;
        gap: 8px;
        overflow-wrap: anywhere;
    }

    .fb-composer-bottom span {
        color: var(--text-muted);
        font-size: 0.9rem;
        font-weight: 500;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        max-width: 100%;
        text-align: center;
    }

    .fb-composer-bottom i {
        color: var(--success);
        font-size: 1.2rem;
        flex-shrink: 0;
    }

    .fb-modal {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.8);
        z-index: 9999;
        justify-content: center;
        align-items: flex-start;
        padding-top: 50px;
    }

    .fb-modal.active {
        display: flex;
    }

    .fb-modal-content {
        background: var(--card-bg);
        width: 100%;
        max-width: 500px;
        border-radius: 8px;
        padding: 20px;
        border: 1px solid var(--border);
    }

    .fb-modal-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid var(--border);
        padding-bottom: 15px;
        margin-bottom: 15px;
    }

    .fb-modal-header h3 {
        color: var(--text-main);
        margin: 0;
    }

    .fb-close {
        background: none;
        border: none;
        color: var(--text-muted);
        font-size: 1.5rem;
        cursor: pointer;
    }

    .fb-post {
        background: var(--card-bg);
        border: 1px solid var(--border);
        border-radius: 8px;
        margin-bottom: 25px;
        overflow: hidden;
    }

    .fb-post-header {
        padding: 15px;
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .fb-post-header img {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        object-fit: cover;
    }

    .fb-post-header strong {
        color: var(--text-main);
        font-size: 1rem;
        display: block;
    }

    .fb-post-header small {
        color: var(--text-muted);
        font-size: 0.8rem;
    }

    .fb-post-image {
        background: #000;
        max-height: 600px;
        display: flex;
        justify-content: center;
        align-items: center;
    }

    .fb-post-image img {
        max-width: 100%;
        max-height: 600px;
        object-fit: contain;
    }

    .fb-post-caption {
        padding: 15px;
        color: var(--text-main);
        font-size: 0.95rem;
        overflow-wrap: anywhere;
    }

    .fb-post-actions {
        display: flex;
        justify-content: space-between;
        padding: 10px 15px;
        border-top: 1px solid var(--border);
        border-bottom: 1px solid var(--border);
    }

    .fb-react-btn {
        background: none;
        border: none;
        cursor: pointer;
        font-size: 1rem;
        display: flex;
        align-items: center;
        gap: 8px;
        color: var(--text-muted);
        transition: color 0.2s;
    }

    .fb-react-btn:hover {
        color: var(--error);
    }

    .fb-react-btn.liked {
        color: var(--error);
        font-weight: 600;
    }

    /* Comments */
    .fb-comments-section {
        padding: 15px;
        background: var(--dark-bg);
    }

    .fb-comment-list {
        margin-bottom: 15px;
    }

    .fb-comment {
        display: flex;
        gap: 10px;
        margin-bottom: 12px;
    }

    .fb-comment img {
        width: 32px;
        height: 32px;
        border-radius: 50%;
        object-fit: cover;
    }

    /* Comment Bubble */
    .fb-comment-bubble {
        background: var(--card-bg);
        padding: 8px 12px;
        border-radius: 12px;
        flex: 1;
        display: inline-block;
        max-width: 85%;
    }

    .fb-comment-bubble strong {
        color: var(--text-main);
        font-size: 0.85rem;
        display: block;
        margin-bottom: 2px;
    }

    .fb-comment-bubble p {
        color: var(--text-main);
        font-size: 0.9rem;
        margin: 0;
        overflow-wrap: anywhere;
    }

    /* Comment Actions */
    .fb-comment-actions {
        display: flex;
        gap: 15px;
        margin-top: 5px;
        margin-left: 45px;
        font-size: 0.75rem;
        color: var(--text-muted);
    }

    .fb-comment-actions form {
        display: inline;
        margin: 0;
    }

    .fb-comment-actions button {
        background: none;
        border: none;
        padding: 0;
        color: inherit;
        cursor: pointer;
        font-weight: 600;
        font-family: inherit;
    }

    .fb-comment-actions button:hover {
        text-decoration: underline;
    }

    .fb-comment-actions button.liked {
        color: var(--primary);
    }

    /* Replies */
    .fb-replies {
        margin-left: 42px;
        margin-top: 10px;
    }

    .fb-comment-form {
        display: flex;
        gap: 10px;
        align-items: center;
        margin-top: 10px;
    }

    .fb-comment-form img {
        width: 32px;
        height: 32px;
        border-radius: 50%;
        object-fit: cover;
    }

    .fb-comment-form input {
        flex: 1;
        min-width: 0;
        padding: 10px 15px;
        border-radius: 20px;
        border: 1px solid var(--border);
        background: var(--card-bg);
        color: var(--text-main);
        font-size: 0.9rem;
    }

    .fb-comment-form input:focus {
        outline: none;
        border-color: var(--primary);
    }

    .fb-comment-form button {
        background: var(--primary);
        color: #fff;
        border: none;
        border-radius: 50%;
        width: 35px;
        height: 35px;
        cursor: pointer;
        flex-shrink: 0;
    }

    .fyp-comment-filter-bar {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-bottom: 12px;
        flex-wrap: wrap;
    }

    .fyp-comment-filter-label {
        font-size: 0.78rem;
        color: var(--text-muted);
        margin-right: 4px;
    }

    .fyp-comment-filter-btn {
        background: var(--card-bg);
        color: var(--text-muted);
        border: 1px solid var(--border);
        border-radius: 14px;
        padding: 3px 11px;
        font-size: 0.78rem;
        cursor: pointer;
        transition: all 0.2s;
        font-family: inherit;
    }

    .fyp-comment-filter-btn:hover {
        border-color: var(--primary);
        color: var(--text-main);
    }

    .fyp-comment-filter-btn.active {
        background: var(--primary);
        border-color: var(--primary);
        color: #fff;
        font-weight: 600;
    }

    .fb-comment-context-muted {
        opacity: 0.58;
    }

    .fyp-comment-filter-empty {
        display: none;
        font-size: 0.85rem;
        color: var(--text-muted);
        font-style: italic;
        margin: 6px 0 12px 0;
    }
</style>

<div class="fb-feed-container">

    <?php if ($message): ?>
        <div class="alert alert-success">
            <?= sanitize($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <?= sanitize($error) ?>
        </div>
    <?php endif; ?>

    <!-- Composer -->
    <div class="fb-composer" id="openComposer">
        <div class="fb-composer-top">
            <img
                src="assets/<?= sanitize($currentUser['profile_image']) ?>"
                onerror="this.onerror=null;this.src='assets/default.png'"
                alt="Your profile picture"
            >

            <div class="fb-composer-fake-input">
                What's on your mind, <?= sanitize($currentUser['first_name']) ?>?
            </div>
        </div>

        <div class="fb-composer-bottom">
            <span>
                <i class="fas fa-images"></i>
                Photo/Image (optional)
            </span>
        </div>
    </div>

    <!-- Create Post Modal -->
    <div class="fb-modal" id="composerModal">
        <div class="fb-modal-content">
            <div class="fb-modal-header">
                <h3>Create Post</h3>
                <button
                    type="button"
                    class="fb-close"
                    id="closeComposer"
                    aria-label="Close"
                >&times;</button>
            </div>

            <form method="POST" enctype="multipart/form-data" class="auth-form">
                <?= csrfField() ?>

                <div class="form-group" style="margin-bottom: 15px;">
                    <textarea
                        name="caption"
                        placeholder="What's on your mind?"
                        rows="3"
                        maxlength="500"
                        style="width: 100%; padding: 10px; background: var(--dark-bg); border: 1px solid var(--border); color: var(--text-main); border-radius: 4px; resize: vertical;"
                    ></textarea>
                </div>

                <div class="form-group" style="margin-bottom: 15px;">
                    <label
                        for="post_image"
                        style="display: block; margin-bottom: 8px; color: var(--text-muted);"
                    >
                        Add an image
                    </label>

                    <input
                        type="file"
                        id="post_image"
                        name="post_image"
                        accept="image/jpeg,image/png,image/gif"
                        style="width: 100%; padding: 10px; background: var(--dark-bg); border: 1px solid var(--border); color: var(--text-main);"
                    >
                </div>

                <button
                    type="submit"
                    name="create_post"
                    class="btn-primary"
                    style="width: 100%;"
                >
                    Post to FYP
                </button>
            </form>
        </div>
    </div>

    <!-- Feed -->
    <div class="feed" data-current-user-id="<?= $currentUserId ?>" data-highlight-comment-id="<?= (int)$highlightCommentId ?>">
        <?php if ($postsQuery->num_rows === 0): ?>
            <p style="text-align: center; color: var(--text-muted);">
                No posts yet. Be the first to share!
            </p>
        <?php else: ?>

            <?php while ($post = $postsQuery->fetch_assoc()): ?>
                <div class="fb-post" id="post-<?= (int)$post['post_id'] ?>" data-post-id="<?= (int)$post['post_id'] ?>"<?= ($highlightPostId && $highlightPostId === (int)$post['post_id']) ? ' style="border-color: var(--primary); box-shadow: 0 0 0 1px var(--primary);"' : '' ?>>

                    <!-- Post Header -->
                    <div class="fb-post-header">
                        <img
                            src="assets/<?= sanitize($post['profile_image']) ?>"
                            onerror="this.onerror=null;this.src='assets/default.png'"
                            alt="Profile picture"
                        >

                        <div>
                            <strong>
                                <a
                                    href="profile.php?id=<?= (int)$post['user_id'] ?>"
                                    style="color: var(--text-main);"
                                >
                                    <?= sanitize($post['first_name'] . ' ' . $post['last_name']) ?>
                                </a>
                            </strong>

                            <small>
                                <?= date('M d, g:ia', strtotime($post['created_at'])) ?>
                            </small>
                        </div>
                    </div>

                    <!-- Caption -->
                    <?php if (!empty($post['caption'])): ?>
                        <div class="fb-post-caption">
                            <?= nl2br(sanitize($post['caption'])) ?>
                        </div>
                    <?php endif; ?>

                    <!-- Image: only display if the post has one -->
                    <?php if (!empty($post['image_url'])): ?>
                        <div class="fb-post-image">
                            <img
                                src="assets/<?= sanitize($post['image_url']) ?>"
                                alt="Post image"
                            >
                        </div>
                    <?php endif; ?>

                    <!-- Post Likes & Comment Count -->
                    <div class="fb-post-actions" style="align-items: center;">
                        <form method="POST" class="fyp-react-form" style="margin: 0;">
                            <?= csrfField() ?>

                            <input
                                type="hidden"
                                name="post_id"
                                value="<?= (int)$post['post_id'] ?>"
                            >

                            <button
                                type="submit"
                                name="react"
                                class="fb-react-btn <?= $post['user_reacted'] ? 'liked' : '' ?>"
                            >
                                <i class="<?= $post['user_reacted'] ? 'fas' : 'far' ?> fa-heart"></i>
                                <span class="react-count-text"><?= (int)$post['reaction_count'] ?> Likes</span>
                            </button>
                        </form>
                        <span class="fb-comment-count" style="color: var(--text-muted); font-size: 0.92rem; display: flex; align-items: center; gap: 6px;">
                            <i class="far fa-comment"></i>
                            <span class="comment-count-text"><?= (int)$post['comment_count'] ?> Comments</span>
                        </span>
                    </div>

                    <!-- Comments Section -->
                    <div class="fb-comments-section">
                        <?php
                        $postId = (int)$post['post_id'];

                        // Fetch top-level comments.
                        $commentStmt = $conn->prepare("
                            SELECT c.*, u.first_name, u.last_name, u.profile_image,
                            (
                                SELECT COUNT(*)
                                FROM comment_reactions cr
                                WHERE cr.comment_id = c.comment_id
                            ) AS comment_likes,
                            (
                                SELECT COUNT(*)
                                FROM comment_reactions cr
                                WHERE cr.comment_id = c.comment_id
                                AND cr.user_id = ?
                            ) AS user_liked
                            FROM post_comments c
                            JOIN users u ON c.user_id = u.user_id
                            WHERE c.post_id = ?
                            AND c.parent_id IS NULL
                            ORDER BY c.created_at ASC
                        ");

                        $commentStmt->bind_param("ii", $currentUserId, $postId);
                        $commentStmt->execute();

                        $comments = $commentStmt->get_result();
                        ?>

                        <div class="fyp-comment-filter-bar" role="group" aria-label="Filter comments" data-active-filter="all">
                            <span class="fyp-comment-filter-label">Show:</span>
                            <button type="button" class="fyp-comment-filter-btn active" data-filter="all">All</button>
                            <button type="button" class="fyp-comment-filter-btn" data-filter="mine">Mine</button>
                            <button type="button" class="fyp-comment-filter-btn" data-filter="others">Others</button>
                        </div>
                        <p class="fyp-comment-filter-empty"></p>

                        <?php if ($comments->num_rows > 0): ?>
                            <div class="fb-comment-list">

                                <?php while ($c = $comments->fetch_assoc()): ?>
                                    <div class="fb-comment-thread" id="comment-<?= (int)$c['comment_id'] ?>" data-comment-id="<?= (int)$c['comment_id'] ?>" data-author-id="<?= (int)$c['user_id'] ?>"<?= ($highlightCommentId && $highlightCommentId === (int)$c['comment_id']) ? ' style="border-left: 3px solid var(--primary); padding-left: 8px;"' : '' ?>>

                                    <!-- Main Comment -->
                                    <div class="fb-comment" data-author-id="<?= (int)$c['user_id'] ?>">
                                        <img
                                            src="assets/<?= sanitize($c['profile_image']) ?>"
                                            onerror="this.onerror=null;this.src='assets/default.png'"
                                            alt="Commenter's profile picture"
                                        >

                                        <div class="fb-comment-bubble">
                                            <strong>
                                                <?= sanitize($c['first_name'] . ' ' . $c['last_name']) ?>
                                            </strong>

                                            <p>
                                                <?= sanitize($c['comment_text']) ?>
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Comment Actions -->
                                    <div class="fb-comment-actions">
                                        <form method="POST" class="fyp-comment-react-form">
                                            <?= csrfField() ?>

                                            <input
                                                type="hidden"
                                                name="comment_id"
                                                value="<?= (int)$c['comment_id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                name="react_comment"
                                                class="<?= $c['user_liked'] ? 'liked' : '' ?>"
                                            >
                                                <?= $c['user_liked'] ? 'Liked' : 'Like' ?>
                                                (<?= (int)$c['comment_likes'] ?>)
                                            </button>
                                        </form>

                                        <button
                                            type="button"
                                            onclick="showReplyForm(<?= (int)$c['comment_id'] ?>)"
                                        >
                                            Reply
                                        </button>
                                    </div>

                                    <!-- Reply Form -->
                                    <div
                                        class="fb-comment-form"
                                        id="reply-form-<?= (int)$c['comment_id'] ?>"
                                        style="display: none; margin-left: 42px; margin-top: 5px;"
                                    >
                                        <form
                                            method="POST"
                                            class="fyp-comment-submit-form"
                                            style="display: flex; width: 100%; gap: 10px;"
                                        >
                                            <?= csrfField() ?>

                                            <input
                                                type="hidden"
                                                name="post_id"
                                                value="<?= $postId ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="parent_id"
                                                value="<?= (int)$c['comment_id'] ?>"
                                            >

                                            <input
                                                type="text"
                                                name="comment_text"
                                                placeholder="Reply to <?= sanitize($c['first_name']) ?>..."
                                                required
                                                maxlength="300"
                                            >

                                            <button type="submit" name="add_comment">
                                                <i class="fas fa-paper-plane"></i>
                                            </button>
                                        </form>
                                    </div>

                                    <!-- Fetch Replies -->
                                    <?php
                                    $parentId = (int)$c['comment_id'];

                                    $replyStmt = $conn->prepare("
                                        SELECT r.*, u.first_name, u.last_name, u.profile_image
                                        FROM post_comments r
                                        JOIN users u ON r.user_id = u.user_id
                                        WHERE r.parent_id = ?
                                        ORDER BY r.created_at ASC
                                    ");

                                    $replyStmt->bind_param("i", $parentId);
                                    $replyStmt->execute();

                                    $replies = $replyStmt->get_result();
                                    ?>

                                    <?php if ($replies->num_rows > 0): ?>
                                        <div class="fb-replies">

                                            <?php while ($r = $replies->fetch_assoc()): ?>
                                                <div class="fb-comment" id="comment-<?= (int)$r['comment_id'] ?>" data-author-id="<?= (int)$r['user_id'] ?>" style="margin-top: 8px;<?= ($highlightCommentId && $highlightCommentId === (int)$r['comment_id']) ? ' border-left: 3px solid var(--primary); padding-left: 8px;' : '' ?>">
                                                    <img
                                                        src="assets/<?= sanitize($r['profile_image']) ?>"
                                                        onerror="this.onerror=null;this.src='assets/default.png'"
                                                        alt="Reply profile picture"
                                                    >

                                                    <div class="fb-comment-bubble" style="background: #252525;">
                                                        <strong>
                                                            <?= sanitize($r['first_name'] . ' ' . $r['last_name']) ?>
                                                        </strong>

                                                        <p>
                                                            <?= sanitize($r['comment_text']) ?>
                                                        </p>
                                                    </div>
                                                </div>
                                            <?php endwhile; ?>

                                        </div>
                                    <?php endif; ?>

                                    <?php $replyStmt->close(); ?>
                                    </div>

                                <?php endwhile; ?>

                            </div>
                        <?php endif; ?>

                        <?php $commentStmt->close(); ?>

                        <!-- Main Comment Input -->
                        <form method="POST" class="fb-comment-form fyp-comment-submit-form">
                            <?= csrfField() ?>

                            <input
                                type="hidden"
                                name="post_id"
                                value="<?= $postId ?>"
                            >

                            <img
                                src="assets/<?= sanitize($currentUser['profile_image']) ?>"
                                onerror="this.onerror=null;this.src='assets/default.png'"
                                alt="Your profile picture"
                            >

                            <input
                                type="text"
                                name="comment_text"
                                placeholder="Write a comment..."
                                required
                                maxlength="300"
                            >

                            <button type="submit" name="add_comment">
                                <i class="fas fa-paper-plane"></i>
                            </button>
                        </form>

                    </div>
                </div>
            <?php endwhile; ?>

        <?php endif; ?>
    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('composerModal');
    const openBtn = document.getElementById('openComposer');
    const closeBtn = document.getElementById('closeComposer');

    if (openBtn && modal) {
        openBtn.addEventListener('click', function() {
            modal.classList.add('active');
        });
    }

    if (closeBtn && modal) {
        closeBtn.addEventListener('click', function() {
            modal.classList.remove('active');
        });
    }

    window.addEventListener('click', function(e) {
        if (modal && e.target === modal) {
            modal.classList.remove('active');
        }
    });

    if (modal) {
        const composerForm = modal.querySelector('form');
        if (composerForm) {
            composerForm.addEventListener('submit', function(e) {
                if (composerForm.dataset.submitting === '1') {
                    e.preventDefault();
                    return;
                }
                composerForm.dataset.submitting = '1';
                const postBtn = composerForm.querySelector('button[name="create_post"]');
                if (postBtn) {
                    setTimeout(function() { postBtn.disabled = true; }, 0);
                }
            });
        }
    }

    const feedContainer = document.querySelector('.feed');
    const currentUserId = feedContainer ? parseInt(feedContainer.dataset.currentUserId || '0', 10) : 0;

    if (feedContainer) {
        feedContainer.addEventListener('click', function(e) {
            const filterBtn = e.target.closest('.fyp-comment-filter-btn');
            if (!filterBtn) return;

            const section = filterBtn.closest('.fb-comments-section');
            if (!section) return;

            const chosenFilter = filterBtn.dataset.filter || 'all';
            setSectionCommentFilter(section, chosenFilter, currentUserId);
        });

        feedContainer.addEventListener('submit', function(e) {
            const form = e.target;
            if (!(form instanceof HTMLFormElement)) return;

            if (form.classList.contains('fyp-react-form')) {
                e.preventDefault();
                submitFypAsync(form, 'react', function(data) {
                    const btn = form.querySelector('.fb-react-btn');
                    if (!btn) return;
                    btn.classList.toggle('liked', Boolean(data.liked));
                    const icon = btn.querySelector('i');
                    if (icon) {
                        icon.className = (data.liked ? 'fas' : 'far') + ' fa-heart';
                    }
                    const countSpan = btn.querySelector('.react-count-text');
                    if (countSpan) {
                        countSpan.textContent = data.reaction_count + ' Likes';
                    }
                });
            } else if (form.classList.contains('fyp-comment-react-form')) {
                e.preventDefault();
                submitFypAsync(form, 'react_comment', function(data) {
                    const btn = form.querySelector('button[type="submit"]');
                    if (!btn) return;
                    btn.classList.toggle('liked', Boolean(data.liked));
                    btn.textContent = (data.liked ? 'Liked' : 'Like') + ' (' + data.comment_likes + ')';
                });
            } else if (form.classList.contains('fyp-comment-submit-form')) {
                e.preventDefault();
                const input = form.querySelector('input[name="comment_text"]');
                if (!input || input.value.trim() === '') return;

                submitFypAsync(form, 'add_comment', function(data) {
                    appendNewCommentOrReply(data, currentUserId);
                    input.value = '';
                    const postCard = form.closest('.fb-post');
                    if (postCard && typeof data.comment_count === 'number') {
                        const cntSpan = postCard.querySelector('.comment-count-text');
                        if (cntSpan) {
                            cntSpan.textContent = data.comment_count + ' Comments';
                        }
                    }
                });
            }
        });

        // If deep-linked via notification highlight_comment / #comment-ID, ensure parent post filter is All
        const highlightTargetId = parseInt(feedContainer.dataset.highlightCommentId || '0', 10) || 0;
        const hashMatch = window.location.hash ? window.location.hash.match(/^#comment-(\d+)$/) : null;
        const targetCommentId = highlightTargetId > 0 ? highlightTargetId : (hashMatch ? parseInt(hashMatch[1], 10) : 0);
        if (targetCommentId > 0) {
            const targetCommentEl = document.getElementById('comment-' + targetCommentId);
            if (targetCommentEl) {
                const section = targetCommentEl.closest('.fb-comments-section');
                if (section) {
                    setSectionCommentFilter(section, 'all', currentUserId);
                }
                targetCommentEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
    }
});

function setSectionCommentFilter(section, filterMode, currentUserId) {
    const allowed = ['all', 'mine', 'others'];
    const mode = allowed.indexOf(filterMode) !== -1 ? filterMode : 'all';

    const bar = section.querySelector('.fyp-comment-filter-bar');
    if (bar) {
        bar.dataset.activeFilter = mode;
        bar.querySelectorAll('.fyp-comment-filter-btn').forEach(function(btn) {
            btn.classList.toggle('active', btn.dataset.filter === mode);
        });
    }

    const threads = section.querySelectorAll('.fb-comment-thread');
    let visibleCount = 0;

    threads.forEach(function(thread) {
        const parentAuthorId = parseInt(thread.dataset.authorId || '0', 10);
        const parentCommentEl = thread.querySelector(':scope > .fb-comment');
        const parentActionsEl = thread.querySelector(':scope > .fb-comment-actions');
        const repliesBox = thread.querySelector(':scope > .fb-replies');
        const replyEls = repliesBox ? repliesBox.querySelectorAll('.fb-comment') : [];

        const parentMatches =
            mode === 'all' ||
            (mode === 'mine' && parentAuthorId === currentUserId) ||
            (mode === 'others' && parentAuthorId !== currentUserId);

        let matchingReplies = 0;
        replyEls.forEach(function(replyEl) {
            const replyAuthorId = parseInt(replyEl.dataset.authorId || '0', 10);
            const replyMatches =
                mode === 'all' ||
                (mode === 'mine' && replyAuthorId === currentUserId) ||
                (mode === 'others' && replyAuthorId !== currentUserId);

            replyEl.style.display = replyMatches ? '' : 'none';
            if (replyMatches) {
                matchingReplies++;
            }
        });

        if (mode === 'all') {
            thread.style.display = '';
            if (parentCommentEl) parentCommentEl.classList.remove('fb-comment-context-muted');
            if (parentActionsEl) parentActionsEl.classList.remove('fb-comment-context-muted');
            if (repliesBox) repliesBox.style.display = '';
            visibleCount++;
            return;
        }

        if (parentMatches || matchingReplies > 0) {
            thread.style.display = '';
            const muteParent = !parentMatches && matchingReplies > 0;
            if (parentCommentEl) parentCommentEl.classList.toggle('fb-comment-context-muted', muteParent);
            if (parentActionsEl) parentActionsEl.classList.toggle('fb-comment-context-muted', muteParent);
            if (repliesBox) repliesBox.style.display = matchingReplies > 0 ? '' : 'none';
            visibleCount++;
        } else {
            thread.style.display = 'none';
            if (parentCommentEl) parentCommentEl.classList.remove('fb-comment-context-muted');
            if (parentActionsEl) parentActionsEl.classList.remove('fb-comment-context-muted');
        }
    });

    const emptyMsgEl = section.querySelector('.fyp-comment-filter-empty');
    if (emptyMsgEl) {
        if (mode !== 'all' && visibleCount === 0) {
            emptyMsgEl.textContent = mode === 'mine'
                ? "You haven't commented on this post yet."
                : 'No comments from other users yet.';
            emptyMsgEl.style.display = 'block';
        } else {
            emptyMsgEl.style.display = 'none';
            emptyMsgEl.textContent = '';
        }
    }
}

async function submitFypAsync(form, actionField, onSuccess) {
    if (form.dataset.submitting === '1') return;
    form.dataset.submitting = '1';

    const submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;

    try {
        const body = new FormData(form);
        body.append(actionField, '1');
        body.append('is_ajax', '1');

        const response = await fetch('fyp.php', {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        const data = await response.json().catch(function() { return null; });

        if ((response.status === 401 || response.status === 403) && data && data.redirect) {
            window.location.href = data.redirect;
            return;
        }

        if (!response.ok || !data || data.status !== 'success') {
            throw new Error((data && data.message) ? data.message : 'Unable to process request right now.');
        }

        onSuccess(data);
    } catch (err) {
        alert(err.message || 'Something went wrong. Please try again.');
    } finally {
        form.dataset.submitting = '0';
        if (submitBtn) submitBtn.disabled = false;
    }
}

function buildCommentBubbleElement(data, isReply) {
    const row = document.createElement('div');
    row.className = 'fb-comment';
    if (data.comment_id) {
        row.id = 'comment-' + data.comment_id;
    }
    if (data.user_id) {
        row.dataset.authorId = String(data.user_id);
    }
    if (isReply) row.style.marginTop = '8px';

    const img = document.createElement('img');
    img.src = data.avatar_url || 'assets/default.png';
    img.alt = isReply ? 'Reply profile picture' : "Commenter's profile picture";
    img.onerror = function() {
        this.onerror = null;
        this.src = 'assets/default.png';
    };

    const bubble = document.createElement('div');
    bubble.className = 'fb-comment-bubble';
    if (isReply) bubble.style.background = '#252525';

    const strong = document.createElement('strong');
    strong.textContent = data.author_name || 'User';

    const p = document.createElement('p');
    p.textContent = data.comment_text || '';

    bubble.appendChild(strong);
    bubble.appendChild(p);
    row.appendChild(img);
    row.appendChild(bubble);
    return row;
}

function createHiddenInput(name, value) {
    const inp = document.createElement('input');
    inp.type = 'hidden';
    inp.name = name;
    inp.value = String(value);
    return inp;
}

function appendNewCommentOrReply(data, currentUserId) {
    const postCard = document.querySelector('.fb-post[data-post-id="' + data.post_id + '"]');
    if (!postCard) return;

    const commentsSection = postCard.querySelector('.fb-comments-section');
    const activeFilterBar = commentsSection ? commentsSection.querySelector('.fyp-comment-filter-bar') : null;
    const activeFilter = activeFilterBar ? (activeFilterBar.dataset.activeFilter || 'all') : 'all';

    if (data.parent_id) {
        const thread = postCard.querySelector('.fb-comment-thread[data-comment-id="' + data.parent_id + '"]');
        if (!thread) return;

        let repliesBox = thread.querySelector('.fb-replies');
        if (!repliesBox) {
            repliesBox = document.createElement('div');
            repliesBox.className = 'fb-replies';
            thread.appendChild(repliesBox);
        }
        repliesBox.appendChild(buildCommentBubbleElement(data, true));
        const replyContainer = document.getElementById('reply-form-' + data.parent_id);
        if (replyContainer) {
            replyContainer.style.display = 'none';
        }
        if (commentsSection) {
            setSectionCommentFilter(commentsSection, activeFilter, currentUserId || 0);
        }
        return;
    }

    if (!commentsSection) return;

    let commentList = commentsSection.querySelector('.fb-comment-list');
    if (!commentList) {
        commentList = document.createElement('div');
        commentList.className = 'fb-comment-list';
        const mainForm = commentsSection.querySelector('form.fyp-comment-submit-form');
        commentsSection.insertBefore(commentList, mainForm || null);
    }

    const thread = document.createElement('div');
    thread.className = 'fb-comment-thread';
    thread.id = 'comment-' + data.comment_id;
    thread.dataset.commentId = String(data.comment_id);
    thread.dataset.authorId = String(data.user_id || currentUserId || 0);

    thread.appendChild(buildCommentBubbleElement(data, false));

    const actionsDiv = document.createElement('div');
    actionsDiv.className = 'fb-comment-actions';

    const reactForm = document.createElement('form');
    reactForm.method = 'POST';
    reactForm.className = 'fyp-comment-react-form';
    reactForm.appendChild(createHiddenInput('csrf_token', data.csrf_token || ''));
    reactForm.appendChild(createHiddenInput('comment_id', data.comment_id));

    const likeBtn = document.createElement('button');
    likeBtn.type = 'submit';
    likeBtn.name = 'react_comment';
    likeBtn.textContent = 'Like (0)';
    reactForm.appendChild(likeBtn);

    const replyBtn = document.createElement('button');
    replyBtn.type = 'button';
    replyBtn.textContent = 'Reply';
    replyBtn.addEventListener('click', function() {
        showReplyForm(data.comment_id);
    });

    actionsDiv.appendChild(reactForm);
    actionsDiv.appendChild(replyBtn);
    thread.appendChild(actionsDiv);

    const replyContainer = document.createElement('div');
    replyContainer.className = 'fb-comment-form';
    replyContainer.id = 'reply-form-' + data.comment_id;
    replyContainer.style.display = 'none';
    replyContainer.style.marginLeft = '42px';
    replyContainer.style.marginTop = '5px';

    const replyForm = document.createElement('form');
    replyForm.method = 'POST';
    replyForm.className = 'fyp-comment-submit-form';
    replyForm.style.display = 'flex';
    replyForm.style.width = '100%';
    replyForm.style.gap = '10px';
    replyForm.appendChild(createHiddenInput('csrf_token', data.csrf_token || ''));
    replyForm.appendChild(createHiddenInput('post_id', data.post_id));
    replyForm.appendChild(createHiddenInput('parent_id', data.comment_id));

    const replyInput = document.createElement('input');
    replyInput.type = 'text';
    replyInput.name = 'comment_text';
    replyInput.placeholder = 'Reply to ' + (data.author_first_name || 'User') + '...';
    replyInput.required = true;
    replyInput.maxLength = 300;
    replyForm.appendChild(replyInput);

    const sendBtn = document.createElement('button');
    sendBtn.type = 'submit';
    sendBtn.name = 'add_comment';
    const sendIcon = document.createElement('i');
    sendIcon.className = 'fas fa-paper-plane';
    sendBtn.appendChild(sendIcon);
    replyForm.appendChild(sendBtn);

    replyContainer.appendChild(replyForm);
    thread.appendChild(replyContainer);

    commentList.appendChild(thread);
    setSectionCommentFilter(commentsSection, activeFilter, currentUserId || 0);
}

// Toggle the reply form.
function showReplyForm(commentId) {
    const form = document.getElementById('reply-form-' + commentId);
    if (!form) return;

    if (form.style.display === 'none') {
        form.style.display = 'flex';
        const input = form.querySelector('input[type="text"]');
        if (input) input.focus();
    } else {
        form.style.display = 'none';
    }
}
</script>

<?php
if (isset($postsStmt)) $postsStmt->close();
$conn->close();
include 'includes/footer.php';
?>