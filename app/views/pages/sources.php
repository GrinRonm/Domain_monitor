<?php
$sources = $sources ?? [];
$typeLabels = ['rdap' => 'RDAP', 'whois' => 'WHOIS', 'dataset' => 'Dataset', 'list' => 'List', 'custom' => 'Custom'];
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Data Sources</span>
        <h2>Источники данных</h2>
        <p class="muted">RDAP и WHOIS проверяют конкретный домен. Discovery-источники поставляют новых кандидатов из публичных списков.</p>
    </div>
    <?php if (\App\Support\Auth::check()): ?><a class="btn btn-primary btn-sm" href="/admin/sources"><?= icon('settings') ?> Управлять</a><?php endif; ?>
</section>

<section class="notice-card">
    <div class="notice-icon"><?= icon('database') ?></div>
    <div>
        <h3>Как это работает</h3>
        <p><strong>Domain Checker</strong> — точечная проверка домена через RDAP с fallback на WHOIS и DNS. <strong>Domain Discovery</strong> — загрузка кандидатов из публичных списков (Tranco, Majestic, собственный URL) и последующая проверка их дат. RDAP/WHOIS не умеют возвращать список всех доменов с истекающим сроком, поэтому это два независимых механизма.</p>
    </div>
</section>

<div class="source-grid">
    <?php foreach ($sources as $source): ?>
        <article class="card source-card">
            <div class="source-head">
                <span class="source-icon"><?= icon($source['is_discovery'] ? 'database' : ($source['type'] === 'rdap' ? 'globe' : 'server')) ?></span>
                <div>
                    <h3><?= e($source['name']) ?></h3>
                    <div class="source-meta">
                        <span class="badge badge-primary"><?= e($typeLabels[$source['type']] ?? $source['type']) ?></span>
                        <span class="badge badge-<?= (int) $source['enabled'] === 1 ? 'success' : 'muted' ?>"><span class="badge-dot"></span><?= (int) $source['enabled'] === 1 ? 'Включён' : 'Выключен' ?></span>
                        <?php if ((int) $source['is_discovery'] === 1): ?><span class="badge badge-warning">Discovery</span><?php endif; ?>
                    </div>
                </div>
            </div>
            <p class="source-description"><?= e($source['description'] ?: 'Описание не задано.') ?></p>
            <?php if ($source['url']): ?><div class="source-url mono"><?= e($source['url']) ?></div><?php endif; ?>
            <div class="source-stats">
                <div><span>Последний запуск</span><strong><?= e(format_datetime($source['last_run_at'])) ?></strong></div>
                <div><span>Успех</span><strong><?= e(format_datetime($source['last_success_at'])) ?></strong></div>
            </div>
            <?php if ($source['last_error']): ?>
                <div class="source-error"><?= icon('alert') ?><span><?= e(truncate_text($source['last_error'], 180)) ?></span></div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>

<?php if ($sources === []): ?>
    <section class="card empty-state"><div class="empty-icon"><?= icon('database') ?></div><h3>Источники не настроены</h3></section>
<?php endif; ?>
