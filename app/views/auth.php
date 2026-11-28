<?php
$title = $title ?? 'Вход';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($title) ?> — Domain Monitor</title>
    <link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
    <link rel="stylesheet" href="<?= asset('css/app.css') ?>">
    <script src="<?= asset('js/app.js') ?>" defer></script>
</head>
<body class="auth-body">
<div class="auth-wrap">
    <a class="brand auth-brand" href="/">
        <span class="brand-mark">DM</span>
        <span class="brand-text"><strong>Domain Monitor</strong><small>RDAP · WHOIS · DNS</small></span>
    </a>
    <div class="auth-card">
        <?= $content ?>
    </div>
    <p class="auth-footnote muted">Доступ защищён CSRF-токеном и ограничением попыток входа.</p>
</div>
</body>
</html>
