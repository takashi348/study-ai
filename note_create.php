<?php
/**
 * Create a new note owned by the currently logged-in user.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user    = current_user();
$userId  = $user['id'];
$errors  = [];
$title   = '';
$subject = '';
$content = '';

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
        $pdo = get_db();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notes (user_id, title, subject, content)
                 VALUES (:user_id, :title, :subject, :content)'
            );
            $stmt->execute([
                ':user_id' => $userId,
                ':title'   => $title,
                ':subject' => $subject !== '' ? $subject : null,
                ':content' => $content,
            ]);

            $newNoteId = (int) $pdo->lastInsertId();
            set_flash('success', 'Note created successfully.');
            redirect('note_view.php?id=' . $newNoteId);
        } catch (PDOException $e) {
            error_log('Failed to create note: ' . $e->getMessage());
            $errors[] = 'Could not save your note. Please try again.';
        }
    }
}

$pageTitle = 'New Note';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <a href="<?= e(url('notes.php')) ?>" class="back-link">&larr; Back to My Notes</a>
    <h1>New Note</h1>
    <p>Add a study note to your personal library.</p>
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

    <form action="<?= e(url('note_create.php')) ?>" method="post" novalidate>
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
                placeholder="e.g. Photosynthesis Overview"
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
                placeholder="e.g. Biology"
            >
        </div>

        <div class="form-group">
            <label for="content" class="form-label">Content</label>
            <textarea
                id="content"
                name="content"
                class="form-input form-textarea"
                rows="10"
                placeholder="Write your study notes here..."
                required
            ><?= e($content) ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save Note</button>
            <a href="<?= e(url('notes.php')) ?>" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
