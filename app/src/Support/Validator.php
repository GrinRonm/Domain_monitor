<?php
declare(strict_types=1);

namespace App\Support;

final class Validator
{
    public static function domain(string $input): array
    {
        $value = trim($input);
        if ($value === '') {
            throw HttpException::validation('Введите доменное имя.');
        }

        // Accept a pasted URL, but only keep its host.
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $host = parse_url($value, PHP_URL_HOST);
            $value = is_string($host) ? $host : '';
        } else {
            $value = preg_split('~[/?#]~', $value, 2)[0] ?? $value;
        }

        $value = strtolower(rtrim(trim($value), '.'));
        if ($value === '') {
            throw HttpException::validation('Некорректное доменное имя.');
        }
        if (filter_var($value, FILTER_VALIDATE_IP)) {
            throw HttpException::validation('IP-адреса не поддерживаются. Укажите доменное имя.');
        }
        if (strlen($value) > 253) {
            throw HttpException::validation('Доменное имя слишком длинное.');
        }

        $tlds = DB::fetchAll('SELECT tld FROM tlds WHERE enabled = 1');
        $tldList = array_map(static fn (array $row): string => strtolower((string) $row['tld']), $tlds);
        usort($tldList, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $matchedTld = null;
        foreach ($tldList as $tld) {
            if (str_ends_with($value, '.' . $tld)) {
                $matchedTld = $tld;
                break;
            }
        }
        if ($matchedTld === null) {
            throw HttpException::validation(
                'Доменная зона не поддерживается. Доступные зоны: ' . implode(', ', array_map(
                    static fn (string $tld): string => '.' . $tld,
                    $tldList
                )) . '.'
            );
        }

        $prefix = substr($value, 0, -strlen($matchedTld) - 1);
        if ($prefix === '' || str_contains($prefix, '.')) {
            throw HttpException::validation(
                'Укажите домен второго уровня без поддомена, например example.com.'
            );
        }
        if (!preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $prefix)) {
            throw HttpException::validation(
                'Доменное имя содержит недопустимые символы. Поддерживаются латинские буквы, цифры и дефис (IDN — в punycode).'
            );
        }
        if (!preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $matchedTld)) {
            throw HttpException::validation('Некорректная доменная зона.');
        }

        return ['domain' => $value, 'tld' => $matchedTld];
    }

    public static function tld(string $input): string
    {
        $tld = strtolower(ltrim(trim($input), '.'));
        if (!preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/', $tld)) {
            throw HttpException::validation('Некорректная доменная зона.');
        }
        return $tld;
    }

    public static function hostname(string $input, string $label = 'Хост'): string
    {
        $host = strtolower(trim($input));
        if (strlen($host) > 253 || !preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $host)) {
            throw HttpException::validation($label . ' имеет некорректный формат.');
        }
        if (in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.local')) {
            throw HttpException::validation($label . ' не может указывать на локальный хост.');
        }
        return $host;
    }

    public static function publicUrl(string $input, string $label = 'URL'): string
    {
        $url = trim($input);
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw HttpException::validation($label . ' имеет некорректный формат.');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw HttpException::validation($label . ' должен использовать http или https.');
        }
        $host = strtolower((string) $parts['host']);
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($public === false) {
                throw HttpException::validation($label . ' не может указывать на частный или служебный IP-адрес.');
            }
        } elseif (in_array($host, ['localhost', 'localhost.localdomain'], true) || str_ends_with($host, '.local')) {
            throw HttpException::validation($label . ' не может указывать на локальный хост.');
        }
        return $url;
    }

    public static function jsonObject(?string $input, string $label = 'JSON'): ?string
    {
        $value = trim((string) $input);
        if ($value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw HttpException::validation($label . ' должен быть JSON-объектом.');
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function intInRange(mixed $value, int $min, int $max, string $label): int
    {
        if (!is_numeric($value)) {
            throw HttpException::validation($label . ' должен быть числом.');
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw HttpException::validation(sprintf('%s должен быть от %d до %d.', $label, $min, $max));
        }
        return $int;
    }

    public static function floatInRange(mixed $value, float $min, float $max, string $label): float
    {
        if (!is_numeric($value)) {
            throw HttpException::validation($label . ' должен быть числом.');
        }
        $number = (float) $value;
        if ($number < $min || $number > $max) {
            throw HttpException::validation(sprintf('%s должен быть от %s до %s.', $label, $min, $max));
        }
        return $number;
    }

    public static function date(?string $value, string $label): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            throw HttpException::validation($label . ' имеет некорректную дату. Используйте YYYY-MM-DD.');
        }
        return $value;
    }
}
