<?php
/**
 * Authenticated user dashboard.
 * Shows live summary stats pulled from notes, quizzes, and quiz_results.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

$notesStmt = $pdo->prepare('SELECT COUNT(*) FROM notes WHERE user_id = :user_id');
$notesStmt->execute([':user_id' => $userId]);
$notesCount = (int) $notesStmt->fetchColumn();

$quizzesStmt = $pdo->prepare('SELECT COUNT(*) FROM quizzes WHERE user_id = :user_id');
$quizzesStmt->execute([':user_id' => $userId]);
$quizzesCount = (int) $quizzesStmt->fetchColumn();

$resultsStmt = $pdo->prepare(
    'SELECT COUNT(*) AS attempts, AVG(percentage) AS avg_percentage
     FROM quiz_results
     WHERE user_id = :user_id'
);
$resultsStmt->execute([':user_id' => $userId]);
$resultSummary = $resultsStmt->fetch();

$attemptsCount = (int) ($resultSummary['attempts'] ?? 0);
$avgScoreLabel = $attemptsCount > 0
    ? number_format((float) $resultSummary['avg_percentage'], 1) . '%'
    : '—';

$pageTitle = 'Dashboard';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <h1>Welcome, <?= e($user['full_name']) ?></h1>
    <p>Signed in as <?= e($user['email']) ?></p>
</div>

<section class="grid grid-2 grid-4" aria-label="Study summary statistics">
    <div class="card stat-card">
        <span class="stat-label">Notes</span>
        <span class="stat-value"><?= $notesCount ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Quizzes</span>
        <span class="stat-value"><?= $quizzesCount ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Quiz Attempts</span>
        <span class="stat-value"><?= $attemptsCount ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Average Score</span>
        <span class="stat-value"><?= e($avgScoreLabel) ?></span>
    </div>
</section>

<h2 class="section-heading">Study Modules</h2>
<section class="grid grid-3" aria-label="Planned study modules">
    <article class="card">
        <span class="badge">Available</span>
        <h3>Notes</h3>
        <p>Create, view, edit, and organize your study notes by subject.</p>
        <div class="card-action">
            <a href="<?= e(url('notes.php')) ?>" class="btn btn-primary btn-sm">Open Notes</a>
        </div>
    </article>

    <article class="card">
        <span class="badge">Schema Ready</span>
        <h3>Quizzes</h3>
        <p>Build multiple-choice quizzes linked to your notes using the <code>quizzes</code> and <code>quiz_questions</code> tables.</p>
    </article>

    <article class="card">
        <span class="badge">Available</span>
        <h3>Quiz Results</h3>
        <p>Track past quiz scores and average accuracy by note or subject.</p>
        <div class="card-action">
            <a href="<?= e(url('progress.php')) ?>" class="btn btn-primary btn-sm">View Progress</a>
        </div>
    </article>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
