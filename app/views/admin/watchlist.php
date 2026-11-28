<?php
$items = $items ?? [];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Watchlist</span>
        <h2>Отслеживаемые домены</h2>
        <p class="muted">Список избранного и управление мониторингом.</p>
    </div>
    <span class="badge badge-muted"><?= count($items) ?> доменов</span>
</section>

<section class="card">
    <div class="card-head"><div><h3>Добавить в watchlist</h3><p class="muted">Если домена нет в базе, будет выполнена проверка</p></div></div>
    <form method="post" action="/admin/watchlist/add" class="inline-form">
        <?= csrf_field() ?>
        <label class="field grow"><span>Домен</span><div class="input-icon"><?= icon('globe') ?><input type="text" name="domain" placeholder="example.com" required maxlength="253"></div></label>
        <label class="field grow"><span>Заметка</span><input type="text" name="note" maxlength="500" placeholder="Необязательно"></label>
        <button class="btn btn-primary" type="submit"><?= icon('plus') ?> Добавить</button>
    </form>
</section>

<section class="card">
    <div class="card-head"><div><h3>Список</h3><p class="muted">Watchlist — отдельно от мониторинга; все проверенные домены уже стоят в расписании.</p></div></div>
    <?php if ($items === []): ?>
        <div class="empty-state compact"><p>Watchlist пуст.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table data-table-wide">
                <thead><tr><th>Домен</th><th>Статус</th><th>Окончание</th><th>Осталось</th><th>Регистратор</th><th>Заметка</th><th>Добавлен</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><a class="domain-link" href="/domain/<?= rawurlencode($item['domain']) ?>"><?= e($item['domain']) ?></a></td>
                        <td><?= status_badge($item['status']) ?></td>
                        <td class="nowrap"><?= e(format_date($item['expiration_date'])) ?></td>
                        <td><?= e(human_days($item['days_until_expiry'])) ?></td>
                        <td><?= e($item['registrar_name'] ?: 'Нет данных') ?></td>
                        <td class="muted"><?= e($item['watchlist_note'] ?: '—') ?></td>
                        <td class="muted nowrap"><?= e(format_datetime($item['watchlisted_at'])) ?></td>
                        <td class="row-actions">
                            <form method="post" action="/admin/watchlist/remove" data-confirm="Удалить из watchlist?"><?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($item['domain']) ?>"><button class="icon-btn danger" type="submit" aria-label="Удалить"><?= icon('trash') ?></button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
