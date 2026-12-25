<?php
/**
 * Admin-only overview page.
 * Lists all users with their note count, quiz count, and total quiz attempts.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_admin();

$pdo = get_db();

$usersStmt = $pdo->query(
    'SELECT
        u.id,
        u.full_name,
        u.email,
        u.role,
        u.created_at,
        (SELECT COUNT(*) FROM notes n WHERE n.user_id = u.id) AS notes_count,
        (SELECT COUNT(*) FROM quizzes q WHERE q.user_id = u.id) AS quizzes_count,
        (SELECT COUNT(*) FROM quiz_results r WHERE r.user_id = u.id) AS attempts_count
     FROM users u
     ORDER BY u.created_at DESC, u.id DESC'
);
$users = $usersStmt->fetchAll();

$totalUsers    = count($users);
$totalNotes    = 0;
$totalQuizzes  = 0;
$totalAttempts = 0;

foreach ($users as $row) {
    $totalNotes    += (int) $row['notes_count'];
    $totalQuizzes  += (int) $row['quizzes_count'];
    $totalAttempts += (int) $row['attempts_count'];
}

$pageTitle = 'Admin Overview';
require __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <a href="<?= e(url('dashboard.php')) ?>" class="back-link">&larr; Back to Dashboard</a>
    <h1>Admin Overview</h1>
    <p>User activity summary across notes, quizzes, and quiz attempts.</p>
</div>

<section class="grid grid-2 grid-4" aria-label="Site-wide statistics">
    <div class="card stat-card">
        <span class="stat-label">Total Users</span>
        <span class="stat-value"><?= $totalUsers ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Total Notes</span>
        <span class="stat-value"><?= $totalNotes ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Total Quizzes</span>
        <span class="stat-value"><?= $totalQuizzes ?></span>
    </div>

    <div class="card stat-card">
        <span class="stat-label">Total Quiz Attempts</span>
        <span class="stat-value"><?= $totalAttempts ?></span>
    </div>
</section>

<h2 class="section-heading">Users</h2>
<section class="card table-card" aria-label="Users list">
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Notes</th>
                    <th>Quizzes</th>
                    <th>Quiz Attempts</th>
                    <th>Joined</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$users): ?>
                    <tr>
                        <td colspan="7" class="note-meta">No users found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($users as $row): ?>
                        <?php
                        $isRowAdmin = ((string) $row['role'] === 'admin');
                        $joinedDate = date('M j, Y', strtotime((string) $row['created_at']));
                        ?>
                        <tr>
                            <td><?= e((string) $row['full_name']) ?></td>
                            <td><?= e((string) $row['email']) ?></td>
                            <td>
                                <span class="badge badge-inline<?= $isRowAdmin ? ' badge-success' : '' ?>">
                                    <?= e($isRowAdmin ? 'Admin' : 'User') ?>
                                </span>
                            </td>
                            <td><?= (int) $row['notes_count'] ?></td>
                            <td><?= (int) $row['quizzes_count'] ?></td>
                            <td><?= (int) $row['attempts_count'] ?></td>
                            <td class="note-meta"><?= e($joinedDate) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
