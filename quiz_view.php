<?php
/**
 * Displays a generated quiz (answer key view) belonging to the currently logged-in user.
 * Supports all 5 question types.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/quiz_ai.php';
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
    'SELECT q.id, q.note_id, q.title, q.description, q.difficulty, q.created_at
     FROM quizzes q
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
    'SELECT id, question_type, question_text,
            option_a, option_b, option_c, option_d,
            correct_option, correct_answer, accepted_answers_json,
            model_answer, grading_rubric, max_points, explanation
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
            <a href="<?= e(url('quiz_generate.php?note_id=' . $noteId . '&reuse=1')) ?>" class="btn btn-outline">New Custom Quiz</a>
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
            <?php $qType = (string) ($question['question_type'] ?: 'multiple_choice'); ?>
            <article class="card quiz-question-card">
                <div class="quiz-question-header">
                    <div class="question-badges">
                        <span class="badge badge-inline">Question <?= $index + 1 ?> of <?= count($questions) ?></span>
                        <span class="badge badge-inline badge-info"><?= e(quiz_type_label($qType)) ?></span>
                    </div>
                    <h2><?= e((string) $question['question_text']) ?></h2>
                </div>

                <?php if ($qType === 'multiple_choice'): ?>
                    <?php
                    $options = [
                        'A' => (string) $question['option_a'],
                        'B' => (string) $question['option_b'],
                        'C' => (string) $question['option_c'],
                        'D' => (string) $question['option_d'],
                    ];
                    $correct = (string) $question['correct_option'];
                    ?>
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
                <?php elseif ($qType === 'true_false'): ?>
                    <p class="review-line"><strong>Correct answer:</strong> <?= e((string) $question['correct_answer']) ?></p>
                <?php elseif ($qType === 'identification'): ?>
                    <?php
                    $alts = json_decode((string) ($question['accepted_answers_json'] ?? '[]'), true);
                    $alts = is_array($alts) ? array_filter($alts, 'is_string') : [];
                    ?>
                    <p class="review-line"><strong>Correct answer:</strong> <?= e((string) $question['correct_answer']) ?></p>
                    <?php if ($alts): ?>
                        <p class="review-line note-meta"><strong>Accepted alternatives:</strong> <?= e(implode(', ', $alts)) ?></p>
                    <?php endif; ?>
                <?php elseif ($qType === 'enumeration'): ?>
                    <?php
                    $items = json_decode((string) ($question['accepted_answers_json'] ?? '[]'), true);
                    $items = is_array($items) ? array_filter($items, 'is_string') : [];
                    ?>
                    <p class="review-line"><strong>Items:</strong> <?= e(implode(', ', $items)) ?></p>
                <?php elseif ($qType === 'essay'): ?>
                    <p class="review-line"><strong>Model answer:</strong><br><?= nl2br(e((string) $question['model_answer'])) ?></p>
                    <?php if (!empty($question['grading_rubric'])): ?>
                        <p class="review-line note-meta"><strong>Rubric:</strong> <?= nl2br(e((string) $question['grading_rubric'])) ?></p>
                    <?php endif; ?>
                <?php endif; ?>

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
