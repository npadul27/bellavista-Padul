<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/auth.php';

$portal = strtolower(trim((string)($_GET['portal'] ?? $_POST['portal'] ?? 'customer')));
if (!in_array($portal, ['customer', 'admin'], true)) {
    $portal = 'customer';
}

$error = '';
$notice = '';
$requestType = trim((string)($_POST['request_type'] ?? 'Forgot Password / Account Recovery'));
$currentIdentifier = trim((string)($_POST['current_identifier'] ?? ''));
$newFullName = trim((string)($_POST['new_full_name'] ?? ''));
$newEmail = trim((string)($_POST['new_email'] ?? ''));
$newUsername = trim((string)($_POST['new_username'] ?? ''));
$notes = trim((string)($_POST['notes'] ?? ''));

function bv_find_target_account_row(PDO $pdo, string $identifier, string $portal): ?array
{
    $tables = ($portal === 'admin') ? ['admins', 'users'] : ['users', 'customers'];
    foreach ($tables as $tbl) {
        $cols = bv_auth_table_columns($pdo, $tbl);
        if (empty($cols)) {
            continue;
        }

        $idCol = in_array('id', $cols, true) ? 'id' : (in_array('user_id', $cols, true) ? 'user_id' : null);
        if ($idCol === null) {
            continue;
        }

        $whereParts = [];
        $params = [':ident' => strtolower($identifier)];

        if (in_array('email', $cols, true)) {
            $whereParts[] = 'LOWER(email) = :ident';
        }
        if (in_array('username', $cols, true)) {
            $whereParts[] = 'LOWER(username) = :ident';
        }

        if (empty($whereParts)) {
            continue;
        }

        $sql = "SELECT * FROM `{$tbl}` WHERE (" . implode(' OR ', $whereParts) . ")";
        if ($tbl === 'users') {
            if (in_array('role', $cols, true)) {
                $sql .= ($portal === 'admin')
                    ? " AND LOWER(COALESCE(role, '')) IN ('admin', 'staff', 'administrator')"
                    : " AND LOWER(COALESCE(role, 'customer')) NOT IN ('admin', 'staff', 'administrator')";
            } elseif (in_array('user_role', $cols, true)) {
                $sql .= ($portal === 'admin')
                    ? " AND LOWER(COALESCE(user_role, '')) IN ('admin', 'staff', 'administrator')"
                    : " AND LOWER(COALESCE(user_role, 'customer')) NOT IN ('admin', 'staff', 'administrator')";
            }
        }
        $sql .= " LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'table' => $tbl,
                'cols'  => $cols,
                'idCol' => $idCol,
                'row'   => $row,
            ];
        }
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPassword = (string)($_POST['new_password'] ?? '');
    $isForgotPassword = (stripos($requestType, 'forgot password') !== false || stripos($requestType, 'password') !== false);

    if ($currentIdentifier === '') {
        $error = 'Please enter your current email address or username.';
    } elseif ($isForgotPassword && $newPassword === '') {
        $error = 'Please enter your new password.';
    } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
        $error = 'New password must be at least 6 characters long.';
    } elseif ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid new email address.';
    } else {
        $found = bv_find_target_account_row($pdo, $currentIdentifier, $portal);

        if ($found === null) {
            $error = 'No matching account was found for that email address or username.';
        } else {
            $tbl = $found['table'];
            $cols = $found['cols'];
            $idCol = $found['idCol'];
            $row = $found['row'];
            $rowId = $row[$idCol];

            $passCol = in_array('password_hash', $cols, true) ? 'password_hash'
                : (in_array('password', $cols, true) ? 'password' : null);

            if ($isForgotPassword && $passCol === null) {
                $error = 'No password column was found on the account table.';
            } else {
                try {
                    $updates = [];
                    $params = [':id' => $rowId];

                    if ($newPassword !== '' && $passCol !== null) {
                        $updates[] = "`{$passCol}` = :phash";
                        $params[':phash'] = password_hash($newPassword, PASSWORD_DEFAULT);
                    }

                    if ($newFullName !== '') {
                        if (in_array('full_name', $cols, true)) {
                            $updates[] = "`full_name` = :fname";
                            $params[':fname'] = $newFullName;
                        } elseif (in_array('name', $cols, true)) {
                            $updates[] = "`name` = :fname";
                            $params[':fname'] = $newFullName;
                        }
                    }

                    if ($newEmail !== '' && in_array('email', $cols, true)) {
                        $updates[] = "`email` = :email";
                        $params[':email'] = $newEmail;
                    }

                    if ($newUsername !== '' && in_array('username', $cols, true)) {
                        $updates[] = "`username` = :uname";
                        $params[':uname'] = $newUsername;
                    }

                    if (empty($updates)) {
                        $error = 'No account fields were updated. Please provide a new password or account detail.';
                    } else {
                        $sql = "UPDATE `{$tbl}` SET " . implode(', ', $updates) . " WHERE `{$idCol}` = :id";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($params);

                        $notice = ($newPassword !== '')
                            ? 'Your password has been updated immediately. You may now sign in with your new password.'
                            : 'Your account details have been updated immediately.';

                        $currentIdentifier = '';
                        $newFullName = '';
                        $newEmail = '';
                        $newUsername = '';
                        $notes = '';
                    }
                } catch (Throwable $e) {
                    $error = 'Unable to update account: ' . $e->getMessage();
                }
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
    <title>Account Recovery &amp; Modification | Bella Vista</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            background: #E6EDF5;
            color: #2F353F;
            font-family: "Poppins", sans-serif;
            padding: 28px 16px;
            display: flex;
            justify-content: center;
        }
        .card {
            width: 100%;
            max-width: 560px;
            background: #FFFFFF;
            border: 1px solid #B7C7DA;
            border-radius: 16px;
            padding: 28px 26px;
            box-shadow: 0 14px 30px rgba(47, 53, 63, 0.08);
            height: fit-content;
        }
        h1 { margin: 0 0 6px; font-size: 1.5rem; color: #1E293B; }
        .sub { margin: 0 0 18px; font-size: 0.86rem; color: #5F6B7C; }
        .alert-err {
            background: #FEF2F2;
            color: #991B1B;
            border: 1px solid #FECACA;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 0.84rem;
            margin-bottom: 14px;
        }
        .alert-ok {
            background: #ECFDF5;
            color: #065F46;
            border: 1px solid #A7F3D0;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 0.84rem;
            margin-bottom: 14px;
        }
        .field { margin-bottom: 13px; }
        .field label {
            display: block;
            font-size: 0.84rem;
            font-weight: 600;
            margin-bottom: 5px;
            color: #1E293B;
            user-select: none;
            -webkit-user-select: none;
        }
        .field input, .field select {
            width: 100%;
            padding: 10px 12px;
            border: 1.5px solid #CBD5E1;
            border-radius: 10px;
            font-size: 0.88rem;
            font-family: inherit;
            background: #FFFFFF;
        }
        .pw-wrap { position: relative; display: flex; align-items: center; }
        .pw-wrap input { padding-right: 68px; }
        .toggle-pw {
            position: relative;
            z-index: 2;
            margin-left: -62px;
            width: 56px;
            height: 34px;
            background: transparent;
            border: none;
            color: #475569;
            font-weight: 600;
            font-size: 0.82rem;
            cursor: pointer;
            user-select: none;
            -webkit-user-select: none;
        }
        .actions { display: flex; gap: 10px; margin-top: 14px; }
        .btn-primary {
            background: #334155;
            color: #FFFFFF;
            border: none;
            padding: 11px 16px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.88rem;
            cursor: pointer;
        }
        .btn-primary:hover { background: #1E293B; }
        .back { margin-top: 16px; font-size: 0.84rem; }
        .back a { color: #1E293B; font-weight: 600; text-decoration: none; }
        .back a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="card">
    <h1>Account Recovery &amp; Modification</h1>
    <p class="sub">Portal: <strong><?= strtoupper(htmlspecialchars($portal)) ?></strong> &mdash; Reset your password or update account details immediately.</p>

    <?php if ($notice !== ''): ?><div class="alert-ok"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" action="account_recovery.php?portal=<?= urlencode($portal) ?>">
        <input type="hidden" name="portal" value="<?= htmlspecialchars($portal) ?>">

        <div class="field">
            <label for="request_type">Request Type</label>
            <select id="request_type" name="request_type">
                <option value="Forgot Password / Account Recovery" <?= $requestType === 'Forgot Password / Account Recovery' ? 'selected' : '' ?>>Forgot Password / Account Recovery</option>
                <option value="Update Account Details" <?= $requestType === 'Update Account Details' ? 'selected' : '' ?>>Update Account Details</option>
            </select>
        </div>

        <div class="field">
            <label for="current_identifier">Current Email Address or Username *</label>
            <input type="text" id="current_identifier" name="current_identifier" value="<?= htmlspecialchars($currentIdentifier) ?>" required>
        </div>

        <div class="field">
            <label for="new_full_name">New Full Name (if applicable)</label>
            <input type="text" id="new_full_name" name="new_full_name" value="<?= htmlspecialchars($newFullName) ?>">
        </div>

        <div class="field">
            <label for="new_email">New Email Address (if applicable)</label>
            <input type="email" id="new_email" name="new_email" value="<?= htmlspecialchars($newEmail) ?>">
        </div>

        <div class="field">
            <label for="new_username">New Username (if applicable)</label>
            <input type="text" id="new_username" name="new_username" value="<?= htmlspecialchars($newUsername) ?>">
        </div>

        <div class="field">
            <label for="new_password">New Password (for reset or update)</label>
            <div class="pw-wrap">
                <input type="password" id="new_password" name="new_password" placeholder="At least 6 characters">
                <button type="button" id="toggleNewPwBtn" class="toggle-pw" aria-label="Show password">Show</button>
            </div>
        </div>

        <div class="field">
            <label for="notes">Reason or Notes (optional)</label>
            <input type="text" id="notes" name="notes" value="<?= htmlspecialchars($notes) ?>" placeholder="e.g., Forgotten password">
        </div>

        <div class="actions">
            <button type="submit" class="btn-primary">Update Password / Account</button>
        </div>
    </form>

    <div class="back">
        <a href="<?= $portal === 'admin' ? 'admin/login.php' : 'login.php' ?>">&larr; Return to <?= $portal === 'admin' ? 'Administrator' : 'Customer' ?> Sign In</a>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('toggleNewPwBtn');
    const input = document.getElementById('new_password');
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