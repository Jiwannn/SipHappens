<?php
$pageTitle = 'Admin Invitations';

// Check Owner permission before any HTML is output.
require_once __DIR__ . '/../includes/functions.php';
requireOwner();

// The admin header also checks admin access and loads the layout.
require_once __DIR__ . '/includes/admin_header.php';

$conn = getConnection();

$error = '';
$generatedCode = null;

/*
|--------------------------------------------------------------------------
| Generate an admin invitation
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isOwner()) {
        $error = 'Only the Owner can generate invitation codes.';
    } elseif (!verifyCsrfToken()) {
        $error = 'Invalid form submission. Please refresh the page.';
    } else {
        $hours = filter_var(
            $_POST['expires_hours'] ?? 24,
            FILTER_VALIDATE_INT
        );

        $allowedHours = [1, 24, 72, 168];

        if (!in_array($hours, $allowedHours, true)) {
            $error = 'Invalid expiration period.';
        } else {
            try {
                // Generate a cryptographically secure random code.
                $plainCode = bin2hex(random_bytes(32));

                // Store only the SHA-256 hash.
                $codeHash = hash('sha256', $plainCode);

                $createdBy = (int)$_SESSION['user_id'];
                $adminCodeRef = allocateReferenceCode($conn, 'admin_codes');

                // MySQL NOW() handles expiration consistently
                // with the registration code validation.
                $stmt = $conn->prepare(
                    "INSERT INTO admin_codes
                        (admin_code_ref, code, is_used, created_by, expires_at)
                     VALUES (
                        ?,
                        ?,
                        0,
                        ?,
                        DATE_ADD(NOW(), INTERVAL ? HOUR)
                     )"
                );

                $stmt->bind_param(
                    "ssii",
                    $adminCodeRef,
                    $codeHash,
                    $createdBy,
                    $hours
                );

                $stmt->execute();
                $stmt->close();

                // Display the plain code once using a session flash.
                // The plain code is not stored in the database.
                $_SESSION['new_admin_invite'] = $plainCode;

                header('Location: admin_codes.php');
                exit();

            } catch (Throwable $e) {
                logError(
                    'Admin invitation creation failed',
                    $e->getMessage()
                );

                $error = 'Could not create the invitation. Please try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Retrieve the newly generated code once
|--------------------------------------------------------------------------
*/
if (isset($_SESSION['new_admin_invite'])) {
    $generatedCode = $_SESSION['new_admin_invite'];
    unset($_SESSION['new_admin_invite']);
}

/*
|--------------------------------------------------------------------------
| Retrieve invitation history
|--------------------------------------------------------------------------
| MySQL determines expiration using its own current time.
*/
$codes = $conn->query("
    SELECT
        code_id,
        admin_code_ref,
        is_used,
        used_by,
        created_by,
        created_at,
        expires_at,
        redeemed_at,
        CASE
            WHEN is_used = 1 THEN 'Used'
            WHEN expires_at IS NOT NULL
                AND expires_at <= NOW() THEN 'Expired'
            ELSE 'Available'
        END AS invitation_status
    FROM admin_codes
    ORDER BY created_at DESC
");
?>

<h1>Admin Invitations</h1>

<p>
    Generate a one-time invitation code for a new admin account.
</p>

<?php if ($error): ?>
    <div class="alert alert-error">
        <?= sanitize($error) ?>
    </div>
<?php endif; ?>

<?php if ($generatedCode): ?>
    <div class="alert alert-success">
        <strong>Invitation created successfully.</strong>

        <p>
            Copy this code now. It will not be displayed again.
        </p>

        <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <input
                type="text"
                id="generatedInvite"
                value="<?= sanitize($generatedCode) ?>"
                readonly
                style="flex:1;min-width:200px;"
            >

            <button
                type="button"
                class="btn-accept"
                onclick="copyInviteCode()"
            >
                Copy Code
            </button>
        </div>

        <p id="copyStatus" style="margin-top:10px;"></p>
    </div>
<?php endif; ?>

<div class="admin-card">
    <h2>Create Invitation</h2>

    <form method="POST">
        <?= csrfField() ?>

        <div class="form-group">
            <label for="expires_hours">
                Invitation expiration
            </label>

            <select
                name="expires_hours"
                id="expires_hours"
                class="form-select"
                required
            >
                <option value="1">1 hour</option>
                <option value="24" selected>24 hours</option>
                <option value="72">3 days</option>
                <option value="168">7 days</option>
            </select>
        </div>

        <button type="submit" class="btn-accept">
            Generate Invitation
        </button>
    </form>
</div>

<h2>Invitation History</h2>

<table class="admin-table">
    <thead>
        <tr>
            <th>Ref ID</th>
            <th>Status</th>
            <th>Created</th>
            <th>Expires</th>
            <th>Redeemed</th>
        </tr>
    </thead>

    <tbody>
    <?php while ($code = $codes->fetch_assoc()): ?>
        <tr>
            <td><span class="admin-ref-badge"><?= sanitize($code['admin_code_ref'] ?? ('#' . (int)$code['code_id'])) ?></span></td>

            <td>
                <?= sanitize($code['invitation_status']) ?>
            </td>

            <td>
                <?= sanitize($code['created_at']) ?>
            </td>

            <td>
                <?= sanitize($code['expires_at'] ?? 'Never') ?>
            </td>

            <td>
                <?= sanitize($code['redeemed_at'] ?? '—') ?>
            </td>
        </tr>
    <?php endwhile; ?>
    </tbody>
</table>

<script>
function copyInviteCode() {
    const input = document.getElementById('generatedInvite');
    const status = document.getElementById('copyStatus');

    input.select();
    input.setSelectionRange(0, 99999);

    navigator.clipboard.writeText(input.value)
        .then(function () {
            status.textContent = 'Code copied to clipboard.';
        })
        .catch(function () {
            status.textContent =
                'Copy failed. Please select and copy the code manually.';
        });
}
</script>

<?php
$conn->close();

require __DIR__ . '/includes/admin_footer.php';
?>
