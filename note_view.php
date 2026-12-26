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

$quizzesStmt = $pdo->prepare(
    'SELECT q.id, q.title, q.created_at, COUNT(qq.id) AS question_count
     FROM quizzes q
     LEFT JOIN quiz_questions qq ON qq.quiz_id = q.id
     WHERE q.note_id = :note_id AND q.user_id = :user_id
     GROUP BY q.id, q.title, q.created_at
     ORDER BY q.created_at DESC, q.id DESC'
);
$quizzesStmt->execute([
    ':note_id' => $noteId,
    ':user_id' => $userId,
]);
$noteQuizzes = $quizzesStmt->fetchAll();

$decksStmt = $pdo->prepare(
    'SELECT d.id, d.title, d.created_at, COUNT(f.id) AS card_count
     FROM flashcard_decks d
     LEFT JOIN flashcards f ON f.deck_id = d.id
     WHERE d.note_id = :note_id AND d.user_id = :user_id
     GROUP BY d.id, d.title, d.created_at
     ORDER BY d.created_at DESC, d.id DESC'
);
$decksStmt->execute([
    ':note_id' => $noteId,
    ':user_id' => $userId,
]);
$noteDecks = $decksStmt->fetchAll();

$chatStmt = $pdo->prepare(
    'SELECT id, role, message, created_at
     FROM note_chat_messages
     WHERE user_id = :user_id AND note_id = :note_id
     ORDER BY id ASC'
);
$chatStmt->execute([
    ':user_id' => $userId,
    ':note_id' => $noteId,
]);
$chatMessages = $chatStmt->fetchAll();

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
        <button
            type="button"
            class="btn btn-outline"
            data-explain-btn
            data-explain-url="<?= e(url('note_explain.php')) ?>"
            data-note-id="<?= (int) $note['id'] ?>"
            data-csrf-token="<?= e(csrf_token()) ?>"
        >Explain simply</button>
        <a href="<?= e(url('quiz_generate.php?note_id=' . (int) $note['id'])) ?>" class="btn btn-primary">Generate Quiz</a>
        <form
            action="<?= e(url('flashcards_generate.php')) ?>"
            method="post"
            class="inline-form"
            data-loading-text="Generating..."
        >
            <?= csrf_field() ?>
            <input type="hidden" name="note_id" value="<?= (int) $note['id'] ?>">
            <button type="submit" class="btn btn-outline">Generate Flashcards</button>
        </form>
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
    <div class="note-content" data-note-content><?= nl2br(e((string) $note['content'])) ?></div>
</article>

<section class="card explain-panel" data-explain-panel aria-live="polite" hidden>
    <div class="explain-panel-header">
        <h2>Simple Explanation</h2>
        <button type="button" class="alert-close" data-explain-close aria-label="Close explanation">&times;</button>
    </div>

    <div class="upload-status" data-explain-status role="status" hidden></div>

    <div class="explain-result" data-explain-result hidden></div>

    <div class="explain-actions" data-explain-actions hidden>
        <button type="button" class="btn btn-primary btn-sm" data-explain-save>Save to Note</button>
        <button type="button" class="btn btn-outline btn-sm" data-explain-retry>Regenerate</button>
    </div>
</section>

<div
    class="chat-widget"
    data-chat-widget
    data-chat-url="<?= e(url('note_chat.php')) ?>"
    data-note-id="<?= (int) $note['id'] ?>"
    data-csrf-token="<?= e(csrf_token()) ?>"
