<?php
/**
 * AJAX endpoint for "Explain simply" on a note.
 * Supports:
 * - action=explain : generates a beginner-friendly explanation with a short example via Gemini
 * - action=save    : appends the explanation as an extra section of the user's note
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/gemini.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in to use this feature.']);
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

$action = (string) ($_POST['action'] ?? 'explain');
$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

try {
    $stmt = $pdo->prepare(
        'SELECT id, title, subject, content
         FROM notes
         WHERE id = :id AND user_id = :user_id
         LIMIT 1'
    );
    $stmt->execute([
        ':id'      => $noteId,
        ':user_id' => $userId,
    ]);
    $note = $stmt->fetch();
} catch (PDOException $e) {
    error_log('Failed to load note for explain simply: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load your note. Please try again.']);
    exit;
}

if (!$note) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Note not found.']);
    exit;
}

if ($action === 'save') {
    $explanation = trim((string) ($_POST['explanation'] ?? ''));
    if ($explanation === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'There is no explanation to save.']);
        exit;
    }

    if (mb_strlen($explanation) > 10000) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'The explanation is too long to save.']);
        exit;
    }

    $updatedContent = rtrim((string) $note['content']) . "\n\nSimple Explanation\n" . $explanation;

    try {
        $updateStmt = $pdo->prepare(
            'UPDATE notes
             SET content = :content
             WHERE id = :id AND user_id = :user_id'
        );
        $updateStmt->execute([
            ':content' => $updatedContent,
            ':id'      => $noteId,
            ':user_id' => $userId,
        ]);

        echo json_encode([
            'ok'      => true,
            'content' => $updatedContent,
            'message' => 'Simple explanation saved to your note.',
        ], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        error_log('Failed to save simple explanation: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not save the explanation to your note. Please try again.']);
    }
    exit;
}

if ($action !== 'explain') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid action.']);
    exit;
}

try {
    $explanation = explain_note_simply_with_gemini(
        (string) $note['title'],
        $note['subject'] !== null ? (string) $note['subject'] : null,
        (string) $note['content']
    );

    echo json_encode([
        'ok'          => true,
        'explanation' => $explanation,
    ], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Unexpected explain simply error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Something went wrong while generating the explanation. Please try again.']);
}
