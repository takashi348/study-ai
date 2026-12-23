<?php
/**
 * Delete a note owned by the currently logged-in user (POST + CSRF only).
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('notes.php');
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
    set_flash('error', 'Your session expired. Please try deleting the note again.');
    redirect('notes.php');
}

$noteId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if (!$noteId || $noteId < 1) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

$user = current_user();
$pdo  = get_db();

try {
    $stmt = $pdo->prepare(
        'DELETE FROM notes
         WHERE id = :id AND user_id = :user_id'
    );
    $stmt->execute([
        ':id'      => $noteId,
        ':user_id' => $user['id'],
    ]);

    if ($stmt->rowCount() > 0) {
        set_flash('success', 'Note deleted.');
    } else {
        set_flash('error', 'Note not found.');
    }
} catch (PDOException $e) {
    error_log('Failed to delete note: ' . $e->getMessage());
    set_flash('error', 'Could not delete the note. Please try again.');
}

redirect('notes.php');
