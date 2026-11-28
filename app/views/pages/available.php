<?php
$zones = $zones ?? [];
$tld = (string) ($tld ?? 'net');
$length = (int) ($length ?? 5);
$lengths = $lengths ?? [3, 4, 5];
$scan = $scan ?? null;
$results = $results ?? ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 50, 'filters' => []];
$counts = $counts ?? ['available' => 0, 'available_verified' => 0, 'available_dns' => 0, 'registered' => 0, 'unknown' => 0];
$activeScans = $activeScans ?? [];
$scanEnabled = $scanEnabled ?? true;

$filters = $results['filters'] ?? [];
$statusFilter = (string) ($filters['status'] ?? 'available');
$confidenceFilter = (string) ($filters['confidence'] ?? '');
$q = (string) ($filters['q'] ?? '');

$zoneRdap = [];
foreach ($zones as $zone) {
    $zoneRdap[strtolower((string) $zone['tld'])] = trim((string) ($zone['rdap_url'] ?? '')) !== '';
}

$statusMeta = static function (string $status): array {
    return match ($status) {
        'running' => ['success', 'Идёт сканирование'],
        'pending' => ['warning', 'В очереди'],
        'paused' => ['muted', 'Пауза'],
        'completed' => ['success', 'Завершено'],
        'failed' => ['danger', 'Ошибка'],
        default => ['muted', $status],
    };
};

$etaText = '—';
if ($scan !== null && $scan['eta_seconds'] !== null) {
    $seconds = max(0, (int) $scan['eta_seconds']);
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    if ($days > 0) {
        $etaText = $days . ' д ' . $hours . ' ч';
    } elseif ($hours > 0) {
        $etaText = $hours . ' ч ' . $minutes . ' мин';
    } else {
        $etaText = max(1, $minutes) . ' мин';
    }
}
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Short Domain Radar</span>
        <h2>Незанятые короткие домены</h2>
        <p class="muted">Сервер перебирает все буквенные комбинации выбранной длины. Быстрый DNS-проход находит кандидатов, RDAP подтверждает свободные имена у реестра.</p>
    </div>
    <div class="period-switch" aria-label="Длина имени">
        <?php foreach ($lengths as $len): ?>
            <a class="period-chip<?= $length === (int) $len ? ' is-active' : '' ?>"
               href="/available?tld=<?= rawurlencode($tld) ?>&length=<?= (int) $len ?>"><?= (int) $len ?> символа</a>
        <?php endforeach; ?>
    </div>
</section>

