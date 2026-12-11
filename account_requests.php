<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$admin = bv_require_admin('login.php');

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reqId = (int)($_POST['request_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');

    if ($reqId > 0 && in_array($decision, ['approve', 'reject'], true)) {
        $stmt = $pdo->prepare("SELECT * FROM `account_requests` WHERE `request_id` = :id LIMIT 1");
        $stmt->execute([':id' => $reqId]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            $errorMsg = 'Request not found.';
        } elseif (($req['status'] ?? '') !== 'Pending') {
            $errorMsg = 'This request has already been processed.';
        } else {
            $portal = (($req['portal'] ?? 'customer') === 'admin') ? 'admin' : 'customer';
            $reqType = (string)($req['request_type'] ?? '');
            $accId = !empty($req['account_id']) ? (int)$req['account_id'] : 0;
            $currIdent = (string)($req['current_identifier'] ?? '');

            $meta = [];
            $rawReason = (string)($req['reason'] ?? '');
            if (preg_match('/^\[REG_META:(\{.*?\})\]\s*(.*)$/s', $rawReason, $m)) {
                $decoded = json_decode($m[1], true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }

            if ($decision === 'approve') {
                if ($reqType === 'New Account Registration' && $portal === 'admin') {
                    $targetTable = null;
                    $preferredTbl = (string)($meta['target_table'] ?? '');
                    $candidates = $preferredTbl !== '' ? [$preferredTbl, 'admins', 'users'] : ['admins', 'users'];

                    foreach ($candidates as $tbl) {
                        $cols = bv_auth_table_columns($pdo, $tbl);
                        if (!empty($cols)) {
                            $targetTable = [$tbl, $cols];
                            break;
                        }
                    }

                    if ($targetTable !== null) {
                        [$tbl, $cols] = $targetTable;
                        $reqEmail = trim((string)($req['requested_email'] ?? $currIdent));
                        $reqUser = trim((string)($req['requested_username'] ?? ''));
                        $reqName = trim((string)($req['requested_name'] ?? ''));
                        $fName = trim((string)($meta['first_name'] ?? ''));
                        $mInit = trim((string)($meta['middle_initial'] ?? ''));
                        $lName = trim((string)($meta['last_name'] ?? ''));
                        $roleVal = trim((string)($meta['role'] ?? 'admin'));

                        $alreadyExists = false;
                        if ($reqEmail !== '' && in_array('email', $cols, true)) {
                            $chk = $pdo->prepare("SELECT 1 FROM `{$tbl}` WHERE LOWER(email) = LOWER(:em) LIMIT 1");
                            $chk->execute([':em' => $reqEmail]);
                            $alreadyExists = (bool)$chk->fetchColumn();
                        }

                        if (!$alreadyExists) {
                            $insCols = [];
                            $insVals = [];
                            $insParams = [];

                            if ($fName !== '' && in_array('first_name', $cols, true)) {
                                $insCols[] = '`first_name`';
                                $insVals[] = ':fn';
                                $insParams[':fn'] = $fName;
                            }
                            if (in_array('middle_initial', $cols, true)) {
                                $insCols[] = '`middle_initial`';
                                $insVals[] = ':mi';
                                $insParams[':mi'] = ($mInit !== '' ? $mInit : null);
                            }
                            if ($lName !== '' && in_array('last_name', $cols, true)) {
                                $insCols[] = '`last_name`';
                                $insVals[] = ':ln';
                                $insParams[':ln'] = $lName;
                            }
                            if ($reqName !== '') {
                                if (in_array('full_name', $cols, true)) {
                                    $insCols[] = '`full_name`';
                                    $insVals[] = ':fulln';
                                    $insParams[':fulln'] = $reqName;
                                } elseif (in_array('name', $cols, true)) {
                                    $insCols[] = '`name`';
                                    $insVals[] = ':fulln';
                                    $insParams[':fulln'] = $reqName;
                                }
                            }
                            if ($reqUser !== '' && in_array('username', $cols, true)) {
                                $insCols[] = '`username`';
                                $insVals[] = ':un';
                                $insParams[':un'] = $reqUser;
                            }
                            if ($reqEmail !== '' && in_array('email', $cols, true)) {
                                $insCols[] = '`email`';
                                $insVals[] = ':em';
                                $insParams[':em'] = $reqEmail;
                            }

                            $passCol = in_array('password_hash', $cols, true) ? 'password_hash'
                                : (in_array('password', $cols, true) ? 'password' : null);
                            if ($passCol !== null && !empty($req['new_password_hash'])) {
                                $insCols[] = "`{$passCol}`";
                                $insVals[] = ':ph';
                                $insParams[':ph'] = (string)$req['new_password_hash'];
                            }

                            if (in_array('role', $cols, true)) {
                                $insCols[] = '`role`';
                                $insVals[] = ':rl';
                                $insParams[':rl'] = $roleVal;
                            } elseif (in_array('user_role', $cols, true)) {
                                $insCols[] = '`user_role`';
                                $insVals[] = ':rl';
                                $insParams[':rl'] = $roleVal;
                            }

                            if (!empty($insCols)) {
                                $sqlIns = "INSERT INTO `{$tbl}` (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")";
                                $stmtIns = $pdo->prepare($sqlIns);
                                $stmtIns->execute($insParams);
                            }
                        }
                    }
                } else {
                    $acc = null;
                    if ($accId > 0) {
                        $tables = ($portal === 'admin') ? ['admins', 'users'] : ['users', 'customers'];
                        foreach ($tables as $tbl) {
                            $cols = bv_auth_table_columns($pdo, $tbl);
                            if (empty($cols)) {
                                continue;
                            }
                            $idCol = in_array('admin_id', $cols, true) ? 'admin_id'
                                : (in_array('user_id', $cols, true) ? 'user_id'
                                : (in_array('customer_id', $cols, true) ? 'customer_id' : 'id'));
                            $stmtAcc = $pdo->prepare("SELECT * FROM `{$tbl}` WHERE `{$idCol}` = :aid LIMIT 1");
                            $stmtAcc->execute([':aid' => $accId]);
                            $row = $stmtAcc->fetch(PDO::FETCH_ASSOC);
                            if ($row) {
                                $passCol = in_array('password_hash', $cols, true) ? 'password_hash' : 'password';
                                $acc = [
                                    'table'    => $tbl,
                                    'id_col'   => $idCol,
                                    'pass_col' => $passCol,
                                    'cols'     => $cols,
                                    'id'       => (int)($row[$idCol] ?? 0),
                                ];
                                break;
                            }
                        }
                    }

                    if ($acc === null && $currIdent !== '') {
                        $found = bv_auth_find_account($pdo, $currIdent, $portal);
                        if ($found && empty($found['_wrong_portal']) && !empty($found['id'])) {
                            $acc = $found;
                        }
                    }

                    if ($acc !== null && !empty($acc['table']) && !empty($acc['id_col']) && !empty($acc['id'])) {
                        $updates = [];
                        $params = [':uid' => (int)$acc['id']];
                        $cols = $acc['cols'] ?? [];

                        if (!empty($req['requested_name'])) {
                            if (in_array('full_name', $cols, true)) {
                                $updates[] = "`full_name` = :rname";
                                $params[':rname'] = (string)$req['requested_name'];
                            } elseif (in_array('name', $cols, true)) {
                                $updates[] = "`name` = :rname";
                                $params[':rname'] = (string)$req['requested_name'];
                            }
                        }

                        if (!empty($req['requested_email']) && in_array('email', $cols, true)) {
                            $updates[] = "`email` = :remail";
                            $params[':remail'] = (string)$req['requested_email'];
                        }

                        if (!empty($req['requested_username']) && in_array('username', $cols, true)) {
                            $updates[] = "`username` = :ruser";
                            $params[':ruser'] = (string)$req['requested_username'];
                        }

                        if (!empty($req['new_password_hash']) && !empty($acc['pass_col'])) {
                            $updates[] = "`{$acc['pass_col']}` = :rpass";
                            $params[':rpass'] = (string)$req['new_password_hash'];
                        }

                        if (!empty($updates)) {
                            $sqlUpd = "UPDATE `{$acc['table']}` SET " . implode(', ', $updates) . " WHERE `{$acc['id_col']}` = :uid";
                            $stmtUpd = $pdo->prepare($sqlUpd);
                            $stmtUpd->execute($params);
                        }
                    }
                }

                $notifMsg = ($reqType === 'New Account Registration')
                    ? 'Your new account has been approved by the admin. You can now sign in to the portal.'
                    : 'Your account request has been approved by the admin. You can now sign in using your updated account.';
                $stmtDone = $pdo->prepare("
                    UPDATE `account_requests`
                    SET `status` = 'Approved',
                        `notification_message` = :msg,
                        `is_seen` = 0,
                        `reviewed_at` = NOW()
                    WHERE `request_id` = :id
                ");
                $stmtDone->execute([
                    ':msg' => $notifMsg,
                    ':id'  => $reqId,
                ]);
                $successMsg = "Request #{$reqId} has been approved and notification has been sent.";
            } else {
                $notifMsg = 'Your account request was rejected by the admin. Please contact the admin if you have questions.';
                $stmtRej = $pdo->prepare("
                    UPDATE `account_requests`
                    SET `status` = 'Rejected',
                        `notification_message` = :msg,
                        `is_seen` = 0,
                        `reviewed_at` = NOW()
                    WHERE `request_id` = :id
                ");
                $stmtRej->execute([
                    ':msg' => $notifMsg,
                    ':id'  => $reqId,
                ]);
                $successMsg = "Request #{$reqId} has been rejected and notification has been sent.";
            }
        }
    }
}

$pendingAccountRequests = 0;
$stmtList = $pdo->query("SELECT * FROM `account_requests` ORDER BY `request_id` DESC");
$requests = $stmtList->fetchAll(PDO::FETCH_ASSOC) ?: [];
foreach ($requests as $reqRow) {
    if (strtolower(trim((string)($reqRow['status'] ?? 'pending'))) === 'pending') {
        $pendingAccountRequests++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Requests Approval | Bella Vista Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            background: #E6EDF5;
            color: #0f172a;
            font-family: "Poppins", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            line-height: 1.5;
        }
        .navbar {
            background-color: #ffffff;
            border-bottom: 1px solid #e5e7eb;
        }
        .navbar-content {
            max-width: 1120px;
            margin: 0 auto;
            padding: 14px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
        }
        .logo {
            text-decoration: none;
            color: #111827;
            font-family: "Playfair Display", Georgia, serif;
            font-size: 1.5rem;
            letter-spacing: 0.12em;
            font-weight: 700;
        }
        .logo span {
            color: #E3A857;
        }
        .nav-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }
        .nav-links a {
            text-decoration: none;
            color: #374151;
            font-size: 0.88rem;
            font-weight: 500;
            transition: color 0.2s ease;
        }
        .nav-links a:hover,
        .nav-links a.active {
            color: #c59b5f;
            font-weight: 600;
        }
        .bv-nav-badge {
            display: inline-block;
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
            border-radius: 999px;
            padding: 1px 7px;
            font-size: 0.72rem;
            font-weight: 700;
            margin-left: 4px;
            line-height: 1.3;
        }
        .bv-settings-wrap {
            position: relative;
        }
        .bv-settings-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            color: #1f2937;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }
        .bv-settings-btn:hover {
            background: #f1f5f9;
        }
        .bv-settings-menu {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 8px);
            min-width: 220px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            box-shadow: 0 12px 24px rgba(15, 23, 42, 0.14);
            padding: 6px;
            z-index: 50;
        }
        .bv-settings-menu.open {
            display: block;
        }
        .bv-settings-menu a {
            display: flex;
            flex-direction: column;
            padding: 9px 12px;
            border-radius: 7px;
            text-decoration: none;
            color: #1f2937;
        }
        .bv-settings-menu a:hover {
            background: #f8fafc;
        }
        .bv-settings-menu a strong {
            font-size: 0.85rem;
        }
        .bv-settings-menu a span {
            font-size: 0.74rem;
            color: #6b7280;
            font-weight: 400;
        }
        .nav-links a.bv-logout-btn {
            text-decoration: none;
            color: #dc2626 !important;
            font-size: 0.88rem;
            font-weight: 600;
            transition: color 0.2s ease;
        }
        .nav-links a.bv-logout-btn:hover {
            color: #991b1b !important;
        }
        .page-shell {
            padding: 28px 16px 64px;
        }
        .wrap {
            max-width: 1120px;
            margin: 0 auto;
            background: #fff;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            padding: 24px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.05);
        }
        .top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }
        h1 { margin: 0; font-size: 1.35rem; }
        .sub-links {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .sub-links a {
            text-decoration: none;
            color: #1e293b;
            font-weight: 600;
            font-size: 0.82rem;
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            padding: 7px 12px;
            border-radius: 8px;
        }
        .sub-links a:hover {
            background: #f1f5f9;
        }
        .alert-ok { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; padding: 10px 12px; border-radius: 8px; font-size: 0.84rem; margin-bottom: 14px; }
        .alert-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 10px 12px; border-radius: 8px; font-size: 0.84rem; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.83rem; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 10px 8px; text-align: left; vertical-align: top; }
        th { background: #f8fafc; font-weight: 600; }
        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        .b-pending { background: #fef3c7; color: #92400e; }
        .b-approved { background: #d1fae5; color: #065f46; }
        .b-rejected { background: #fee2e2; color: #991b1b; }
        .btn-app {
            background: #059669;
            color: #fff;
            border: none;
            padding: 6px 10px;
            border-radius: 7px;
            font-weight: 600;
            font-size: 0.78rem;
            cursor: pointer;
        }
        .btn-rej {
            background: #dc2626;
            color: #fff;
            border: none;
            padding: 6px 10px;
            border-radius: 7px;
            font-weight: 600;
            font-size: 0.78rem;
            cursor: pointer;
        }
    </style>
</head>
<body>

<header class="navbar">
    <div class="navbar-content">
        <a href="dashboard.php" class="logo">
            BELLA <span>VISTA</span>
        </a>
        <nav class="nav-links">
            <a href="dashboard.php">Dashboard</a>
            <a href="reservations.php">Reservations</a>
            <a href="menu.php">Menu</a>
            <a href="tables.php">Tables</a>
            <a href="account_requests.php" class="active">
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

<div class="page-shell">
<div class="wrap">
    <div class="top">
        <div>
            <h1>Account Recovery &amp; Change Requests</h1>
            <div style="font-size:0.83rem;color:#475569;">Logged in as: <strong><?= htmlspecialchars((string)($admin['name'] ?? 'Admin')) ?></strong></div>
        </div>
        <div class="sub-links">
            <a href="accounts.php">Accounts</a>
        </div>
    </div>

    <?php if ($successMsg !== ''): ?><div class="alert-ok"><?= htmlspecialchars($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?= htmlspecialchars($errorMsg) ?></div><?php endif; ?>

    <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Portal &amp; Type</th>
                    <th>Current Account</th>
                    <th>Requested Changes</th>
                    <th>Status &amp; Notification</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($requests)): ?>
                    <tr><td colspan="6" style="text-align:center;color:#64748b;padding:20px;">No account requests at the moment.</td></tr>
                <?php else: ?>
                    <?php foreach ($requests as $r): ?>
                        <?php
                        $st = (string)($r['status'] ?? 'Pending');
                        $badgeClass = ($st === 'Approved') ? 'b-approved' : (($st === 'Rejected') ? 'b-rejected' : 'b-pending');
                        $cleanReason = preg_replace('/^\[REG_META:\{.*?\}\]\s*/s', '', (string)($r['reason'] ?? ''));
                        ?>
                        <tr>
                            <td>#<?= (int)$r['request_id'] ?></td>
                            <td>
                                <div><strong><?= htmlspecialchars(strtoupper((string)$r['portal'])) ?></strong></div>
                                <div><?= htmlspecialchars((string)$r['request_type']) ?></div>
                            </td>
                            <td><?= htmlspecialchars((string)$r['current_identifier']) ?></td>
                            <td>
                                <?php if (!empty($r['requested_name'])): ?><div>Name: <strong><?= htmlspecialchars((string)$r['requested_name']) ?></strong></div><?php endif; ?>
                                <?php if (!empty($r['requested_email'])): ?><div>Email: <strong><?= htmlspecialchars((string)$r['requested_email']) ?></strong></div><?php endif; ?>
                                <?php if (!empty($r['requested_username'])): ?><div>Username: <strong><?= htmlspecialchars((string)$r['requested_username']) ?></strong></div><?php endif; ?>
                                <?php if (!empty($r['new_password_hash'])): ?><div>New Password: <em>[Set / Hashed]</em></div><?php endif; ?>
                                <?php if ($cleanReason !== ''): ?><div style="color:#475569;">Reason: <?= htmlspecialchars($cleanReason) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($st) ?></span>
                                <div style="margin-top:5px;color:#334155;"><?= htmlspecialchars((string)($r['notification_message'] ?? '')) ?></div>
                            </td>
                            <td>
                                <?php if ($st === 'Pending'): ?>
                                    <form method="POST" style="display:flex;gap:6px;">
                                        <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                                        <button type="submit" name="decision" value="approve" class="btn-app">Approve</button>
                                        <button type="submit" name="decision" value="reject" class="btn-rej">Reject</button>
                                    </form>
                                <?php else: ?>
                                    <span style="color:#64748b;">Reviewed</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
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
</script>
</body>
</html>