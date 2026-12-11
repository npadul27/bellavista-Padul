<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$loggedAdmin = $_SESSION['bv_admin'] ?? null;
$identifier = $loggedAdmin ? ($loggedAdmin['email'] !== '' ? $loggedAdmin['email'] : $loggedAdmin['username']) : '';
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim((string)($_POST['identifier'] ?? $identifier));
    $currentPw = (string)($_POST['current_password'] ?? '');
    $newPw = (string)($_POST['new_password'] ?? '');
    $confirmPw = (string)($_POST['confirm_password'] ?? '');

    if ($identifier === '' || $currentPw === '' || $newPw === '' || $confirmPw === '') {
        $error = 'Please fill in all fields.';
    } elseif ($newPw !== $confirmPw) {
        $error = 'New password and confirmation do not match.';
    } elseif ($currentPw === $newPw) {
        $error = 'New password must be different from the current password.';
    } else {
        $pwErrors = bv_auth_validate_strong_password($newPw);
        if (!empty($pwErrors)) {
            $error = 'Weak password. Required: ' . implode(', ', $pwErrors) . '.';
        } else {
            $acc = bv_auth_find_account($pdo, $identifier, 'admin');
            if (!$acc || !empty($acc['_wrong_portal'])) {
                $error = 'Admin/Staff account not found.';
            } elseif (!bv_auth_verify_password($currentPw, $acc['hash'])) {
                $error = 'Current password is incorrect.';
            } else {
                $newHash = password_hash($newPw, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE `{$acc['table']}` SET `{$acc['pass_col']}` = :hash WHERE `{$acc['id_col']}` = :id");
                $upd->execute([':hash' => $newHash, ':id' => $acc['id']]);
                $success = 'Admin password updated successfully!';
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
    <title>Change Admin Password | Bella Vista Dining</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#E6EDF5;font-family:"Poppins",sans-serif;color:#2F353F;padding:16px}
        .card{width:100%;max-width:440px;background:#fff;border-radius:16px;padding:28px;box-shadow:0 16px 36px rgba(0,0,0,.25)}
        .logo{text-align:center;font-family:"Playfair Display",serif;font-size:1.7rem;font-weight:700;letter-spacing:.1em;margin:0}
        .logo span{color:#E3A857}
        .sub{text-align:center;color:#5F6B7C;font-size:.86rem;margin:6px 0 18px}
        .field{margin-bottom:13px}
        .field label{display:block;font-size:.83rem;font-weight:600;margin-bottom:5px}
        .pw-wrap{position:relative;display:flex;align-items:center}
        input{width:100%;padding:10px 12px;border:1px solid #B7C7DA;border-radius:8px;font-size:.9rem;font-family:inherit}
        .pw-wrap input{padding-right:64px}
        .toggle-pw{position:absolute;right:8px;background:none;border:none;color:#5F6B7C;font-size:.78rem;font-weight:600;cursor:pointer}
        .hint{font-size:.75rem;color:#5F6B7C;margin-top:4px}
        .btn{width:100%;padding:11px;border:none;border-radius:8px;background:#2F353F;color:#fff;font-size:.92rem;font-weight:600;cursor:pointer;margin-top:4px}
        .err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;padding:10px 12px;border-radius:8px;font-size:.83rem;margin-bottom:14px}
        .ok{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:10px 12px;border-radius:8px;font-size:.83rem;margin-bottom:14px}
        .links{text-align:center;margin-top:14px;font-size:.84rem;color:#5F6B7C}
        .links a{color:#2F353F;font-weight:600;text-decoration:none}
    </style>
</head>
<body>
<div class="card">
    <h1 class="logo">BELLA <span>VISTA</span></h1>
    <p class="sub">Change Admin / Staff Password</p>

    <?php if ($error !== ''): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="ok"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <form method="POST" action="change_password.php">
        <div class="field">
            <label>Admin Email or Username</label>
            <input type="text" name="identifier" value="<?= htmlspecialchars($identifier) ?>" <?= $loggedAdmin ? 'readonly' : '' ?> required>
        </div>
        <div class="field">
            <label>Current Password</label>
            <div class="pw-wrap">
                <input type="password" id="adm_cur_pw" name="current_password" required>
                <button type="button" class="toggle-pw" onclick="togglePw('adm_cur_pw', this)">Show</button>
            </div>
        </div>
        <div class="field">
            <label>New Strong Password</label>
            <div class="pw-wrap">
                <input type="password" id="adm_new_pw" name="new_password" required>
                <button type="button" class="toggle-pw" onclick="togglePw('adm_new_pw', this)">Show</button>
            </div>
            <div class="hint">Min. 8 chars with uppercase, lowercase, number, and symbol (!@#$%).</div>
        </div>
        <div class="field">
            <label>Confirm New Password</label>
            <div class="pw-wrap">
                <input type="password" id="adm_conf_pw" name="confirm_password" required>
                <button type="button" class="toggle-pw" onclick="togglePw('adm_conf_pw', this)">Show</button>
            </div>
        </div>
        <button type="submit" class="btn">Update Admin Password</button>
    </form>

    <div class="links">
        <a href="dashboard.php">Dashboard</a> &bull;
        <a href="login.php">Admin Login</a>
    </div>
</div>
<script>
function togglePw(id, btn) {
    const el = document.getElementById(id);
    if (!el) return;
    const isHidden = el.type === 'password';
    el.type = isHidden ? 'text' : 'password';
    btn.textContent = isHidden ? 'Hide' : 'Show';
}
</script>
</body>
</html>