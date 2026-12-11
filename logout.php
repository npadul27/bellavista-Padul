<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$roleParam = strtolower(trim((string)($_GET['role'] ?? '')));
$isAdminLogout = ($roleParam === 'admin')
    || (!empty($_SESSION['bv_admin']) && $roleParam !== 'customer')
    || (!empty($_SESSION['admin_logged_in']) && $roleParam !== 'customer')
    || ((($_SESSION['role'] ?? $_SESSION['user_role'] ?? '') === 'admin') && $roleParam !== 'customer');

if ($isAdminLogout) {
    unset(
        $_SESSION['bv_admin'],
        $_SESSION['admin_logged_in'],
        $_SESSION['admin_name'],
        $_SESSION['admin_email']
    );

    if (empty($_SESSION['bv_customer'])) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        session_destroy();
    }

    header('Location: admin/login.php');
    exit;
}

// Customer logout
unset(
    $_SESSION['bv_customer'],
    $_SESSION['customer_logged_in']
);

if (empty($_SESSION['bv_admin'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

header('Location: login.php');
exit;
