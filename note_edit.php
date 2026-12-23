<?php
/**
 * Edit an existing note owned by the currently logged-in user.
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

if (!$note) {
    set_flash('error', 'Note not found.');
    redirect('notes.php');
}

$errors  = [];
$title   = (string) $note['title'];
$subject = (string) ($note['subject'] ?? '');
$content = (string) $note['content'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $title     = trim((string) ($_POST['title'] ?? ''));
    $subject   = trim((string) ($_POST['subject'] ?? ''));
    $content   = trim((string) ($_POST['content'] ?? ''));

    if (!verify_csrf(is_string($csrfToken) ? $csrfToken : null)) {
        $errors[] = 'Your session expired. Please submit the form again.';
    }

    if ($title === '') {
        $errors[] = 'Please enter a title for your note.';
    } elseif (mb_strlen($title) > 200) {
        $errors[] = 'Title must be 200 characters or fewer.';
    }

    if (mb_strlen($subject) > 100) {
        $errors[] = 'Subject must be 100 characters or fewer.';
    }

    if ($content === '') {
        $errors[] = 'Please enter content for your note.';
    }

    if (!$errors) {
        try {
            $updateStmt = $pdo->prepare(
                'UPDATE notes
                 SET title = :title, subject = :subject, content = :content
                 WHERE id = :id AND user_id = :user_id'
            );
            $updateStmt->execute([
                ':title'   => $title,
                ':subject' => $subject !== '' ? $subject : null,
                ':content' => $content,
                ':id'      => $noteId,
                ':user_id' => $userId,
            ]);

            set_flash('success', 'Note updated successfully.');
            redirect('note_view.php?id=' . $noteId);
        } catch (PDOException $e) {
            error_log('Failed to update note: ' . $e->getMessage());
            $errors[] = 'Could not update your note. Please try again.';
        }
    }
}

$pageTitle = 'Edit Note';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="back-link">&larr; Back to Note</a>
    <h1>Edit Note</h1>
    <p>Update the title, subject, or content of your note.</p>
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

    <form action="<?= e(url('note_edit.php?id=' . $noteId)) ?>" method="post" novalidate>
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="title" class="form-label">Title</label>
            <input
                type="text"
                id="title"
                name="title"
                class="form-input"
                value="<?= e($title) ?>"
                maxlength="200"
                required
            >
        </div>

        <div class="form-group">
            <label for="subject" class="form-label">Subject <span class="label-optional">(optional)</span></label>
            <input
                type="text"
                id="subject"
                name="subject"
                class="form-input"
                value="<?= e($subject) ?>"
                maxlength="100"
            >
        </div>

        <div class="form-group">
            <label for="content" class="form-label">Content</label>
            <textarea
                id="content"
                name="content"
                class="form-input form-textarea"
                rows="10"
                required
            ><?= e($content) ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
