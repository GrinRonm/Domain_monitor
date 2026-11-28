<?php
$settings = $settings ?? [];
$tlds = $tlds ?? [];
$heartbeat = $settings['worker_heartbeat'] ?? null;
$heartbeatTs = $heartbeat ? strtotime((string) $heartbeat) : null;
$poll = (int) ($settings['worker_poll_seconds'] ?? 20);
$heartbeatFresh = $heartbeatTs !== null && (time() - $heartbeatTs) < max(120, $poll * 4);
$intervals = [
    ['> 90 дней', $settings['monitor_interval_gt90_days'] ?? null, 'дней'],
    ['30–90 дней', $settings['monitor_interval_30_90_days'] ?? null, 'дней'],
    ['7–30 дней', $settings['monitor_interval_7_30_days'] ?? null, 'дней'],
    ['< 7 дней', $settings['monitor_interval_lt7_days'] ?? null, 'дней'],
    ['Истёкшие', $settings['monitor_interval_expired_days'] ?? null, 'дней'],
    ['Неизвестные', $settings['monitor_interval_unknown_hours'] ?? null, 'часов'],
    ['Свободные', $settings['monitor_interval_available_days'] ?? null, 'дней'],
];
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Configuration</span>
        <h2>Настройки</h2>
        <p class="muted">Публичный обзор конфигурации. Изменение интервалов и источников — в админ-панели.</p>
    </div>
    <a class="btn btn-primary btn-sm" href="/admin/settings"><?= icon('settings') ?> Открыть админ-панель</a>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Состояние мониторинга</h3><p class="muted">Фоновый Python-обработчик</p></div></div>
        <div class="status-list">
            <div class="status-row">
                <span>Мониторинг</span>
                <span class="badge badge-<?= ($settings['monitor_enabled'] ?? '0') === '1' ? 'success' : 'muted' ?>"><span class="badge-dot"></span><?= ($settings['monitor_enabled'] ?? '0') === '1' ? 'Включён' : 'Выключен' ?></span>
            </div>
            <div class="status-row">
                <span>Пауза</span>
                <span class="badge badge-<?= ($settings['monitor_paused'] ?? '0') === '1' ? 'warning' : 'success' ?>"><span class="badge-dot"></span><?= ($settings['monitor_paused'] ?? '0') === '1' ? 'На паузе' : 'Нет' ?></span>
            </div>
            <div class="status-row">
                <span>Heartbeat worker</span>
                <span class="badge badge-<?= $heartbeatFresh ? 'success' : 'danger' ?>"><span class="badge-dot"></span><?= $heartbeatFresh ? 'Активен' : 'Нет сигнала' ?></span>
            </div>
            <div class="status-row"><span>Последний heartbeat</span><strong><?= e(format_datetime($heartbeat)) ?></strong></div>
            <div class="status-row"><span>Последний цикл</span><strong><?= e(format_datetime($settings['worker_last_run_at'] ?? null)) ?></strong></div>
            <div class="status-row"><span>Опрос очереди</span><strong><?= (int) $poll ?> сек.</strong></div>
            <div class="status-row"><span>Размер пакета</span><strong><?= (int) ($settings['worker_batch_size'] ?? 3) ?> домена</strong></div>
            <div class="status-row"><span>Последний Discovery</span><strong><?= e(format_datetime($settings['last_discovery_at'] ?? null)) ?></strong></div>
        </div>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Интервалы проверок</h3><p class="muted">Зависят от количества дней до окончания регистрации</p></div></div>
        <div class="interval-list">
            <?php foreach ($intervals as [$label, $value, $unit]): ?>
                <div class="interval-row">
                    <span><?= e($label) ?></span>
                    <strong><?= $value !== null ? e((string) $value) . ' ' . e($unit) : 'Нет данных' ?></strong>
                </div>
            <?php endforeach; ?>
            <div class="interval-row highlight">
                <span>Порог «скоро истекает»</span>
                <strong><?= (int) ($settings['expiry_warning_days'] ?? 30) ?> дней</strong>
            </div>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <div><h3>Поддерживаемые доменные зоны</h3><p class="muted">Для каждой зоны настроен RDAP и/или WHOIS-адаптер</p></div>
        <span class="badge badge-muted"><?= count($tlds) ?> зон</span>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Зона</th><th>RDAP</th><th>WHOIS</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach ($tlds as $tld): ?>
                <tr>
                    <td><span class="tld-chip">.<?= e($tld['tld']) ?></span></td>
                    <td class="mono small"><?= $tld['rdap_url'] ? e($tld['rdap_url']) : '<span class="muted">Нет данных</span>' ?></td>
                    <td class="mono small"><?= $tld['whois_server'] ? e($tld['whois_server']) : '<span class="muted">Нет данных</span>' ?></td>
                    <td><?= (int) $tld['enabled'] === 1 ? '<span class="badge badge-success"><span class="badge-dot"></span>Включена</span>' : '<span class="badge badge-muted"><span class="badge-dot"></span>Выключена</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Сервис</h3><p class="muted">Версия и данные</p></div></div>
        <div class="status-list">
            <div class="status-row"><span>Версия</span><strong>v<?= e($settings['app_version'] ?? '1.0.0') ?></strong></div>
            <div class="status-row"><span>Источники</span><strong><?= (int) ($sourcesCount ?? 0) ?></strong></div>
            <div class="status-row"><span>Watchlist</span><strong><?= (int) ($watchlistCount ?? 0) ?></strong></div>
            <div class="status-row"><span>База данных</span><strong>SQLite / WAL</strong></div>
            <div class="status-row"><span>API</span><strong>REST JSON</strong></div>
        </div>
    </section>
    <section class="notice-card full-height">
        <div class="notice-icon"><?= icon('shield') ?></div>
        <div>
            <h3>Безопасность</h3>
            <p>API проверки доступен только внутри Docker-сети и защищён внутренним токеном. SQLite не публикуется наружу. Публичные формы защищены CSRF-токенами, входящие домены валидируются, запросы ограничены по частоте.</p>
        </div>
    </section>
</div>
