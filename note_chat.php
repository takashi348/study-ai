<?php
/**
 * AJAX endpoint for "Chat with this note".
 * - action=ask   : sends the note, last 6 messages, and question to Gemini; saves both turns.
 * - action=clear : deletes saved chat history for this user and note.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/gemini.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in to chat with your notes.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Invalid request method.']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.']);
    exit;
}

$noteId = filter_input(INPUT_POST, 'note_id', FILTER_VALIDATE_INT);
if (!$noteId || $noteId < 1) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Note not found.']);
    exit;
}

$action = (string) ($_POST['action'] ?? 'ask');
$user   = current_user();
$userId = $user['id'];

// Release the PHP session lock before any DB/API work so concurrent requests don't hang.
session_write_close();

$pdo    = get_db();

try {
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
} catch (PDOException $e) {
    error_log('Failed to load note for chat: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load your note. Please try again.']);
    exit;
}

if (!$note) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Note not found.']);
    exit;
}

if ($action === 'clear') {
    try {
        $delStmt = $pdo->prepare(
            'DELETE FROM note_chat_messages
             WHERE user_id = :user_id AND note_id = :note_id'
        );
        $delStmt->execute([
            ':user_id' => $userId,
            ':note_id' => $noteId,
        ]);
        echo json_encode(['ok' => true]);
    } catch (PDOException $e) {
        error_log('Failed to clear note chat: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not clear chat history. Please try again.']);
    }
    exit;
}

if ($action !== 'ask') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid action.']);
    exit;
}

$question = trim((string) ($_POST['message'] ?? ''));
if ($question === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please enter a question.']);
    exit;
}

if (mb_strlen($question) > 1000) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Question must be 1,000 characters or fewer.']);
    exit;
}

// Fetch last 6 messages for conversational context (oldest -> newest).
$history = [];
try {
    $historyStmt = $pdo->prepare(
        'SELECT role, message
         FROM note_chat_messages
         WHERE user_id = :user_id AND note_id = :note_id
         ORDER BY id DESC
         LIMIT 6'
    );
    $historyStmt->execute([
        ':user_id' => $userId,
        ':note_id' => $noteId,
    ]);
    $history = array_reverse($historyStmt->fetchAll());
} catch (PDOException $e) {
    error_log('Failed to fetch note chat history: ' . $e->getMessage());
}

try {
    $reply = chat_with_note_gemini(
        (string) $note['title'],
        $note['subject'] !== null ? (string) $note['subject'] : null,
        (string) $note['content'],
        $history,
        $question
    );
} catch (RuntimeException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    error_log('Unexpected note chat error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Something went wrong while answering your question. Please try again.']);
    exit;
}

try {
    $pdo->beginTransaction();

    $insertStmt = $pdo->prepare(
        'INSERT INTO note_chat_messages (user_id, note_id, role, message)
         VALUES (:user_id, :note_id, :role, :message)'
    );

    $insertStmt->execute([
        ':user_id' => $userId,
        ':note_id' => $noteId,
        ':role'    => 'user',
        ':message' => $question,
    ]);

    $insertStmt->execute([
        ':user_id' => $userId,
        ':note_id' => $noteId,
        ':role'    => 'assistant',
        ':message' => $reply,
    ]);

    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Failed to save note chat messages: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not save this chat message. Please try again.']);
    exit;
}

echo json_encode([
    'ok'                => true,
    'user_message'      => $question,
    'assistant_message' => $reply,
    'timestamp'         => date('g:i A'),
], JSON_UNESCAPED_UNICODE);
