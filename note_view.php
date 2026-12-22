<?php
/**
 * View a single note belonging to the currently logged-in user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$noteId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$noteId || $noteId < 1) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

$pdo  = get_db();
$stmt = $pdo->prepare(
    'SELECT id, title, subject, content, created_at, updated_at
     FROM notes
     WHERE id = :id AND user_id = :user_id
     LIMIT 1'
);
$stmt->execute([
    ':id'      => $noteId,
    ':user_id' => $userId,
]);
$note = $stmt->fetch();

if (!$note) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

$createdAt = date('M j, Y g:i A', strtotime((string) $note['created_at']));
$updatedAt = date('M j, Y g:i A', strtotime((string) $note['updated_at']));

$pageTitle = (string) $note['title'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-header page-header-row">
    <div>
        <a href="<?= e(url('notes.php')) ?>" class="back-link">&larr; Back to My Notes</a>
        <?php if ($note['subject'] !== null && $note['subject'] !== ''): ?>
            <div class="note-view-badge">
                <span class="badge"><?= e((string) $note['subject']) ?></span>
            </div>
        <?php endif; ?>
        <h1><?= e((string) $note['title']) ?></h1>
        <p class="note-meta">
            Created <?= e($createdAt) ?> &middot; Last updated <?= e($updatedAt) ?>
        </p>
    </div>

    <div class="note-actions">
        <a href="<?= e(url('note_edit.php?id=' . (int) $note['id'])) ?>" class="btn btn-outline">Edit</a>
        <form
            action="<?= e(url('note_delete.php')) ?>"
            method="post"
            class="inline-form"
            data-confirm="Delete this note? This cannot be undone."
        >
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $note['id'] ?>">
            <button type="submit" class="btn btn-danger">Delete</button>
        </form>
    </div>
</div>

<article class="card note-detail-card">
    <div class="note-content"><?= nl2br(e((string) $note['content'])) ?></div>
</article>

<?php require __DIR__ . '/includes/footer.php'; ?>
