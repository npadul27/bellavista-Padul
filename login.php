<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

if (function_exists('bv_current_admin') && bv_current_admin() !== null) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$notice = '';
$identifier = trim((string)($_GET['ident'] ?? ''));

if (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $notice = 'Administrator account created successfully. Please sign in below.';
} elseif (isset($_GET['pending_approval']) && $_GET['pending_approval'] === '1') {
    $notice = 'Account request submitted! Please wait for main admin verification and approval before signing in to the admin portal.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim((string)($_POST['identifier'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        $error = 'Please enter your administrator email address or username and password.';
    } else {
        $acc = bv_auth_find_account($pdo, $identifier, 'admin');

        if ($acc && !empty($acc['_wrong_portal'])) {
            $error = 'Customer accounts are not permitted in the administrator portal. Please use an authorized administrator or staff account.';
        } elseif ($acc && bv_auth_verify_password($password, $acc['hash'])) {
            session_regenerate_id(true);
            $_SESSION['bv_admin'] = [
                'id'       => (int)$acc['id'],
                'name'     => (string)$acc['name'],
                'email'    => (string)$acc['email'],
                'username' => (string)$acc['username'],
                'role'     => 'admin',
            ];
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_name'] = (string)$acc['name'];
            $_SESSION['admin_email'] = (string)$acc['email'];
            $_SESSION['user_id'] = (int)$acc['id'];
            $_SESSION['user_role'] = 'admin';
            $_SESSION['role'] = 'admin';

            header('Location: dashboard.php');
            exit;
        } else {
            // Check if credentials match a pending or rejected registration request
            $stmtPend = $pdo->prepare("
                SELECT `status`, `new_password_hash`
                FROM `account_requests`
                WHERE `portal` = 'admin'
                  AND `request_type` = 'New Account Registration'
                  AND (
                        LOWER(COALESCE(`current_identifier`, '')) = LOWER(:ident)
                     OR LOWER(COALESCE(`requested_email`, '')) = LOWER(:ident)
                     OR LOWER(COALESCE(`requested_username`, '')) = LOWER(:ident)
                  )
                ORDER BY `request_id` DESC
                LIMIT 1
            ");
            $stmtPend->execute([':ident' => $identifier]);
            $reqRow = $stmtPend->fetch(PDO::FETCH_ASSOC);

            if ($reqRow && !empty($reqRow['new_password_hash']) && bv_auth_verify_password($password, (string)$reqRow['new_password_hash'])) {
                $reqStatus = (string)($reqRow['status'] ?? 'Pending');
                if ($reqStatus === 'Pending') {
                    $error = 'Your account is still Pending Approval. Please wait for the main admin to approve your account before accessing the admin portal.';
                } elseif ($reqStatus === 'Rejected') {
                    $error = 'Your account registration request was Rejected by the administrator. Please contact the main admin for assistance.';
                } else {
                    $error = 'Invalid administrator email address, username, or password.';
                }
            } else {
                $error = 'Invalid administrator email address, username, or password.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator Sign In | Bella Vista</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: #E6EDF5;
            color: #1e293b;
            font-family: "Poppins", sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .card {
            width: 100%;
            max-width: 430px;
            background: #fff;
            border-radius: 18px;
            padding: 32px 28px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, 0.25);
        }
        .badge {
            display: block;
            width: fit-content;
            margin: 0 auto 12px;
            background: #fef3c7;
            color: #92400e;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            padding: 5px 12px;
            border-radius: 999px;
        }
        .brand { text-align: center; margin-bottom: 20px; }
        .brand h1 {
            margin: 0;
            font-family: "Playfair Display", Georgia, serif;
            font-size: 1.75rem;
            color: #0f172a;
        }
        .brand h1 span { color: #d99b43; }
        .brand p { margin: 6px 0 0; font-size: 0.85rem; color: #64748b; }
        .alert-err {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 0.83rem;
            margin-bottom: 14px;
        }
        .alert-ok {
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 0.83rem;
            margin-bottom: 14px;
        }
        .field { margin-bottom: 14px; }
        .field label {
            display: block;
            font-size: 0.84rem;
            font-weight: 600;
            margin-bottom: 6px;
            color: #0f172a;
            user-select: none;
            -webkit-user-select: none;
        }
        .pw-wrap { position: relative; display: flex; align-items: center; }
        .field input {
            width: 100%;
            padding: 11px 14px;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.9rem;
            font-family: inherit;
        }
        .pw-wrap input { padding-right: 68px; }
        .toggle-pw {
            position: relative;
            z-index: 2;
            margin-left: -62px;
            width: 56px;
            height: 36px;
            background: transparent;
            border: none;
            color: #475569;
            font-weight: 600;
            font-size: 0.82rem;
            font-family: inherit;
            cursor: pointer;
            user-select: none;
            -webkit-user-select: none;
        }
        .toggle-pw:hover { color: #0f172a; }
        .btn-submit {
            width: 100%;
            background: #272d37;
            color: #fff;
            border: none;
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 0.92rem;
            font-weight: 600;
            cursor: pointer;
            margin-top: 4px;
        }
        .btn-submit:hover { background: #0f172a; }
        .links {
            margin-top: 16px;
            text-align: center;
            font-size: 0.83rem;
            line-height: 1.9;
        }
        .links a { color: #1e293b; font-weight: 600; text-decoration: none; }
        .links a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="card">
    <span class="badge">ADMIN &amp; STAFF ONLY</span>
    <div class="brand">
        <h1>BELLA <span>VISTA</span></h1>
        <p>Authorized Management Portal</p>
    </div>

    <?php if ($notice !== ''): ?><div class="alert-ok"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" action="login.php">
        <div class="field">
            <label for="identifier">Administrator Email or Username</label>
            <input type="text" id="identifier" name="identifier" value="<?= htmlspecialchars($identifier) ?>" required autofocus>
        </div>

        <div class="field">
            <label for="password">Password</label>
            <div class="pw-wrap">
                <input type="password" id="password" name="password" required>
                <button type="button" id="togglePwBtn" class="toggle-pw" aria-label="Show password">Show</button>
            </div>
        </div>

        <button type="submit" class="btn-submit">Sign In to Administrator Panel</button>
    </form>

    <div class="links">
        <div><a href="../account_recovery.php?portal=admin">Account Recovery &amp; Modification</a></div>
        <div><a href="register.php">Create Administrator Account</a></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('togglePwBtn');
    const input = document.getElementById('password');
    if (!btn || !input) return;

    btn.addEventListener('click', function (e) {
        e.preventDefault();
        const isHidden = input.type === 'password';
        input.type = isHidden ? 'text' : 'password';
        btn.textContent = isHidden ? 'Hide' : 'Show';
        btn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        input.focus();
    });
});
</script>
</body>
</html>