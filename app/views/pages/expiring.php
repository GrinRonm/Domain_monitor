<?php
$result = $result ?? ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 50, 'filters' => []];
$filters = $result['filters'] ?? [];
$error = $error ?? null;
$periods = $periods ?? [7, 14, 30, 60, 90];
$currentDays = (int) ($filters['days'] ?? 30);
$sort = (string) ($filters['sort'] ?? 'expires_asc');
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Expiration Radar</span>
        <h2>Домены с приближающимся окончанием</h2>
        <p class="muted">Отслеживаемые домены, у которых скоро истекает срок регистрации. Дата окончания регистрации и дата удаления показаны раздельно.</p>
    </div>
    <div class="period-switch">
        <?php foreach ($periods as $period): ?>
            <a class="period-chip<?= $currentDays === (int) $period ? ' is-active' : '' ?>" href="<?= e(query_url(['days' => $period, 'min_days' => null, 'max_days' => null, 'page' => 1])) ?>"><?= (int) $period ?> дней</a>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($error): ?>
    <div class="alert alert-error"><?= icon('alert') ?><span><?= e($error) ?></span></div>
<?php endif; ?>

<?php $feeds = $feeds ?? []; $feedAutoEnabled = $feedAutoEnabled ?? true; ?>
<section class="card feed-status-card">
    <div class="card-head">
        <div>
            <h3>Автоматические ленты истекающих доменов</h3>
            <p class="muted">Обработчик сам скачивает публичные списки и ставит найденные домены в очередь RDAP/WHOIS-проверки.</p>
        </div>
        <span class="badge badge-<?= $feedAutoEnabled ? 'success' : 'muted' ?>"><span class="badge-dot"></span><?= $feedAutoEnabled ? 'Автозагрузка включена' : 'Автозагрузка выключена' ?></span>
    </div>
    <?php if ($feeds === []): ?>
        <div class="empty-state compact"><p>Ленты ещё не настроены.</p></div>
    <?php else: ?>
        <div class="feed-status-grid">
            <?php foreach ($feeds as $feed): ?>
                <?php
                $interval = max(5, (int) $feed['interval_minutes']);
                $lastTs = !empty($feed['last_run_at']) ? strtotime((string) $feed['last_run_at']) : null;
                $nextTs = $lastTs !== null ? $lastTs + $interval * 60 : null;
                $enabled = (int) $feed['enabled'] === 1;
                ?>
                <div class="feed-status-item">
                    <div class="feed-status-top">
                        <strong><?= e($feed['name']) ?></strong>
                        <span class="badge badge-<?= $enabled ? 'success' : 'muted' ?>"><span class="badge-dot"></span><?= $enabled ? 'Вкл.' : 'Выкл.' ?></span>
                    </div>
                    <div class="feed-status-meta">
                        <span>Каждые <?= $interval >= 60 ? intdiv($interval, 60) . ' ч' : $interval . ' мин' ?></span>
                        <span>Последний запуск: <?= e(format_datetime($feed['last_run_at'], 'ещё не было')) ?></span>
                        <?php if ($enabled): ?><span>Следующий: <?= e($nextTs !== null ? format_datetime(gmdate('Y-m-d\TH:i:s\Z', $nextTs)) : 'в ближайшем цикле') ?></span><?php endif; ?>
                    </div>
                    <div class="feed-status-numbers">
                        <span><strong><?= number_format((int) $feed['last_found'], 0, ',', ' ') ?></strong> найдено</span>
                        <span><strong><?= number_format((int) $feed['last_added'], 0, ',', ' ') ?></strong> новых</span>
                        <span><strong><?= number_format((int) $feed['last_checked'], 0, ',', ' ') ?></strong> в очередь</span>
                    </div>
                    <?php if ($feed['last_error']): ?>
                        <div class="text-danger small"><?= e(truncate_text($feed['last_error'], 120)) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="feed-status-actions">
        <a class="btn btn-ghost btn-sm" href="/available"><?= icon('globe') ?> Незанятые домены</a>
        <?php if (\App\Support\Auth::check()): ?><a class="btn btn-ghost btn-sm" href="/admin/discovery"><?= icon('settings') ?> Настроить ленты</a><?php endif; ?>
    </div>
