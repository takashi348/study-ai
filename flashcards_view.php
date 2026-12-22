<?php
/**
 * Displays a flashcard deck belonging to the currently logged-in user
 * with an interactive 3D flip-card view and an all-cards overview toggle.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$user   = current_user();
$userId = $user['id'];
$deckId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$deckId || $deckId < 1) {
    set_flash('error', 'Flashcard deck not found.');
    redirect('notes.php');
}

$pdo  = get_db();
$stmt = $pdo->prepare(
    'SELECT d.id, d.note_id, d.title, d.created_at
     FROM flashcard_decks d
     WHERE d.id = :id AND d.user_id = :user_id
     LIMIT 1'
);
$stmt->execute([
    ':id'      => $deckId,
    ':user_id' => $userId,
]);
$deck = $stmt->fetch();

if (!$deck) {
    set_flash('error', 'Flashcard deck not found.');
    redirect('notes.php');
}

$cardsStmt = $pdo->prepare(
    'SELECT id, term, definition
     FROM flashcards
     WHERE deck_id = :deck_id
     ORDER BY id ASC'
);
$cardsStmt->execute([':deck_id' => $deckId]);
$cards = $cardsStmt->fetchAll();

$createdAt = date('M j, Y g:i A', strtotime((string) $deck['created_at']));
$noteId    = $deck['note_id'] !== null ? (int) $deck['note_id'] : null;

$pageTitle = (string) $deck['title'];
require __DIR__ . '/includes/header.php';
?>

<div class="page-header page-header-row">
    <div>
        <?php if ($noteId !== null): ?>
            <a href="<?= e(url('note_view.php?id=' . $noteId)) ?>" class="back-link">&larr; Back to Note</a>
        <?php else: ?>
            <a href="<?= e(url('notes.php')) ?>" class="back-link">&larr; Back to My Notes</a>
        <?php endif; ?>
        <h1><?= e((string) $deck['title']) ?></h1>
        <p class="note-meta">
            <?= count($cards) ?> cards &middot; Created <?= e($createdAt) ?>
        </p>
    </div>

    <div class="note-actions">
        <?php if ($cards): ?>
            <div class="mode-toggle" role="group" aria-label="Flashcard view mode">
                <button type="button" class="mode-btn is-active" data-fc-mode="flip">Flip view</button>
                <button type="button" class="mode-btn" data-fc-mode="list">All cards</button>
            </div>
        <?php endif; ?>
        <?php if ($noteId !== null): ?>
            <form
                action="<?= e(url('flashcards_generate.php')) ?>"
                method="post"
                class="inline-form"
                data-loading-text="Generating..."
            >
                <?= csrf_field() ?>
                <input type="hidden" name="note_id" value="<?= $noteId ?>">
                <button type="submit" class="btn btn-outline btn-sm">Regenerate</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$cards): ?>
    <section class="card empty-state">
        <h2>No flashcards found</h2>
        <p>This deck does not have any saved cards yet.</p>
    </section>
<?php else: ?>
    <section class="flashcard-app" data-flashcard-app data-mode="flip">
        <div class="flashcard-flip-view" data-fc-flip-view>
            <div class="quiz-progress">
                <div class="quiz-progress-meta">
                    <span data-fc-counter>Card 1 of <?= count($cards) ?></span>
                    <span data-fc-side-label>Term</span>
                </div>
                <div class="quiz-progress-track" aria-hidden="true">
                    <div class="quiz-progress-fill" data-fc-progress></div>
                </div>
            </div>

            <div class="flashcard-stage">
                <?php foreach ($cards as $index => $card): ?>
                    <div
                        class="flashcard<?= $index === 0 ? ' is-current' : '' ?>"
                        role="button"
                        tabindex="0"
                        aria-label="Flip flashcard"
                        data-flashcard
                        data-index="<?= $index ?>"
                    >
                        <div class="flashcard-inner">
                            <div class="flashcard-face flashcard-front">
                                <span class="flashcard-label">Term</span>
                                <div class="flashcard-text"><?= e((string) $card['term']) ?></div>
                                <span class="flashcard-hint">Click or press Space to flip</span>
                            </div>
                            <div class="flashcard-face flashcard-back">
                                <span class="flashcard-label">Definition</span>
                                <div class="flashcard-text flashcard-definition"><?= nl2br(e((string) $card['definition'])) ?></div>
                                <span class="flashcard-hint">Click or press Space to flip back</span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="flashcard-controls">
                <button type="button" class="btn btn-outline" data-fc-prev>&larr; Previous</button>
                <button type="button" class="btn btn-outline btn-sm" data-fc-shuffle>Shuffle</button>
                <button type="button" class="btn btn-primary" data-fc-next>Next &rarr;</button>
            </div>
        </div>

        <div class="grid grid-2 flashcard-list-view" data-fc-list-view hidden>
            <?php foreach ($cards as $index => $card): ?>
                <article class="card flashcard-pair-card">
                    <span class="badge">Card <?= $index + 1 ?></span>
                    <h2 class="flashcard-pair-term"><?= e((string) $card['term']) ?></h2>
                    <p class="flashcard-pair-def"><?= nl2br(e((string) $card['definition'])) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
