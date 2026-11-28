<?php
$totals = $totals ?? [];
$byTld = $by_tld ?? [];
$maxTld = 1;
foreach ($byTld as $row) {
    $maxTld = max($maxTld, (int) $row['total']);
}
$chartLabels = array_map(static fn (array $row): string => (new DateTimeImmutable($row['date']))->format('d.m'), $checks_by_day ?? []);
$chartValues = array_map(static fn (array $row): int => (int) $row['count'], $checks_by_day ?? []);
$stats = [
    ['label' => 'Всего проверено', 'value' => $totals['domains'] ?? 0, 'icon' => 'globe', 'tone' => 'primary', 'hint' => 'уникальных доменов'],
    ['label' => 'Свободных', 'value' => $totals['available'] ?? 0, 'icon' => 'check', 'tone' => 'success', 'hint' => 'доступны для регистрации'],
    ['label' => 'Занятых', 'value' => $totals['registered'] ?? 0, 'icon' => 'server', 'tone' => 'primary', 'hint' => 'зарегистрировано'],
    ['label' => 'Скоро истекают', 'value' => $totals['expiring'] ?? 0, 'icon' => 'clock', 'tone' => 'warning', 'hint' => 'в течение ' . ($warning_days ?? 30) . ' дней'],
    ['label' => 'Истекли', 'value' => $totals['expired'] ?? 0, 'icon' => 'alert', 'tone' => 'danger', 'hint' => 'дата окончания прошла'],
];
?>
<section class="hero-card">
    <div class="hero-glow"></div>
    <div class="hero-content">
        <span class="eyebrow"><span class="live-dot"></span> Проверка в реальном времени</span>
        <h2>Узнайте всё о домене<br><span class="gradient-text">за несколько секунд</span></h2>
        <p>RDAP, WHOIS и DNS-записи из первоисточников. Результаты и история сохраняются в SQLite.</p>
        <form class="search-form" method="get" action="/check" autocomplete="off">
            <div class="search-box">
                <?= icon('globe') ?>
                <input type="text" name="domain" placeholder="testsite.com" aria-label="Доменное имя" required maxlength="253" spellcheck="false">
                <button class="btn btn-primary" type="submit"><?= icon('search') ?> Проверить</button>
            </div>
        </form>
        <div class="hero-meta">
            <span><?= icon('shield') ?> Проверка домена второго уровня</span>
            <span><?= icon('database') ?> Сохранение истории</span>
            <span><?= icon('clock') ?> Автоматический мониторинг</span>
        </div>
    </div>
</section>

<section class="stat-grid">
    <?php foreach ($stats as $stat): ?>
        <article class="card stat-card tone-<?= e($stat['tone']) ?>">
            <div class="stat-top">
                <span class="stat-icon"><?= icon($stat['icon']) ?></span>
                <span class="stat-label"><?= e($stat['label']) ?></span>
            </div>
            <div class="stat-value"><?= number_format((int) $stat['value'], 0, ',', ' ') ?></div>
            <div class="stat-hint"><?= e($stat['hint']) ?></div>
        </article>
    <?php endforeach; ?>
</section>

<?php $shortRadar = $short_radar ?? ['checked' => 0, 'verified' => 0, 'dns_candidates' => 0, 'active_scans' => 0]; ?>
<section class="card short-overview-card">
    <div class="short-overview-head">
        <div>
            <h3>Незанятые короткие домены</h3>
            <p class="muted">Отдельная база перебора 3–5 символьных имён (не смешивается с основным мониторингом).</p>
        </div>
        <a class="link" href="/available">Открыть радар <?= icon('arrow') ?></a>
    </div>
    <div class="short-overview-metrics">
        <div class="short-overview-metric">
            <span class="muted">Проверено комбинаций</span>
            <strong><?= number_format((int) $shortRadar['checked'], 0, ',', ' ') ?></strong>
        </div>
        <div class="short-overview-metric">
            <span class="muted">Подтверждено RDAP (свободны)</span>
            <strong class="text-success"><?= number_format((int) $shortRadar['verified'], 0, ',', ' ') ?></strong>
        </div>
        <div class="short-overview-metric">
            <span class="muted">Ожидают RDAP-проверки</span>
            <strong><?= number_format((int) $shortRadar['dns_candidates'], 0, ',', ' ') ?></strong>
        </div>
        <div class="short-overview-metric">
            <span class="muted">Активных сканов</span>
            <strong><?= (int) $shortRadar['active_scans'] ?></strong>
        </div>
    </div>
