<?php
$error = $error ?? null;
$flashes = flash_messages();
?>
<div class="auth-icon"><?= icon('shield') ?></div>
<h1>Админ-панель</h1>
<p class="muted">Управление зонами, источниками, очередью и мониторингом.</p>
<?php foreach ($flashes as $flash): ?>
    <div class="alert alert-<?= e($flash['type'] === 'success' ? 'success' : 'error') ?>">
        <?= icon($flash['type'] === 'success' ? 'check' : 'alert') ?><span><?= e($flash['message']) ?></span>
    </div>
<?php endforeach; ?>
<?php if ($error): ?>
    <div class="alert alert-error"><?= icon('alert') ?><span><?= e($error) ?></span></div>
<?php endif; ?>
<form method="post" action="/admin/login" class="form-stack">
    <?= csrf_field() ?>
    <label class="field">
        <span>Логин</span>
        <div class="input-icon"><?= icon('user') ?><input type="text" name="username" autocomplete="username" required autofocus></div>
    </label>
    <label class="field">
        <span>Пароль</span>
        <div class="input-icon"><?= icon('lock') ?><input type="password" name="password" autocomplete="current-password" required></div>
    </label>
    <button class="btn btn-primary btn-block" type="submit"><?= icon('lock') ?> Войти</button>
</form>
<div class="auth-links"><a href="/">← Вернуться на сайт</a></div>