</section>

<section class="card filter-card">
    <form method="get" action="/expiring" class="filter-grid">
        <label class="field">
            <span>Доменная зона</span>
            <select name="tld">
                <option value="">Все зоны</option>
                <?php foreach ($tlds ?? [] as $row): ?>
                    <option value="<?= e($row['tld']) ?>" <?= selected($filters['tld'] ?? '', $row['tld']) ?>>.<?= e($row['tld']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Регистратор</span>
            <select name="registrar">
                <option value="">Все регистраторы</option>
                <?php foreach ($registrars ?? [] as $row): ?>
                    <option value="<?= (int) $row['id'] ?>" <?= selected($filters['registrar'] ?? 0, $row['id']) ?>><?= e($row['name']) ?> (<?= (int) $row['domains_count'] ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Статус</span>
            <select name="status">
                <option value="">Все статусы</option>
                <option value="registered" <?= selected($filters['status'] ?? '', 'registered') ?>>Занят</option>
                <option value="expiring" <?= selected($filters['status'] ?? '', 'expiring') ?>>Истекает скоро</option>
                <option value="expired" <?= selected($filters['status'] ?? '', 'expired') ?>>Истёк</option>
                <option value="unknown" <?= selected($filters['status'] ?? '', 'unknown') ?>>Неизвестно</option>
                <option value="error" <?= selected($filters['status'] ?? '', 'error') ?>>Ошибка</option>
            </select>
        </label>
        <label class="field">
            <span>Дней до окончания</span>
            <div class="range-row">
                <input type="number" name="min_days" value="<?= e($filters['min_days'] ?? '') ?>" min="-3650" max="3650" placeholder="от">
                <input type="number" name="max_days" value="<?= e($filters['max_days'] ?? '') ?>" min="-3650" max="3650" placeholder="до">
            </div>
        </label>
        <label class="field">
            <span>Окончание с</span>
            <input type="date" name="date_from" value="<?= e($filters['date_from'] ?? '') ?>">
        </label>
        <label class="field">
            <span>Окончание по</span>
            <input type="date" name="date_to" value="<?= e($filters['date_to'] ?? '') ?>">
        </label>
        <label class="field">
            <span>Сортировка</span>
            <select name="sort">
                <option value="expires_asc" <?= selected($sort, 'expires_asc') ?>>Сначала ближайшие</option>
                <option value="expires_desc" <?= selected($sort, 'expires_desc') ?>>Сначала поздние</option>
                <option value="domain_asc" <?= selected($sort, 'domain_asc') ?>>По имени A–Z</option>
                <option value="domain_desc" <?= selected($sort, 'domain_desc') ?>>По имени Z–A</option>
                <option value="checked_desc" <?= selected($sort, 'checked_desc') ?>>По последней проверке</option>
            </select>
        </label>
        <div class="filter-actions">
            <input type="hidden" name="only_with_expiry" value="0">
            <label class="check-field"><input type="checkbox" name="only_with_expiry" value="1" <?= checked($filters['only_with_expiry'] ?? true) ?>><span>Только с датой окончания</span></label>
            <label class="check-field"><input type="checkbox" name="include_expired" value="1" <?= checked($filters['include_expired'] ?? false) ?>><span>Включая истёкшие</span></label>
            <button class="btn btn-primary btn-sm" type="submit"><?= icon('search') ?> Применить</button>
            <a class="btn btn-ghost btn-sm" href="/expiring">Сбросить</a>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <div>
            <h3>Найдено: <?= number_format((int) $result['total'], 0, ',', ' ') ?></h3>
            <p class="muted">Период: <?= (int) ($filters['min_days'] ?? 0) ?> … <?= (int) ($filters['max_days'] ?? $currentDays) ?> дней от сегодня</p>
        </div>
        <span class="badge badge-<?= $currentDays <= 7 ? 'danger' : ($currentDays <= 30 ? 'warning' : 'muted') ?>"><?= $currentDays ?> дней</span>
    </div>

    <?php if ($result['items'] === []): ?>
        <div class="empty-state">
            <div class="empty-icon"><?= icon('clock') ?></div>
            <h3>В выбранном периоде доменов нет</h3>
            <p>Измените фильтры или добавьте домены в мониторинг через проверку и watchlist.</p>
            <a class="btn btn-primary btn-sm" href="/check">Проверить домен</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table data-table-wide">
                <thead>
                <tr>
                    <th><a href="<?= e(query_url(['sort' => $sort === 'domain_asc' ? 'domain_desc' : 'domain_asc', 'page' => 1])) ?>">Домен</a></th>
                    <th>Зона</th>
                    <th><a href="<?= e(query_url(['sort' => $sort === 'expires_asc' ? 'expires_desc' : 'expires_asc', 'page' => 1])) ?>">Окончание</a></th>
                    <th>Осталось</th>
                    <th>Регистратор</th>
                    <th>DNS-серверы</th>
                    <th>Проверен</th>
                    <th>Статус</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($result['items'] as $item): ?>
                    <?php
                    $days = $item['days_until_expiry'];
                    $daysClass = $days === null ? 'muted' : ($days < 0 ? 'text-danger' : ($days <= 7 ? 'text-danger' : ($days <= 30 ? 'text-warning' : 'text-success')));
                    $ns = is_array($item['nameservers'] ?? null) ? $item['nameservers'] : [];
                    ?>
                    <tr>
                        <td><a class="domain-link" href="/domain/<?= rawurlencode($item['domain']) ?>"><?= e($item['domain']) ?></a></td>
                        <td><span class="tld-chip">.<?= e($item['tld']) ?></span></td>
                        <td class="nowrap"><strong><?= e(format_date($item['expiration_date'])) ?></strong></td>
                        <td class="nowrap <?= $daysClass ?>"><?= e(human_days($days)) ?></td>
                        <td><?= e($item['registrar_name'] ?: 'Нет данных') ?></td>
                        <td>
                            <?php if ($ns === []): ?>
                                <span class="muted">Нет данных</span>
                            <?php else: ?>
                                <div class="mini-stack">
                                    <?php foreach (array_slice($ns, 0, 2) as $server): ?><span class="chip chip-mono"><?= e($server) ?></span><?php endforeach; ?>
                                    <?php if (count($ns) > 2): ?><span class="muted small">+<?= count($ns) - 2 ?></span><?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap muted"><?= e(format_datetime($item['last_checked_at'])) ?></td>
                        <td><?= status_badge($item['status']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ((int) $result['pages'] > 1): ?>
            <nav class="pagination" aria-label="Страницы">
                <?php $page = (int) $result['page']; $pages = (int) $result['pages']; ?>
                <a class="page-btn<?= $page <= 1 ? ' is-disabled' : '' ?>" href="<?= e(query_url(['page' => max(1, $page - 1)])) ?>">←</a>
                <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?>
                    <a class="page-btn<?= $i === $page ? ' is-active' : '' ?>" href="<?= e(query_url(['page' => $i])) ?>"><?= $i ?></a>
                <?php endfor; ?>
                <a class="page-btn<?= $page >= $pages ? ' is-disabled' : '' ?>" href="<?= e(query_url(['page' => min($pages, $page + 1)])) ?>">→</a>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="notice-card">
    <div class="notice-icon"><?= icon('clock') ?></div>
    <div>
        <h3>Дата окончания ≠ дата удаления</h3>
        <p>После expiration домен может пройти периоды grace period, redemption period и pending delete. Если источник передаёт дату удаления или redemption, она показывается на странице домена отдельно. Не считайте домен доступным сразу после даты окончания регистрации.</p>
    </div>
</section>
