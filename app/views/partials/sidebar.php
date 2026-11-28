<?php
$active = $active ?? '';
$isCheck = $active === 'check' || $active === 'domain';
$items = [
    ['key' => 'overview', 'href' => '/', 'icon' => 'overview', 'label' => 'Обзор'],
    ['key' => 'check', 'href' => '/check', 'icon' => 'search', 'label' => 'Проверить домен'],
    ['key' => 'expiring', 'href' => '/expiring', 'icon' => 'clock', 'label' => 'Домен скоро закончится'],
    ['key' => 'available', 'href' => '/available', 'icon' => 'globe', 'label' => 'Незанятые домены'],
    ['key' => 'domains', 'href' => '/domains', 'icon' => 'star', 'label' => 'Мои домены'],
    ['key' => 'history', 'href' => '/history', 'icon' => 'history', 'label' => 'История проверок'],
    ['key' => 'sources', 'href' => '/sources', 'icon' => 'database', 'label' => 'Источники данных'],
    ['key' => 'settings', 'href' => '/settings', 'icon' => 'settings', 'label' => 'Настройки'],
];
?>
<aside class="sidebar" id="sidebar" aria-label="Основная навигация">
    <a class="brand" href="/">
        <span class="brand-mark">DM</span>
        <span class="brand-text">
            <strong>Domain Monitor</strong>
            <small>RDAP · WHOIS · DNS</small>
        </span>
    </a>

    <nav class="side-nav">
        <div class="nav-label">Сервис</div>
        <?php foreach ($items as $item): ?>
            <?php $itemActive = $item['key'] === $active || ($item['key'] === 'check' && $isCheck); ?>
            <a class="nav-item<?= $itemActive ? ' is-active' : '' ?>" href="<?= e($item['href']) ?>">
                <?= icon($item['icon']) ?>
                <span><?= e($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-bottom">
        <?php if (\App\Support\Auth::check()): ?>
            <a class="nav-item nav-admin<?= $active === 'admin' ? ' is-active' : '' ?>" href="/admin">
                <?= icon('shield') ?><span>Админ-панель</span>
            </a>
        <?php else: ?>
            <a class="nav-item nav-admin" href="/admin/login">
                <?= icon('lock') ?><span>Вход в админ-панель</span>
            </a>
        <?php endif; ?>
        <div class="sidebar-note">
            <span class="live-dot"></span>
            <span><?= setting('monitor_enabled', '1') === '1' ? 'Мониторинг включён' : 'Мониторинг выключен' ?></span>
        </div>
    </div>
</aside>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
