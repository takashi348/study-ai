<?php
/**
 * Generates a 5-question multiple-choice quiz from a user's note via Gemini
 * and saves it to the quizzes and quiz_questions tables.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/gemini.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('notes.php');
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
    set_flash('error', 'Your session expired. Please try generating the quiz again.');
    redirect('notes.php');
}

$noteId = filter_input(INPUT_POST, 'note_id', FILTER_VALIDATE_INT);
if (!$noteId || $noteId < 1) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

$noteStmt = $pdo->prepare(
    'SELECT id, title, subject, content
     FROM notes
     WHERE id = :id AND user_id = :user_id
     LIMIT 1'
);
$noteStmt->execute([
    ':id'      => $noteId,
    ':user_id' => $userId,
]);
$note = $noteStmt->fetch();

if (!$note) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

try {
    $questions = generate_quiz_from_note(
        (string) $note['title'],
        $note['subject'] !== null ? (string) $note['subject'] : null,
        (string) $note['content']
    );
} catch (RuntimeException $e) {
    set_flash('error', $e->getMessage());
    redirect('note_view.php?id=' . $noteId);
}

$quizTitle = 'Quiz: ' . (string) $note['title'];
if (mb_strlen($quizTitle) > 200) {
    $quizTitle = mb_substr($quizTitle, 0, 197) . '...';
}

$description = ($note['subject'] !== null && $note['subject'] !== '')
    ? 'AI-generated 5-question multiple-choice quiz for ' . (string) $note['subject'] . '.'
    : 'AI-generated 5-question multiple-choice quiz from your note.';

try {
    $pdo->beginTransaction();

    $insertQuizStmt = $pdo->prepare(
        'INSERT INTO quizzes (user_id, note_id, title, description)
         VALUES (:user_id, :note_id, :title, :description)'
    );
    $insertQuizStmt->execute([
        ':user_id'     => $userId,
        ':note_id'     => $noteId,
        ':title'       => $quizTitle,
        ':description' => $description,
    ]);

    $quizId = (int) $pdo->lastInsertId();

    $insertQuestionStmt = $pdo->prepare(
        'INSERT INTO quiz_questions
            (quiz_id, question_text, option_a, option_b, option_c, option_d, correct_option, explanation)
         VALUES
            (:quiz_id, :question_text, :option_a, :option_b, :option_c, :option_d, :correct_option, :explanation)'
    );

    foreach ($questions as $question) {
        $insertQuestionStmt->execute([
            ':quiz_id'        => $quizId,
            ':question_text'  => $question['question'],
            ':option_a'       => $question['options']['A'],
            ':option_b'       => $question['options']['B'],
            ':option_c'       => $question['options']['C'],
            ':option_d'       => $question['options']['D'],
            ':correct_option' => $question['correct_option'],
            ':explanation'    => $question['explanation'],
        ]);
    }

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Failed to save generated quiz: ' . $e->getMessage());
    set_flash('error', 'Could not save the generated quiz. Make sure the quiz_questions table includes the explanation column.');
    redirect('note_view.php?id=' . $noteId);
}

set_flash('success', 'Quiz generated with 5 questions and saved.');
redirect('quiz_view.php?id=' . $quizId);
