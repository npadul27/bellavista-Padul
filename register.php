<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$error = '';
$firstName = '';
$middleInitial = '';
$lastName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName = trim((string)($_POST['first_name'] ?? ''));
    $middleInitial = strtoupper(trim((string)($_POST['middle_initial'] ?? '')));
    $middleInitial = rtrim($middleInitial, '.');
    $lastName = trim((string)($_POST['last_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($firstName === '' || $lastName === '' || $email === '' || $password === '') {
        $error = 'Please complete all required fields (First Name, Last Name, Email Address, and Password).';
    } elseif ($middleInitial !== '' && (!ctype_alpha($middleInitial) || strlen($middleInitial) > 2)) {
        $error = 'Middle Initial must contain letters only (up to 2 characters).';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } else {
        $nameParts = [$firstName];
        if ($middleInitial !== '') {
            $nameParts[] = $middleInitial . '.';
        }
        $nameParts[] = $lastName;
        $fullName = implode(' ', $nameParts);

        try {
            $targetTable = null;
            foreach (['admins', 'users'] as $tbl) {
                $cols = bv_auth_table_columns($pdo, $tbl);
                if (!empty($cols)) {
                    $targetTable = [$tbl, $cols];
                    break;
                }
            }

            if ($targetTable === null) {
                $error = 'No administrator or user table was found in the database.';
            } else {
                [$tbl, $cols] = $targetTable;

                $emailExistsInUsers = false;
                if (in_array('email', $cols, true)) {
                    $chkEmail = $pdo->prepare("SELECT 1 FROM `{$tbl}` WHERE LOWER(email) = LOWER(:email) LIMIT 1");
                    $chkEmail->execute([':email' => $email]);
                    $emailExistsInUsers = (bool)$chkEmail->fetchColumn();
                }

                $pendingExists = false;
                $chkReq = $pdo->prepare("
                    SELECT 1 FROM `account_requests`
                    WHERE `portal` = 'admin'
                      AND `status` = 'Pending'
                      AND (
                            LOWER(COALESCE(`current_identifier`, '')) = LOWER(:email)
                         OR LOWER(COALESCE(`requested_email`, '')) = LOWER(:email)
                      )
                    LIMIT 1
                ");
                $chkReq->execute([':email' => $email]);
                $pendingExists = (bool)$chkReq->fetchColumn();

                if ($emailExistsInUsers) {
                    $error = 'An account with that email address already exists.';
                } elseif ($pendingExists) {
                    $error = 'A pending registration request with that email address is already waiting for admin approval.';
                } else {
                    $generatedUsername = '';
                    $emailPrefix = strstr($email, '@', true);
                    $baseRaw = $emailPrefix !== false ? $emailPrefix : ($firstName . '_' . $lastName);
                    $baseUser = preg_replace('/[^a-zA-Z0-9_]/', '', strtolower($baseRaw));
                    if ($baseUser === '') {
                        $baseUser = 'admin';
                    }
                    $baseUser = substr($baseUser, 0, 24);
                    $candidate = $baseUser;
                    $suffix = 1;

                    $hasUserCol = in_array('username', $cols, true);
                    $chkUser = $hasUserCol
                        ? $pdo->prepare("SELECT 1 FROM `{$tbl}` WHERE LOWER(username) = LOWER(:u) LIMIT 1")
                        : null;
                    $chkReqUser = $pdo->prepare("
                        SELECT 1 FROM `account_requests`
                        WHERE `status` = 'Pending' AND LOWER(COALESCE(`requested_username`, '')) = LOWER(:u)
                        LIMIT 1
                    ");

                    while (true) {
                        $takenInMain = false;
                        if ($chkUser) {
                            $chkUser->execute([':u' => $candidate]);
                            $takenInMain = (bool)$chkUser->fetchColumn();
                        }
                        $chkReqUser->execute([':u' => $candidate]);
                        $takenInReq = (bool)$chkReqUser->fetchColumn();

                        if (!$takenInMain && !$takenInReq) {
                            break;
                        }
                        $suffixStr = (string)$suffix;
                        $candidate = substr($baseUser, 0, max(1, 30 - strlen($suffixStr))) . $suffixStr;
                        $suffix++;
                    }
                    $generatedUsername = $candidate;

                    $existingCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                    // Bootstrap first admin if table is completely empty
                    if ($existingCount === 0) {
                        $insCols = [];
                        $insVals = [];
                        $insParams = [];

                        if (in_array('first_name', $cols, true)) {
                            $insCols[] = '`first_name`';
                            $insVals[] = ':fname_only';
                            $insParams[':fname_only'] = $firstName;
                        }
                        if (in_array('middle_initial', $cols, true)) {
                            $insCols[] = '`middle_initial`';
                            $insVals[] = ':mi_only';
                            $insParams[':mi_only'] = ($middleInitial !== '' ? $middleInitial : null);
                        }
                        if (in_array('last_name', $cols, true)) {
                            $insCols[] = '`last_name`';
                            $insVals[] = ':lname_only';
                            $insParams[':lname_only'] = $lastName;
                        }
                        if (in_array('full_name', $cols, true)) {
                            $insCols[] = '`full_name`';
                            $insVals[] = ':fname';
                            $insParams[':fname'] = $fullName;
                        } elseif (in_array('name', $cols, true)) {
                            $insCols[] = '`name`';
                            $insVals[] = ':fname';
                            $insParams[':fname'] = $fullName;
                        }
                        if (in_array('username', $cols, true)) {
                            $insCols[] = '`username`';
                            $insVals[] = ':uname';
                            $insParams[':uname'] = $generatedUsername;
                        }
                        if (in_array('email', $cols, true)) {
                            $insCols[] = '`email`';
                            $insVals[] = ':email';
                            $insParams[':email'] = $email;
                        }

                        $passCol = in_array('password_hash', $cols, true) ? 'password_hash'
                            : (in_array('password', $cols, true) ? 'password' : null);
                        if ($passCol !== null) {
                            $insCols[] = "`{$passCol}`";
                            $insVals[] = ':phash';
                            $insParams[':phash'] = $passwordHash;
                        }

                        if (in_array('role', $cols, true)) {
                            $insCols[] = '`role`';
                            $insVals[] = ':role';
                            $insParams[':role'] = 'admin';
                        } elseif (in_array('user_role', $cols, true)) {
                            $insCols[] = '`user_role`';
                            $insVals[] = ':role';
                            $insParams[':role'] = 'admin';
                        }

                        $sql = "INSERT INTO `{$tbl}` (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")";
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($insParams);

                        header('Location: login.php?registered=1');
                        exit;
                    }

                    // Queue new staff/admin registration for main admin approval
                    $metaJson = json_encode([
                        'first_name'     => $firstName,
                        'middle_initial' => $middleInitial,
                        'last_name'      => $lastName,
                        'role'           => 'admin',
                        'target_table'   => $tbl,
                    ], JSON_UNESCAPED_UNICODE);

                    $reasonPayload = '[REG_META:' . $metaJson . '] New administrator/staff account registration';

                    $stmtReqIns = $pdo->prepare("
                        INSERT INTO `account_requests` (
                            `portal`,
                            `request_type`,
                            `account_id`,
                            `current_identifier`,
                            `requested_name`,
                            `requested_email`,
                            `requested_username`,
                            `new_password_hash`,
                            `reason`,
                            `status`,
                            `notification_message`,
                            `is_seen`
                        ) VALUES (
                            'admin',
                            'New Account Registration',
                            NULL,
                            :curr_ident,
                            :req_name,
                            :req_email,
                            :req_user,
                            :pass_hash,
                            :reason,
                            'Pending',
                            'Pending main admin approval before account activation.',
                            0
                        )
                    ");
                    $stmtReqIns->execute([
                        ':curr_ident' => $email,
                        ':req_name'   => $fullName,
                        ':req_email'  => $email,
                        ':req_user'   => $generatedUsername,
                        ':pass_hash'  => $passwordHash,
                        ':reason'     => $reasonPayload,
                    ]);

                    header('Location: login.php?pending_approval=1&ident=' . urlencode($email));
                    exit;
                }
            }
        } catch (Throwable $e) {
            $error = 'Registration failed: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Administrator Account | Bella Vista</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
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
            max-width: 460px;
            background: #fff;
            border-radius: 18px;
            padding: 30px 26px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, 0.25);
        }
        h1 { margin: 0 0 6px; font-size: 1.4rem; color: #0f172a; }
        p.sub { margin: 0 0 16px; font-size: 0.84rem; color: #64748b; }
        .alert-err {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 0.83rem;
            margin-bottom: 14px;
        }
        .name-row {
            display: grid;
            grid-template-columns: 1fr 82px 1fr;
            gap: 10px;
        }
        @media (max-width: 480px) {
            .name-row { grid-template-columns: 1fr; }
        }
        .field { margin-bottom: 13px; }
        .field label {
            display: block;
            font-size: 0.83rem;
            font-weight: 600;
            margin-bottom: 5px;
            user-select: none;
            -webkit-user-select: none;
        }
        .opt { font-weight: 400; color: #64748b; font-size: 0.78rem; }
        .field input {
            width: 100%;
            padding: 10px 12px;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.88rem;
            font-family: inherit;
        }
        .btn {
            width: 100%;
            background: #272d37;
            color: #fff;
            border: none;
            padding: 11px 14px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
        }
        .btn:hover { background: #0f172a; }
        .back { margin-top: 14px; text-align: center; font-size: 0.83rem; }
        .back a { color: #1e293b; font-weight: 600; text-decoration: none; }
        .back a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="card">
    <h1>Create Administrator Account</h1>
    <p class="sub">New staff/admin registrations require main admin approval before sign-in access is granted.</p>

    <?php if ($error !== ''): ?><div class="alert-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" action="register.php">
        <div class="name-row">
            <div class="field">
                <label for="first_name">First Name</label>
                <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($firstName) ?>" required>
            </div>
            <div class="field">
                <label for="middle_initial">M.I. <span class="opt">(Opt.)</span></label>
                <input type="text" id="middle_initial" name="middle_initial" maxlength="2" value="<?= htmlspecialchars($middleInitial) ?>" placeholder="A">
            </div>
            <div class="field">
                <label for="last_name">Last Name</label>
                <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($lastName) ?>" required>
            </div>
        </div>
        <div class="field">
            <label for="email">Email Address</label>
            <input type="email" id="email" name="email" value="<?= htmlspecialchars($email) ?>" required>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
        </div>
        <button type="submit" class="btn">Submit Account Request</button>
    </form>

    <div class="back"><a href="login.php">&larr; Return to Administrator Sign In</a></div>
</div>
</body>
</html>