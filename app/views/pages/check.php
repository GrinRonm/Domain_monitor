<?php
$result = $result ?? null;
$error = $error ?? null;
$domainInput = $domainInput ?? '';
$alternatives = $alternatives ?? [];
$days = $result['days_until_expiry'] ?? null;
?>
<section class="check-hero card">
    <div class="card-head">
        <div>
            <span class="eyebrow"><span class="live-dot"></span> Domain Checker</span>
            <h2>Проверка домена</h2>
            <p class="muted">Введите домен второго уровня. Поддерживаются зоны, включённые в настройках.</p>
        </div>
        <span class="badge badge-muted"><?= icon('shield') ?> RDAP → WHOIS fallback</span>
    </div>
    <form class="search-form" method="get" action="/check" autocomplete="off">
        <div class="search-box search-box-lg">
            <?= icon('globe') ?>
            <input type="text" name="domain" value="<?= e($domainInput) ?>" placeholder="testsite.com" aria-label="Доменное имя" required maxlength="253" spellcheck="false">
            <button class="btn btn-primary" type="submit"><?= icon('search') ?> Проверить</button>
        </div>
    </form>
    <div class="check-tips">
        <span><?= icon('database') ?> Результат сохраняется в базе</span>
        <span><?= icon('clock') ?> Автопроверка по расписанию</span>
        <span><?= icon('shield') ?> Без фиктивных данных</span>
    </div>
</section>

<?php if ($error): ?>
    <div class="alert alert-error alert-lg" role="alert">
        <?= icon('alert') ?>
        <div><strong>Проверка не выполнена</strong><span><?= e($error) ?></span></div>
    </div>
<?php endif; ?>

