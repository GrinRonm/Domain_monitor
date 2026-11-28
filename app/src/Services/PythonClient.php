<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Env;
use App\Support\HttpException;
use App\Support\Logger;

final class PythonClient
{
    private string $baseUrl;
    private string $token;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) Env::get('PYTHON_API_URL', 'http://python-api:8000'), '/');
        $this->token = (string) Env::get('INTERNAL_API_TOKEN', '');
        $this->timeout = Env::int('PYTHON_API_TIMEOUT', 60);
    }

    public function check(string $domain): array
    {
        $response = $this->request('POST', '/v1/check', ['domain' => $domain, 'persist' => true], $this->timeout);
        if (!isset($response['data']) || !is_array($response['data'])) {
            throw HttpException::server('Сервис проверки вернул некорректный ответ.');
        }
        return $response['data'];
    }

    public function health(): array
    {
        try {
            return $this->request('GET', '/health', null, 5);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function request(string $method, string $path, ?array $payload, int $timeout): array
    {
        if ($this->token === '') {
            throw HttpException::server('Не задан INTERNAL_API_TOKEN для связи с сервисом проверки.');
        }

        $headers = [
            'Accept: application/json',
            'X-Internal-Token: ' . $this->token,
            'User-Agent: DomainMonitor-PHP/1.0',
        ];
        $content = null;
        if ($payload !== null) {
            $content = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $content ?? '',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($this->baseUrl . $path, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $status = (int) $m[1];
            }
        }

        if ($body === false) {
            Logger::error('Python API request failed', ['path' => $path, 'method' => $method]);
            throw new HttpException(503, 'Сервис проверки временно недоступен. Попробуйте позже.', 'checker_unavailable');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            Logger::error('Python API returned invalid JSON', ['path' => $path, 'status' => $status, 'body' => substr($body, 0, 300)]);
            throw new HttpException(502, 'Сервис проверки вернул некорректный ответ.', 'checker_bad_response');
        }

        if ($status >= 400 || ($decoded['ok'] ?? true) === false) {
            $message = $decoded['error']['message'] ?? $decoded['detail'] ?? 'Ошибка сервиса проверки.';
            if (is_array($message)) {
                $message = 'Некорректные данные запроса.';
            }
            $code = (string) ($decoded['error']['code'] ?? 'checker_error');
            if ($status === 422) {
                throw HttpException::validation((string) $message);
            }
            if ($status === 429) {
                throw HttpException::tooMany((string) $message, (int) ($decoded['error']['retry_after'] ?? 60));
            }
            if ($status === 404) {
                throw HttpException::notFound((string) $message);
            }
            throw new HttpException(503, (string) $message, $code);
        }

        return $decoded;
    }
}
