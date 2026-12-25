<?php
/**
 * User login page.
 * Verifies credentials with password_verify() and regenerates the session ID.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_guest();

$errors = [];
$email  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $email     = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password  = (string) ($_POST['password'] ?? '');

    if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
        $errors[] = 'Your session expired. Please submit the form again.';
    } elseif ($email === '' || $password === '') {
        $errors[] = 'Please enter both your email address and password.';
    } else {
        $pdo  = get_db();
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, (string) $user['password_hash'])) {
            // Rehash automatically if PHP's default cost/algorithm is upgraded later.
            if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $rehashStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
                $rehashStmt->execute([
                    ':hash' => $newHash,
                    ':id'   => (int) $user['id'],
                ]);
            }

            login_user($user);
            set_flash('success', 'Welcome back, ' . $user['full_name'] . '!');
            redirect('dashboard.php');
        }

        $errors[] = 'Invalid email or password.';
    }
}

$pageTitle = 'Log In';
require __DIR__ . '/includes/header.php';
?>

<div class="auth-wrapper">
    <section class="card auth-card">
        <div class="auth-header">
            <h1>Welcome back</h1>
            <p>Log in to access your study workspace.</p>
        </div>

        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert">
                <ul class="alert-list">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form action="<?= e(url('login.php')) ?>" method="post" novalidate>
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="email" class="form-label">Email Address</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-input"
                    value="<?= e($email) ?>"
                    autocomplete="email"
                    required
                >
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password</label>
                <div class="password-field">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-input"
                        autocomplete="current-password"
                        required
                    >
                    <button
                        type="button"
                        class="password-toggle"
                        data-toggle-password="password"
                        aria-label="Show password"
                    >Show</button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Log In</button>
        </form>

        <p class="auth-footer">
            Don&apos;t have an account? <a href="<?= e(url('register.php')) ?>">Sign up</a>
        </p>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
