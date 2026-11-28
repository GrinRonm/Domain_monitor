<?php
$settings = $settings ?? [];
$numericGroups = [
    'Интервалы мониторинга (дни/часы)' => [
        ['monitor_interval_gt90_days', 'Более 90 дней', 'дней', '0.1', '365'],
        ['monitor_interval_30_90_days', '30–90 дней', 'дней', '0.1', '365'],
        ['monitor_interval_7_30_days', '7–30 дней', 'дней', '0.1', '365'],
        ['monitor_interval_lt7_days', 'Менее 7 дней', 'дней', '0.02', '30'],
        ['monitor_interval_expired_days', 'Истёкшие домены', 'дней', '0.1', '365'],
        ['monitor_interval_unknown_hours', 'Неизвестный статус', 'часов', '0.5', '720'],
        ['monitor_interval_available_days', 'Свободные домены', 'дней', '0.1', '365'],
        ['expiry_warning_days', 'Порог «скоро истекает»', 'дней', '1', '365'],
    ],
    'Повторы и worker' => [
        ['check_retry_base_minutes', 'База задержки повтора', 'минут', '1', '1440'],
        ['check_retry_max_attempts', 'Максимум попыток', 'раз', '1', '20'],
        ['worker_poll_seconds', 'Опрос очереди', 'секунд', '5', '3600'],
        ['worker_batch_size', 'Размер пакета', 'доменов', '1', '50'],
    ],
    'Discovery и лимиты' => [
        ['discovery_default_limit', 'Лимит кандидатов по умолчанию', 'шт.', '1', '100000'],
        ['discovery_check_limit', 'Немедленных проверок', 'шт.', '0', '1000'],
        ['rate_limit_check_per_minute', 'Проверок в минуту', 'запросов', '1', '600'],
        ['rate_limit_api_per_minute', 'API-запросов в минуту', 'запросов', '1', '2000'],
        ['admin_login_attempts', 'Попыток входа', 'раз', '1', '100'],
        ['admin_login_window_minutes', 'Окно попыток входа', 'минут', '1', '1440'],
    ],
    'Таймауты адаптеров' => [
        ['rdap_timeout_seconds', 'RDAP', 'секунд', '1', '60'],
        ['whois_timeout_seconds', 'WHOIS', 'секунд', '1', '60'],
        ['dns_timeout_seconds', 'DNS', 'секунд', '1', '30'],
    ],
];
?>
<?= \App\Support\View::partial('admin/tabs') ?>
<section class="page-head-row">
    <div>
        <span class="eyebrow"><span class="live-dot"></span> Runtime Settings</span>
        <h2>Настройки системы</h2>
        <p class="muted">Изменения вступают в силу для новых проверок и следующего цикла worker.</p>
    </div>
    <span class="badge badge-muted">SQLite settings</span>
</section>

<form method="post" action="/admin/settings/save" class="settings-form">
    <?= csrf_field() ?>
    <section class="card">
        <div class="card-head"><div><h3>Режим мониторинга</h3><p class="muted">Глобальные переключатели фонового обработчика</p></div></div>
        <div class="check-row">
            <label class="check-field"><input type="checkbox" name="monitor_enabled" value="1" <?= checked(($settings['monitor_enabled'] ?? '1') === '1') ?>><span>Мониторинг включён</span></label>
            <label class="check-field"><input type="checkbox" name="monitor_paused" value="1" <?= checked(($settings['monitor_paused'] ?? '0') === '1') ?>><span>Пауза (не выполнять плановые проверки)</span></label>
        </div>
    </section>

    <?php foreach ($numericGroups as $group => $fields): ?>
        <section class="card">
            <div class="card-head"><div><h3><?= e($group) ?></h3></div></div>
            <div class="settings-grid">
                <?php foreach ($fields as [$key, $label, $unit, $min, $max]): ?>
                    <label class="field">
                        <span><?= e($label) ?> <small class="muted">(<?= e($unit) ?>)</small></span>
                        <input type="number" name="<?= e($key) ?>" value="<?= e($settings[$key] ?? '') ?>" min="<?= e($min) ?>" max="<?= e($max) ?>" step="0.01" required>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <div class="sticky-actions">
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> Сохранить настройки</button>
        <span class="muted">Интервалы можно задавать дробными (0.25 дня = 6 часов).</span>
    </div>
</form>