<section class="card filter-card">
    <form method="get" action="/available" class="filter-grid available-filter">
        <label class="field">
            <span>Доменная зона</span>
            <select name="tld">
                <?php foreach ($zones as $zone): ?>
                    <option value="<?= e($zone['tld']) ?>" <?= selected($tld, $zone['tld']) ?>>.<?= e($zone['tld']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Длина имени</span>
            <select name="length">
                <?php foreach ($lengths as $len): ?>
                    <option value="<?= (int) $len ?>" <?= selected($length, $len) ?>><?= (int) $len ?> символа</option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="filter-actions">
            <button class="btn btn-primary btn-sm" type="submit"><?= icon('search') ?> Показать</button>
        </div>
        <div class="available-zone-chips">
            <?php foreach ($zones as $zone): ?>
                <a class="period-chip<?= $tld === strtolower((string) $zone['tld']) ? ' is-active' : '' ?>"
                   href="/available?tld=<?= rawurlencode((string) $zone['tld']) ?>&length=<?= $length ?>">.<?= e($zone['tld']) ?></a>
            <?php endforeach; ?>
        </div>
    </form>
</section>

<?php if (!$scanEnabled): ?>
    <div class="alert alert-warning"><?= icon('alert') ?><span>Фоновое сканирование отключено в настройках (<span class="mono">short_scan_enabled</span>). Включите его в админ-панели.</span></div>
<?php endif; ?>

<?php if ($scan === null): ?>
    <section class="card scan-hero">
        <div class="scan-hero-main">
            <div class="empty-icon"><?= icon('globe') ?></div>
            <div>
                <h3>Поиск свободных имён в .<?= e($tld) ?></h3>
                <p class="muted">Диапазон <?= number_format(26 ** $length, 0, ',', ' ') ?> комбинаций. Сканирование идёт в фоне и не блокирует сайт; результаты появляются по мере проверки.</p>
            </div>
        </div>
        <form method="post" action="/available/start" class="scan-start-form">
            <?= csrf_field() ?>
            <input type="hidden" name="tld" value="<?= e($tld) ?>">
            <input type="hidden" name="length" value="<?= (int) $length ?>">
            <label class="field">
                <span>Режим проверки</span>
                <select name="mode">
                    <option value="dns">DNS — быстро, затем RDAP-подтверждение</option>
                    <option value="rdap" <?= empty($zoneRdap[$tld]) ? 'disabled' : '' ?>>RDAP — точно, но медленно (<?= empty($zoneRdap[$tld]) ? 'нет RDAP' : '1 запрос/сек' ?>)</option>
                </select>
            </label>
            <button class="btn btn-primary" type="submit"><?= icon('play') ?> Начать поиск</button>
        </form>
    </section>
<?php else: ?>
    <?php [$tone, $statusLabel] = $statusMeta((string) $scan['status']); ?>
    <section class="card scan-live" data-scan-live data-tld="<?= e($tld) ?>" data-length="<?= (int) $length ?>" data-status="<?= e($scan['status']) ?>">
        <div class="scan-live-head">
            <div>
                <div class="scan-title-row">
                    <h3>.<?= e($tld) ?> · <?= (int) $length ?> символа</h3>
                    <span class="badge badge-<?= e($tone) ?>" data-scan-status-badge><span class="badge-dot"></span><span data-scan-field="status_label"><?= e($statusLabel) ?></span></span>
                    <span class="badge badge-muted"><?= strtoupper(e($scan['mode'])) ?>-режим</span>
                </div>
                <p class="muted">Проверено <strong data-scan-field="checked"><?= number_format((int) $scan['checked'], 0, ',', ' ') ?></strong> из <?= number_format((int) $scan['total'], 0, ',', ' ') ?> · осталось <?= e($etaText) ?></p>
            </div>
            <div class="scan-actions">
                <?php if (in_array($scan['status'], ['pending', 'running'], true)): ?>
                    <form method="post" action="/available/control">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $scan['id'] ?>">
                        <input type="hidden" name="tld" value="<?= e($tld) ?>">
                        <input type="hidden" name="length" value="<?= (int) $length ?>">
                        <input type="hidden" name="action" value="pause">
                        <button class="btn btn-ghost btn-sm" type="submit"><?= icon('pause') ?> Пауза</button>
                    </form>
                <?php elseif (in_array($scan['status'], ['paused', 'failed'], true)): ?>
                    <form method="post" action="/available/control">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $scan['id'] ?>">
                        <input type="hidden" name="tld" value="<?= e($tld) ?>">
                        <input type="hidden" name="length" value="<?= (int) $length ?>">
                        <input type="hidden" name="action" value="resume">
                        <button class="btn btn-primary btn-sm" type="submit"><?= icon('play') ?> Продолжить</button>
                    </form>
                <?php endif; ?>
                <form method="post" action="/available/control" data-confirm="Начать сканирование заново? Найденные результаты этого диапазона будут очищены.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $scan['id'] ?>">
                    <input type="hidden" name="tld" value="<?= e($tld) ?>">
                    <input type="hidden" name="length" value="<?= (int) $length ?>">
                    <input type="hidden" name="action" value="restart">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= icon('refresh') ?> Начать заново</button>
                </form>
            </div>
        </div>

        <div class="progress scan-progress"><span data-scan-field="progress" style="width: <?= e((string) min(100, (float) $scan['progress'])) ?>%"></span></div>
        <div class="scan-progress-meta">
            <span><strong data-scan-field="progress_label"><?= e(number_format((float) $scan['progress'], 2, ',', ' ')) ?></strong>%</span>
            <span class="muted">Старт: <?= e(format_datetime($scan['started_at'])) ?></span>
            <?php if ($scan['last_error']): ?><span class="text-danger"><?= e(truncate_text($scan['last_error'], 90)) ?></span><?php endif; ?>
        </div>
    </section>

    <section class="stat-grid available-stats">
        <div class="stat-card">
            <div class="stat-top"><div class="stat-icon"><?= icon('activity') ?></div><div class="stat-label">Проверено</div></div>
            <div class="stat-value" data-scan-field="checked"><?= number_format((int) $scan['checked'], 0, ',', ' ') ?></div>
            <div class="stat-hint">из <?= number_format((int) $scan['total'], 0, ',', ' ') ?> комбинаций</div>
        </div>
        <div class="stat-card tone-success">
            <div class="stat-top"><div class="stat-icon"><?= icon('globe') ?></div><div class="stat-label">Свободно</div></div>
            <div class="stat-value" data-scan-field="available"><?= number_format((int) $scan['available'], 0, ',', ' ') ?></div>
            <div class="stat-hint">всего найдено</div>
        </div>
        <div class="stat-card tone-success">
            <div class="stat-top"><div class="stat-icon"><?= icon('check') ?></div><div class="stat-label">Подтверждено RDAP</div></div>
            <div class="stat-value" data-scan-field="verified"><?= number_format((int) $counts['available_verified'], 0, ',', ' ') ?></div>
            <div class="stat-hint">проверено у реестра</div>
        </div>
        <div class="stat-card tone-warning">
            <div class="stat-top"><div class="stat-icon"><?= icon('server') ?></div><div class="stat-label">Занято</div></div>
            <div class="stat-value" data-scan-field="registered"><?= number_format((int) $scan['registered'], 0, ',', ' ') ?></div>
            <div class="stat-hint">имена существуют</div>
        </div>
        <div class="stat-card tone-danger">
            <div class="stat-top"><div class="stat-icon"><?= icon('alert') ?></div><div class="stat-label">Ошибки</div></div>
            <div class="stat-value" data-scan-field="errors"><?= number_format((int) $scan['errors'], 0, ',', ' ') ?></div>
            <div class="stat-hint">таймауты и сбои DNS</div>
        </div>
    </section>
<?php endif; ?>

<section class="card">
    <div class="card-head">
        <div>
            <h3>Свободные домены .<?= e($tld) ?></h3>
            <p class="muted">Сначала показаны имена, подтверждённые RDAP. DNS-кандидаты проверяются автоматически в фоне.</p>
        </div>
        <div class="scan-result-tabs">
            <a class="period-chip<?= $statusFilter === 'available' ? ' is-active' : '' ?>" href="<?= e(query_url(['status' => 'available', 'page' => 1])) ?>">Свободные</a>
            <a class="period-chip<?= $statusFilter === 'registered' ? ' is-active' : '' ?>" href="<?= e(query_url(['status' => 'registered', 'page' => 1])) ?>">Занятые</a>
        </div>
    </div>

    <form method="get" action="/available" class="inline-form scan-filter-form">
        <input type="hidden" name="tld" value="<?= e($tld) ?>">
        <input type="hidden" name="length" value="<?= (int) $length ?>">
        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
        <label class="field grow">
            <span>Поиск по имени</span>
            <div class="input-icon"><?= icon('search') ?><input type="text" name="q" value="<?= e($q) ?>" placeholder="например, ab" maxlength="63" spellcheck="false"></div>
        </label>
        <label class="field">
            <span>Подтверждение</span>
            <select name="confidence">
                <option value="rdap" <?= selected($confidenceFilter, 'rdap') ?>>Подтверждённые RDAP</option>
                <option value="all" <?= selected($confidenceFilter, 'all') ?>>Все (включая DNS)</option>
                <option value="dns" <?= selected($confidenceFilter, 'dns') ?>>Только DNS-кандидаты</option>
            </select>
        </label>
        <button class="btn btn-ghost btn-sm" type="submit"><?= icon('search') ?> Фильтр</button>
        <?php if ($q !== '' || ($confidenceFilter !== 'rdap' && $confidenceFilter !== 'all')): ?><a class="btn btn-ghost btn-sm" href="<?= e(query_url(['q' => null, 'confidence' => null, 'page' => 1])) ?>">Сбросить</a><?php endif; ?>
    </form>

    <?php if ($results['items'] === []): ?>
        <div class="empty-state">
            <div class="empty-icon"><?= icon('globe') ?></div>
            <h3><?= $scan === null ? 'Поиск ещё не запускался' : 'Подтверждённых доменов пока нет' ?></h3>
            <p><?= $scan === null
                ? 'Запустите сканирование, чтобы сервер начал перебор имён в фоне.'
                : ($counts['available_dns'] > 0
                    ? 'DNS-кандидатов в очереди на RDAP-проверку: ' . number_format((int) $counts['available_dns'], 0, ',', ' ') . '. Они появятся здесь после подтверждения у реестра (или выберите фильтр «Все»).'
                    : 'Результаты появятся по мере проверки комбинаций. Можно оставить страницу открытой — прогресс обновляется автоматически.') ?></p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                <tr>
                    <th>Домен</th>
                    <th>Зона</th>
                    <th>Длина</th>
                    <th>Подтверждение</th>
                    <th>Проверен</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($results['items'] as $item): ?>
                    <tr>
                        <td><a class="domain-link domain-link-lg" href="/check?domain=<?= rawurlencode($item['domain']) ?>"><?= e($item['domain']) ?></a></td>
                        <td><span class="tld-chip">.<?= e($item['tld']) ?></span></td>
                        <td class="muted"><?= (int) $item['length'] ?></td>
                        <td>
                            <?php if ($item['confidence'] === 'rdap'): ?>
                                <span class="badge badge-success"><span class="badge-dot"></span>RDAP</span>
                            <?php else: ?>
                                <span class="badge badge-warning" title="Свободен по DNS (NXDOMAIN). RDAP-подтверждение выполняется автоматически."><span class="badge-dot"></span>DNS</span>
                            <?php endif; ?>
                        </td>
                        <td class="muted nowrap"><?= e(format_datetime($item['checked_at'])) ?></td>
                        <td class="row-actions">
                            <a class="btn btn-ghost btn-sm" href="/check?domain=<?= rawurlencode($item['domain']) ?>"><?= icon('search') ?> Проверить</a>
                            <form method="post" action="/watchlist/add">
                                <?= csrf_field() ?>
                                <input type="hidden" name="domain" value="<?= e($item['domain']) ?>">
                                <button class="icon-btn" type="submit" aria-label="В избранное" title="Добавить в избранное"><?= icon('star') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="scan-list-meta">
            <span class="muted">Найдено: <strong><?= number_format((int) $results['total'], 0, ',', ' ') ?></strong></span>
            <a class="btn btn-ghost btn-sm" href="<?= e(query_url(['page' => null])) ?>"><?= icon('refresh') ?> Обновить список</a>
        </div>

        <?php if ((int) $results['pages'] > 1): ?>
            <nav class="pagination" aria-label="Страницы">
                <?php $page = (int) $results['page']; $pages = (int) $results['pages']; ?>
                <a class="page-btn<?= $page <= 1 ? ' is-disabled' : '' ?>" href="<?= e(query_url(['page' => max(1, $page - 1)])) ?>">←</a>
                <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?>
                    <a class="page-btn<?= $i === $page ? ' is-active' : '' ?>" href="<?= e(query_url(['page' => $i])) ?>"><?= $i ?></a>
                <?php endfor; ?>
                <a class="page-btn<?= $page >= $pages ? ' is-disabled' : '' ?>" href="<?= e(query_url(['page' => min($pages, $page + 1)])) ?>">→</a>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($activeScans !== []): ?>
    <section class="card">
        <div class="card-head"><div><h3>Фоновые сканирования</h3><p class="muted">Обработчик ведёт одно сканирование за цикл, остальные ждут очереди.</p></div></div>
        <div class="scan-mini-list">
            <?php foreach ($activeScans as $active): ?>
                <?php [$activeTone, $activeLabel] = $statusMeta((string) $active['status']); ?>
                <a class="scan-mini" href="/available?tld=<?= rawurlencode($active['tld']) ?>&length=<?= (int) $active['length'] ?>">
                    <div class="scan-mini-top">
                        <strong>.<?= e($active['tld']) ?> · <?= (int) $active['length'] ?> симв.</strong>
                        <span class="badge badge-<?= e($activeTone) ?>"><span class="badge-dot"></span><?= e($activeLabel) ?></span>
                    </div>
                    <div class="progress"><span style="width: <?= e((string) min(100, (float) $active['progress'])) ?>%"></span></div>
                    <div class="scan-mini-meta">
                        <span><?= number_format((int) $active['checked'], 0, ',', ' ') ?> / <?= number_format((int) $active['total'], 0, ',', ' ') ?></span>
                        <span class="text-success"><?= number_format((int) $active['available'], 0, ',', ' ') ?> свободно</span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<section class="notice-card">
    <div class="notice-icon"><?= icon('alert') ?></div>
    <div>
        <h3>Как это работает и где ограничения</h3>
        <p>Для 5-символьных имён пространство составляет <?= number_format(26 ** 5, 0, ',', ' ') ?> комбинаций, поэтому полный проход занимает дни. DNS-проверка ловит отсутствие имени в зоне (NXDOMAIN), но зарегистрированный домен без делегирования тоже может выглядеть свободным — такие кандидаты автоматически перепроверяются через RDAP. Перед регистрацией всегда проверяйте домен у регистратора: доступность может измениться в любой момент.</p>
    </div>
</section>
