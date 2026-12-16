<?php
declare(strict_types=1);

final class Router
{
    /** @var array<int, array{string, string, array, string}> */
    private array $routes = [];

    /** $access: 'public' | 'auth' | 'staff' (moderator or admin) | 'admin' */
    public function add(string $method, string $pattern, array $handler, string $access = 'auth'): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler, $access];
    }

    public function dispatch(string $method, string $path): void
    {
        $path = '/' . trim($path, '/');
        $pathMatched = false;
        foreach ($this->routes as [$m, $regex, $handler, $access]) {
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if ($m !== $method) {
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($access === 'auth') {
                Auth::require();
            } elseif ($access === 'staff') {
                Auth::requireStaff();
            } elseif ($access === 'admin') {
                Auth::requireAdmin();
            }
            [$class, $fn] = $handler;
            $class::$fn($params);
            return;
        }
        throw new HttpException($pathMatched ? 'Method not allowed' : 'Not found', $pathMatched ? 405 : 404, 'not_found');
    }
}
