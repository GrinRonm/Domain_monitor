<?php
$checkErrors = $checkErrors ?? [];
$domainErrors = $domainErrors ?? [];
$jobErrors = $jobErrors ?? [];
$sourceErrors = $sourceErrors ?? [];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Incident Log</span>
        <h2>Ошибки и сбои</h2>
        <p class="muted">Технические ошибки не превращаются в ложный статус «Свободен».</p>
    </div>
</section>

<section class="card">
    <div class="card-head"><div><h3>Ошибки проверок</h3><p class="muted">Последние 100 неуспешных обращений</p></div></div>
    <?php if ($checkErrors === []): ?>
        <div class="empty-state compact"><p>Ошибок проверок нет.</p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table data-table-wide"><thead><tr><th>Домен</th><th>Источник</th><th>Ошибка</th><th>Когда</th></tr></thead><tbody>
        <?php foreach ($checkErrors as $err): ?>
            <tr><td><a class="domain-link" href="/domain/<?= rawurlencode($err['domain']) ?>"><?= e($err['domain']) ?></a></td><td><span class="source-pill"><?= e($err['source'] ?: '—') ?></span></td><td class="error-cell"><?= e(truncate_text($err['error'], 180)) ?></td><td class="muted nowrap"><?= e(format_datetime($err['checked_at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-head"><div><h3>Домены с последней ошибкой</h3><p class="muted">Ошибка сохранена в карточке домена</p></div></div>
    <?php if ($domainErrors === []): ?>
        <div class="empty-state compact"><p>Нет доменов с ошибками.</p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="data-table data-table-wide"><thead><tr><th>Домен</th><th>Зона</th><th>Статус</th><th>Сбоев подряд</th><th>Ошибка</th><th>Последняя проверка</th></tr></thead><tbody>
        <?php foreach ($domainErrors as $err): ?>
            <tr><td><a class="domain-link" href="/domain/<?= rawurlencode($err['domain']) ?>"><?= e($err['domain']) ?></a></td><td><span class="tld-chip">.<?= e($err['tld']) ?></span></td><td><?= status_badge($err['status']) ?></td><td><?= (int) $err['consecutive_failures'] ?></td><td class="error-cell"><?= e(truncate_text($err['last_error'], 160)) ?></td><td class="muted nowrap"><?= e(format_datetime($err['last_checked_at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><div><h3>Ошибки Discovery</h3></div></div>
        <?php if ($jobErrors === []): ?><div class="empty-state compact"><p>Ошибок нет.</p></div><?php else: ?>
            <div class="change-list"><?php foreach ($jobErrors as $err): ?><div class="change-row"><span class="badge badge-danger">Job #<?= (int) $err['id'] ?></span><div><div><?= e($err['source_name'] ?: '—') ?></div><div class="muted small"><?= e(truncate_text($err['error'], 160)) ?> · <?= e(format_datetime($err['created_at'])) ?></div></div></div><?php endforeach; ?></div>
        <?php endif; ?>
    </section>
    <section class="card">
        <div class="card-head"><div><h3>Ошибки источников</h3></div></div>
        <?php if ($sourceErrors === []): ?><div class="empty-state compact"><p>Ошибок нет.</p></div><?php else: ?>
            <div class="change-list"><?php foreach ($sourceErrors as $err): ?><div class="change-row"><span class="badge badge-danger"><?= e($err['type']) ?></span><div><div><strong><?= e($err['name']) ?></strong></div><div class="muted small"><?= e(truncate_text($err['last_error'], 160)) ?> · <?= e(format_datetime($err['last_run_at'])) ?></div></div></div><?php endforeach; ?></div>
        <?php endif; ?>
    </section>
</div>
