<?php
$items = $items ?? [];
$edit = $edit ?? null;
$isEdit = is_array($edit);
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Registry Adapters</span>
        <h2>Доменные зоны</h2>
        <p class="muted">Новые зоны подключаются без изменения кода: достаточно указать RDAP URL и/или WHOIS-сервер.</p>
    </div>
    <span class="badge badge-muted"><?= count($items) ?> зон</span>
</section>

<div class="grid-2 admin-grid">
    <section class="card">
        <div class="card-head"><div><h3><?= $isEdit ? 'Редактировать зону' : 'Добавить зону' ?></h3><p class="muted">Пустой RDAP/WHOIS означает отсутствие адаптера</p></div></div>
        <form method="post" action="/admin/tlds/save" class="form-stack">
            <?= csrf_field() ?>
            <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
            <label class="field"><span>Доменная зона</span><input type="text" name="tld" value="<?= e($isEdit ? $edit['tld'] : '') ?>" placeholder="io" required maxlength="253"></label>
            <label class="field"><span>RDAP URL</span><input type="url" name="rdap_url" value="<?= e($isEdit ? ($edit['rdap_url'] ?? '') : '') ?>" placeholder="https://rdap.example/"></label>
            <label class="field"><span>WHOIS-сервер</span><input type="text" name="whois_server" value="<?= e($isEdit ? ($edit['whois_server'] ?? '') : '') ?>" placeholder="whois.example"></label>
            <label class="check-field"><input type="checkbox" name="enabled" value="1" <?= checked($isEdit ? (int) $edit['enabled'] === 1 : true) ?>><span>Зона включена</span></label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= icon('check') ?> Сохранить</button>
                <?php if ($isEdit): ?><a class="btn btn-ghost" href="/admin/tlds">Отмена</a><?php endif; ?>
            </div>
        </form>
        <div class="hint-box">
            <strong>Подсказка.</strong> Для .ru публичный RDAP может отсутствовать — используется WHOIS <span class="mono">whois.tcinet.ru</span>. Для .dev RDAP Google: <span class="mono">https://pubapi.registry.google/rdap/</span>.
        </div>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Список зон</h3><p class="muted">RDAP/WHOIS и количество доменов</p></div></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Зона</th><th>Адаптеры</th><th>Домены</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><span class="tld-chip">.<?= e($item['tld']) ?></span></td>
                        <td class="small">
                            <div><?= $item['rdap_url'] ? 'RDAP' : '<span class="muted">RDAP: нет</span>' ?></div>
                            <div><?= $item['whois_server'] ? 'WHOIS' : '<span class="muted">WHOIS: нет</span>' ?></div>
                        </td>
                        <td><?= (int) $item['domains_count'] ?></td>
                        <td><?= (int) $item['enabled'] === 1 ? '<span class="badge badge-success"><span class="badge-dot"></span>Вкл.</span>' : '<span class="badge badge-muted"><span class="badge-dot"></span>Выкл.</span>' ?></td>
                        <td class="row-actions">
                            <a class="icon-btn" href="/admin/tlds?edit=<?= (int) $item['id'] ?>" aria-label="Редактировать"><?= icon('settings') ?></a>
                            <form method="post" action="/admin/tlds/toggle"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>"><button class="icon-btn" type="submit" aria-label="Переключить"><?= icon('refresh') ?></button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
