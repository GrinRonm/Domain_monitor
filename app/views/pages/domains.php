<?php
$items = $items ?? [];
?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Watchlist</span>
        <h2>Мои домены</h2>
        <p class="muted">Избранные домены для быстрого доступа и контроля сроков. Добавление выполняет реальную проверку.</p>
    </div>
    <span class="badge badge-muted"><?= count($items) ?> <?= plural_ru(count($items), 'домен', 'домена', 'доменов') ?></span>
</section>

<section class="card">
    <div class="card-head">
        <div><h3>Добавить домен</h3><p class="muted">Если домен ещё не проверялся, сервис выполнит проверку RDAP/WHOIS.</p></div>
    </div>
    <form method="post" action="/watchlist/add" class="inline-form">
        <?= csrf_field() ?>
        <label class="field grow">
            <span>Доменное имя</span>
            <div class="input-icon"><?= icon('globe') ?><input type="text" name="domain" placeholder="example.com" required maxlength="253" spellcheck="false"></div>
        </label>
        <label class="field grow">
            <span>Заметка (необязательно)</span>
            <input type="text" name="note" maxlength="500" placeholder="Например: клиентский домен">
        </label>
        <button class="btn btn-primary" type="submit"><?= icon('plus') ?> Добавить</button>
    </form>
</section>

<?php if ($items === []): ?>
    <section class="card empty-state">
        <div class="empty-icon"><?= icon('star') ?></div>
        <h3>В избранном пока пусто</h3>
        <p>Проверьте домен и нажмите «В избранное» на странице результата.</p>
        <a class="btn btn-primary btn-sm" href="/check">Проверить домен</a>
    </section>
<?php else: ?>
    <div class="watch-grid">
        <?php foreach ($items as $item): ?>
            <?php $days = $item['days_until_expiry']; ?>
            <article class="card watch-card tone-<?= e(status_tone($item['status'])) ?>">
                <div class="watch-head">
                    <div>
                        <a class="domain-link domain-link-lg" href="/domain/<?= rawurlencode($item['domain']) ?>"><?= e($item['domain']) ?></a>
                        <div class="watch-meta">
                            <?= status_badge($item['status']) ?>
                            <span class="tld-chip">.<?= e($item['tld']) ?></span>
                        </div>
                    </div>
                    <form method="post" action="/watchlist/remove" data-confirm="Удалить домен из избранного?">
                        <?= csrf_field() ?><input type="hidden" name="domain" value="<?= e($item['domain']) ?>">
                        <button class="icon-btn danger" type="submit" aria-label="Удалить из избранного"><?= icon('trash') ?></button>
                    </form>
                </div>
                <div class="watch-details">
                    <div><span>Окончание</span><strong><?= e(format_date($item['expiration_date'])) ?></strong></div>
                    <div><span>Осталось</span><strong class="<?= $days !== null && $days <= 30 ? 'text-warning' : '' ?>"><?= e(human_days($days)) ?></strong></div>
                    <div><span>Регистратор</span><strong><?= e($item['registrar_name'] ?: 'Нет данных') ?></strong></div>
                    <div><span>Проверен</span><strong><?= e(format_datetime($item['last_checked_at'])) ?></strong></div>
                </div>
                <?php if ($item['watchlist_note']): ?><p class="watch-note"><?= e($item['watchlist_note']) ?></p><?php endif; ?>
                <div class="watch-actions">
                    <a class="btn btn-ghost btn-sm" href="/domain/<?= rawurlencode($item['domain']) ?>">Открыть <?= icon('arrow') ?></a>
                    <button class="btn btn-ghost btn-sm refresh-domain" type="button" data-domain="<?= e($item['domain']) ?>"><?= icon('refresh') ?> Обновить</button>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
