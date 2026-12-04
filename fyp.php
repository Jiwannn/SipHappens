<?php
require_once 'includes/functions.php';
requireLogin();

$pageTitle = 'For You Page';
$baseUrl = '';
$conn = getConnection();

$message = '';
$error = '';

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
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $fileType = $finfo->file($_FILES['post_image']['tmp_name']);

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
            $stmt = $conn->prepare(
                "INSERT INTO posts (user_id, image_url, caption)
                 VALUES (?, ?, ?)"
            );

            $stmt->bind_param(
                "iss",
                $_SESSION['user_id'],
                $imageName,
                $caption
            );

            if ($stmt->execute()) {
                $message = 'Post created successfully!';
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
}

// 2. Handle Post Likes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['react'])) {
    if (verifyCsrfToken()) {
        $postId = filter_var($_POST['post_id'] ?? 0, FILTER_VALIDATE_INT);

        if ($postId) {
            $check = $conn->prepare(
                "SELECT reaction_id
                 FROM post_reactions
                 WHERE post_id = ? AND user_id = ?"
            );

            $check->bind_param("ii", $postId, $_SESSION['user_id']);
            $check->execute();

            $exists = $check->get_result()->num_rows > 0;
            $check->close();

            if ($exists) {
                $del = $conn->prepare(
                    "DELETE FROM post_reactions
                     WHERE post_id = ? AND user_id = ?"
                );

                $del->bind_param("ii", $postId, $_SESSION['user_id']);
                $del->execute();
                $del->close();
            } else {
                $ins = $conn->prepare(
                    "INSERT INTO post_reactions
                     (post_id, user_id, reaction_type)
                     VALUES (?, ?, 'heart')"
                );

                $ins->bind_param("ii", $postId, $_SESSION['user_id']);
                $ins->execute();
                $ins->close();
            }
        }
    }

    header('Location: fyp.php');
    exit();
}

// 3. Handle New Comment / Reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_comment'])) {
    if (verifyCsrfToken()) {
        $postId = filter_var($_POST['post_id'] ?? 0, FILTER_VALIDATE_INT);

        $parentId = !empty($_POST['parent_id'])
            ? filter_var($_POST['parent_id'], FILTER_VALIDATE_INT)
            : null;

        $commentText = trim($_POST['comment_text'] ?? '');

        if ($postId && $commentText !== '') {
            $stmt = $conn->prepare(
                "INSERT INTO post_comments
                 (post_id, parent_id, user_id, comment_text)
                 VALUES (?, ?, ?, ?)"
            );

            $stmt->bind_param(
                "iiis",
                $postId,
                $parentId,
                $_SESSION['user_id'],
                $commentText
            );

            $stmt->execute();
            $stmt->close();
        }
    }

    header('Location: fyp.php');
    exit();
}

// 4. Handle Comment Likes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['react_comment'])) {
    if (verifyCsrfToken()) {
        $commentId = filter_var($_POST['comment_id'] ?? 0, FILTER_VALIDATE_INT);

        if ($commentId) {
            $check = $conn->prepare(
                "SELECT reaction_id
                 FROM comment_reactions
                 WHERE comment_id = ? AND user_id = ?"
            );

            $check->bind_param("ii", $commentId, $_SESSION['user_id']);
            $check->execute();

            $exists = $check->get_result()->num_rows > 0;
            $check->close();

            if ($exists) {
                $del = $conn->prepare(
                    "DELETE FROM comment_reactions
                     WHERE comment_id = ? AND user_id = ?"
                );

                $del->bind_param("ii", $commentId, $_SESSION['user_id']);
                $del->execute();
                $del->close();
            } else {
                $ins = $conn->prepare(
                    "INSERT INTO comment_reactions (comment_id, user_id)
                     VALUES (?, ?)"
                );

                $ins->bind_param("ii", $commentId, $_SESSION['user_id']);
                $ins->execute();
                $ins->close();
            }
        }
    }

    header('Location: fyp.php');
    exit();
}

// 5. Fetch Posts
$postsQuery = $conn->query("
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
               AND r.user_id = " . (int)$_SESSION['user_id'] . "
           ) AS user_reacted
    FROM posts p
    JOIN users u ON p.user_id = u.user_id
    ORDER BY p.created_at DESC
");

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
                onerror="this.src='https://via.placeholder.com/40'"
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
    <div class="feed">
        <?php if ($postsQuery->num_rows === 0): ?>
            <p style="text-align: center; color: var(--text-muted);">
                No posts yet. Be the first to share!
            </p>
        <?php else: ?>

            <?php while ($post = $postsQuery->fetch_assoc()): ?>
                <div class="fb-post">

                    <!-- Post Header -->
                    <div class="fb-post-header">
                        <img
                            src="assets/<?= sanitize($post['profile_image']) ?>"
                            onerror="this.src='https://via.placeholder.com/40'"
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

                    <!-- Post Likes -->
                    <div class="fb-post-actions">
                        <form method="POST" style="margin: 0;">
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

                                <?= (int)$post['reaction_count'] ?> Likes
                            </button>
                        </form>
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
                                AND cr.user_id = " . (int)$_SESSION['user_id'] . "
                            ) AS user_liked
                            FROM post_comments c
                            JOIN users u ON c.user_id = u.user_id
                            WHERE c.post_id = ?
                            AND c.parent_id IS NULL
                            ORDER BY c.created_at ASC
                        ");

                        $commentStmt->bind_param("i", $postId);
                        $commentStmt->execute();

                        $comments = $commentStmt->get_result();
                        ?>

                        <?php if ($comments->num_rows > 0): ?>
                            <div class="fb-comment-list">

                                <?php while ($c = $comments->fetch_assoc()): ?>

                                    <!-- Main Comment -->
                                    <div class="fb-comment">
                                        <img
                                            src="assets/<?= sanitize($c['profile_image']) ?>"
                                            onerror="this.src='https://via.placeholder.com/32'"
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
                                        <form method="POST">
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
                                                <div class="fb-comment" style="margin-top: 8px;">
                                                    <img
                                                        src="assets/<?= sanitize($r['profile_image']) ?>"
                                                        onerror="this.src='https://via.placeholder.com/32'"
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

                                <?php endwhile; ?>

                            </div>
                        <?php endif; ?>

                        <?php $commentStmt->close(); ?>

                        <!-- Main Comment Input -->
                        <form method="POST" class="fb-comment-form">
                            <?= csrfField() ?>

                            <input
                                type="hidden"
                                name="post_id"
                                value="<?= $postId ?>"
                            >

                            <img
                                src="assets/<?= sanitize($currentUser['profile_image']) ?>"
                                onerror="this.src='https://via.placeholder.com/32'"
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

    openBtn.addEventListener('click', function() {
        modal.classList.add('active');
    });

    closeBtn.addEventListener('click', function() {
        modal.classList.remove('active');
    });

    window.addEventListener('click', function(e) {
        if (e.target === modal) {
            modal.classList.remove('active');
        }
    });
});

// Toggle the reply form.
function showReplyForm(commentId) {
    const form = document.getElementById('reply-form-' + commentId);

    if (form.style.display === 'none') {
        form.style.display = 'flex';
        form.querySelector('input[type="text"]').focus();
    } else {
        form.style.display = 'none';
    }
}
</script>

<?php
$conn->close();
include 'includes/footer.php';
?>