<?php
$overview = $overview ?? [];
$totals = $overview['totals'] ?? [];
$queue = $queue ?? [];
$jobs = $jobs ?? [];
$python = $pythonHealth ?? [];
$pythonOk = (bool) ($python['ok'] ?? false);
$heartbeatTs = !empty($workerHeartbeat) ? strtotime((string) $workerHeartbeat) : null;
$workerFresh = $heartbeatTs !== null && (time() - $heartbeatTs) < 180;
$statCards = [
    ['label' => 'Домены', 'value' => $totals['domains'] ?? 0, 'icon' => 'globe'],
    ['label' => 'Свободные', 'value' => $totals['available'] ?? 0, 'icon' => 'check'],
    ['label' => 'Занятые', 'value' => $totals['registered'] ?? 0, 'icon' => 'server'],
    ['label' => 'Скоро истекут', 'value' => $totals['expiring'] ?? 0, 'icon' => 'clock'],
    ['label' => 'Истекли', 'value' => $totals['expired'] ?? 0, 'icon' => 'alert'],
    ['label' => 'Проверок', 'value' => $totals['checks'] ?? 0, 'icon' => 'history'],
];
?>
<?= \App\Support\View::partial('admin/tabs') ?>

<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Control Center</span>
        <h2>Состояние системы</h2>
        <p class="muted">Фоновые задачи, источники и быстрые действия администратора.</p>
    </div>
    <div class="head-actions">
        <a class="btn btn-ghost btn-sm" href="/admin/queue"><?= icon('activity') ?> Очередь</a>
        <a class="btn btn-primary btn-sm" href="/admin/discovery"><?= icon('play') ?> Discovery</a>
    </div>
</section>

<div class="health-grid">
    <div class="card health-card">
        <span class="health-icon <?= $pythonOk ? 'ok' : 'bad' ?>"><?= icon('server') ?></span>
        <div><span class="muted">Python API</span><strong><?= $pythonOk ? 'Доступен' : 'Недоступен' ?></strong></div>
    </div>
    <div class="card health-card">
        <span class="health-icon <?= $dbWritable ? 'ok' : 'bad' ?>"><?= icon('database') ?></span>
        <div><span class="muted">SQLite</span><strong><?= $dbWritable ? 'Запись доступна' : 'Нет записи' ?> · <?= e(format_bytes((int) $dbSize)) ?></strong></div>
    </div>
    <div class="card health-card">
        <span class="health-icon <?= $workerFresh ? 'ok' : 'bad' ?>"><?= icon('activity') ?></span>
        <div><span class="muted">Python Worker</span><strong><?= $workerFresh ? 'Активен' : 'Нет heartbeat' ?></strong></div>
    </div>
    <div class="card health-card">
        <span class="health-icon <?= ($overview['monitor_paused'] ?? false) ? 'warn' : 'ok' ?>"><?= icon('clock') ?></span>
        <div><span class="muted">Мониторинг</span><strong><?= ($overview['monitor_enabled'] ?? true) ? (($overview['monitor_paused'] ?? false) ? 'Пауза' : 'Работает') : 'Выключен' ?></strong></div>
    </div>
</div>

