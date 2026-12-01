<?php
require_once __DIR__ . '/../includes/functions.php';

if (isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$error = '';

// Preserve non-sensitive form values after submission
$firstName = '';
$lastName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Keep entered values if validation fails
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');

    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    // Verify CSRF token
    if (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page and try again';

    // Validate required fields
    } elseif (empty($firstName) || empty($lastName) || empty($email) || empty($password) || empty($confirmPassword)) {
        $error = 'Please fill in all fields';

    // Validate input lengths
    } elseif (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($email) > 255) {
        $error = 'One or more fields are too long';

    // Validate email
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address';

    // Validate password confirmation
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match';

    // Validate password length
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters';

    } else {
        $conn = getConnection();

        // Check if email already exists
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();

        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $error = 'Email already registered';
            $stmt->close();
        } else {
            $stmt->close();

            // Hash password before storing
            $hash = password_hash($password, PASSWORD_DEFAULT);

            // Insert new user using prepared statement
            $stmt = $conn->prepare(
                "INSERT INTO users (first_name, last_name, email, password_hash)
                 VALUES (?, ?, ?, ?)"
            );

            $stmt->bind_param("ssss", $firstName, $lastName, $email, $hash);

            if ($stmt->execute()) {
                $newUserId = $stmt->insert_id;

                // TRIGGER 1 fires here automatically

                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);

                // Log the user in
                $_SESSION['user_id'] = $newUserId;
                $_SESSION['user_name'] = $firstName;

                // Generate a new CSRF token after registration
                unset($_SESSION['csrf_token']);

                $stmt->close();
                $conn->close();

                header('Location: ../index.php');
                exit();
            } else {
                $error = 'Registration failed. Please try again.';
                $stmt->close();
            }
        }

        $conn->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - SipHappens Coffee</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.2.1/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="auth-page">
    <div class="auth-container">
        <div class="auth-box">
            <div class="auth-logo">
                <i class="fas fa-mug-hot"></i>
                <h1>SipHappens <span>Coffee</span></h1>
            </div>

            <h2>Create Account</h2>

            <?php if ($error): ?>
                <div class="alert alert-error">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="auth-form">

                <?= csrfField() ?>

                <div class="form-row">
                    <div class="form-group">
                        <input
                            type="text"
                            name="first_name"
                            id="first_name"
                            maxlength="100"
                            value="<?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                        <label for="first_name">First Name</label>
                    </div>

                    <div class="form-group">
                        <input
                            type="text"
                            name="last_name"
                            id="last_name"
                            maxlength="100"
                            value="<?= htmlspecialchars($lastName, ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                        <label for="last_name">Last Name</label>
                    </div>
                </div>

                <div class="form-group">
                    <input
                        type="email"
                        name="email"
                        id="email"
                        maxlength="255"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                    <label for="email">Email Address</label>
                </div>

                <div class="form-group">
                    <input type="password" name="password" id="password" required>
                    <label for="password">Password</label>
                </div>

                <div class="form-group">
                    <input type="password" name="confirm_password" id="confirm_password" required>
                    <label for="confirm_password">Confirm Password</label>
                </div>

                <button type="submit" class="auth-button">Create Account</button>
            </form>

            <p class="auth-switch">
                Already have an account? <a href="login.php">Sign In</a>
            </p>
        </div>
    </div>
</body>
</html>