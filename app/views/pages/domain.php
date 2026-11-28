<?php
$item = $item ?? [];
$alternatives = $alternatives ?? [];
$days = $item['days_until_expiry'] ?? null;
$tone = status_tone($item['status'] ?? null);
$checks = $item['checks'] ?? [];
$history = $item['history'] ?? [];
$dns = $item['dns'] ?? [];
?>
<section class="domain-hero card tone-<?= e($tone) ?>">
    <div class="domain-hero-top">
        <div class="result-domain">
            <div class="domain-avatar xl"><?= e(strtoupper(substr($item['domain'] ?? '?', 0, 1))) ?></div>
            <div>
                <div class="breadcrumbs"><a href="/">Обзор</a><span class="crumb-sep">/</span><a href="/domains">Домены</a><span class="crumb-sep">/</span><span><?= e($item['domain']) ?></span></div>
                <h2><?= e($item['domain']) ?></h2>
                <div class="result-meta">
                    <span class="tld-chip">.<?= e($item['tld']) ?></span>
                    <?= status_badge($item['status'], $days !== null ? human_days($days) : null) ?>
                    <?php if ($item['watchlisted']): ?><span class="badge badge-warning"><span class="badge-dot"></span>Watchlist</span><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="result-actions">
            <button class="btn btn-primary btn-sm" type="button" id="refreshDomain" data-domain="<?= e($item['domain']) ?>"><?= icon('refresh') ?> Проверить снова</button>
            <?php if ($item['watchlisted']): ?>
                <form method="post" action="/watchlist/remove" data-confirm="Удалить домен из избранного?"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($item['domain']) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= icon('star') ?> Убрать</button></form>
            <?php else: ?>
                <form method="post" action="/watchlist/add"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($item['domain']) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= icon('star') ?> В избранное</button></form>
            <?php endif; ?>
            <a class="btn btn-ghost btn-sm" href="/check?domain=<?= rawurlencode($item['domain']) ?>"><?= icon('search') ?> Проверить</a>
        </div>
    </div>

    <?php if ($item['last_error']): ?>
        <div class="inline-error"><?= icon('alert') ?><span><?= e($item['last_error']) ?></span></div>
    <?php endif; ?>

    <div class="detail-grid detail-grid-lg">
        <div class="detail-item"><span>Дата регистрации</span><strong><?= e(format_date($item['registration_date'])) ?></strong></div>
        <div class="detail-item"><span>Последнее обновление</span><strong><?= e(format_date($item['updated_date'])) ?></strong></div>
        <div class="detail-item"><span>Окончание регистрации</span><strong class="<?= $days !== null && $days <= 30 ? 'text-warning' : '' ?>"><?= e(format_date($item['expiration_date'])) ?></strong></div>
        <div class="detail-item"><span>Дата удаления</span><strong><?= e(format_date($item['deletion_date'])) ?></strong></div>
        <div class="detail-item"><span>Redemption до</span><strong><?= e(format_date($item['redemption_until'])) ?></strong></div>
        <div class="detail-item"><span>Регистратор</span><strong><?= e($item['registrar_name'] ?: 'Нет данных') ?></strong></div>
        <div class="detail-item"><span>Страна регистратора</span><strong><?= e($item['registrar_country'] ?: 'Нет данных') ?></strong></div>
        <div class="detail-item"><span>DNSSEC</span><strong><?= $item['dnssec'] === null ? 'Нет данных' : ($item['dnssec'] ? 'Подписан' : 'Не подписан') ?></strong></div>
        <div class="detail-item"><span>Источник</span><strong><?= e($item['source'] ?: 'Нет данных') ?></strong></div>
        <div class="detail-item"><span>Последняя проверка</span><strong><?= e(format_datetime($item['last_checked_at'])) ?></strong></div>
        <div class="detail-item"><span>Следующая проверка</span><strong><?= e(format_datetime($item['next_check_at'])) ?></strong></div>
        <div class="detail-item"><span>Всего проверок</span><strong><?= (int) $item['check_count'] ?></strong></div>
    </div>

    <div class="source-line">
        <span><?= icon('database') ?> RDAP: <?= $item['rdap_url'] ? '<span class="mono">' . e($item['rdap_url']) . '</span>' : 'Нет данных' ?></span>
        <span><?= icon('server') ?> WHOIS: <?= $item['whois_server'] ? '<span class="mono">' . e($item['whois_server']) . '</span>' : 'Нет данных' ?></span>
        <?php if ($item['discovered_at']): ?><span><?= icon('activity') ?> Discovery: <?= e(format_datetime($item['discovered_at'])) ?></span><?php endif; ?>
    </div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Статусы и NS</h3><p class="muted">EPP-статусы и DNS-серверы из реестра</p></div></div>
        <?php if ($item['statuses'] !== []): ?>
            <div class="chip-list"><?php foreach ($item['statuses'] as $status): ?><span class="chip"><?= e($status) ?></span><?php endforeach; ?></div>
        <?php else: ?><p class="muted">Статусы не переданы источником.</p><?php endif; ?>
        <h4 class="section-subtitle">DNS-серверы</h4>
        <?php if ($item['nameservers'] === []): ?>
            <p class="muted">Нет данных</p>
        <?php else: ?>
            <div class="ns-list">
                <?php foreach ($item['nameservers'] as $ns): ?><div class="ns-item"><span class="ns-dot"></span><span class="mono"><?= e($ns) ?></span></div><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Регистратор</h3><p class="muted">Данные из RDAP/WHOIS</p></div></div>
        <div class="status-list">
            <div class="status-row"><span>Название</span><strong><?= e($item['registrar_name'] ?: 'Нет данных') ?></strong></div>
            <div class="status-row"><span>IANA ID</span><strong><?= e($item['registrar_iana_id'] ?: 'Нет данных') ?></strong></div>
            <div class="status-row"><span>Страна</span><strong><?= e($item['registrar_country'] ?: 'Нет данных') ?></strong></div>
            <div class="status-row"><span>Сайт</span><strong><?= $item['registrar_website'] ? '<a class="link" href="' . e($item['registrar_website']) . '" target="_blank" rel="noopener noreferrer">' . e($item['registrar_website']) . '</a>' : 'Нет данных' ?></strong></div>
            <div class="status-row"><span>Сбоев подряд</span><strong><?= (int) $item['consecutive_failures'] ?></strong></div>
            <div class="status-row"><span>Мониторинг</span><strong><?= $item['monitored'] ? 'Включён' : 'Выключен' ?></strong></div>
        </div>
        <?php if ($item['watchlist_note']): ?><p class="watch-note"><?= e($item['watchlist_note']) ?></p><?php endif; ?>
    </section>
