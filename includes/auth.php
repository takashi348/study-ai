<?php
/**
 * Session management, authentication guards, CSRF protection,
 * flash messages, and output escaping helpers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL . '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Escapes text for safe HTML output (prevents XSS).
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Builds an app-relative URL using BASE_URL.
 */
function url(string $path = ''): string
{
    $trimmed = ltrim($path, '/');
    return $trimmed === '' ? BASE_URL . '/' : BASE_URL . '/' . $trimmed;
}

/**
 * Redirects to an app-relative path and stops execution.
 */
function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

/**
 * Returns (and lazily generates) a CSRF token stored in the session.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Renders a hidden CSRF input field for POST forms.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verifies a submitted CSRF token against the session token.
 */
function verify_csrf(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || !is_string($token)) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Returns true if a user is currently authenticated.
 */
function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']) && is_int($_SESSION['user_id']);
}

/**
 * Returns basic info for the currently signed-in user, or null.
 */
function current_user(): ?array
{
    if (!is_logged_in()) {
        return null;
    }

    return [
        'id'        => $_SESSION['user_id'],
        'full_name' => (string) ($_SESSION['user_name'] ?? ''),
        'email'     => (string) ($_SESSION['user_email'] ?? ''),
        'role'      => (string) ($_SESSION['user_role'] ?? 'user'),
    ];
}

/**
 * Returns true if the current user is an admin (verified against the database
 * so role updates take effect immediately without requiring re-login).
 */
function is_admin(): bool
{
    if (!is_logged_in()) {
        return false;
    }

    static $cachedUserId = null;
    static $cachedResult = null;

    $userId = (int) $_SESSION['user_id'];
    if ($cachedUserId === $userId && $cachedResult !== null) {
        return $cachedResult;
    }

    try {
        $pdo  = get_db();
        $stmt = $pdo->prepare('SELECT role FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $role = $stmt->fetchColumn();
        $isAdmin = ($role === 'admin');
        $_SESSION['user_role'] = $isAdmin ? 'admin' : 'user';
    } catch (PDOException $e) {
        error_log('Failed to check admin role: ' . $e->getMessage());
        $isAdmin = false;
    }

    $cachedUserId = $userId;
    $cachedResult = $isAdmin;

    return $isAdmin;
}

/**
 * Ensures the visitor is a logged-in admin; otherwise responds with HTTP 403.
 */
function require_admin(): void
{
    require_login();

    if (!is_admin()) {
        http_response_code(403);
        $pageTitle = 'Not Allowed';
        require __DIR__ . '/header.php';
        echo '<section class="card empty-state">';
        echo '<h1>Not Allowed</h1>';
        echo '<p>You do not have permission to access this admin page.</p>';
        echo '<a href="' . e(url('dashboard.php')) . '" class="btn btn-primary">Back to Dashboard</a>';
        echo '</section>';
        require __DIR__ . '/footer.php';
        exit;
    }
}

/**
 * Signs a user into the current session, regenerating the session ID
 * to mitigate session fixation attacks.
 */
function login_user(array $user): void
{
    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);
    $_SESSION['user_id']    = (int) $user['id'];
    $_SESSION['user_name']  = (string) $user['full_name'];
    $_SESSION['user_email'] = (string) $user['email'];
    $_SESSION['user_role']  = (($user['role'] ?? 'user') === 'admin') ? 'admin' : 'user';
}

/**
 * Ensures the visitor is logged in; otherwise redirects to login.php.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        set_flash('error', 'Please log in to access that page.');
        redirect('login.php');
    }
}

/**
 * Ensures the visitor is a guest; logged-in users go to dashboard.php.
 */
function require_guest(): void
{
    if (is_logged_in()) {
        redirect('dashboard.php');
    }
}

/**
 * Stores a one-time flash notification in the session.
 */
function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type'    => $type, // 'success', 'error', 'info'
        'message' => $message,
    ];
}

/**
 * Retrieves and clears the current flash notification, if any.
 */
function get_flash(): ?array
{
    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}
