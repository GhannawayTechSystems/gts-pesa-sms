<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: admin/dashboard.php');
    exit;
}

$error = '';
$identityValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identity = trim($_POST['identity'] ?? '');
    $password = $_POST['password'] ?? '';
    $identityValue = $identity;

    if (
        !isset($_POST['csrf_token'], $_SESSION['login_csrf']) ||
        !hash_equals($_SESSION['login_csrf'], $_POST['csrf_token'])
    ) {
        $error = 'Invalid request. Refresh the page and try again.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, full_name, username, email, password_hash, is_active
            FROM users
            WHERE username = :username OR email = :email
            LIMIT 1
        ");

        $stmt->execute([
            'username' => $identity,
            'email' => $identity
        ]);

        $user = $stmt->fetch();

        if (
            $user &&
            (int)$user['is_active'] === 1 &&
            password_verify($password, $user['password_hash'])
        ) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['username'] = $user['username'];

            // Upgrade password hash when PHP's default changes.
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $update = $pdo->prepare(
                    "UPDATE users SET password_hash = ? WHERE id = ?"
                );
                $update->execute([$newHash, $user['id']]);
            }

            $audit = $pdo->prepare("
                INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, ip_address)
                VALUES (?, 'login', 'user', ?, ?)
            ");

            $audit->execute([
                $user['id'],
                $user['id'],
                $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            unset($_SESSION['login_csrf']);

            header('Location: admin/dashboard.php');
            exit;
        }

        $error = 'Incorrect username/email or password, or account disabled.';
    }
}

$_SESSION['login_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['login_csrf'];

// Optional custom background image if present in assets/img/login-bg.jpg
$bgImagePath = __DIR__ . '/assets/img/login-bg.jpg';
$hasCustomBg = file_exists($bgImagePath);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>GTS-Pesa | Login</title>

<!-- Modern Typography -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #ffffff;
    --primary-hover: #1a3d5f;
    --accent: #0284c7;
    --accent-bright: #38bdf8;
    --surface: rgb(255 255 255 / 0%);
    --text-main: #c1c4c9;
    --text-muted: #64748b;
    --border: #e2e8f0;
    --green-bg: #d1fae5;
    --green-text: #065f46;
    --green-border: #10b981;
    --red-bg: #fee2e2;
    --red-text: #991b1b;
    --red-border: #ef4444;
    --shadow-lg: 0 24px 60px -12px rgba(2, 6, 23, 0.45), 0 10px 24px -8px rgba(2, 6, 23, 0.25);
    --radius-md: 10px;
    --radius-lg: 18px;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    min-height: 100vh;
    padding: 24px;
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    color: var(--text-main);
    display: flex;
    align-items: center;
    justify-content: center;
    position: relative;
    overflow-x: hidden;
    background:
        radial-gradient(circle at 15% 20%, rgba(56, 189, 248, 0.22), transparent 42%),
        radial-gradient(circle at 85% 80%, rgba(2, 132, 199, 0.26), transparent 45%),
        radial-gradient(circle at 75% 15%, rgba(16, 185, 129, 0.12), transparent 35%),
        linear-gradient(135deg, #071322 0%, #0b192c 48%, #102542 100%);
}

/* Optional background image layer */
.bg-layer {
    position: fixed;
    inset: 0;
    z-index: 0;
    pointer-events: none;
    <?php if ($hasCustomBg): ?>
    background: url('assets/img/login-bg.jpg') center center / cover no-repeat;
    opacity: 0.22;
    filter: saturate(0.8) contrast(1.05);
    <?php else: ?>
    background-image:
        linear-gradient(to right, rgba(148, 163, 184, 0.06) 1px, transparent 1px),
        linear-gradient(to bottom, rgba(148, 163, 184, 0.06) 1px, transparent 1px);
    background-size: 36px 36px;
    mask-image: radial-gradient(ellipse at center, rgba(0, 0, 0, 0.85) 25%, transparent 80%);
    -webkit-mask-image: radial-gradient(ellipse at center, rgba(0, 0, 0, 0.85) 25%, transparent 80%);
    <?php endif; ?>
}

/* Ambient glowing orbs */
.bg-orb {
    position: fixed;
    border-radius: 50%;
    filter: blur(80px);
    z-index: 0;
    pointer-events: none;
}

.bg-orb.orb-1 {
    width: 340px;
    height: 340px;
    top: -80px;
    left: -80px;
    background: rgba(56, 189, 248, 0.18);
}

.bg-orb.orb-2 {
    width: 420px;
    height: 420px;
    bottom: -120px;
    right: -100px;
    background: rgba(2, 132, 199, 0.22);
}

.login-shell {
    position: relative;
    z-index: 1;
    width: 100%;
    max-width: 440px;
}

.card {
    background: var(--surface);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    padding: 34px 32px;
    border-radius: var(--radius-lg);
    width: 100%;
    box-shadow: var(--shadow-lg);
    border: 1px solid rgba(255, 255, 255, 0.65);
}

.brand-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 22px;
}

.brand {
    display: inline-flex;
    align-items: center;
    gap: 11px;
    font-size: 23px;
    font-weight: 800;
    letter-spacing: -0.5px;
    color: var(--primary);
}

