<?php
$current = parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH) ?: '/admin';
$tabs = [
    ['href' => '/admin', 'label' => 'Обзор', 'match' => ['/admin']],
    ['href' => '/admin/tlds', 'label' => 'Доменные зоны', 'match' => ['/admin/tlds']],
    ['href' => '/admin/sources', 'label' => 'Источники', 'match' => ['/admin/sources']],
    ['href' => '/admin/discovery', 'label' => 'Discovery', 'match' => ['/admin/discovery']],
    ['href' => '/admin/queue', 'label' => 'Очередь', 'match' => ['/admin/queue']],
    ['href' => '/admin/errors', 'label' => 'Ошибки', 'match' => ['/admin/errors']],
    ['href' => '/admin/watchlist', 'label' => 'Watchlist', 'match' => ['/admin/watchlist']],
    ['href' => '/admin/settings', 'label' => 'Настройки', 'match' => ['/admin/settings']],
];
?>
<div class="admin-bar">
    <nav class="admin-tabs" aria-label="Админ-навигация">
        <?php foreach ($tabs as $tab): ?>
            <?php $isActive = in_array($current, $tab['match'], true); ?>
            <a class="admin-tab<?= $isActive ? ' is-active' : '' ?>" href="<?= e($tab['href']) ?>"><?= e($tab['label']) ?></a>
        <?php endforeach; ?>
    </nav>
    <form method="post" action="/admin/logout" class="admin-logout">
        <?= csrf_field() ?>
        <button class="btn btn-ghost btn-sm" type="submit"><?= icon('lock') ?> Выйти</button>
    </form>
</div>
