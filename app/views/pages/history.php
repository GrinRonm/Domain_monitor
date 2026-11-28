<?php
$result = $result ?? ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'per_page' => 50];
$error = $error ?? null;
$filters = $_GET;
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Audit Log</span>
        <h2>История проверок</h2>
        <p class="muted">Каждая проверка сохраняется в SQLite: источник, статус, длительность и ошибка.</p>
    </div>
    <span class="badge badge-muted"><?= number_format((int) $result['total'], 0, ',', ' ') ?> записей</span>
</section>

<?php if ($error): ?><div class="alert alert-error"><?= icon('alert') ?><span><?= e($error) ?></span></div><?php endif; ?>

<section class="card filter-card">
    <form method="get" action="/history" class="filter-grid">
        <label class="field">
            <span>Домен</span>
            <div class="input-icon"><?= icon('search') ?><input type="text" name="q" value="<?= e($filters['q'] ?? '') ?>" placeholder="example.com"></div>
        </label>
        <label class="field">
            <span>Зона</span>
            <select name="tld">
                <option value="">Все зоны</option>
                <?php foreach ($tlds ?? [] as $row): ?><option value="<?= e($row['tld']) ?>" <?= selected($filters['tld'] ?? '', $row['tld']) ?>>.<?= e($row['tld']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Статус результата</span>
            <select name="status">
                <option value="">Любой</option>
                <?php foreach (['available', 'registered', 'expiring', 'expired', 'unknown', 'error'] as $status): ?>
                    <option value="<?= e($status) ?>" <?= selected($filters['status'] ?? '', $status) ?>><?= e(status_label($status)) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Источник</span>
            <select name="source">
                <option value="">Все источники</option>
                <?php foreach ($sources ?? [] as $row): ?><option value="<?= e($row['source']) ?>" <?= selected($filters['source'] ?? '', $row['source']) ?>><?= e($row['source']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Успех</span>
            <select name="success">
                <option value="">Все</option>
                <option value="1" <?= selected($filters['success'] ?? '', '1') ?>>Успешные</option>
                <option value="0" <?= selected($filters['success'] ?? '', '0') ?>>С ошибкой</option>
            </select>
        </label>
        <label class="field">
            <span>С даты</span>
            <input type="date" name="date_from" value="<?= e($filters['date_from'] ?? '') ?>">
        </label>
        <label class="field">
            <span>По дату</span>
            <input type="date" name="date_to" value="<?= e($filters['date_to'] ?? '') ?>">
        </label>
        <div class="filter-actions">
            <button class="btn btn-primary btn-sm" type="submit"><?= icon('search') ?> Применить</button>
            <a class="btn btn-ghost btn-sm" href="/history">Сбросить</a>
        </div>
    </form>
</section>

<section class="card">
    <?php if ($result['items'] === []): ?>
        <div class="empty-state">
            <div class="empty-icon"><?= icon('history') ?></div>
            <h3>Записей нет</h3>
            <p>Измените фильтры или выполните первую проверку.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table data-table-wide">
                <thead>
                <tr><th>Домен</th><th>Статус</th><th>Источник</th><th>Успех</th><th>Длительность</th><th>Регистрация</th><th>Окончание</th><th>Проверен</th><th>Ошибка</th></tr>
                </thead>
                <tbody>
                <?php foreach ($result['items'] as $row): ?>
                    <tr>
                        <td><a class="domain-link" href="/domain/<?= rawurlencode($row['domain']) ?>"><?= e($row['domain']) ?></a></td>
                        <td><?= status_badge($row['status']) ?></td>
                        <td><span class="source-pill"><?= e($row['source'] ?: '—') ?></span></td>
                        <td><?= (int) $row['success'] === 1 ? '<span class="badge badge-success"><span class="badge-dot"></span>OK</span>' : '<span class="badge badge-danger"><span class="badge-dot"></span>Ошибка</span>' ?></td>
                        <td class="nowrap muted"><?= e(format_duration($row['duration_ms'] !== null ? (int) $row['duration_ms'] : null)) ?></td>
                        <td class="nowrap muted"><?= e(format_date($row['registration_date'])) ?></td>
                        <td class="nowrap"><?= e(format_date($row['expiration_date'])) ?></td>
                        <td class="nowrap muted"><?= e(format_datetime($row['checked_at'])) ?></td>
                        <td class="error-cell"><?= $row['error'] ? '<span title="' . e($row['error']) . '">' . e(truncate_text($row['error'], 70)) . '</span>' : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ((int) $result['pages'] > 1): ?>
            <nav class="pagination">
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
