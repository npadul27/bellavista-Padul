<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$admin = bv_require_admin('login.php');

$error = '';
$success = '';
$name = '';
$email = '';
$username = '';
$role = 'admin';

$targetTable = !empty(bv_auth_table_columns($pdo, 'admins')) ? 'admins' : 'users';
$cols = bv_auth_table_columns($pdo, $targetTable);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_admin') {
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $username = trim((string)($_POST['username'] ?? ''));
    $role = in_array(($_POST['role'] ?? 'admin'), ['admin', 'staff'], true) ? $_POST['role'] : 'admin';
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    if ($name === '' || $email === '' || $password === '') {
        $error = 'Name, email, and password are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email format.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $pwErrors = bv_auth_validate_strong_password($password);
        if (!empty($pwErrors)) {
            $error = 'Weak password. Required: ' . implode(', ', $pwErrors) . '.';
        } else {
            $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$targetTable}` WHERE LOWER(email) = LOWER(:email)");
            $dupStmt->execute([':email' => $email]);
            if ((int)$dupStmt->fetchColumn() > 0) {
                $error = 'An account with this email already exists.';
            } else {
                $data = [];
                if (in_array('full_name', $cols, true)) $data['full_name'] = $name;
                elseif (in_array('name', $cols, true)) $data['name'] = $name;
                if (in_array('email', $cols, true)) $data['email'] = $email;
                if (in_array('username', $cols, true)) $data['username'] = ($username !== '' ? $username : $email);
                if (in_array('role', $cols, true)) $data['role'] = $role;
                elseif (in_array('user_role', $cols, true)) $data['user_role'] = $role;

                $passCol = in_array('password_hash', $cols, true) ? 'password_hash' : 'password';
                $data[$passCol] = password_hash($password, PASSWORD_DEFAULT);

                $fields = array_keys($data);
                $placeholders = array_map(fn($f) => ':' . $f, $fields);
                $sql = "INSERT INTO `{$targetTable}` (`" . implode('`, `', $fields) . "`) VALUES (" . implode(', ', $placeholders) . ")";
                $stmt = $pdo->prepare($sql);
                $params = [];
                foreach ($data as $k => $v) {
                    $params[':' . $k] = $v;
                }
                $stmt->execute($params);

                $success = "New {$role} account ({$email}) created successfully.";
                $name = $email = $username = '';
            }
        }
    }
}

$pendingAccountRequests = 0;
try {
    $chkReqTbl = $pdo->query("SHOW TABLES LIKE 'account_requests'");
    if ($chkReqTbl && $chkReqTbl->rowCount() > 0) {
        $pendingAccountRequests = (int)$pdo->query("
            SELECT COUNT(*) FROM `account_requests`
            WHERE LOWER(COALESCE(`status`, 'pending')) = 'pending'
        ")->fetchColumn();
    }
} catch (PDOException $e) {
    $pendingAccountRequests = 0;
}

$adminList = [];
try {
    if ($targetTable === 'admins') {
        $adminList = $pdo->query("SELECT * FROM admins ORDER BY 1 DESC")->fetchAll(PDO::FETCH_ASSOC);
    } elseif (in_array('role', $cols, true)) {
        $adminList = $pdo->query("SELECT * FROM users WHERE LOWER(role) IN ('admin','staff','superadmin','manager') ORDER BY 1 DESC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    // Ignore
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Accounts | Bella Vista Dining</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#E6EDF5;color:#2F353F;font-family:"Poppins",sans-serif}
        .navbar{background:#fff;border-bottom:1px solid #e5e7eb}
        .navbar-content{max-width:1120px;margin:0 auto;padding:14px 16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px}
        .logo{text-decoration:none;color:#111827;font-family:"Playfair Display",serif;font-size:1.5rem;letter-spacing:.12em;font-weight:700}
        .logo span{color:#E3A857}
        .nav-links{display:flex;gap:18px;align-items:center;flex-wrap:wrap}
        .nav-links a{text-decoration:none;color:#374151;font-size:.88rem;font-weight:500;transition:color .2s ease}
        .nav-links a.active,.nav-links a:hover{color:#c59b5f;font-weight:600}
        .bv-nav-badge{display:inline-block;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;border-radius:999px;padding:1px 7px;font-size:.72rem;font-weight:700;margin-left:4px;line-height:1.3}
        .bv-settings-wrap{position:relative}
        .bv-settings-btn{display:inline-flex;align-items:center;gap:6px;background:#f8fafc;border:1px solid #cbd5e1;color:#1f2937;padding:6px 12px;border-radius:8px;font-size:.85rem;font-weight:600;font-family:inherit;cursor:pointer;transition:background-color .15s ease}
        .bv-settings-btn:hover{background:#f1f5f9}
        .bv-settings-menu{display:none;position:absolute;right:0;top:calc(100% + 8px);min-width:220px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 12px 24px rgba(15,23,42,.14);padding:6px;z-index:50}
        .bv-settings-menu.open{display:block}
        .bv-settings-menu a{display:flex;flex-direction:column;padding:9px 12px;border-radius:7px;text-decoration:none;color:#1f2937}
        .bv-settings-menu a:hover{background:#f8fafc}
        .bv-settings-menu a strong{font-size:.85rem}
        .bv-settings-menu a span{font-size:.74rem;color:#6b7280;font-weight:400}
        .nav-links a.bv-logout-btn{text-decoration:none;color:#dc2626 !important;font-size:.88rem;font-weight:600;transition:color .2s ease}
        .nav-links a.bv-logout-btn:hover{color:#991b1b !important}
        .wrap{max-width:1000px;margin:0 auto;padding:32px 16px}
        .card{background:#fff;border:1px solid #B7C7DA;border-radius:14px;padding:22px;margin-bottom:20px}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
        .field{margin-bottom:12px}
        .field label{display:block;font-size:.83rem;font-weight:600;margin-bottom:5px}
        .pw-wrap{position:relative;display:flex;align-items:center}
        input,select{width:100%;padding:9px 11px;border:1px solid #B7C7DA;border-radius:8px;font-size:.9rem;font-family:inherit}
        .pw-wrap input{padding-right:64px}
        .toggle-pw{position:absolute;right:8px;background:none;border:none;color:#5F6B7C;font-size:.78rem;font-weight:600;cursor:pointer}
        .btn{padding:10px 18px;border:none;border-radius:8px;background:#2F353F;color:#fff;font-weight:600;cursor:pointer}
        .err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;padding:10px 12px;border-radius:8px;font-size:.84rem;margin-bottom:14px}
        .ok{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:10px 12px;border-radius:8px;font-size:.84rem;margin-bottom:14px}
        table{width:100%;border-collapse:collapse;font-size:.86rem}
        th,td{padding:10px;border-bottom:1px solid #e2e8f0;text-align:left}
    </style>
</head>
<body>
<header class="navbar">
    <div class="navbar-content">
        <a href="dashboard.php" class="logo">BELLA <span>VISTA</span></a>
        <nav class="nav-links">
            <a href="dashboard.php">Dashboard</a>
            <a href="reservations.php">Reservations</a>
            <a href="menu.php">Menu</a>
            <a href="tables.php">Tables</a>
            <a href="account_requests.php">
                Account Requests<?php if ($pendingAccountRequests > 0): ?><span class="bv-nav-badge"><?= $pendingAccountRequests ?></span><?php endif; ?>
            </a>
            <div class="bv-settings-wrap">
                <button type="button" class="bv-settings-btn" id="bvSettingsBtn" aria-expanded="false" onclick="toggleBvSettings(event)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="3"></circle>
                        <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l-.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                    </svg>
                    <span>Settings &amp; Privacy</span>
                </button>
                <div class="bv-settings-menu" id="bvSettingsMenu">
                    <a href="change_password.php">
                        <strong>Change Password</strong>
                        <span>Update account password</span>
                    </a>
                    <a href="accounts.php">
                        <strong>Privacy &amp; Role Access</strong>
                        <span>Manage admin &amp; staff roles</span>
                    </a>
                </div>
            </div>
            <a href="../logout.php?role=admin" class="bv-logout-btn">Logout</a>
        </nav>
    </div>
</header>

<div class="wrap">
    <div class="card">
        <h2 style="margin-top:0">Create New Admin / Staff Account</h2>
        <p style="font-size:.86rem;color:#5F6B7C;margin-top:-6px">Passwords must be at least 8 characters with uppercase, lowercase, number, and symbol.</p>

        <?php if ($error !== ''): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <?php if ($success !== ''): ?><div class="ok"><?= htmlspecialchars($success) ?></div><?php endif; ?>

        <form method="POST" action="accounts.php">
            <input type="hidden" name="action" value="create_admin">
            <div class="grid">
                <div class="field">
                    <label>Full Name</label>
                    <input type="text" name="name" value="<?= htmlspecialchars($name) ?>" required>
                </div>
                <div class="field">
                    <label>Email Address</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($email) ?>" required>
                </div>
                <div class="field">
                    <label>Username (optional)</label>
                    <input type="text" name="username" value="<?= htmlspecialchars($username) ?>">
                </div>
                <div class="field">
                    <label>Role</label>
                    <select name="role">
                        <option value="admin" <?= $role === 'admin' ? 'selected' : '' ?>>Admin</option>
                        <option value="staff" <?= $role === 'staff' ? 'selected' : '' ?>>Staff</option>
                    </select>
                </div>
                <div class="field">
                    <label>Strong Password</label>
                    <div class="pw-wrap">
                        <input type="password" id="new_admin_pw" name="password" required>
                        <button type="button" class="toggle-pw" onclick="togglePw('new_admin_pw', this)">Show</button>
                    </div>
                </div>
                <div class="field">
                    <label>Confirm Password</label>
                    <div class="pw-wrap">
                        <input type="password" id="confirm_admin_pw" name="confirm_password" required>
                        <button type="button" class="toggle-pw" onclick="togglePw('confirm_admin_pw', this)">Show</button>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn">Create Admin Account</button>
        </form>
    </div>

    <div class="card">
        <h3 style="margin-top:0">Existing Admin &amp; Staff Accounts</h3>
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($adminList as $item): ?>
                    <tr>
                        <td><?= htmlspecialchars((string)($item['full_name'] ?? $item['name'] ?? $item['username'] ?? 'Admin')) ?></td>
                        <td><?= htmlspecialchars((string)($item['email'] ?? '')) ?></td>
                        <td><strong><?= strtoupper(htmlspecialchars((string)($item['role'] ?? 'admin'))) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
function toggleBvSettings(e) {
    e.stopPropagation();
    const menu = document.getElementById('bvSettingsMenu');
    const btn = document.getElementById('bvSettingsBtn');
    if (!menu || !btn) return;
    const isOpen = menu.classList.toggle('open');
    btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}
document.addEventListener('click', function () {
    const menu = document.getElementById('bvSettingsMenu');
    const btn = document.getElementById('bvSettingsBtn');
    if (menu) menu.classList.remove('open');
    if (btn) btn.setAttribute('aria-expanded', 'false');
});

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