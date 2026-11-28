<?php
$items = $items ?? [];
$edit = $edit ?? null;
$isEdit = is_array($edit);
$types = ['rdap' => 'RDAP', 'whois' => 'WHOIS', 'dataset' => 'Dataset', 'list' => 'List', 'custom' => 'Custom'];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Data Pipeline</span>
        <h2>Источники данных</h2>
        <p class="muted">RDAP/WHOIS-адаптеры и Discovery-источники. Новый источник подключается настройкой, без правки кода.</p>
    </div>
    <a class="btn btn-ghost btn-sm" href="/admin/discovery"><?= icon('play') ?> Запустить Discovery</a>
</section>

<div class="grid-2 admin-grid">
    <section class="card">
        <div class="card-head"><div><h3><?= $isEdit ? 'Редактировать источник' : 'Добавить источник' ?></h3><p class="muted">URL обязателен для dataset/list</p></div></div>
        <form method="post" action="/admin/sources/save" class="form-stack">
            <?= csrf_field() ?>
            <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
            <label class="field"><span>Название</span><input type="text" name="name" value="<?= e($isEdit ? $edit['name'] : '') ?>" required maxlength="120"></label>
            <label class="field"><span>Тип</span>
                <select name="type">
                    <?php foreach ($types as $value => $label): ?><option value="<?= e($value) ?>" <?= selected($isEdit ? $edit['type'] : 'dataset', $value) ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="field"><span>URL</span><input type="url" name="url" value="<?= e($isEdit ? ($edit['url'] ?? '') : '') ?>" placeholder="https://example.com/list.csv"></label>
            <label class="field"><span>Описание</span><textarea name="description" rows="3"><?= e($isEdit ? ($edit['description'] ?? '') : '') ?></textarea></label>
            <label class="field"><span>Config (JSON)</span><textarea name="config" rows="4" class="mono"><?= e($isEdit ? ($edit['config'] ?? '') : '{"format":"plain","domain_column":0,"limit":1000,"check_limit":20}') ?></textarea></label>
            <div class="check-row">
                <label class="check-field"><input type="checkbox" name="enabled" value="1" <?= checked($isEdit ? (int) $edit['enabled'] === 1 : true) ?>><span>Включён</span></label>
                <label class="check-field"><input type="checkbox" name="is_discovery" value="1" <?= checked($isEdit ? (int) $edit['is_discovery'] === 1 : true) ?>><span>Discovery-источник</span></label>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= icon('check') ?> Сохранить</button>
                <?php if ($isEdit): ?><a class="btn btn-ghost" href="/admin/sources">Отмена</a><?php endif; ?>
            </div>
        </form>
        <div class="hint-box"><strong>Форматы:</strong> <span class="mono">tranco_zip</span> — ZIP с rank,domain; <span class="mono">csv</span> — CSV с <span class="mono">domain_column</span>; <span class="mono">plain</span> — один домен в строке. Discovery загружает только кандидатов, затем worker проверяет их сроки.</div>
    </section>

    <section class="card">
        <div class="card-head"><div><h3>Настроенные источники</h3><p class="muted">Статус и последние запуски</p></div></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Источник</th><th>Тип</th><th>Статус</th><th>Последний запуск</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><strong><?= e($item['name']) ?></strong><div class="muted small"><?= e($item['url'] ?: '—') ?></div></td>
                        <td><span class="source-pill"><?= e($types[$item['type']] ?? $item['type']) ?></span><?php if ((int) $item['is_discovery'] === 1): ?><div class="badge badge-warning mt-4">Discovery</div><?php endif; ?></td>
                        <td><?= (int) $item['enabled'] === 1 ? '<span class="badge badge-success"><span class="badge-dot"></span>Вкл.</span>' : '<span class="badge badge-muted"><span class="badge-dot"></span>Выкл.</span>' ?></td>
                        <td class="muted small"><?= e(format_datetime($item['last_run_at'])) ?><?php if ($item['last_error']): ?><div class="text-danger"><?= e(truncate_text($item['last_error'], 60)) ?></div><?php endif; ?></td>
                        <td class="row-actions">
                            <a class="icon-btn" href="/admin/sources?edit=<?= (int) $item['id'] ?>" aria-label="Редактировать"><?= icon('settings') ?></a>
                            <form method="post" action="/admin/sources/toggle"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $item['id'] ?>"><button class="icon-btn" type="submit" aria-label="Переключить"><?= icon('refresh') ?></button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
