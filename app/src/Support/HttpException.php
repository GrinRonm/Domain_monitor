<?php
declare(strict_types=1);

namespace App\Support;

class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'error',
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, string $code = 'bad_request'): self
    {
        return new self(400, $message, $code);
    }

    public static function notFound(string $message = 'Не найдено', string $code = 'not_found'): self
    {
        return new self(404, $message, $code);
    }

    public static function validation(string $message, array $details = []): self
    {
        return new self(422, $message, 'validation_error', $details);
    }

    public static function forbidden(string $message = 'Доступ запрещён'): self
    {
        return new self(403, $message, 'forbidden');
    }

    public static function unauthorized(string $message = 'Требуется авторизация'): self
    {
        return new self(401, $message, 'unauthorized');
    }

    public static function tooMany(string $message = 'Слишком много запросов', int $retryAfter = 60): self
    {
        return new self(429, $message, 'rate_limited', ['retry_after' => $retryAfter]);
    }

    public static function server(string $message = 'Внутренняя ошибка сервера'): self
    {
        return new self(500, $message, 'internal_error');
    }
}