>
    <section
        class="card chat-panel"
        id="noteChatPanel"
        aria-label="Chat with this note"
        data-chat-panel
        hidden
    >
        <div class="chat-header">
            <div>
                <h2>Chat with this note</h2>
                <p class="note-meta">Answers come only from this note.</p>
            </div>
            <div class="chat-header-actions">
                <button
                    type="button"
                    class="btn btn-outline btn-sm"
                    data-chat-clear
                    <?= $chatMessages ? '' : 'hidden' ?>
                >Clear</button>
                <button
                    type="button"
                    class="alert-close"
                    data-chat-close
                    aria-label="Close chat"
                >&times;</button>
            </div>
        </div>

        <div class="chat-messages" data-chat-messages role="log" aria-live="polite">
            <p class="chat-empty note-meta" data-chat-empty <?= $chatMessages ? 'hidden' : '' ?>>
                Ask anything about this note to get started.
            </p>

            <?php foreach ($chatMessages as $msg): ?>
                <?php
                $isUserMsg = ((string) $msg['role'] === 'user');
                $msgTime   = date('g:i A', strtotime((string) $msg['created_at']));
                ?>
                <div class="chat-bubble-row <?= $isUserMsg ? 'is-user' : 'is-assistant' ?>">
                    <div class="chat-bubble <?= $isUserMsg ? 'chat-bubble-user' : 'chat-bubble-assistant' ?>">
                        <div class="chat-bubble-text"><?= nl2br(e((string) $msg['message'])) ?></div>
                        <span class="chat-bubble-meta"><?= e($isUserMsg ? 'You' : APP_NAME) ?> &middot; <?= e($msgTime) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="upload-status chat-status" data-chat-status role="status" hidden></div>

        <form class="chat-form" data-chat-form>
            <label for="chatQuestion" class="sr-only">Ask a question about this note</label>
            <input
                type="text"
                id="chatQuestion"
                name="message"
                class="form-input chat-input"
                maxlength="1000"
                placeholder="Ask a question..."
                autocomplete="off"
                data-chat-input
                required
            >
            <button type="submit" class="btn btn-primary" data-chat-send>Send</button>
        </form>
    </section>

    <button
        type="button"
        class="chat-fab"
        aria-expanded="false"
        aria-controls="noteChatPanel"
        aria-label="Open chat with this note"
        title="Chat with this note"
        data-chat-fab
    >
        <svg class="chat-fab-icon chat-fab-icon-chat" viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
        </svg>
        <svg class="chat-fab-icon chat-fab-icon-close" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <line x1="18" y1="6" x2="6" y2="18"/>
            <line x1="6" y1="6" x2="18" y2="18"/>
        </svg>
    </button>
</div>

<?php if ($noteQuizzes): ?>
    <section class="note-quizzes-section" aria-label="Generated quizzes for this note">
        <h2 class="section-heading">Generated Quizzes</h2>
        <div class="grid grid-2">
            <?php foreach ($noteQuizzes as $quiz): ?>
                <article class="card note-quiz-card">
                    <h3>
                        <a href="<?= e(url('quiz_view.php?id=' . (int) $quiz['id'])) ?>">
                            <?= e((string) $quiz['title']) ?>
                        </a>
                    </h3>
                    <p class="note-meta">
                        <?= (int) $quiz['question_count'] ?> questions
                        &middot; Created <?= e(date('M j, Y g:i A', strtotime((string) $quiz['created_at']))) ?>
                    </p>
                    <div class="card-action note-actions">
                        <a href="<?= e(url('quiz_take.php?id=' . (int) $quiz['id'])) ?>" class="btn btn-primary btn-sm">Take Quiz</a>
                        <a href="<?= e(url('quiz_view.php?id=' . (int) $quiz['id'])) ?>" class="btn btn-outline btn-sm">View Answers</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($noteDecks): ?>
    <section class="note-quizzes-section" aria-label="Generated flashcard decks for this note">
        <h2 class="section-heading">Flashcard Decks</h2>
        <div class="grid grid-2">
            <?php foreach ($noteDecks as $deck): ?>
                <article class="card note-quiz-card">
                    <h3>
                        <a href="<?= e(url('flashcards_view.php?id=' . (int) $deck['id'])) ?>">
                            <?= e((string) $deck['title']) ?>
                        </a>
                    </h3>
                    <p class="note-meta">
                        <?= (int) $deck['card_count'] ?> cards
                        &middot; Created <?= e(date('M j, Y g:i A', strtotime((string) $deck['created_at']))) ?>
                    </p>
                    <div class="card-action">
                        <a href="<?= e(url('flashcards_view.php?id=' . (int) $deck['id'])) ?>" class="btn btn-primary btn-sm">Study Flashcards</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
