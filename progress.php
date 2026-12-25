<?php
/**
 * Quiz progress & accuracy page.
 * Shows overall accuracy, breakdown by note or subject, and past quiz attempts
 * for the currently logged-in user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

$groupBy        = (($_GET['group'] ?? '') === 'note') ? 'note' : 'subject';
$filterSubject  = trim((string) ($_GET['subject'] ?? ''));
$filterNoteRaw  = filter_input(INPUT_GET, 'note_id', FILTER_VALIDATE_INT);
$filterNoteId   = ($filterNoteRaw && $filterNoteRaw > 0) ? (int) $filterNoteRaw : 0;

// 1. Overall summary stats
$overallStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS attempts,
        COALESCE(AVG(percentage), 0) AS avg_accuracy,
        COALESCE(MAX(percentage), 0) AS best_score,
        COALESCE(SUM(score), 0) AS total_correct,
        COALESCE(SUM(total_questions), 0) AS total_questions
     FROM quiz_results
     WHERE user_id = :user_id'
);
$overallStmt->execute([':user_id' => $userId]);
$overall = $overallStmt->fetch();

$totalAttempts   = (int) ($overall['attempts'] ?? 0);
$avgAccuracy     = (float) ($overall['avg_accuracy'] ?? 0);
$bestScore       = (float) ($overall['best_score'] ?? 0);
$totalCorrect    = (int) ($overall['total_correct'] ?? 0);
$totalQuestions  = (int) ($overall['total_questions'] ?? 0);

// 2. Grouped breakdown (by subject or by note)
if ($groupBy === 'note') {
    $breakdownStmt = $pdo->prepare(
        "SELECT
            n.id AS note_id,
            COALESCE(n.title, 'Deleted Note') AS label,
            COALESCE(NULLIF(TRIM(n.subject), ''), 'General') AS sub_label,
            COUNT(r.id) AS attempts,
            AVG(r.percentage) AS avg_accuracy,
            MAX(r.percentage) AS best_score
         FROM quiz_results r
         INNER JOIN quizzes q ON q.id = r.quiz_id AND q.user_id = r.user_id
         LEFT JOIN notes n ON n.id = q.note_id AND n.user_id = r.user_id
         WHERE r.user_id = :user_id
         GROUP BY n.id, n.title, n.subject
         ORDER BY avg_accuracy DESC, attempts DESC"
    );
    $breakdownStmt->execute([':user_id' => $userId]);
    $breakdownRows = $breakdownStmt->fetchAll();
} else {
    $breakdownStmt = $pdo->prepare(
        "SELECT
            COALESCE(NULLIF(TRIM(n.subject), ''), 'General') AS label,
            COUNT(r.id) AS attempts,
            AVG(r.percentage) AS avg_accuracy,
            MAX(r.percentage) AS best_score
         FROM quiz_results r
         INNER JOIN quizzes q ON q.id = r.quiz_id AND q.user_id = r.user_id
         LEFT JOIN notes n ON n.id = q.note_id AND n.user_id = r.user_id
         WHERE r.user_id = :user_id
         GROUP BY label
         ORDER BY avg_accuracy DESC, attempts DESC"
    );
    $breakdownStmt->execute([':user_id' => $userId]);
    $breakdownRows = $breakdownStmt->fetchAll();
}

// 3. Past quiz attempts (optionally filtered by subject or note_id)
$historyWhere  = ['r.user_id = :user_id'];
$historyParams = [':user_id' => $userId];

if ($filterNoteId > 0) {
    $historyWhere[]            = 'n.id = :note_id';
    $historyParams[':note_id'] = $filterNoteId;
} elseif ($filterSubject !== '') {
    $historyWhere[]            = "COALESCE(NULLIF(TRIM(n.subject), ''), 'General') = :subject";
    $historyParams[':subject'] = $filterSubject;
}

$historySql =
    "SELECT
        r.id,
        r.quiz_id,
        r.score,
        r.total_questions,
        r.percentage,
        r.completed_at,
        q.title AS quiz_title,
        n.id AS note_id,
        n.title AS note_title,
        COALESCE(NULLIF(TRIM(n.subject), ''), 'General') AS subject_label
     FROM quiz_results r
     INNER JOIN quizzes q ON q.id = r.quiz_id AND q.user_id = r.user_id
     LEFT JOIN notes n ON n.id = q.note_id AND n.user_id = r.user_id
     WHERE " . implode(' AND ', $historyWhere) . '
     ORDER BY r.completed_at DESC, r.id DESC';

$historyStmt = $pdo->prepare($historySql);
$historyStmt->execute($historyParams);
$history = $historyStmt->fetchAll();

// Active filter label for clear-filter button
$activeFilterLabel = '';
if ($filterNoteId > 0) {
    $activeFilterLabel = $history[0]['note_title'] ?? 'Selected note';
} elseif ($filterSubject !== '') {
    $activeFilterLabel = $filterSubject;
}

$pageTitle = 'Progress';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header page-header-row">
    <div>
        <a href="<?= e(url('dashboard.php')) ?>" class="back-link">&larr; Back to Dashboard</a>
        <h1>Progress</h1>
        <p>Track your average accuracy and past quiz scores by subject or note.</p>
    </div>

    <div class="mode-toggle" role="group" aria-label="Group progress by">
        <a
            href="<?= e(url('progress.php?group=subject')) ?>"
            class="mode-btn<?= $groupBy === 'subject' ? ' is-active' : '' ?>"
        >By Subject</a>
        <a
            href="<?= e(url('progress.php?group=note')) ?>"
            class="mode-btn<?= $groupBy === 'note' ? ' is-active' : '' ?>"
        >By Note</a>
    </div>
</div>

<?php if ($totalAttempts === 0): ?>
    <section class="card empty-state">
        <h2>No quiz results yet</h2>
        <p>Generate and complete a quiz from one of your notes to start tracking your accuracy.</p>
        <a href="<?= e(url('notes.php')) ?>" class="btn btn-primary">Go to My Notes</a>
    </section>
<?php else: ?>
    <section class="grid grid-2 grid-4" aria-label="Overall quiz accuracy">
        <div class="card stat-card">
            <span class="stat-label">Quiz Attempts</span>
            <span class="stat-value"><?= $totalAttempts ?></span>
        </div>

        <div class="card stat-card">
            <span class="stat-label">Average Accuracy</span>
            <span class="stat-value"><?= e(number_format($avgAccuracy, 1)) ?>%</span>
        </div>

        <div class="card stat-card">
            <span class="stat-label">Best Score</span>
            <span class="stat-value"><?= e(number_format($bestScore, 1)) ?>%</span>
        </div>

        <div class="card stat-card">
            <span class="stat-label">Correct Answers</span>
            <span class="stat-value"><?= $totalCorrect ?> / <?= $totalQuestions ?></span>
        </div>
    </section>

    <h2 class="section-heading">
        Average Accuracy <?= $groupBy === 'note' ? 'by Note' : 'by Subject' ?>
    </h2>
    <section class="grid grid-2" aria-label="Accuracy breakdown">
        <?php foreach ($breakdownRows as $row): ?>
            <?php
            $rowAvg   = (float) $row['avg_accuracy'];
            $rowBest  = (float) $row['best_score'];
            $rowCount = (int) $row['attempts'];
            $label    = (string) $row['label'];
            $fillClass = $rowAvg >= 80 ? 'is-good' : ($rowAvg >= 50 ? 'is-mid' : 'is-low');

            if ($groupBy === 'note') {
                $rowNoteId = isset($row['note_id']) ? (int) $row['note_id'] : 0;
                $filterUrl = $rowNoteId > 0
                    ? url('progress.php?group=note&note_id=' . $rowNoteId)
                    : url('progress.php?group=note');
                $isActive  = ($rowNoteId > 0 && $filterNoteId === $rowNoteId);
            } else {
                $filterUrl = url('progress.php?group=subject&subject=' . rawurlencode($label));
                $isActive  = ($filterSubject !== '' && $filterSubject === $label);
            }
            ?>
            <div class="card progress-card<?= $isActive ? ' is-active' : '' ?>">
                <a href="<?= e($filterUrl) ?>" class="progress-card-link">
                    <div class="progress-card-top">
                        <div>
                            <h3 class="progress-card-title"><?= e($label) ?></h3>
                            <?php if ($groupBy === 'note' && !empty($row['sub_label'])): ?>
                                <span class="note-meta"><?= e((string) $row['sub_label']) ?></span>
                            <?php endif; ?>
                        </div>
                        <span class="progress-card-pct"><?= e(number_format($rowAvg, 1)) ?>%</span>
                    </div>

                    <div class="quiz-progress-track" aria-hidden="true">
                        <div
                            class="quiz-progress-fill <?= e($fillClass) ?>"
                            data-progress-width="<?= e(number_format(min(100, max(0, $rowAvg)), 1)) ?>"
                        ></div>
                    </div>

                    <div class="progress-card-meta">
                        <span><?= $rowCount ?> <?= $rowCount === 1 ? 'attempt' : 'attempts' ?></span>
                        <span>Best: <?= e(number_format($rowBest, 1)) ?>%</span>
                    </div>
                </a>

                <div class="progress-card-actions">
                    <?php
                    $practiceUrl = $groupBy === 'note' && isset($row['note_id']) && (int) $row['note_id'] > 0
                        ? url('quiz_generate.php?note_id=' . (int) $row['note_id'] . '&reuse=1')
                        : url('quiz_generate.php?subject=' . rawurlencode($label));
                    ?>
                    <a href="<?= e($practiceUrl) ?>" class="btn btn-primary btn-sm">
                        <?= $groupBy === 'note' ? 'Practice this note' : 'Practice this subject' ?>
                    </a>
                </div>
            </div>
        <?php endforeach; ?>
    </section>

    <div class="section-heading-row">
        <h2 class="section-heading">Past Quiz Scores</h2>
        <?php if ($activeFilterLabel !== ''): ?>
            <div class="active-filter">
                <span class="note-meta">Filtered by: <strong><?= e($activeFilterLabel) ?></strong></span>
                <a href="<?= e(url('progress.php?group=' . $groupBy)) ?>" class="btn btn-outline btn-sm">Clear</a>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!$history): ?>
        <section class="card empty-state">
            <p>No quiz attempts match this filter.</p>
            <a href="<?= e(url('progress.php?group=' . $groupBy)) ?>" class="btn btn-outline btn-sm">Show All Attempts</a>
        </section>
    <?php else: ?>
        <section class="card table-card" aria-label="Past quiz attempts">
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Quiz</th>
                            <th>Note</th>
                            <th>Subject</th>
                            <th>Score</th>
                            <th>Accuracy</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $attempt): ?>
                            <?php
                            $pct        = (float) $attempt['percentage'];
                            $badgeClass = $pct >= 80 ? 'badge-success' : ($pct >= 50 ? 'badge-info' : 'badge-error');
                            $attemptDate = date('M j, Y g:i A', strtotime((string) $attempt['completed_at']));
                            ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('quiz_take.php?id=' . (int) $attempt['quiz_id'])) ?>">
                                        <?= e((string) $attempt['quiz_title']) ?>
                                    </a>
                                </td>
                                <td>
                                    <?php if ($attempt['note_id'] !== null): ?>
                                        <a href="<?= e(url('note_view.php?id=' . (int) $attempt['note_id'])) ?>">
                                            <?= e((string) $attempt['note_title']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="note-meta">Deleted note</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-inline"><?= e((string) $attempt['subject_label']) ?></span>
                                </td>
                                <td><?= (int) $attempt['score'] ?> / <?= (int) $attempt['total_questions'] ?></td>
                                <td>
                                    <span class="badge badge-inline <?= e($badgeClass) ?>">
                                        <?= e(number_format($pct, 1)) ?>%
                                    </span>
                                </td>
                                <td class="note-meta"><?= e($attemptDate) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
