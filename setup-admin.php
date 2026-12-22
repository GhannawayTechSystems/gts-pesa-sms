<?php
require_once __DIR__ . '/config/database.php';

session_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The setup form is only available before the first account exists.
    if ((int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0) {
        exit('Setup is locked. A system user already exists.');
    }

    if (
        !isset($_POST['csrf_token'], $_SESSION['setup_csrf']) ||
        !hash_equals($_SESSION['setup_csrf'], $_POST['csrf_token'])
    ) {
        exit('Invalid request. Refresh the page and try again.');
    }

    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($fullName === '' || $username === '') {
        $error = 'Full name and username are required.';
    } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,80}$/', $username)) {
        $error = 'Username must be 3–80 characters and use letters, numbers, dots, underscores or hyphens.';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } elseif (strlen($password) < 12) {
        $error = 'Use a password with at least 12 characters.';
    } elseif ($password !== $confirm) {
        $error = 'The passwords do not match.';
    } else {
        try {
            $pdo->beginTransaction();

            // Check the role exists.
            $roleStmt = $pdo->prepare(
                "SELECT id FROM roles WHERE role_name = ? LIMIT 1"
            );
            $roleStmt->execute(['Super Admin']);
            $roleId = $roleStmt->fetchColumn();

            if (!$roleId) {
                throw new RuntimeException(
                    'Super Admin role not found. Run the roles SQL first.'
                );
            }

            // Create the account.
            $stmt = $pdo->prepare(
                "INSERT INTO users
                (full_name, username, email, password_hash, is_active)
                VALUES (?, ?, ?, ?, 1)"
            );

            $stmt->execute([
                $fullName,
                $username,
                $email !== '' ? $email : null,
                password_hash($password, PASSWORD_DEFAULT)
            ]);

            $userId = (int)$pdo->lastInsertId();

            // Assign Super Admin role.
            $assign = $pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id)
                 VALUES (?, ?)"
            );
            $assign->execute([$userId, $roleId]);

            // Record the setup event.
            $audit = $pdo->prepare(
                "INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, details)
                VALUES (?, 'super_admin_created', 'user', ?, ?)"
            );

            $audit->execute([
                $userId,
                $userId,
                json_encode(['username' => $username])
            ]);

            $pdo->commit();

            unset($_SESSION['setup_csrf']);

            header('Location: login.php?setup=success');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log($e->getMessage());
            $error = 'Account creation failed. Check the Super Admin role and database tables.';
        }
    }
}

// Do not show setup after the first user has been created.
if ((int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0) {
    exit('GTS-Pesa setup is locked. <a href="login.php">Go to login</a>.');
}

$_SESSION['setup_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['setup_csrf'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>GTS-Pesa | Initial Setup</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f1f5f9;font-family:Arial,sans-serif;
display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.card{background:white;padding:30px;border-radius:14px;width:100%;
max-width:460px;box-shadow:0 8px 30px #00000012}
h2{color:#123b68;margin-top:0}
input{width:100%;padding:13px;margin:8px 0 16px;
border:1px solid #cbd5e1;border-radius:7px}
button{width:100%;padding:14px;border:0;border-radius:7px;
background:#123b68;color:white;font-weight:bold;cursor:pointer}
.error{background:#fee2e2;color:#991b1b;padding:12px;border-radius:7px}
small{color:#64748b}
</style>
</head>
<body>
<div class="card">
<h2>GTS-Pesa</h2>
<p>Create your first Super Admin account.</p>

<?php if (!empty($error)): ?>
<div class="error"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<form method="POST">
<input type="hidden" name="csrf_token"
value="<?= htmlspecialchars($csrf) ?>">

<label>Full name</label>
<input name="full_name" required maxlength="150"
value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>">

<label>Username</label>
<input name="username" required minlength="3" maxlength="80"
value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">

<label>Email address (optional)</label>
<input type="email" name="email" maxlength="190"
value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">

<label>Password</label>
<input type="password" name="password" required minlength="12"
autocomplete="new-password">

<label>Confirm password</label>
<input type="password" name="confirm_password" required
autocomplete="new-password">

<small>Use at least 12 characters.</small>
<br><br>
<button type="submit">Create Super Admin</button>
</form>
</div>
</body>
</html>