<section class="stat-grid stat-grid-sm">
    <?php foreach ($statCards as $card): ?>
        <article class="card stat-card">
            <div class="stat-top"><span class="stat-icon"><?= icon($card['icon']) ?></span><span class="stat-label"><?= e($card['label']) ?></span></div>
            <div class="stat-value"><?= number_format((int) $card['value'], 0, ',', ' ') ?></div>
        </article>
    <?php endforeach; ?>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Быстрая проверка</h3><p class="muted">Немедленный RDAP/WHOIS-запрос</p></div></div>
        <form method="post" action="/admin/queue/check" class="form-stack">
            <?= csrf_field() ?>
            <label class="field"><span>Домен</span><div class="input-icon"><?= icon('globe') ?><input type="text" name="domain" placeholder="example.com" required maxlength="253"></div></label>
            <button class="btn btn-primary" type="submit"><?= icon('search') ?> Проверить сейчас</button>
        </form>
        <div class="quick-links">
            <a href="/admin/tlds"><?= icon('globe') ?> Доменные зоны</a>
            <a href="/admin/sources"><?= icon('database') ?> Источники</a>
            <a href="/admin/settings"><?= icon('settings') ?> Интервалы</a>
            <a href="/admin/errors"><?= icon('alert') ?> Ошибки</a>
        </div>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Очередь и задания</h3><p class="muted">Текущее состояние фоновой обработки</p></div></div>
        <div class="queue-summary">
            <div class="queue-cell"><span class="muted">В ожидании</span><strong><?= (int) ($queue['pending'] ?? 0) ?></strong></div>
            <div class="queue-cell"><span class="muted">Выполняется</span><strong><?= (int) ($queue['running'] ?? 0) ?></strong></div>
            <div class="queue-cell"><span class="muted">Ошибки</span><strong class="text-danger"><?= (int) ($queue['failed'] ?? 0) ?></strong></div>
            <div class="queue-cell"><span class="muted">Discovery jobs</span><strong><?= (int) ($jobs['pending'] ?? 0) + (int) ($jobs['running'] ?? 0) ?></strong></div>
        </div>
        <div class="status-list">
            <div class="status-row"><span>Последний цикл worker</span><strong><?= e(format_datetime($workerLastRun)) ?></strong></div>
            <div class="status-row"><span>Последний Discovery</span><strong><?= e(format_datetime($lastDiscovery)) ?></strong></div>
            <div class="status-row"><span>Python health</span><strong class="mono small"><?= e($pythonOk ? 'ok' : ($python['error'] ?? 'error')) ?></strong></div>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-head"><div><h3>Последние Discovery-задания</h3><p class="muted">Загрузка кандидатов из публичных источников</p></div><a class="link" href="/admin/discovery">Все задания <?= icon('arrow') ?></a></div>
    <?php if ($recentJobs === []): ?>
        <div class="empty-state compact"><p>Заданий пока нет.</p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>#</th><th>Источник</th><th>Статус</th><th>Найдено</th><th>Добавлено</th><th>Проверено</th><th>Создано</th></tr></thead><tbody>
        <?php foreach ($recentJobs as $job): ?>
            <tr><td>#<?= (int) $job['id'] ?></td><td><?= e($job['source_name'] ?: '—') ?></td><td><span class="badge badge-<?= in_array($job['status'], ['completed'], true) ? 'success' : (in_array($job['status'], ['failed', 'cancelled'], true) ? 'danger' : 'warning') ?>"><?= e($job['status']) ?></span></td><td><?= (int) $job['domains_found'] ?></td><td><?= (int) $job['domains_added'] ?></td><td><?= (int) $job['domains_checked'] ?></td><td class="muted nowrap"><?= e(format_datetime($job['created_at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Последние ошибки проверок</h3><p class="muted">Технические сбои источников</p></div><a class="link" href="/admin/errors">Все ошибки</a></div>
        <?php if (($overview['latest_errors'] ?? []) === []): ?>
            <div class="empty-state compact"><p>Ошибок нет.</p></div>
        <?php else: ?>
            <div class="change-list">
                <?php foreach ($overview['latest_errors'] as $err): ?>
                    <div class="change-row"><span class="badge badge-danger">Error</span><div><div><a class="domain-link" href="/domain/<?= rawurlencode($err['domain']) ?>"><?= e($err['domain']) ?></a></div><div class="muted small"><?= e(truncate_text($err['error'], 120)) ?> · <?= e(format_datetime($err['checked_at'])) ?></div></div></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Аудит действий</h3><p class="muted">Последние действия администратора</p></div></div>
        <?php if ($audit === []): ?>
            <div class="empty-state compact"><p>Записей нет.</p></div>
        <?php else: ?>
            <div class="change-list">
                <?php foreach ($audit as $entry): ?>
                    <div class="change-row"><span class="change-type"><?= e($entry['action']) ?></span><div><div class="small"><?= e($entry['details'] ?: '—') ?></div><div class="muted small"><?= e(format_datetime($entry['created_at'])) ?> · <?= e($entry['ip'] ?: '—') ?></div></div></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
