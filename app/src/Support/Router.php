<?php
declare(strict_types=1);

namespace App\Support;

final class Router
{
    private array $routes = [];

    public function get(string $pattern, callable|array $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable|array $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function delete(string $pattern, callable|array $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable|array $handler): void
    {
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static fn (array $m): string => '(?P<' . $m[1] . '>[^/]+)',
            $pattern
        );
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#u',
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $path): Response
    {
        $path = rawurldecode($path);
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        $method = strtoupper($method);
        $allowed = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $allowed[] = $route['method'];
            if ($route['method'] !== $method) {
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }
            $handler = $route['handler'];
            $result = is_array($handler)
                ? (new $handler[0]())->{$handler[1]}($params)
                : $handler($params);
            if ($result instanceof Response) {
                return $result;
            }
            if (is_string($result)) {
                return Response::html($result);
            }
            throw new \RuntimeException('Route handler returned an invalid response.');
        }

        if ($allowed !== []) {
            return Response::json([
                'ok' => false,
                'error' => ['code' => 'method_not_allowed', 'message' => 'Метод не поддерживается.'],
            ], 405, ['Allow' => implode(', ', array_unique($allowed))]);
        }

        throw HttpException::notFound('Страница или маршрут не найдены.', 'not_found');
    }
}