<?php if ($result): ?>
    <?php $tone = status_tone($result['status']); ?>
    <section class="result-hero card tone-<?= e($tone) ?>">
        <div class="result-head">
            <div class="result-domain">
                <div class="domain-avatar"><?= e(strtoupper(substr($result['domain'], 0, 1))) ?></div>
                <div>
                    <h2><?= e($result['domain']) ?></h2>
                    <div class="result-meta">
                        <span class="tld-chip">.<?= e($result['tld']) ?></span>
                        <?= status_badge($result['status'], $days !== null ? human_days($days) : null) ?>
                        <span class="muted">Проверено <?= e(format_datetime($result['last_checked_at'])) ?></span>
                    </div>
                </div>
            </div>
            <div class="result-actions">
                <button class="btn btn-ghost btn-sm" type="button" id="refreshDomain" data-domain="<?= e($result['domain']) ?>"><?= icon('refresh') ?> Повторить</button>
                <?php if ($result['watchlisted']): ?>
                    <form method="post" action="/watchlist/remove"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($result['domain']) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= icon('star') ?> В избранном</button></form>
                <?php else: ?>
                    <form method="post" action="/watchlist/add"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($result['domain']) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= icon('star') ?> В избранное</button></form>
                <?php endif; ?>
                <a class="btn btn-primary btn-sm" href="/domain/<?= rawurlencode($result['domain']) ?>">Подробнее <?= icon('arrow') ?></a>
            </div>
        </div>

        <?php if ($result['status'] === 'available'): ?>
            <div class="result-message success-message">
                <div class="message-icon"><?= icon('check') ?></div>
                <div>
                    <h3>Домен свободен</h3>
                    <p>RDAP/WHOIS явно сообщил об отсутствии регистрации. Проверьте альтернативные зоны ниже.</p>
                </div>
            </div>
        <?php elseif ($result['status'] === 'unknown'): ?>
            <div class="result-message warning-message">
                <div class="message-icon"><?= icon('alert') ?></div>
                <div>
                    <h3>Статус достоверно не определён</h3>
                    <p>Источник не дал однозначного ответа. Домен не помечен как свободный.</p>
                    <?php if ($result['last_error']): ?><p class="mono small"><?= e($result['last_error']) ?></p><?php endif; ?>
                </div>
            </div>
        <?php elseif ($result['status'] === 'error'): ?>
            <div class="result-message danger-message">
                <div class="message-icon"><?= icon('alert') ?></div>
                <div>
                    <h3>Ошибка проверки</h3>
                    <p>Техническая ошибка источника. Данные не подтверждены.</p>
                    <?php if ($result['last_error']): ?><p class="mono small"><?= e($result['last_error']) ?></p><?php endif; ?>
                </div>
            </div>
        <?php elseif ($result['status'] === 'expired'): ?>
            <div class="result-message danger-message">
                <div class="message-icon"><?= icon('clock') ?></div>
                <div>
                    <h3>Срок регистрации истёк</h3>
                    <p>Домен всё ещё может находиться в периодах продления или восстановления. Дата окончания регистрации не равна дате удаления и повторной доступности.</p>
                </div>
            </div>
        <?php elseif ($result['status'] === 'expiring'): ?>
            <div class="result-message warning-message">
                <div class="message-icon"><?= icon('clock') ?></div>
                <div>
                    <h3>Регистрация скоро закончится</h3>
                    <p>До даты окончания регистрации <?= e(human_days($days)) ?>. Рекомендуется связаться с регистратором.</p>
                </div>
            </div>
        <?php endif; ?>

        <div class="detail-grid">
            <div class="detail-item"><span>Регистрация</span><strong><?= e(format_date($result['registration_date'])) ?></strong></div>
            <div class="detail-item"><span>Обновление</span><strong><?= e(format_date($result['updated_date'])) ?></strong></div>
            <div class="detail-item"><span>Окончание регистрации</span><strong class="<?= $days !== null && $days <= 30 ? 'text-warning' : '' ?>"><?= e(format_date($result['expiration_date'])) ?></strong></div>
            <div class="detail-item"><span>Удаление / redemption</span><strong><?= e(format_date($result['deletion_date'] ?? $result['redemption_until'])) ?></strong></div>
            <div class="detail-item"><span>Регистратор</span><strong><?= e($result['registrar_name'] ?: 'Нет данных') ?></strong></div>
            <div class="detail-item"><span>Страна регистратора</span><strong><?= e($result['registrar_country'] ?: 'Нет данных') ?></strong></div>
            <div class="detail-item"><span>Источник</span><strong><?= e($result['source'] ?: 'Нет данных') ?></strong></div>
            <div class="detail-item"><span>Следующая проверка</span><strong><?= e(format_datetime($result['next_check_at'])) ?></strong></div>
        </div>

        <?php if ($result['statuses'] !== []): ?>
            <div class="detail-block">
                <h4>Статусы домена</h4>
                <div class="chip-list">
                    <?php foreach ($result['statuses'] as $status): ?><span class="chip"><?= e($status) ?></span><?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="detail-block">
            <h4>DNS-серверы</h4>
            <?php if ($result['nameservers'] === []): ?>
                <p class="muted">Нет данных</p>
            <?php else: ?>
                <div class="chip-list">
                    <?php foreach ($result['nameservers'] as $ns): ?><span class="chip chip-mono"><?= e($ns) ?></span><?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($result['dns_by_type'] !== []): ?>
            <div class="detail-block">
                <h4>DNS-записи</h4>
                <div class="dns-summary">
                    <?php foreach ($result['dns_by_type'] as $type => $records): ?>
                        <div class="dns-summary-row"><span class="dns-type"><?= e($type) ?></span><span><?= count($records) ?> <?= plural_ru(count($records), 'запись', 'записи', 'записей') ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="source-line">
            <span><?= icon('database') ?> RDAP: <?= $result['rdap_url'] ? '<span class="mono">' . e($result['rdap_url']) . '</span>' : 'Нет данных' ?></span>
            <span><?= icon('server') ?> WHOIS: <?= $result['whois_server'] ? '<span class="mono">' . e($result['whois_server']) . '</span>' : 'Нет данных' ?></span>
        </div>
    </section>

    <?php if ($result['status'] === 'available' && $alternatives !== []): ?>
        <section class="card">
            <div class="card-head">
                <div><h3>Проверить альтернативные зоны</h3><p class="muted">Свободен только текущий домен — остальные зоны нужно проверить отдельно.</p></div>
            </div>
            <div class="alt-grid">
                <?php foreach ($alternatives as $alt): ?>
                    <a class="alt-card" href="/check?domain=<?= rawurlencode($alt['domain']) ?>">
                        <span class="alt-tld">.<?= e($alt['tld']) ?></span>
                        <strong><?= e($alt['domain']) ?></strong>
                        <span class="link">Проверить <?= icon('arrow') ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
<?php elseif ($domainInput === ''): ?>
    <section class="empty-check card">
        <div class="empty-icon"><?= icon('search') ?></div>
        <h3>Введите домен для проверки</h3>
        <p>Например: <button class="example-domain" type="button" data-domain="example.com">example.com</button>, <button class="example-domain" type="button" data-domain="yandex.ru">yandex.ru</button> или <button class="example-domain" type="button" data-domain="example.dev">example.dev</button>.</p>
        <div class="supported-zones">
            <?php foreach (\App\Support\DB::fetchAll('SELECT tld FROM tlds WHERE enabled = 1 ORDER BY tld') as $row): ?>
                <span class="tld-chip">.<?= e($row['tld']) ?></span>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
