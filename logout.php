<?php
/**
 * Logs out the current user safely via POST + CSRF validation.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(is_logged_in() ? 'dashboard.php' : 'index.php');
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
    set_flash('error', 'Invalid logout request. Please try again.');
    redirect(is_logged_in() ? 'dashboard.php' : 'index.php');
}

// Clear session data and remove the session cookie.
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        (bool) $params['secure'],
        (bool) $params['httponly']
    );
}

session_destroy();

// Start a fresh session solely to display the logout confirmation banner.
session_start();
set_flash('info', 'You have been logged out.');
redirect('login.php');