</section>

<div class="grid-2 grid-chart">
    <section class="card">
        <div class="card-head">
            <div>
                <h3>Проверки за 14 дней</h3>
                <p class="muted">Количество обращений к проверке доменов</p>
            </div>
            <span class="badge badge-muted"><?= number_format((int) ($totals['checks'] ?? 0), 0, ',', ' ') ?> всего</span>
        </div>
        <div class="chart-wrap">
            <canvas id="checksChart" height="220" data-labels="<?= json_attr($chartLabels) ?>" data-values="<?= json_attr($chartValues) ?>" aria-label="График проверок за 14 дней" role="img"></canvas>
            <noscript><p class="muted">Для графика требуется JavaScript.</p></noscript>
        </div>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h3>Доменные зоны</h3>
                <p class="muted">Распределение проверенных доменов</p>
            </div>
            <a class="link" href="/settings">Настроить <?= icon('arrow') ?></a>
        </div>
        <?php if ($byTld === []): ?>
            <div class="empty-state compact"><p>Проверок пока нет.</p></div>
        <?php else: ?>
            <div class="tld-list">
                <?php foreach ($byTld as $row): ?>
                    <div class="tld-row">
                        <div class="tld-row-top">
                            <span class="tld-name">.<?= e($row['tld']) ?></span>
                            <span class="muted"><?= (int) $row['total'] ?> <?= plural_ru((int) $row['total'], 'домен', 'домена', 'доменов') ?></span>
                        </div>
                        <div class="progress"><span style="width: <?= e((string) max(2, round(((int) $row['total'] / $maxTld) * 100))) ?>%"></span></div>
                        <div class="tld-row-meta">
                            <span class="text-success"><?= (int) $row['available'] ?> свободных</span>
                            <span class="text-warning"><?= (int) $row['expiring'] ?> истекают</span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<div class="grid-2">
    <section class="card">
        <div class="card-head">
            <div>
                <h3>Последние проверки</h3>
                <p class="muted">Свежие результаты из истории</p>
            </div>
            <a class="link" href="/history">Вся история <?= icon('arrow') ?></a>
        </div>
        <?php if (($recent_checks ?? []) === []): ?>
            <div class="empty-state compact">
                <p>Проверок ещё не было. Начните с проверки домена.</p>
                <a class="btn btn-primary btn-sm" href="/check">Проверить домен</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Домен</th><th>Статус</th><th>Источник</th><th>Когда</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent_checks as $check): ?>
                        <tr>
                            <td><a class="domain-link" href="/domain/<?= rawurlencode($check['domain']) ?>"><?= e($check['domain']) ?></a></td>
                            <td><?= status_badge($check['status']) ?></td>
                            <td><span class="source-pill"><?= e($check['source'] ?: '—') ?></span></td>
                            <td class="nowrap muted"><?= e(format_datetime($check['checked_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head">
            <div>
                <h3>Ближайшие даты окончания</h3>
                <p class="muted">Из уже проверенных доменов</p>
            </div>
            <a class="link" href="/expiring">Все сроки <?= icon('arrow') ?></a>
        </div>
        <?php if (($nearest ?? []) === []): ?>
            <div class="empty-state compact"><p>Нет доменов с известной датой окончания.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Домен</th><th>Окончание</th><th>Осталось</th><th>Статус</th></tr></thead>
                    <tbody>
                    <?php foreach ($nearest as $row): ?>
                        <?php $days = days_until($row['expiration_date']); ?>
                        <tr>
                            <td><a class="domain-link" href="/domain/<?= rawurlencode($row['domain']) ?>"><?= e($row['domain']) ?></a></td>
                            <td class="nowrap"><?= e(format_date($row['expiration_date'])) ?></td>
                            <td class="nowrap <?= $days !== null && $days <= 30 ? 'text-warning' : '' ?>"><?= e(human_days($days)) ?></td>
                            <td><?= status_badge($row['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="notice-card">
    <div class="notice-icon"><?= icon('database') ?></div>
    <div>
        <h3>О достоверности и охвате</h3>
        <p>Статус «Свободен» выставляется только при явном ответе RDAP (404) или WHOIS об отсутствии регистрации. При сбое источника отображается «Неизвестно» или «Ошибка», а не ложная доступность. Discovery подключает публичные списки доменов и проверяет их даты, но не является полным списком всех истекающих доменов интернета.</p>
    </div>
</section>
