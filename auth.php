<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function bv_auth_validate_strong_password(string $password): array
{
    $errors = [];
    if (strlen($password) < 8) {
        $errors[] = 'At least 8 characters long';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'At least 1 uppercase letter (A-Z)';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = 'At least 1 lowercase letter (a-z)';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = 'At least 1 number (0-9)';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $errors[] = 'At least 1 special character (!@#$%^&*)';
    }
    return $errors;
}

function bv_auth_table_columns(PDO $pdo, string $table): array
{
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['Field'])) {
                $cols[] = (string)$r['Field'];
            }
        }
    } catch (PDOException $e) {
        // Table not found
    }
    return $cols;
}

function bv_auth_find_account(PDO $pdo, string $identifier, string $portal): ?array
{
    $tables = ($portal === 'admin') ? ['admins', 'users'] : ['users', 'customers'];

    foreach ($tables as $tbl) {
        $cols = bv_auth_table_columns($pdo, $tbl);
        if (empty($cols)) {
            continue;
        }

        $idCol = in_array('admin_id', $cols, true) ? 'admin_id'
            : (in_array('user_id', $cols, true) ? 'user_id'
            : (in_array('customer_id', $cols, true) ? 'customer_id' : 'id'));

        $passCol = in_array('password_hash', $cols, true) ? 'password_hash' : 'password';
        $where = [];
        $params = [':ident' => $identifier];

        if (in_array('email', $cols, true)) {
            $where[] = "LOWER(email) = LOWER(:ident)";
        }
        if (in_array('username', $cols, true)) {
            $where[] = "LOWER(username) = LOWER(:ident)";
        }
        if (empty($where)) {
            continue;
        }

        $sql = "SELECT * FROM `{$tbl}` WHERE (" . implode(' OR ', $where) . ") LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            continue;
        }

        $roleVal = strtolower(trim((string)($row['role'] ?? $row['user_role'] ?? ($tbl === 'admins' ? 'admin' : 'customer'))));
        $isAdminRow = in_array($roleVal, ['admin', 'staff', 'superadmin', 'manager'], true) || $tbl === 'admins';

        if ($portal === 'admin' && !$isAdminRow) {
            return ['_wrong_portal' => true];
        }
        if ($portal === 'customer' && $isAdminRow) {
            return ['_wrong_portal' => true];
        }

        return [
            'table'    => $tbl,
            'id_col'   => $idCol,
            'pass_col' => $passCol,
            'cols'     => $cols,
            'row'      => $row,
            'id'       => (int)($row[$idCol] ?? 0),
            'name'     => (string)($row['full_name'] ?? $row['name'] ?? $row['username'] ?? $row['email'] ?? 'User'),
            'email'    => (string)($row['email'] ?? ''),
            'username' => (string)($row['username'] ?? ''),
            'phone'    => (string)($row['phone'] ?? $row['contact_number'] ?? ''),
            'role'     => $isAdminRow ? 'admin' : 'customer',
            'hash'     => (string)($row[$passCol] ?? ''),
        ];
    }

    return null;
}

function bv_auth_verify_password(string $plain, string $storedHash): bool
{
    if ($storedHash === '') {
        return false;
    }
    if (password_verify($plain, $storedHash)) {
        return true;
    }
    return hash_equals($storedHash, $plain);
}

function bv_current_admin(): ?array
{
    if (!empty($_SESSION['bv_admin']) && is_array($_SESSION['bv_admin'])) {
        return $_SESSION['bv_admin'];
    }
    return null;
}

function bv_current_customer(): ?array
{
    if (!empty($_SESSION['bv_customer']) && is_array($_SESSION['bv_customer'])) {
        return $_SESSION['bv_customer'];
    }
    return null;
}

function bv_require_admin(string $loginPath = 'login.php'): array
{
    $admin = bv_current_admin();
    if ($admin === null) {
        header('Location: ' . $loginPath);
        exit;
    }
    return $admin;
}

function bv_require_customer(string $loginPath = 'login.php'): array
{
    $customer = bv_current_customer();
    if ($customer === null) {
        header('Location: ' . $loginPath);
        exit;
    }
    return $customer;
}

function bv_auth_fetch_notifications(PDO $pdo, string $portal, string $identifier): array
{
    $ident = trim($identifier);
    if ($ident === '') {
        return [];
    }
    try {
        $stmt = $pdo->prepare("
            SELECT *
            FROM `account_requests`
            WHERE `portal` = :portal
              AND (
                    LOWER(`current_identifier`) = LOWER(:ident)
                 OR LOWER(COALESCE(`requested_email`, '')) = LOWER(:ident)
                 OR LOWER(COALESCE(`requested_username`, '')) = LOWER(:ident)
              )
              AND `notification_message` IS NOT NULL
              AND `notification_message` <> ''
            ORDER BY `request_id` DESC
            LIMIT 10
        ");
        $stmt->execute([
            ':portal' => $portal,
            ':ident'  => $ident,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}