</div>

<?php if ($item['status'] === 'available' && $alternatives !== []): ?>
    <section class="card">
        <div class="card-head"><div><h3>Альтернативные зоны</h3><p class="muted">Проверьте доступность отдельно</p></div></div>
        <div class="alt-grid">
            <?php foreach ($alternatives as $alt): ?>
                <a class="alt-card" href="/check?domain=<?= rawurlencode($alt['domain']) ?>"><span class="alt-tld">.<?= e($alt['tld']) ?></span><strong><?= e($alt['domain']) ?></strong><span class="link">Проверить <?= icon('arrow') ?></span></a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<section class="card">
    <div class="card-head"><div><h3>DNS-записи</h3><p class="muted">A, AAAA, CNAME, MX, NS, TXT и другие</p></div><span class="badge badge-muted"><?= count($dns) ?> записей</span></div>
    <?php if ($dns === []): ?>
        <div class="empty-state compact"><p>DNS-записи не получены. Возможно, домен не делегирован или DNS-запрос завершился ошибкой.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Тип</th><th>Имя</th><th>Значение</th><th>TTL</th><th>Приоритет</th><th>Источник</th></tr></thead>
                <tbody>
                <?php foreach ($dns as $record): ?>
                    <tr>
                        <td><span class="dns-type"><?= e($record['record_type']) ?></span></td>
                        <td class="mono small"><?= e($record['name']) ?></td>
                        <td class="mono break-all"><?= e($record['value']) ?></td>
                        <td class="muted"><?= $record['ttl'] !== null ? (int) $record['ttl'] : '—' ?></td>
                        <td class="muted"><?= $record['priority'] !== null ? (int) $record['priority'] : '—' ?></td>
                        <td><span class="source-pill"><?= e($record['source'] ?: 'DNS') ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>История изменения окончания</h3><p class="muted">Только изменения expiration</p></div></div>
        <?php $expirationHistory = $item['expiration_history'] ?? []; ?>
        <?php if ($expirationHistory === []): ?>
            <div class="empty-state compact"><p>Изменений даты окончания пока не зафиксировано.</p></div>
        <?php else: ?>
            <div class="timeline">
                <?php foreach ($expirationHistory as $change): ?>
                    <div class="timeline-item">
                        <span class="timeline-dot"></span>
                        <div><div class="timeline-date"><?= e(format_datetime($change['changed_at'])) ?></div><div><?= e($change['old_value'] ?: '—') ?> <span class="muted">→</span> <strong><?= e($change['new_value'] ?: '—') ?></strong></div><div class="muted small"><?= e($change['source'] ?: '') ?></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>История изменений</h3><p class="muted">Последние изменения полей</p></div></div>
        <?php if ($history === []): ?>
            <div class="empty-state compact"><p>История изменений пуста.</p></div>
        <?php else: ?>
            <div class="change-list">
                <?php foreach (array_slice($history, 0, 20) as $change): ?>
                    <div class="change-row">
                        <span class="change-type"><?= e($change['change_type']) ?></span>
                        <div><div class="small"><strong><?= e($change['field_name'] ?: '—') ?></strong>: <?= e(truncate_text($change['old_value'], 50) ?: '—') ?> <span class="muted">→</span> <?= e(truncate_text($change['new_value'], 50) ?: '—') ?></div><div class="muted small"><?= e(format_datetime($change['changed_at'])) ?> · <?= e($change['source'] ?: '—') ?></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="card-head"><div><h3>История проверок</h3><p class="muted">Последние 100 проверок</p></div><a class="link" href="/history?q=<?= rawurlencode($item['domain']) ?>">В общую историю <?= icon('arrow') ?></a></div>
    <?php if ($checks === []): ?>
        <div class="empty-state compact"><p>Проверок нет.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Дата</th><th>Статус</th><th>Источник</th><th>Длительность</th><th>Окончание</th><th>Ошибка</th></tr></thead>
                <tbody>
                <?php foreach ($checks as $check): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_datetime($check['checked_at'])) ?></td>
                        <td><?= status_badge($check['status']) ?></td>
                        <td><span class="source-pill"><?= e($check['source'] ?: '—') ?></span></td>
                        <td class="muted nowrap"><?= e(format_duration($check['duration_ms'] !== null ? (int) $check['duration_ms'] : null)) ?></td>
                        <td class="nowrap"><?= e(format_date($check['expiration_date'])) ?></td>
                        <td class="error-cell"><?= $check['error'] ? '<span title="' . e($check['error']) . '">' . e(truncate_text($check['error'], 60)) . '</span>' : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="notice-card">
    <div class="notice-icon"><?= icon('clock') ?></div>
    <div><h3>О датах</h3><p>Дата окончания регистрации (expiration) — это не дата удаления. После неё домен может быть продлён, перейти в redemption period или pending delete. Если реестр передаёт deletion date или redemption until, они отображаются отдельно. «Свободен» появляется только при явном ответе источника.</p></div>
</section>
