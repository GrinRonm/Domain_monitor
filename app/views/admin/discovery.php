<?php
$sources = $sources ?? [];
$jobs = $jobs ?? [];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Domain Discovery</span>
        <h2>Discovery-задания</h2>
        <p class="muted">Источники поставляют кандидатов, worker проверяет их RDAP/WHOIS и сохраняет сроки.</p>
    </div>
    <span class="badge badge-muted"><?= count($jobs) ?> заданий</span>
</section>

<section class="notice-card">
    <div class="notice-icon"><?= icon('database') ?></div>
    <div><h3>Важно об охвате</h3><p>RDAP/WHOIS-запрос по одному домену не возвращает список всех истекающих доменов. Discovery загружает публичные списки (Tranco, Majestic, custom URL), поэтому результаты мониторинга — это выборка проверенных кандидатов, а не полный список интернета. Лимит немедленной проверки ограничивает нагрузку на реестры и соблюдает rate limits.</p></div>
</section>

<div class="grid-2 admin-grid">
    <section class="card">
        <div class="card-head"><div><h3>Новое задание</h3><p class="muted">Поставить в очередь обработчика</p></div></div>
        <?php if ($sources === []): ?>
            <div class="empty-state compact"><p>Нет включённых Discovery-источников.</p><a class="btn btn-primary btn-sm" href="/admin/sources">Настроить источники</a></div>
        <?php else: ?>
            <form method="post" action="/admin/discovery/start" class="form-stack">
                <?= csrf_field() ?>
                <label class="field"><span>Источник</span>
                    <select name="source_id" required>
                        <?php foreach ($sources as $source): ?><option value="<?= (int) $source['id'] ?>"><?= e($source['name']) ?> (<?= (int) $source['enabled'] === 1 ? 'вкл.' : 'выкл.' ?>)</option><?php endforeach; ?>
                    </select>
                </label>
                <label class="field"><span>Лимит кандидатов</span><input type="number" name="limit" value="<?= (int) $defaultLimit ?>" min="1" max="100000" required></label>
                <label class="field"><span>Немедленно проверить (0–1000)</span><input type="number" name="check_limit" value="<?= (int) $defaultCheckLimit ?>" min="0" max="1000" required></label>
                <button class="btn btn-primary" type="submit"><?= icon('play') ?> Запустить Discovery</button>
            </form>
            <div class="hint-box">Остальные найденные домены добавляются в мониторинг с отложенной следующей проверкой, чтобы не перегружать реестры.</div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Как работает задание</h3><p class="muted">Этапы обработки</p></div></div>
        <ol class="steps">
            <li><span>1</span><div><strong>Загрузка</strong><p>Python-worker скачивает публичный список с защитой от SSRF и ограничением размера.</p></div></li>
            <li><span>2</span><div><strong>Фильтрация</strong><p>Оставляются домены второго уровня в поддерживаемых зонах.</p></div></li>
            <li><span>3</span><div><strong>Сохранение</strong><p>Новые домены попадают в SQLite с источником и датой обнаружения.</p></div></li>
            <li><span>4</span><div><strong>Проверка</strong><p>Ограниченная очередь запускает RDAP/WHOIS-проверку с rate limit.</p></div></li>
        </ol>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <div>
            <h3>Автоматические ленты истекающих доменов</h3>
            <p class="muted">Worker сам скачивает публичные списки по расписанию, добавляет новые домены и ставит их в очередь проверки. Ручной запуск не обязателен.</p>
        </div>
        <span class="badge badge-<?= !empty($feedAutoEnabled) ? 'success' : 'muted' ?>"><span class="badge-dot"></span><?= !empty($feedAutoEnabled) ? 'Автозагрузка включена' : 'Автозагрузка выключена' ?></span>
    </div>

    <form method="post" action="/admin/feeds/save" class="feed-admin-global">
        <?= csrf_field() ?>
        <input type="hidden" name="update_auto" value="1">
        <label class="check-field"><input type="checkbox" name="auto_enabled" value="1" <?= checked(!empty($feedAutoEnabled)) ?>><span>Автоматически загружать ленты</span></label>
        <label class="field feed-admin-inline">
            <span>Немедленных проверок из ленты</span>
            <input type="number" name="feed_check_limit" value="<?= (int) ($feedCheckLimit ?? 50) ?>" min="0" max="1000">
        </label>
        <button class="btn btn-primary btn-sm" type="submit"><?= icon('check') ?> Сохранить</button>
    </form>

    <?php if (($feeds ?? []) === []): ?>
        <div class="empty-state compact"><p>Ленты не настроены. Примените миграцию <span class="mono">003_short_scans_and_feeds.sql</span>.</p></div>
    <?php else: ?>
        <div class="feed-admin-list">
            <?php foreach ($feeds as $feed): ?>
                <?php
                $config = json_decode((string) ($feed['config'] ?? '{}'), true);
                $feedLimit = is_array($config) && isset($config['limit']) ? (int) $config['limit'] : (int) ($feedDefaultLimit ?? 2000);
                $lastTs = !empty($feed['last_run_at']) ? strtotime((string) $feed['last_run_at']) : null;
                $nextTs = $lastTs !== null ? $lastTs + max(5, (int) $feed['interval_minutes']) * 60 : null;
                ?>
                <form method="post" action="/admin/feeds/save" class="feed-admin-row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $feed['id'] ?>">
                    <div class="feed-admin-info">
                        <strong><?= e($feed['name']) ?></strong>
                        <div class="source-url"><?= e($feed['url']) ?></div>
                        <div class="muted small">
                            Последний запуск: <?= e(format_datetime($feed['last_run_at'], 'ещё не было')) ?>
                            <?php if ((int) $feed['enabled'] === 1): ?> · следующий: <?= e($nextTs !== null ? format_datetime(gmdate('Y-m-d\TH:i:s\Z', $nextTs)) : 'в ближайшем цикле') ?><?php endif; ?>
                        </div>
                        <?php if ($feed['last_error']): ?><div class="text-danger small"><?= e(truncate_text($feed['last_error'], 160)) ?></div><?php endif; ?>
                    </div>
                    <label class="check-field"><input type="checkbox" name="feeds[<?= (int) $feed['id'] ?>][enabled]" value="1" <?= checked((int) $feed['enabled'] === 1) ?>><span>Вкл.</span></label>
                    <label class="field feed-admin-inline">
                        <span>Интервал, мин</span>
                        <input type="number" name="feeds[<?= (int) $feed['id'] ?>][interval_minutes]" value="<?= (int) $feed['interval_minutes'] ?>" min="5" max="10080">
                    </label>
                    <label class="field feed-admin-inline">
                        <span>Лимит доменов</span>
                        <input type="number" name="feeds[<?= (int) $feed['id'] ?>][limit]" value="<?= $feedLimit ?>" min="50" max="100000">
                    </label>
                    <div class="form-actions">
                        <button class="btn btn-ghost btn-sm" type="submit"><?= icon('check') ?> Сохранить</button>
                        <button class="btn btn-primary btn-sm" type="submit" formaction="/admin/feeds/run" formnovalidate><?= icon('play') ?> Запустить сейчас</button>
                    </div>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="hint-box">
        <strong>Что происходит:</strong> worker скачивает CSV/plain-список, оставляет домены в включённых зонах, добавляет новые в мониторинг и ставит часть в очередь немедленной проверки. Остальные проверяются фоновым монитором по расписанию.
    </div>
