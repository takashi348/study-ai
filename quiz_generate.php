<?php
/**
 * Custom Quiz Generator page.
 * GET  : shows the builder form (difficulty + counts per question type, max 50 total).
 * POST : generates questions in batches via Gemini, validates, saves to DB, and opens quiz_take.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/quiz_ai.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

$types   = quiz_question_types();
$errors  = [];
$noteId  = filter_input(INPUT_GET, 'note_id', FILTER_VALIDATE_INT) ?: 0;
$subject = trim((string) ($_GET['subject'] ?? ''));
$reuse   = (($_GET['reuse'] ?? '') === '1');

// Default custom settings
$difficulty = 'medium';
$counts = [
    'multiple_choice' => 5,
    'true_false'      => 0,
    'identification'  => 0,
    'enumeration'     => 0,
    'essay'           => 0,
];

// Load all user notes (scoped strictly to user_id) for the selector.
$allNotesStmt = $pdo->prepare(
    'SELECT id, title, subject
     FROM notes
     WHERE user_id = :user_id
     ORDER BY updated_at DESC, id DESC'
);
$allNotesStmt->execute([':user_id' => $userId]);
$allNotes = $allNotesStmt->fetchAll();

if (!$allNotes) {
    set_flash('info', 'Create a note first before generating a quiz.');
    redirect('note_create.php');
}

// If opened via "Practice this subject", pre-select the latest note in that subject.
if ($noteId < 1 && $subject !== '') {
    foreach ($allNotes as $n) {
        $nSubject = trim((string) ($n['subject'] ?? ''));
        $nLabel   = $nSubject !== '' ? $nSubject : 'General';
        if ($nLabel === $subject) {
            $noteId = (int) $n['id'];
            break;
        }
    }
    $reuse = true;
}

if ($noteId < 1) {
    $noteId = (int) $allNotes[0]['id'];
}

// Ensure selected note actually belongs to this user.
$selectedNote = null;
foreach ($allNotes as $n) {
    if ((int) $n['id'] === $noteId) {
        $selectedNote = $n;
        break;
    }
}
if (!$selectedNote) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

// Optionally pre-fill custom settings from the most recent quiz for this subject or note.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $reuse) {
    $lastSettingsJson = null;

    if ($subject !== '') {
        $lastStmt = $pdo->prepare(
            "SELECT q.settings_json
             FROM quizzes q
             LEFT JOIN notes n ON n.id = q.note_id AND n.user_id = q.user_id
             WHERE q.user_id = :user_id
               AND q.settings_json IS NOT NULL
               AND COALESCE(NULLIF(TRIM(n.subject), ''), 'General') = :subject
             ORDER BY q.created_at DESC, q.id DESC
             LIMIT 1"
        );
        $lastStmt->execute([':user_id' => $userId, ':subject' => $subject]);
        $lastSettingsJson = $lastStmt->fetchColumn();
    } else {
        $lastStmt = $pdo->prepare(
            'SELECT settings_json
             FROM quizzes
             WHERE user_id = :user_id AND note_id = :note_id AND settings_json IS NOT NULL
             ORDER BY created_at DESC, id DESC
             LIMIT 1'
        );
        $lastStmt->execute([':user_id' => $userId, ':note_id' => $noteId]);
        $lastSettingsJson = $lastStmt->fetchColumn();
    }

    if (is_string($lastSettingsJson) && $lastSettingsJson !== '') {
        $saved = json_decode($lastSettingsJson, true);
        if (is_array($saved)) {
            if (isset($saved['difficulty']) && in_array($saved['difficulty'], ['easy', 'medium', 'hard'], true)) {
                $difficulty = $saved['difficulty'];
            }
            if (isset($saved['counts']) && is_array($saved['counts'])) {
                foreach (array_keys($types) as $typeKey) {
                    $counts[$typeKey] = max(0, min(QUIZ_MAX_QUESTIONS, (int) ($saved['counts'][$typeKey] ?? 0)));
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken  = $_POST['csrf_token'] ?? null;
    $postNoteId = filter_input(INPUT_POST, 'note_id', FILTER_VALIDATE_INT) ?: 0;
    $difficulty = strtolower(trim((string) ($_POST['difficulty'] ?? 'medium')));
    $rawCounts  = $_POST['counts'] ?? [];

    if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
        $errors[] = 'Your session expired. Please submit the form again.';
    }

    if (!in_array($difficulty, ['easy', 'medium', 'hard'], true)) {
        $difficulty = 'medium';
    }

    $totalRequested = 0;
    foreach (array_keys($types) as $typeKey) {
        $val = is_array($rawCounts) ? ($rawCounts[$typeKey] ?? 0) : 0;
        $num = filter_var($val, FILTER_VALIDATE_INT);
        $num = ($num !== false && $num >= 0) ? $num : 0;
        $counts[$typeKey] = $num;
        $totalRequested  += $num;
    }

    if ($totalRequested < 1) {
        $errors[] = 'Please request at least 1 question.';
    } elseif ($totalRequested > QUIZ_MAX_QUESTIONS) {
        $errors[] = sprintf('You can request at most %d questions per quiz.', QUIZ_MAX_QUESTIONS);
    }

    $noteStmt = $pdo->prepare(
        'SELECT id, title, subject, content
         FROM notes
         WHERE id = :id AND user_id = :user_id
         LIMIT 1'
    );
    $noteStmt->execute([
        ':id'      => $postNoteId,
        ':user_id' => $userId,
    ]);
    $note = $noteStmt->fetch();

    if (!$note) {
        $errors[] = 'Selected note was not found.';
    } else {
        $noteId = (int) $note['id'];
    }

    if (!$errors && $note) {
        try {
            $questions = generate_custom_quiz_from_note(
                (string) $note['title'],
                $note['subject'] !== null ? (string) $note['subject'] : null,
                (string) $note['content'],
                $difficulty,
                $counts
            );
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
            $questions = [];
        }

        if (!$errors && $questions) {
            $quizTitle = 'Quiz: ' . (string) $note['title'];
            if (mb_strlen($quizTitle) > 200) {
                $quizTitle = mb_substr($quizTitle, 0, 197) . '...';
            }

            $parts = [];
            foreach ($counts as $typeKey => $qty) {
                if ($qty > 0) {
                    $parts[] = $qty . ' ' . $types[$typeKey];
                }
            }

            $description = sprintf(
                '%s difficulty · %d questions (%s).',
                ucfirst($difficulty),
                count($questions),
                implode(', ', $parts)
            );

            $settingsJson = json_encode([
                'difficulty' => $difficulty,
                'counts'     => $counts,
            ], JSON_UNESCAPED_UNICODE);

            try {
                $pdo->beginTransaction();

                $insertQuizStmt = $pdo->prepare(
                    'INSERT INTO quizzes (user_id, note_id, title, description, difficulty, settings_json)
                     VALUES (:user_id, :note_id, :title, :description, :difficulty, :settings_json)'
                );
                $insertQuizStmt->execute([
                    ':user_id'       => $userId,
                    ':note_id'       => $noteId,
                    ':title'         => $quizTitle,
                    ':description'   => $description,
                    ':difficulty'    => $difficulty,
                    ':settings_json' => $settingsJson ?: null,
                ]);

                $quizId = (int) $pdo->lastInsertId();

                $insertQuestionStmt = $pdo->prepare(
                    'INSERT INTO quiz_questions (
                        quiz_id, question_type, question_text,
                        option_a, option_b, option_c, option_d,
                        correct_option, correct_answer, accepted_answers_json,
                        model_answer, grading_rubric, max_points, explanation
                     ) VALUES (
                        :quiz_id, :question_type, :question_text,
                        :option_a, :option_b, :option_c, :option_d,
                        :correct_option, :correct_answer, :accepted_answers_json,
                        :model_answer, :grading_rubric, :max_points, :explanation
                     )'
                );

                foreach ($questions as $q) {
                    $acceptedJson = $q['accepted_answers'] !== null
                        ? json_encode($q['accepted_answers'], JSON_UNESCAPED_UNICODE)
                        : null;

                    $insertQuestionStmt->execute([
                        ':quiz_id'               => $quizId,
                        ':question_type'         => $q['question_type'],
                        ':question_text'         => $q['question'],
                        ':option_a'              => $q['options']['A'],
                        ':option_b'              => $q['options']['B'],
                        ':option_c'              => $q['options']['C'],
                        ':option_d'              => $q['options']['D'],
                        ':correct_option'        => $q['correct_option'],
                        ':correct_answer'        => $q['correct_answer'],
                        ':accepted_answers_json' => $acceptedJson,
                        ':model_answer'          => $q['model_answer'],
                        ':grading_rubric'        => $q['grading_rubric'],
                        ':max_points'            => $q['max_points'],
                        ':explanation'           => $q['explanation'],
                    ]);
                }

                $pdo->commit();
                set_flash('success', sprintf('Generated %d questions! Ready to start.', count($questions)));
                redirect('quiz_take.php?id=' . $quizId);
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Failed to save custom quiz: ' . $e->getMessage());
                $errors[] = 'Could not save the generated quiz. Please try again.';
            }
        }
    }
}

$initialTotal = array_sum($counts);
$pageTitle    = 'Generate Quiz';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="back-link">&larr; Back to Note</a>
    <h1>Generate Custom Quiz</h1>
    <p>Choose your difficulty and set how many questions of each type you want (1 to <?= QUIZ_MAX_QUESTIONS ?> total).</p>
</div>

<section class="card form-card">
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
        action="<?= e(url('quiz_generate.php?note_id=' . $noteId)) ?>"
        method="post"
        data-quiz-builder
        data-max-total="<?= QUIZ_MAX_QUESTIONS ?>"
        data-loading-text="Generating quiz..."
    >
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="note_id" class="form-label">Source Note</label>
            <select id="note_id" name="note_id" class="form-input" required>
                <?php foreach ($allNotes as $n): ?>
                    <?php
                    $label = (string) $n['title'];
                    if (!empty($n['subject'])) {
                        $label .= ' (' . (string) $n['subject'] . ')';
                    }
                    ?>
                    <option value="<?= (int) $n['id'] ?>"<?= (int) $n['id'] === $noteId ? ' selected' : '' ?>>
                        <?= e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <span class="form-label">Difficulty</span>
            <div class="difficulty-group" role="radiogroup" aria-label="Quiz difficulty">
                <?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $val => $label): ?>
                    <label class="difficulty-option">
                        <input
                            type="radio"
                            name="difficulty"
                            value="<?= e($val) ?>"
                            <?= $difficulty === $val ? 'checked' : '' ?>
                        >
                        <span><?= e($label) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="form-group">
            <div class="builder-counts-header">
                <span class="form-label">Questions by Type</span>
                <span class="builder-total" data-builder-total>
                    Total: <strong><?= $initialTotal ?></strong> / <?= QUIZ_MAX_QUESTIONS ?>
                </span>
            </div>

            <div class="builder-counts-grid">
                <?php foreach ($types as $typeKey => $label): ?>
                    <div class="builder-count-row">
                        <label for="count_<?= e($typeKey) ?>" class="builder-count-label"><?= e($label) ?></label>
                        <input
                            type="number"
                            id="count_<?= e($typeKey) ?>"
                            name="counts[<?= e($typeKey) ?>]"
                            class="form-input builder-count-input"
                            min="0"
                            max="<?= QUIZ_MAX_QUESTIONS ?>"
                            value="<?= (int) $counts[$typeKey] ?>"
                            data-builder-count
                        >
                    </div>
                <?php endforeach; ?>
            </div>

            <span class="form-hint" data-builder-hint>
                Generated in batches of up to <?= QUIZ_BATCH_SIZE ?> questions per type. Larger quizzes take a little longer.
            </span>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary" data-builder-submit>Generate Quiz</button>
            <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
