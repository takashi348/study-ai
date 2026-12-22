<?php
/**
 * Public landing page for guests.
 * Authenticated users are redirected straight to the dashboard.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_guest();

$pageTitle = 'Welcome';
require __DIR__ . '/includes/header.php';
?>

<section class="hero">
    <span class="hero-eyebrow">Study Assistant</span>
    <h1>Organize notes, practice quizzes, and track your progress.</h1>
    <p class="hero-lead">
        A clean, mobile-friendly workspace to keep all your study materials in one place.
        Create a free account to get started.
    </p>
    <div class="hero-actions">
        <a href="<?= e(url('register.php')) ?>" class="btn btn-primary">Create an Account</a>
        <a href="<?= e(url('login.php')) ?>" class="btn btn-outline">Log In</a>
    </div>
</section>

<section class="grid grid-3" aria-label="Core features">
    <article class="card">
        <h2>Study Notes</h2>
        <p>Save and organize your class notes by subject so key concepts are always easy to review.</p>
    </article>

    <article class="card">
        <h2>Practice Quizzes</h2>
        <p>Turn your study topics into multiple-choice quizzes linked directly to your notes.</p>
    </article>

    <article class="card">
        <h2>Quiz Results</h2>
        <p>Monitor your scores and average accuracy over time to see which subjects need more focus.</p>
    </article>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