</section>

<section class="card">
    <div class="card-head"><div><h3>История заданий</h3><p class="muted">Статусы, прогресс и ошибки</p></div></div>
    <?php if ($jobs === []): ?>
        <div class="empty-state compact"><p>Заданий пока нет.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table data-table-wide">
                <thead><tr><th>#</th><th>Источник</th><th>Статус</th><th>Лимит</th><th>Найдено</th><th>Добавлено</th><th>Проверено</th><th>Создано</th><th>Завершено</th><th>Ошибка</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($jobs as $job): ?>
                    <?php $params = json_decode((string) $job['params'], true) ?: []; ?>
                    <tr>
                        <td>#<?= (int) $job['id'] ?></td>
                        <td><?= e($job['source_name'] ?: '—') ?></td>
                        <td><span class="badge badge-<?= $job['status'] === 'completed' ? 'success' : (in_array($job['status'], ['failed', 'cancelled'], true) ? 'danger' : 'warning') ?>"><span class="badge-dot"></span><?= e($job['status']) ?></span></td>
                        <td class="muted"><?= (int) ($params['limit'] ?? 0) ?> / check <?= (int) ($params['check_limit'] ?? 0) ?></td>
                        <td><?= (int) $job['domains_found'] ?></td>
                        <td><?= (int) $job['domains_added'] ?></td>
                        <td><?= (int) $job['domains_checked'] ?></td>
                        <td class="muted nowrap"><?= e(format_datetime($job['created_at'])) ?></td>
                        <td class="muted nowrap"><?= e(format_datetime($job['finished_at'])) ?></td>
                        <td class="error-cell"><?= $job['error'] ? '<span title="' . e($job['error']) . '">' . e(truncate_text($job['error'], 60)) . '</span>' : '<span class="muted">—</span>' ?></td>
                        <td><?php if (in_array($job['status'], ['pending', 'running'], true)): ?><form method="post" action="/admin/discovery/cancel"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $job['id'] ?>"><button class="icon-btn danger" type="submit" aria-label="Отменить"><?= icon('x') ?></button></form><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
