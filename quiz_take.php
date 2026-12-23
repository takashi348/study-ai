<?php
/**
 * Take a quiz (one question at a time or all at once), grade answers server-side,
 * save the attempt to quiz_results, and display the score with explanations.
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
    'SELECT q.id, q.note_id, q.title, q.description, q.created_at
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
    'SELECT id, question_text, option_a, option_b, option_c, option_d, correct_option, explanation
     FROM quiz_questions
     WHERE quiz_id = :quiz_id
     ORDER BY id ASC'
);
$questionsStmt->execute([':quiz_id' => $quizId]);
$questions = $questionsStmt->fetchAll();

$noteId          = $quiz['note_id'] !== null ? (int) $quiz['note_id'] : null;
$validOptions    = ['A', 'B', 'C', 'D'];
$errors          = [];
$submitted       = false;
$selectedAnswers = [];
$result          = null;
$mode            = (($_GET['mode'] ?? '') === 'all') ? 'all' : 'single';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $questions) {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $mode      = (($_POST['mode'] ?? '') === 'all') ? 'all' : 'single';
    $rawAns    = $_POST['answers'] ?? [];

    if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
        $errors[] = 'Your session expired. Please submit your answers again.';
    }

    if (is_array($rawAns)) {
        foreach ($questions as $q) {
            $qId    = (int) $q['id'];
            $choice = strtoupper(trim((string) ($rawAns[$qId] ?? '')));
            if (in_array($choice, $validOptions, true)) {
                $selectedAnswers[$qId] = $choice;
            }
        }
    }

    if (!$errors && count($selectedAnswers) < count($questions)) {
        $missing = count($questions) - count($selectedAnswers);
        $errors[] = sprintf(
            'Please answer all questions before submitting (%d remaining).',
            $missing
        );
    }

    if (!$errors) {
        $total = count($questions);
        $score = 0;

        foreach ($questions as $q) {
            $qId = (int) $q['id'];
            if (($selectedAnswers[$qId] ?? '') === (string) $q['correct_option']) {
                $score++;
            }
        }

        $percentage = round(($score / $total) * 100, 2);

        try {
            $insertStmt = $pdo->prepare(
                'INSERT INTO quiz_results (user_id, quiz_id, score, total_questions, percentage)
                 VALUES (:user_id, :quiz_id, :score, :total_questions, :percentage)'
            );
            $insertStmt->execute([
                ':user_id'         => $userId,
                ':quiz_id'         => $quizId,
                ':score'           => $score,
                ':total_questions' => $total,
                ':percentage'      => $percentage,
            ]);

            $submitted = true;
            $result    = [
                'score'      => $score,
                'total'      => $total,
                'percentage' => $percentage,
            ];
        } catch (PDOException $e) {
            error_log('Failed to save quiz result: ' . $e->getMessage());
            $errors[] = 'Could not save your quiz result. Please try submitting again.';
        }
    }
}

$pageTitle = ($submitted ? 'Results: ' : 'Take Quiz: ') . (string) $quiz['title'];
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
        <?php if ($quiz['description'] !== null && $quiz['description'] !== ''): ?>
            <p class="note-meta"><?= e((string) $quiz['description']) ?></p>
        <?php endif; ?>
    </div>

    <?php if (!$submitted && $questions): ?>
        <div class="mode-toggle" role="group" aria-label="Quiz display mode" data-mode-toggle>
            <button
                type="button"
                class="mode-btn<?= $mode === 'single' ? ' is-active' : '' ?>"
                data-mode-btn="single"
            >One at a time</button>
            <button
                type="button"
                class="mode-btn<?= $mode === 'all' ? ' is-active' : '' ?>"
                data-mode-btn="all"
            >All at once</button>
        </div>
    <?php endif; ?>
</div>

<?php if (!$questions): ?>
    <section class="card empty-state">
        <h2>No questions available</h2>
        <p>This quiz does not have any saved questions to take yet.</p>
        <?php if ($noteId !== null): ?>
            <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-primary">Back to Note</a>
        <?php endif; ?>
    </section>

<?php elseif ($submitted && $result !== null): ?>
    <?php
    $pct      = (float) $result['percentage'];
    $scoreMsg = $pct >= 80
        ? 'Great job! You have a strong grasp of this material.'
        : ($pct >= 50
            ? 'Good effort! Review the explanations below to lock in the details.'
            : 'Keep practicing! Read through the explanations and try again.');
    $badgeClass = $pct >= 80 ? 'badge-success' : ($pct >= 50 ? 'badge-info' : 'badge-error');
    ?>
    <section class="card result-summary-card" aria-label="Quiz result summary">
        <span class="badge <?= e($badgeClass) ?>">Result Saved</span>
        <div class="result-score-row">
            <div class="result-score">
                <?= (int) $result['score'] ?> / <?= (int) $result['total'] ?>
            </div>
            <div class="result-percentage"><?= e(number_format($pct, 1)) ?>%</div>
        </div>
        <p class="result-message"><?= e($scoreMsg) ?></p>
        <div class="form-actions">
            <a href="<?= e(url('quiz_take.php?id=' . $quizId)) ?>" class="btn btn-primary">Retake Quiz</a>
            <a href="<?= e(url('dashboard.php')) ?>" class="btn btn-outline">Dashboard</a>
            <?php if ($noteId !== null): ?>
                <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-outline">Back to Note</a>
            <?php endif; ?>
        </div>
    </section>

    <h2 class="section-heading">Answer Review</h2>
    <section class="quiz-list" aria-label="Answer review">
        <?php foreach ($questions as $index => $question): ?>
            <?php
            $qId       = (int) $question['id'];
            $userPick  = $selectedAnswers[$qId] ?? '';
            $correct   = (string) $question['correct_option'];
            $isRight   = ($userPick === $correct);
            $options   = [
                'A' => (string) $question['option_a'],
                'B' => (string) $question['option_b'],
                'C' => (string) $question['option_c'],
                'D' => (string) $question['option_d'],
            ];
            ?>
            <article class="card quiz-question-card">
                <div class="quiz-question-header">
                    <span class="badge <?= $isRight ? 'badge-success' : 'badge-error' ?>">
                        Question <?= $index + 1 ?> &middot; <?= $isRight ? 'Correct' : 'Incorrect' ?>
                    </span>
                    <h2><?= e((string) $question['question_text']) ?></h2>
                </div>

                <ul class="quiz-options">
                    <?php foreach ($options as $letter => $text): ?>
                        <?php
                        $isCorrectOpt = ($letter === $correct);
                        $isWrongPick  = ($letter === $userPick && !$isCorrectOpt);
                        $optClass     = 'quiz-option';
                        if ($isCorrectOpt) {
                            $optClass .= ' quiz-option-correct';
                        } elseif ($isWrongPick) {
                            $optClass .= ' quiz-option-wrong';
                        }
                        ?>
                        <li class="<?= e($optClass) ?>">
                            <span class="quiz-option-letter"><?= e($letter) ?></span>
                            <span class="quiz-option-text"><?= e($text) ?></span>
                            <?php if ($isCorrectOpt): ?>
                                <span class="quiz-correct-tag">Correct Answer</span>
                            <?php elseif ($isWrongPick): ?>
                                <span class="quiz-correct-tag">Your Answer</span>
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

<?php else: ?>
    <?php if ($errors): ?>
        <div class="alert alert-error" role="alert">
            <ul class="alert-list">
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form
        action="<?= e(url('quiz_take.php?id=' . $quizId)) ?>"
        method="post"
        class="quiz-take-form"
        data-quiz-form
        data-mode="<?= e($mode) ?>"
    >
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="<?= e($mode) ?>" data-mode-input>

        <div class="quiz-progress" data-quiz-progress>
            <div class="quiz-progress-meta">
                <span data-progress-label>Question 1 of <?= count($questions) ?></span>
                <span data-answered-label>0 / <?= count($questions) ?> answered</span>
            </div>
            <div class="quiz-progress-track" aria-hidden="true">
                <div class="quiz-progress-fill" data-progress-fill></div>
            </div>
        </div>

        <div class="quiz-list">
            <?php foreach ($questions as $index => $question): ?>
                <?php
                $qId     = (int) $question['id'];
                $current = $selectedAnswers[$qId] ?? '';
                $options = [
                    'A' => (string) $question['option_a'],
                    'B' => (string) $question['option_b'],
                    'C' => (string) $question['option_c'],
                    'D' => (string) $question['option_d'],
                ];
                ?>
                <fieldset
                    class="card quiz-question-card quiz-step"
                    data-question-index="<?= $index ?>"
                >
                    <legend class="sr-only">Question <?= $index + 1 ?></legend>
                    <div class="quiz-question-header">
                        <span class="badge">Question <?= $index + 1 ?> of <?= count($questions) ?></span>
                        <h2><?= e((string) $question['question_text']) ?></h2>
                    </div>

                    <div class="quiz-options">
                        <?php foreach ($options as $letter => $text): ?>
                            <?php $checked = ($current === $letter); ?>
                            <label class="quiz-option quiz-option-choice<?= $checked ? ' is-selected' : '' ?>">
                                <input
                                    type="radio"
                                    name="answers[<?= $qId ?>]"
                                    value="<?= e($letter) ?>"
                                    class="quiz-radio"
                                    <?= $checked ? 'checked' : '' ?>
                                >
                                <span class="quiz-option-letter"><?= e($letter) ?></span>
                                <span class="quiz-option-text"><?= e($text) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endforeach; ?>
        </div>

        <div class="quiz-nav-bar" data-quiz-nav>
            <button type="button" class="btn btn-outline" data-prev-btn>&larr; Previous</button>
            <div class="quiz-nav-right">
                <button type="button" class="btn btn-primary" data-next-btn>Next &rarr;</button>
                <button type="submit" class="btn btn-primary" data-submit-btn>Submit Quiz</button>
            </div>
        </div>
    </form>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
