<?php
declare(strict_types=1);

use App\Support\Csrf;
use App\Support\Env;
use App\Support\Settings;
use App\Support\Session;

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = '/'): string
{
    return $path === '' ? '/' : $path;
}

function asset(string $path): string
{
    $version = rawurlencode((string) Env::get('APP_VERSION', '1.0.0'));
    return '/assets/' . ltrim($path, '/') . '?v=' . $version;
}

function csrf_token(): string
{
    return Csrf::token();
}

function csrf_field(): string
{
    return Csrf::field();
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function client_ip(): string
{
    $candidate = $_SERVER['HTTP_X_REAL_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : '0.0.0.0';
}

function format_date(?string $value, string $fallback = 'Нет данных'): string
{
    if ($value === null || trim($value) === '') {
        return $fallback;
    }
    try {
        $dt = new DateTimeImmutable($value);
        return $dt->format('d.m.Y');
    } catch (Throwable) {
        return $fallback;
    }
}

function format_datetime(?string $value, string $fallback = 'Нет данных'): string
{
    if ($value === null || trim($value) === '') {
        return $fallback;
    }
    try {
        $dt = new DateTimeImmutable($value);
        return $dt->format('d.m.Y H:i');
    } catch (Throwable) {
        return $fallback;
    }
}

function days_until(?string $value): ?int
{
    if ($value === null || trim($value) === '') {
        return null;
    }
    try {
        $today = new DateTimeImmutable('today');
        $date = (new DateTimeImmutable($value))->setTime(0, 0, 0);
        return (int) $today->diff($date)->format('%r%a');
    } catch (Throwable) {
        return null;
    }
}

function human_days(?int $days): string
{
    if ($days === null) {
        return 'Нет данных';
    }
    if ($days === 0) {
        return 'сегодня';
    }
    if ($days === 1) {
        return 'завтра';
    }
    if ($days > 1) {
        return 'через ' . $days . ' ' . plural_ru($days, 'день', 'дня', 'дней');
    }
    $abs = abs($days);
    if ($abs === 1) {
        return 'вчера';
    }
    return $abs . ' ' . plural_ru($abs, 'день', 'дня', 'дней') . ' назад';
}

function plural_ru(int $number, string $one, string $few, string $many): string
{
    $n = abs($number) % 100;
    $n1 = $n % 10;
    if ($n > 10 && $n < 20) {
        return $many;
    }
    if ($n1 > 1 && $n1 < 5) {
        return $few;
    }
    if ($n1 === 1) {
        return $one;
    }
    return $many;
}

function status_label(?string $status): string
{
    return match ($status) {
        'available' => 'Свободен',
        'registered' => 'Занят',
        'expiring' => 'Истекает скоро',
        'expired' => 'Истёк',
        'unknown' => 'Неизвестно',
        'error' => 'Ошибка проверки',
        default => 'Неизвестно',
    };
}

function status_tone(?string $status): string
{
    return match ($status) {
        'available' => 'success',
        'registered' => 'primary',
        'expiring' => 'warning',
        'expired', 'error' => 'danger',
        default => 'muted',
    };
}

function status_badge(?string $status, ?string $extra = null): string
{
    $tone = status_tone($status);
    $label = status_label($status);
    $html = '<span class="badge badge-' . e($tone) . '"><span class="badge-dot"></span>' . e($label);
    if ($extra !== null && $extra !== '') {
        $html .= ' <span class="badge-extra">' . e($extra) . '</span>';
    }
    return $html . '</span>';
}

function source_label(?string $source): string
{
    return match ($source) {
        'rdap', 'RDAP' => 'RDAP',
        'whois', 'WHOIS' => 'WHOIS',
        'dns' => 'DNS',
        default => $source !== null && $source !== '' ? $source : 'Нет данных',
    };
}

function selected(mixed $value, mixed $expected): string
{
    return (string) $value === (string) $expected ? 'selected' : '';
}

function checked(mixed $value): string
{
    return $value ? 'checked' : '';
}

function json_attr(mixed $value): string
{
    return e(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}

function query_url(array $changes = [], ?array $base = null): string
{
    $params = $base ?? $_GET;
    foreach ($changes as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        } else {
            $params[$key] = $value;
        }
    }
    $query = http_build_query($params);
    return $query === '' ? '?' : '?' . $query;
}

function format_duration(?int $ms): string
{
    if ($ms === null) {
        return '—';
    }
    if ($ms < 1000) {
        return $ms . ' мс';
    }
    return number_format($ms / 1000, 1, ',', ' ') . ' с';
}

function truncate_text(?string $text, int $limit = 120): string
{
    $text = (string) $text;
    if (strlen($text) <= $limit) {
        return $text;
    }
    return substr($text, 0, max(0, $limit - 1)) . '…';
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' Б';
    }
    if ($bytes < 1024 * 1024) {
        return number_format($bytes / 1024, 1, ',', ' ') . ' КБ';
    }
    if ($bytes < 1024 * 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' МБ';
    }
    return number_format($bytes / (1024 * 1024 * 1024), 2, ',', ' ') . ' ГБ';
}

function is_api_request(): bool
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return str_starts_with($path, '/api/');
}

function flash_messages(): array
{
    return Session::flashes();
}

function setting(string $key, mixed $default = null): mixed
{
    return Settings::get($key, $default);
}

function env_value(string $key, ?string $default = null): ?string
{
    return Env::get($key, $default);
}

function icon(string $name, string $class = 'icon'): string
{
    $paths = [
        'overview' => '<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'star' => '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9L12 3Z"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V21h-4v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9A1.7 1.7 0 0 0 3.1 14H3v-4h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.5V3h4v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.5 1h.1v4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
        'shield' => '<path d="M12 3 5 6v5c0 4.4 2.9 8.4 7 10 4.1-1.6 7-5.6 7-10V6l-7-3Z"/><path d="m9 12 2 2 4-4"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-14.7-3L3 11"/><path d="M3 4v7h7"/><path d="M4 13a8 8 0 0 0 14.7 3L21 13"/><path d="M21 20v-7h-7"/>',
        'external' => '<path d="M14 4h6v6"/><path d="m20 4-9 9"/><path d="M20 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h5"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'alert' => '<path d="M12 3 2 21h20L12 3Z"/><path d="M12 9v5"/><path d="M12 17h.01"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'trash' => '<path d="M4 7h16"/><path d="M10 11v6M14 11v6"/><path d="M6 7l1 14h10l1-14"/><path d="M9 7V4h6v3"/>',
        'play' => '<path d="m8 5 11 7-11 7V5Z"/>',
        'pause' => '<path d="M8 5v14M16 5v14"/>',
        'x' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'arrow' => '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18 15 15 0 0 1 0-18Z"/>',
        'server' => '<rect x="3" y="4" width="18" height="6" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 7h.01M7 17h.01"/>',
        'activity' => '<path d="M3 12h4l2-7 4 14 2-7h6"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'lock' => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
    ];
    $body = $paths[$name] ?? $paths['overview'];
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}
