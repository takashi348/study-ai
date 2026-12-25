<?php
/**
 * Take a custom quiz (one question at a time or all at once), grade all 5 question types
 * server-side (MCQ, True/False, Identification, Enumeration with partial credit, Essay via Gemini),
 * save overall and per-question results, and show final score with explanations.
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

$noteId          = $quiz['note_id'] !== null ? (int) $quiz['note_id'] : null;
$validMcqOptions = ['A', 'B', 'C', 'D'];
$errors          = [];
$submitted       = false;
$selectedAnswers = [];
$gradedItems     = [];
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
            $qId = (int) $q['id'];
            $val = $rawAns[$qId] ?? '';
            $selectedAnswers[$qId] = is_string($val) ? trim($val) : '';
        }
    }

    if (!$errors) {
        $unanswered = 0;
        foreach ($questions as $q) {
            $qId = (int) $q['id'];
            if (($selectedAnswers[$qId] ?? '') === '') {
                $unanswered++;
            }
        }
        if ($unanswered > 0) {
            $errors[] = sprintf(
                'Please answer all questions before submitting (%d remaining).',
                $unanswered
            );
        }
    }

    if (!$errors) {
        $earnedTotal  = 0.0;
        $maxTotal     = 0.0;
        $correctCount = 0;

        try {
            foreach ($questions as $q) {
                $qId       = (int) $q['id'];
                $qType     = (string) ($q['question_type'] ?: 'multiple_choice');
                $maxPts    = max(0.01, (float) ($q['max_points'] ?: 1.0));
                $userAns   = (string) ($selectedAnswers[$qId] ?? '');
                $earnedPts = 0.0;
                $isCorrect = false;
                $feedback  = null;

                if ($qType === 'multiple_choice') {
                    $choice    = strtoupper($userAns);
                    $expected  = strtoupper((string) ($q['correct_option'] ?? $q['correct_answer'] ?? ''));
                    $isCorrect = in_array($choice, $validMcqOptions, true) && ($choice === $expected);
                    $earnedPts = $isCorrect ? $maxPts : 0.0;
                    $userAns   = $choice;
                } elseif ($qType === 'true_false') {
                    $choice    = ucfirst(strtolower($userAns));
                    $expected  = ucfirst(strtolower((string) ($q['correct_answer'] ?? '')));
                    $isCorrect = ($choice === 'True' || $choice === 'False') && ($choice === $expected);
                    $earnedPts = $isCorrect ? $maxPts : 0.0;
                    $userAns   = $choice;
                } elseif ($qType === 'identification') {
                    $normUser = normalize_answer_text($userAns);
                    $accepted = [normalize_answer_text((string) ($q['correct_answer'] ?? ''))];
                    $altsRaw  = json_decode((string) ($q['accepted_answers_json'] ?? '[]'), true);
                    if (is_array($altsRaw)) {
                        foreach ($altsRaw as $alt) {
                            if (is_string($alt) && trim($alt) !== '') {
                                $accepted[] = normalize_answer_text($alt);
                            }
                        }
                    }
                    $accepted  = array_filter(array_unique($accepted), fn($s) => $s !== '');
                    $isCorrect = $normUser !== '' && in_array($normUser, $accepted, true);
                    $earnedPts = $isCorrect ? $maxPts : 0.0;
                } elseif ($qType === 'enumeration') {
                    $expectedItems = json_decode((string) ($q['accepted_answers_json'] ?? '[]'), true);
                    if (!is_array($expectedItems)) {
                        $expectedItems = [];
                    }
                    $expectedItems = array_values(array_filter(
                        array_map(fn($v) => is_string($v) ? trim($v) : '', $expectedItems),
                        fn($v) => $v !== ''
                    ));
                    $maxPts = max(1.0, (float) count($expectedItems));

                    $userTokens = preg_split('/[\r\n,;]+/', $userAns) ?: [];
                    $normUserSet = [];
                    foreach ($userTokens as $tok) {
                        $nt = normalize_answer_text($tok);
                        if ($nt !== '') {
                            $normUserSet[$nt] = true;
                        }
                    }

                    $matched = [];
                    $missed  = [];
                    foreach ($expectedItems as $expItem) {
                        $nExp = normalize_answer_text($expItem);
                        if (isset($normUserSet[$nExp])) {
                            $matched[] = $expItem;
                        } else {
                            $missed[] = $expItem;
                        }
                    }

                    $earnedPts = (float) count($matched);
                    $isCorrect = (count($matched) === count($expectedItems) && count($expectedItems) > 0);
                    $feedback  = sprintf(
                        'Matched %d of %d items.',
                        count($matched),
                        count($expectedItems)
                    );
                    if ($missed) {
                        $feedback .= ' Missing: ' . implode(', ', $missed) . '.';
                    }
                } elseif ($qType === 'essay') {
                    $graded = grade_essay_with_gemini(
                        (string) $q['question_text'],
                        (string) ($q['model_answer'] ?? ''),
                        (string) ($q['grading_rubric'] ?? ''),
                        $userAns,
                        $maxPts
                    );
                    $earnedPts = (float) $graded['score'];
                    $feedback  = (string) $graded['feedback'];
                    $isCorrect = ($earnedPts >= ($maxPts * 0.7));
                }

                $earnedTotal += $earnedPts;
                $maxTotal    += $maxPts;
                if ($isCorrect) {
                    $correctCount++;
                }

                $gradedItems[$qId] = [
                    'user_answer'   => $userAns,
                    'points_earned' => $earnedPts,
                    'max_points'    => $maxPts,
                    'is_correct'    => $isCorrect,
                    'feedback'      => $feedback,
                ];
            }
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        if (!$errors) {
            $totalQuestions = count($questions);
            $percentage     = $maxTotal > 0 ? round(($earnedTotal / $maxTotal) * 100, 2) : 0.0;

            try {
                $pdo->beginTransaction();

                $insertStmt = $pdo->prepare(
                    'INSERT INTO quiz_results
                        (user_id, quiz_id, score, total_questions, earned_points, max_points, percentage)
                     VALUES
                        (:user_id, :quiz_id, :score, :total_questions, :earned_points, :max_points, :percentage)'
                );
                $insertStmt->execute([
                    ':user_id'         => $userId,
                    ':quiz_id'         => $quizId,
                    ':score'           => $correctCount,
                    ':total_questions' => $totalQuestions,
                    ':earned_points'   => round($earnedTotal, 2),
                    ':max_points'      => round($maxTotal, 2),
                    ':percentage'      => $percentage,
                ]);

                $resultId = (int) $pdo->lastInsertId();

                $insertAnswerStmt = $pdo->prepare(
                    'INSERT INTO quiz_result_answers
                        (result_id, question_id, user_answer, points_earned, max_points, is_correct, feedback)
                     VALUES
                        (:result_id, :question_id, :user_answer, :points_earned, :max_points, :is_correct, :feedback)'
                );

                foreach ($gradedItems as $qId => $item) {
                    $insertAnswerStmt->execute([
                        ':result_id'     => $resultId,
                        ':question_id'   => $qId,
                        ':user_answer'   => $item['user_answer'],
                        ':points_earned' => round($item['points_earned'], 2),
                        ':max_points'    => round($item['max_points'], 2),
                        ':is_correct'    => $item['is_correct'] ? 1 : 0,
                        ':feedback'      => $item['feedback'],
                    ]);
                }

                $pdo->commit();
                $submitted = true;
                $result    = [
                    'correct_count' => $correctCount,
                    'total'         => $totalQuestions,
                    'earned_points' => $earnedTotal,
                    'max_points'    => $maxTotal,
                    'percentage'    => $percentage,
                ];
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Failed to save quiz result: ' . $e->getMessage());
                $errors[] = 'Could not save your quiz result. Please try submitting again.';
            }
        }
    }
}

$pageTitle = ($submitted ? 'Results: ' : 'Take Quiz: ') . (string) $quiz['title'];
require __DIR__ . '/includes/header.php';

$formatPts = fn(float $n): string => rtrim(rtrim(number_format($n, 2), '0'), '.');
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
    $pct        = (float) $result['percentage'];
    $scoreMsg   = $pct >= 80
        ? 'Great job! You have a strong grasp of this material.'
        : ($pct >= 50
            ? 'Good effort! Review the feedback and explanations below.'
            : 'Keep practicing! Read through the explanations and try again.');
    $badgeClass = $pct >= 80 ? 'badge-success' : ($pct >= 50 ? 'badge-info' : 'badge-error');
    ?>
    <section class="card result-summary-card" aria-label="Quiz result summary">
        <span class="badge <?= e($badgeClass) ?>">Result Saved</span>
        <div class="result-score-row">
            <div class="result-score">
                <?= e($formatPts((float) $result['earned_points'])) ?> / <?= e($formatPts((float) $result['max_points'])) ?> pts
            </div>
            <div class="result-percentage"><?= e(number_format($pct, 1)) ?>%</div>
        </div>
        <p class="result-message"><?= e($scoreMsg) ?></p>
        <div class="form-actions">
            <a href="<?= e(url('quiz_take.php?id=' . $quizId)) ?>" class="btn btn-primary">Retake Quiz</a>
            <a href="<?= e(url('progress.php')) ?>" class="btn btn-outline">View Progress</a>
            <?php if ($noteId !== null): ?>
                <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-outline">Back to Note</a>
            <?php endif; ?>
        </div>
    </section>

    <h2 class="section-heading">Answer Review</h2>
    <section class="quiz-list" aria-label="Answer review">
        <?php foreach ($questions as $index => $question): ?>
            <?php
            $qId    = (int) $question['id'];
            $qType  = (string) ($question['question_type'] ?: 'multiple_choice');
            $g      = $gradedItems[$qId];
            $isOk   = (bool) $g['is_correct'];
            $badgeC = $isOk ? 'badge-success' : ($g['points_earned'] > 0 ? 'badge-info' : 'badge-error');
            $status = $isOk ? 'Correct' : ($g['points_earned'] > 0 ? 'Partial Credit' : 'Incorrect');
            ?>
            <article class="card quiz-question-card">
                <div class="quiz-question-header">
                    <div class="question-badges">
                        <span class="badge badge-inline"><?= e(quiz_type_label($qType)) ?></span>
                        <span class="badge badge-inline <?= e($badgeC) ?>">
                            Q<?= $index + 1 ?> &middot; <?= e($status) ?>
                            (<?= e($formatPts((float) $g['points_earned'])) ?>/<?= e($formatPts((float) $g['max_points'])) ?> pts)
                        </span>
                    </div>
                    <h2><?= e((string) $question['question_text']) ?></h2>
                </div>

                <?php if ($qType === 'multiple_choice'): ?>
                    <?php
                    $correct = (string) ($question['correct_option'] ?? '');
                    $options = [
                        'A' => (string) $question['option_a'],
                        'B' => (string) $question['option_b'],
                        'C' => (string) $question['option_c'],
                        'D' => (string) $question['option_d'],
                    ];
                    ?>
                    <ul class="quiz-options">
                        <?php foreach ($options as $letter => $text): ?>
                            <?php
                            $isCorrectOpt = ($letter === $correct);
                            $isWrongPick  = ($letter === $g['user_answer'] && !$isCorrectOpt);
                            $optClass     = 'quiz-option' . ($isCorrectOpt ? ' quiz-option-correct' : ($isWrongPick ? ' quiz-option-wrong' : ''));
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
                <?php elseif ($qType === 'true_false'): ?>
                    <p class="review-line"><strong>Your answer:</strong> <?= e($g['user_answer']) ?></p>
                    <p class="review-line"><strong>Correct answer:</strong> <?= e((string) $question['correct_answer']) ?></p>
                <?php elseif ($qType === 'identification'): ?>
                    <?php
                    $alts = json_decode((string) ($question['accepted_answers_json'] ?? '[]'), true);
                    $alts = is_array($alts) ? array_filter($alts, 'is_string') : [];
                    ?>
                    <p class="review-line"><strong>Your answer:</strong> <?= e($g['user_answer']) ?></p>
                    <p class="review-line"><strong>Correct answer:</strong> <?= e((string) $question['correct_answer']) ?></p>
                    <?php if ($alts): ?>
                        <p class="review-line note-meta"><strong>Accepted alternatives:</strong> <?= e(implode(', ', $alts)) ?></p>
                    <?php endif; ?>
                <?php elseif ($qType === 'enumeration'): ?>
                    <?php
                    $expItems = json_decode((string) ($question['accepted_answers_json'] ?? '[]'), true);
                    $expItems = is_array($expItems) ? array_filter($expItems, 'is_string') : [];
                    ?>
                    <p class="review-line"><strong>Your answer:</strong> <?= nl2br(e($g['user_answer'])) ?></p>
                    <p class="review-line"><strong>Expected items:</strong> <?= e(implode(', ', $expItems)) ?></p>
                <?php elseif ($qType === 'essay'): ?>
                    <p class="review-line"><strong>Your answer:</strong><br><?= nl2br(e($g['user_answer'])) ?></p>
                    <p class="review-line"><strong>Model answer:</strong><br><?= nl2br(e((string) $question['model_answer'])) ?></p>
                    <?php if (!empty($question['grading_rubric'])): ?>
                        <p class="review-line note-meta"><strong>Rubric:</strong> <?= nl2br(e((string) $question['grading_rubric'])) ?></p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($g['feedback'] !== null && $g['feedback'] !== ''): ?>
                    <p class="quiz-feedback"><strong>Feedback:</strong> <?= e((string) $g['feedback']) ?></p>
                <?php endif; ?>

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
        data-loading-text="Grading quiz..."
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
                $qType   = (string) ($question['question_type'] ?: 'multiple_choice');
                $current = (string) ($selectedAnswers[$qId] ?? '');
                ?>
                <fieldset
                    class="card quiz-question-card quiz-step"
                    data-question-index="<?= $index ?>"
                >
                    <legend class="sr-only">Question <?= $index + 1 ?></legend>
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
                        ?>
                        <div class="quiz-options">
                            <?php foreach ($options as $letter => $text): ?>
                                <?php $checked = (strtoupper($current) === $letter); ?>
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

                    <?php elseif ($qType === 'true_false'): ?>
                        <div class="quiz-options">
                            <?php foreach (['True', 'False'] as $tf): ?>
                                <?php $checked = (strcasecmp($current, $tf) === 0); ?>
                                <label class="quiz-option quiz-option-choice<?= $checked ? ' is-selected' : '' ?>">
                                    <input
                                        type="radio"
                                        name="answers[<?= $qId ?>]"
                                        value="<?= e($tf) ?>"
                                        class="quiz-radio"
                                        <?= $checked ? 'checked' : '' ?>
                                    >
                                    <span class="quiz-option-letter"><?= e($tf[0]) ?></span>
                                    <span class="quiz-option-text"><?= e($tf) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>

                    <?php elseif ($qType === 'identification'): ?>
                        <input
                            type="text"
                            name="answers[<?= $qId ?>]"
                            class="form-input"
                            value="<?= e($current) ?>"
                            placeholder="Type your answer..."
                            data-answer-input
                        >

                    <?php elseif ($qType === 'enumeration'): ?>
                        <textarea
                            name="answers[<?= $qId ?>]"
                            class="form-input"
                            rows="4"
                            placeholder="List one item per line (or separate with commas)..."
                            data-answer-input
                        ><?= e($current) ?></textarea>
                        <span class="form-hint">Partial credit is awarded for each correct item.</span>

                    <?php elseif ($qType === 'essay'): ?>
                        <textarea
                            name="answers[<?= $qId ?>]"
                            class="form-input"
                            rows="6"
                            placeholder="Write your essay answer here..."
                            data-answer-input
                        ><?= e($current) ?></textarea>
                        <span class="form-hint">Graded by AI using a rubric (up to <?= e($formatPts((float) ($question['max_points'] ?: ESSAY_MAX_POINTS))) ?> points).</span>
                    <?php endif; ?>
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
