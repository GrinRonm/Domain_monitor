<?php
$items = $items ?? [];
$counts = $counts ?? [];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Task Queue</span>
        <h2>Очередь проверок</h2>
        <p class="muted">Ручные и повторные проверки, которые обрабатывает Python-worker.</p>
    </div>
    <div class="head-actions">
        <span class="badge badge-warning"><?= (int) ($counts['pending'] ?? 0) ?> в ожидании</span>
        <span class="badge badge-danger"><?= (int) ($counts['failed'] ?? 0) ?> ошибок</span>
    </div>
</section>

<section class="card">
    <div class="card-head"><div><h3>Поставить проверку в очередь</h3><p class="muted">Worker выполнит её в ближайшем цикле</p></div></div>
    <form method="post" action="/admin/queue/check" class="inline-form">
        <?= csrf_field() ?>
        <label class="field grow"><span>Домен</span><div class="input-icon"><?= icon('globe') ?><input type="text" name="domain" placeholder="example.com" required maxlength="253"></div></label>
        <button class="btn btn-primary" type="submit"><?= icon('play') ?> Проверить</button>
    </form>
</section>

<section class="card">
    <div class="card-head"><div><h3>Задачи</h3><p class="muted">Последние 300 записей</p></div></div>
    <?php if ($items === []): ?>
        <div class="empty-state compact"><p>Очередь пуста.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table data-table-wide">
                <thead><tr><th>#</th><th>Домен</th><th>Причина</th><th>Статус</th><th>Попытки</th><th>Доступна с</th><th>Обновлена</th><th>Ошибка</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td>#<?= (int) $item['id'] ?></td>
                        <td><a class="domain-link" href="/domain/<?= rawurlencode($item['domain']) ?>"><?= e($item['domain']) ?></a></td>
                        <td><span class="source-pill"><?= e($item['reason']) ?></span></td>
                        <td><span class="badge badge-<?= $item['status'] === 'done' ? 'success' : (in_array($item['status'], ['failed', 'cancelled'], true) ? 'danger' : ($item['status'] === 'running' ? 'warning' : 'muted')) ?>"><span class="badge-dot"></span><?= e($item['status']) ?></span></td>
                        <td><?= (int) $item['attempts'] ?></td>
                        <td class="muted nowrap"><?= e(format_datetime($item['available_at'])) ?></td>
                        <td class="muted nowrap"><?= e(format_datetime($item['updated_at'])) ?></td>
                        <td class="error-cell"><?= $item['last_error'] ? '<span title="' . e($item['last_error']) . '">' . e(truncate_text($item['last_error'], 60)) . '</span>' : '<span class="muted">—</span>' ?></td>
                        <td class="row-actions">
                            <?php if (in_array($item['status'], ['failed', 'done', 'cancelled'], true)): ?>
                                <form method="post" action="/admin/queue/retry"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>"><button class="btn btn-ghost btn-xs" type="submit">Повторить</button></form>
                            <?php endif; ?>
                            <?php if (in_array($item['status'], ['pending', 'running'], true)): ?>
                                <form method="post" action="/admin/queue/cancel"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>"><button class="icon-btn danger" type="submit" aria-label="Отменить"><?= icon('x') ?></button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
