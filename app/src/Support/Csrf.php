<?php
declare(strict_types=1);

namespace App\Support;

final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            Session::set('_csrf', $token);
        }
        return $token;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    public static function verify(): bool
    {
        $expected = Session::get('_csrf');
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        return is_string($provided) && $provided !== '' && hash_equals($expected, $provided);
    }

    public static function requireValid(): void
    {
        if (!self::verify()) {
            throw new HttpException(419, 'CSRF-токен недействителен. Обновите страницу и повторите действие.', 'csrf_error');
        }
    }
}
