<?php
/**
 * Displays a generated quiz belonging to the currently logged-in user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$quizId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$quizId || $quizId < 1) {
    set_flash('error', 'Quiz not found.');
    redirect('notes.php');
}

$pdo  = get_db();
$stmt = $pdo->prepare(
    'SELECT q.id, q.note_id, q.title, q.description, q.created_at, n.title AS note_title
     FROM quizzes q
     LEFT JOIN notes n ON n.id = q.note_id AND n.user_id = q.user_id
     WHERE q.id = :id AND q.user_id = :user_id
     LIMIT 1'
);
$stmt->execute([
    ':id'      => $quizId,
    ':user_id' => $userId,
]);
$quiz = $stmt->fetch();

if (!$quiz) {
    set_flash('error', 'Quiz not found.');
    redirect('notes.php');
}

$questionsStmt = $pdo->prepare(
    'SELECT id, question_text, option_a, option_b, option_c, option_d, correct_option, explanation
     FROM quiz_questions
     WHERE quiz_id = :quiz_id
     ORDER BY id ASC'
);
$questionsStmt->execute([':quiz_id' => $quizId]);
$questions = $questionsStmt->fetchAll();

$createdAt = date('M j, Y g:i A', strtotime((string) $quiz['created_at']));
$noteId    = $quiz['note_id'] !== null ? (int) $quiz['note_id'] : null;

$pageTitle = (string) $quiz['title'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-header page-header-row">
    <div>
        <?php if ($noteId !== null): ?>
            <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="back-link">&larr; Back to Note</a>
        <?php else: ?>
            <a href="<?= e(url('notes.php')) ?>" class="back-link">&larr; Back to My Notes</a>
        <?php endif; ?>
        <h1><?= e((string) $quiz['title']) ?></h1>
        <p class="note-meta">
            <?= e((string) ($quiz['description'] ?? '')) ?>
            &middot; Created <?= e($createdAt) ?>
        </p>
    </div>

    <div class="note-actions">
        <a href="<?= e(url('quiz_take.php?id=' . (int) $quiz['id'])) ?>" class="btn btn-primary">Take Quiz</a>
        <?php if ($noteId !== null): ?>
            <form
                action="<?= e(url('quiz_generate.php')) ?>"
                method="post"
                class="inline-form"
                data-loading-text="Generating..."
            >
                <?= csrf_field() ?>
                <input type="hidden" name="note_id" value="<?= $noteId ?>">
                <button type="submit" class="btn btn-outline">Regenerate New Quiz</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$questions): ?>
    <section class="card empty-state">
        <h2>No questions found</h2>
        <p>This quiz does not have any saved questions yet.</p>
    </section>
<?php else: ?>
    <section class="quiz-list" aria-label="Quiz questions">
        <?php foreach ($questions as $index => $question): ?>
            <?php
            $options = [
                'A' => (string) $question['option_a'],
                'B' => (string) $question['option_b'],
                'C' => (string) $question['option_c'],
                'D' => (string) $question['option_d'],
            ];
            $correct = (string) $question['correct_option'];
            ?>
            <article class="card quiz-question-card">
                <div class="quiz-question-header">
                    <span class="badge">Question <?= $index + 1 ?> of <?= count($questions) ?></span>
                    <h2><?= e((string) $question['question_text']) ?></h2>
                </div>

                <ul class="quiz-options">
                    <?php foreach ($options as $letter => $text): ?>
                        <?php $isCorrect = ($letter === $correct); ?>
                        <li class="quiz-option<?= $isCorrect ? ' quiz-option-correct' : '' ?>">
                            <span class="quiz-option-letter"><?= e($letter) ?></span>
                            <span class="quiz-option-text"><?= e($text) ?></span>
                            <?php if ($isCorrect): ?>
                                <span class="quiz-correct-tag">Correct</span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php if ($question['explanation'] !== null && $question['explanation'] !== ''): ?>
                    <p class="quiz-explanation">
                        <strong>Explanation:</strong> <?= e((string) $question['explanation']) ?>
                    </p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
