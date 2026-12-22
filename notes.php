<?php
/**
 * Notes list page.
 * Displays only notes belonging to the currently logged-in user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$pdo    = get_db();

$stmt = $pdo->prepare(
    'SELECT id, title, subject, content, created_at, updated_at
     FROM notes
     WHERE user_id = :user_id
     ORDER BY updated_at DESC, id DESC'
);
$stmt->execute([':user_id' => $userId]);
$notes = $stmt->fetchAll();

$pageTitle = 'My Notes';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header page-header-row">
    <div>
        <h1>My Notes</h1>
        <p>Create, review, and manage your personal study notes.</p>
    </div>
    <a href="<?= e(url('note_create.php')) ?>" class="btn btn-primary">+ New Note</a>
</div>

<?php if (!$notes): ?>
    <section class="card empty-state">
        <h2>No notes yet</h2>
        <p>Start capturing your study material by creating your first note.</p>
        <a href="<?= e(url('note_create.php')) ?>" class="btn btn-primary">Create Your First Note</a>
    </section>
<?php else: ?>
    <section class="grid grid-2" aria-label="Your notes">
        <?php foreach ($notes as $note): ?>
            <?php
            $rawContent = (string) $note['content'];
            $preview    = mb_strlen($rawContent) > 160
                ? mb_substr($rawContent, 0, 160) . '...'
                : $rawContent;
            $updatedAt  = date('M j, Y g:i A', strtotime((string) $note['updated_at']));
            $noteId     = (int) $note['id'];
            ?>
            <article class="card note-card">
                <div class="note-card-header">
                    <?php if ($note['subject'] !== null && $note['subject'] !== ''): ?>
                        <span class="badge"><?= e((string) $note['subject']) ?></span>
                    <?php endif; ?>
                    <h2 class="note-card-title">
                        <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>"><?= e((string) $note['title']) ?></a>
                    </h2>
                </div>

                <p class="note-card-preview"><?= nl2br(e($preview)) ?></p>

                <div class="note-card-footer">
                    <span class="note-meta">Updated <?= e($updatedAt) ?></span>
                    <div class="note-actions">
                        <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-outline btn-sm">View</a>
                        <form
                            action="<?= e(url('quiz_generate.php')) ?>"
                            method="post"
                            class="inline-form"
                            data-loading-text="Generating..."
                        >
                            <?= csrf_field() ?>
                            <input type="hidden" name="note_id" value="<?= $noteId ?>">
                            <button type="submit" class="btn btn-primary btn-sm">Generate Quiz</button>
                        </form>
                        <a href="<?= e(url('note_edit.php?id=' . $noteId)) ?>" class="btn btn-outline btn-sm">Edit</a>
                        <form
                            action="<?= e(url('note_delete.php')) ?>"
                            method="post"
                            class="inline-form"
                            data-confirm="Delete this note? This cannot be undone."
                        >
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= $noteId ?>">
                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
