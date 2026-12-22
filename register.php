<?php
/**
 * User registration page.
 * Validates input, hashes passwords with password_hash(), and logs the user in.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_guest();

$errors   = [];
$fullName = '';
$email    = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken       = $_POST['csrf_token'] ?? null;
    $fullName        = trim((string) ($_POST['full_name'] ?? ''));
    $email           = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password        = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
        $errors[] = 'Your session expired. Please submit the form again.';
    }

    if ($fullName === '' || mb_strlen($fullName) < 2) {
        $errors[] = 'Full name must be at least 2 characters.';
    } elseif (mb_strlen($fullName) > 100) {
        $errors[] = 'Full name must be 100 characters or fewer.';
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    } elseif (strlen($email) > 190) {
        $errors[] = 'Email address is too long.';
    }

    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        $pdo = get_db();

        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute([':email' => $email]);

        if ($checkStmt->fetch()) {
            $errors[] = 'An account with this email address already exists.';
        } else {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            try {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO users (full_name, email, password_hash)
                     VALUES (:full_name, :email, :password_hash)'
                );
                $insertStmt->execute([
                    ':full_name'     => $fullName,
                    ':email'         => $email,
                    ':password_hash' => $passwordHash,
                ]);

                $userId = (int) $pdo->lastInsertId();
                login_user([
                    'id'        => $userId,
                    'full_name' => $fullName,
                    'email'     => $email,
                ]);

                set_flash('success', 'Account created! Welcome to ' . APP_NAME . ', ' . $fullName . '.');
                redirect('dashboard.php');
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    $errors[] = 'An account with this email address already exists.';
                } else {
                    error_log('Registration error: ' . $e->getMessage());
                    $errors[] = 'Something went wrong while creating your account. Please try again.';
                }
            }
        }
    }
}

$pageTitle = 'Create Account';
require __DIR__ . '/includes/header.php';
?>

<div class="auth-wrapper">
    <section class="card auth-card">
        <div class="auth-header">
            <h1>Create your account</h1>
            <p>Start organizing your study notes and quizzes.</p>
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

        <form action="<?= e(url('register.php')) ?>" method="post" novalidate>
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="full_name" class="form-label">Full Name</label>
                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    class="form-input"
                    value="<?= e($fullName) ?>"
                    autocomplete="name"
                    maxlength="100"
                    required
                >
            </div>

            <div class="form-group">
                <label for="email" class="form-label">Email Address</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-input"
                    value="<?= e($email) ?>"
                    autocomplete="email"
                    maxlength="190"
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
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                    <button
                        type="button"
                        class="password-toggle"
                        data-toggle-password="password"
                        aria-label="Show password"
                    >Show</button>
                </div>
                <span class="form-hint">Must be at least 8 characters.</span>
            </div>

            <div class="form-group">
                <label for="confirm_password" class="form-label">Confirm Password</label>
                <div class="password-field">
                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        class="form-input"
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                    <button
                        type="button"
                        class="password-toggle"
                        data-toggle-password="confirm_password"
                        aria-label="Show password"
                    >Show</button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-block">Sign Up</button>
        </form>

        <p class="auth-footer">
            Already have an account? <a href="<?= e(url('login.php')) ?>">Log in</a>
        </p>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
