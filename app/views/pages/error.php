<?php
$status = $status ?? 500;
$message = $message ?? 'Произошла ошибка.';
?>
<section class="error-page card">
    <div class="error-code"><?= e((string) $status) ?></div>
    <h2><?= $status === 404 ? 'Страница не найдена' : ($status === 429 ? 'Слишком много запросов' : 'Ошибка') ?></h2>
    <p><?= e($message) ?></p>
    <div class="error-actions">
        <a class="btn btn-primary" href="/"><?= icon('overview') ?> На главную</a>
        <a class="btn btn-ghost" href="/check"><?= icon('search') ?> Проверить домен</a>
    </div>
</section>
