<?php
/**
 * Generates term-and-definition flashcards from a user's note via Gemini
 * and saves them to the flashcard_decks and flashcards tables.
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
    set_flash('error', 'Your session expired. Please try generating flashcards again.');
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
    $cards = generate_flashcards_from_note(
        (string) $note['title'],
        $note['subject'] !== null ? (string) $note['subject'] : null,
        (string) $note['content']
    );
} catch (RuntimeException $e) {
    set_flash('error', $e->getMessage());
    redirect('note_view.php?id=' . $noteId);
}

$deckTitle = 'Flashcards: ' . (string) $note['title'];
if (mb_strlen($deckTitle) > 200) {
    $deckTitle = mb_substr($deckTitle, 0, 197) . '...';
}

try {
    $pdo->beginTransaction();

    $insertDeckStmt = $pdo->prepare(
        'INSERT INTO flashcard_decks (user_id, note_id, title)
         VALUES (:user_id, :note_id, :title)'
    );
    $insertDeckStmt->execute([
        ':user_id' => $userId,
        ':note_id' => $noteId,
        ':title'   => $deckTitle,
    ]);

    $deckId = (int) $pdo->lastInsertId();

    $insertCardStmt = $pdo->prepare(
        'INSERT INTO flashcards (deck_id, term, definition)
         VALUES (:deck_id, :term, :definition)'
    );

    foreach ($cards as $card) {
        $insertCardStmt->execute([
            ':deck_id'    => $deckId,
            ':term'       => $card['term'],
            ':definition' => $card['definition'],
        ]);
    }

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Failed to save generated flashcards: ' . $e->getMessage());
    set_flash('error', 'Could not save the generated flashcards. Please try again.');
    redirect('note_view.php?id=' . $noteId);
}

set_flash('success', sprintf('Generated %d flashcards.', count($cards)));
redirect('flashcards_view.php?id=' . $deckId);