.brand-badge {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: linear-gradient(135deg, #38bdf8, #0284c7);
    color: #ffffff;
    display: grid;
    place-items: center;
    font-size: 17px;
    font-weight: 800;
    box-shadow: 0 6px 16px rgba(2, 132, 199, 0.35);
}

.brand span {
    color: var(--accent);
}

.env-pill {
    font-size: 11px;
    font-weight: 700;
    color: var(--green-text);
    background: var(--green-bg);
    padding: 4px 10px;
    border-radius: 999px;
    letter-spacing: 0.3px;
}

h2 {
    color: var(--text-main);
    margin: 0 0 6px;
    font-size: 22px;
    font-weight: 800;
    letter-spacing: -0.4px;
}

.subtitle {
    color: var(--text-muted);
    margin: 0 0 22px;
    font-size: 13.5px;
    line-height: 1.5;
}

.field {
    margin-bottom: 16px;
}

label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 7px;
}

.input-wrap {
    position: relative;
    display: flex;
    align-items: center;
}

input {
    width: 100%;
    padding: 12.5px 14px;
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    background: #f8fafc;
    color: var(--text-main);
    font-family: inherit;
    font-size: 14px;
    font-weight: 500;
    transition: all 0.2s ease;
}

input.has-toggle {
    padding-right: 44px;
}

input:focus {
    outline: none;
    background: #ffffff;
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.14);
}

.toggle-pass {
    position: absolute;
    right: 10px;
    background: transparent;
    border: 0;
    color: var(--text-muted);
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 700;
    padding: 5px 7px;
    border-radius: 6px;
    cursor: pointer;
    transition: color 0.15s ease, background-color 0.15s ease;
}

.toggle-pass:hover {
    color: var(--primary);
    background: #e2e8f0;
}

button.submit-btn {
    width: 100%;
    padding: 13px 16px;
    margin-top: 6px;
    border: 0;
    border-radius: var(--radius-md);
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: #ffffff;
    font-family: inherit;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 6px 16px rgba(2, 132, 199, 0.28);
    transition: transform 0.15s ease, box-shadow 0.2s ease;
}

button.submit-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 10px 22px rgba(2, 132, 199, 0.36);
}

button.submit-btn:active {
    transform: translateY(0);
}

.error,
.success {
    padding: 12px 14px;
    border-radius: var(--radius-md);
    margin-bottom: 18px;
    font-size: 13px;
    font-weight: 600;
    display: flex;
    align-items: flex-start;
    gap: 9px;
}

.error {
    background: var(--red-bg);
    color: var(--red-text);
    border-left: 4px solid var(--red-border);
}

.success {
    background: var(--green-bg);
    color: var(--green-text);
    border-left: 4px solid var(--green-border);
}

.card-footer {
    margin-top: 22px;
    padding-top: 16px;
    border-top: 1px solid var(--border);
    text-align: center;
    font-size: 12px;
    color: var(--text-muted);
}

@media (max-width: 480px) {
    body {
        padding: 14px;
    }

    .card {
        padding: 24px 20px;
        border-radius: 14px;
    }
}
</style>
</head>
<body>

<div class="bg-layer" aria-hidden="true"></div>
<div class="bg-orb orb-1" aria-hidden="true"></div>
<div class="bg-orb orb-2" aria-hidden="true"></div>

<div class="login-shell">
    <div class="card">
        <div class="brand-row">
            <div class="brand">
                <div class="brand-badge">G</div>
                <div>GTS<span>-Pesa</span></div>
            </div>
            <span class="env-pill">Secure Portal</span>
        </div>

        <h2>Welcome back</h2>
        <p class="subtitle">Sign in to your GTS-Pesa payment management workspace.</p>

        <?php if (isset($_GET['setup'])): ?>
            <div class="success">
                <span>✓</span>
                <div>Super Admin account created. You can now log in.</div>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error">
                <span>!</span>
                <div><?= htmlspecialchars($error) ?></div>
            </div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">

            <div class="field">
                <label for="identity">Username or email</label>
                <input
                    id="identity"
                    type="text"
                    name="identity"
                    value="<?= htmlspecialchars($identityValue) ?>"
                    placeholder="Enter username or email"
                    required
                    autocomplete="username"
                >
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <input
                        id="password"
                        class="has-toggle"
                        type="password"
                        name="password"
                        placeholder="Enter your password"
                        required
                        autocomplete="current-password"
                    >
                    <button
                        type="button"
                        class="toggle-pass"
                        id="togglePasswordBtn"
                        aria-label="Show or hide password"
                    >
                        Show
                    </button>
                </div>
            </div>

            <button type="submit" class="submit-btn">Sign In</button>
        </form>

        <div class="card-footer">
            <strong>GTS-Pesa</strong> Payment Management System &bull; Ghannaway Tech Systems
        </div>
    </div>
</div>

<script>
(function () {
    const toggleBtn = document.getElementById('togglePasswordBtn');
    const passwordInput = document.getElementById('password');

    if (toggleBtn && passwordInput) {
        toggleBtn.addEventListener('click', function () {
            const isHidden = passwordInput.type === 'password';
            passwordInput.type = isHidden ? 'text' : 'password';
            toggleBtn.textContent = isHidden ? 'Hide' : 'Show';
        });
    }
})();
</script>
</body>
</html>