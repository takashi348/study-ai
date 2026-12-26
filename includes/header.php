<?php
/**
 * Shared HTML head and responsive top navigation bar.
 * Expects optional $pageTitle string before inclusion.
 */

declare(strict_types=1);

$htmlTitle = isset($pageTitle) && $pageTitle !== ''
    ? $pageTitle . ' | ' . APP_NAME
    : APP_NAME;

$user  = current_user();
$flash = get_flash();
$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#4f46e5">
    <meta name="mobile-web-app-capable" content="yes">
    <title><?= e($htmlTitle) ?></title>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('studymate-theme');
                var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                var theme = (saved === 'dark' || saved === 'light') ? saved : (prefersDark ? 'dark' : 'light');
                document.documentElement.setAttribute('data-theme', theme);
            } catch (e) {
                document.documentElement.setAttribute('data-theme', 'light');
            }
        })();
    </script>
    <link rel="manifest" href="<?= e(url('manifest.json')) ?>">
    <link rel="apple-touch-icon" href="<?= e(url('assets/icons/icon-192.png')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
    <script src="<?= e(url('assets/js/app.js')) ?>" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="container nav-container">
            <a href="<?= e(url($user ? 'dashboard.php' : 'index.php')) ?>" class="brand">
                <span class="brand-badge" aria-hidden="true">S</span>
                <span class="brand-name"><?= e(APP_NAME) ?></span>
            </a>

            <div class="nav-controls">
                <button
                    type="button"
                    class="theme-toggle"
                    id="themeToggle"
                    aria-label="Toggle dark mode"
                    title="Toggle dark mode"
                    data-theme-toggle
                >
                    <svg class="theme-icon theme-icon-moon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                    </svg>
                    <svg class="theme-icon theme-icon-sun" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="5"/>
                        <line x1="12" y1="1" x2="12" y2="3"/>
                        <line x1="12" y1="21" x2="12" y2="23"/>
                        <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/>
                        <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/>
                        <line x1="1" y1="12" x2="3" y2="12"/>
                        <line x1="21" y1="12" x2="23" y2="12"/>
                        <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/>
                        <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/>
                    </svg>
                </button>

                <button
                    type="button"
                    class="nav-toggle"
                    id="navToggle"
                    aria-expanded="false"
                    aria-controls="navMenu"
                    aria-label="Toggle navigation menu"
                >
                    <span class="nav-toggle-bar"></span>
                    <span class="nav-toggle-bar"></span>
                    <span class="nav-toggle-bar"></span>
                </button>
            </div>

            <nav class="nav-menu" id="navMenu" aria-label="Main navigation">
                <?php if ($user): ?>
                    <?php $isNotesPage = in_array($currentScript, ['notes.php', 'note_create.php', 'note_view.php', 'note_edit.php', 'quiz_view.php', 'quiz_take.php', 'flashcards_view.php'], true); ?>
                    <a href="<?= e(url('dashboard.php')) ?>" class="nav-link<?= $currentScript === 'dashboard.php' ? ' is-active' : '' ?>">Dashboard</a>
                    <a href="<?= e(url('notes.php')) ?>" class="nav-link<?= $isNotesPage ? ' is-active' : '' ?>">Notes</a>
                    <a href="<?= e(url('progress.php')) ?>" class="nav-link<?= $currentScript === 'progress.php' ? ' is-active' : '' ?>">Progress</a>
                    <?php if (is_admin()): ?>
                        <a href="<?= e(url('admin.php')) ?>" class="nav-link<?= $currentScript === 'admin.php' ? ' is-active' : '' ?>">Admin</a>
                    <?php endif; ?>
                    <span class="nav-user">Hi, <?= e($user['full_name']) ?></span>
                    <form action="<?= e(url('logout.php')) ?>" method="post" class="nav-logout-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline btn-sm">Log Out</button>
                    </form>
                <?php else: ?>
                    <a href="<?= e(url('index.php')) ?>" class="nav-link<?= $currentScript === 'index.php' ? ' is-active' : '' ?>">Home</a>
                    <a href="<?= e(url('login.php')) ?>" class="nav-link<?= $currentScript === 'login.php' ? ' is-active' : '' ?>">Log In</a>
                    <a href="<?= e(url('register.php')) ?>" class="btn btn-primary btn-sm">Sign Up</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="main-content">
        <div class="container">
            <?php if ($flash): ?>
                <?php
                $flashType = in_array($flash['type'], ['success', 'error', 'info'], true)
                    ? $flash['type']
                    : 'info';
                ?>
                <div class="alert alert-<?= e($flashType) ?>" role="alert" data-flash>
                    <span><?= e((string) $flash['message']) ?></span>
                    <button type="button" class="alert-close" aria-label="Dismiss message">&times;</button>
                </div>
            <?php endif; ?>
