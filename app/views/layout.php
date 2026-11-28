<?php
$title = $title ?? 'Domain Monitor';
$pageTitle = $pageTitle ?? $title;
$pageSubtitle = $pageSubtitle ?? '';
$active = $active ?? '';
$version = setting('app_version', '1.0.0');
$flashes = flash_messages();
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="description" content="Domain Monitor — проверка доменов через RDAP и WHOIS, мониторинг сроков регистрации.">
    <title><?= e($title) ?> — Domain Monitor</title>
    <link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
    <link rel="stylesheet" href="<?= asset('css/app.css') ?>">
    <script src="<?= asset('js/app.js') ?>" defer></script>
</head>
<body data-csrf="<?= e(csrf_token()) ?>">
<a class="skip-link" href="#main">К содержимому</a>
<div class="app-shell">
    <?= \App\Support\View::partial('sidebar', ['active' => $active]) ?>
    <div class="app-main">
        <header class="topbar">
            <button class="icon-btn menu-toggle" id="menuToggle" type="button" aria-label="Открыть меню" aria-controls="sidebar" aria-expanded="false">
                <?= icon('menu') ?>
            </button>
            <div class="topbar-title">
                <div class="breadcrumbs"><span>Domain Monitor</span><span class="crumb-sep">/</span><span><?= e($pageTitle) ?></span></div>
                <h1><?= e($pageTitle) ?></h1>
                <?php if ($pageSubtitle !== ''): ?><p><?= e($pageSubtitle) ?></p><?php endif; ?>
            </div>
            <div class="topbar-actions">
                <a class="btn btn-ghost btn-sm topbar-check" href="/check"><?= icon('search') ?><span>Проверить</span></a>
                <?php if (\App\Support\Auth::check()): ?>
                    <a class="btn btn-primary btn-sm" href="/admin"><?= icon('shield') ?><span>Админ</span></a>
                <?php else: ?>
                    <a class="btn btn-ghost btn-sm" href="/admin/login"><?= icon('lock') ?><span>Вход</span></a>
                <?php endif; ?>
            </div>
        </header>

        <main class="content" id="main">
            <?php foreach ($flashes as $flash): ?>
                <div class="alert alert-<?= e($flash['type'] === 'success' ? 'success' : 'error') ?>" role="status">
                    <?= icon($flash['type'] === 'success' ? 'check' : 'alert') ?>
                    <span><?= e($flash['message']) ?></span>
                    <button class="alert-close" type="button" aria-label="Закрыть"><?= icon('x') ?></button>
                </div>
            <?php endforeach; ?>
            <?= $content ?>
        </main>

        <footer class="app-footer">
            <div>
                <strong>Domain Monitor</strong> <span class="muted">v<?= e($version) ?></span>
                <span class="footer-sep">·</span>
                <span class="muted">Данные RDAP/WHOIS предоставляются реестрами и могут быть неполными.</span>
            </div>
            <div class="muted">Discovery — это источники кандидатов, а не полный список всех истекающих доменов интернета.</div>
        </footer>
    </div>
</div>
<div class="toast-root" id="toastRoot" aria-live="polite"></div>
</body>
</html>
