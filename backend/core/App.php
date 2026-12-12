<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\ConfigException;
use App\Core\Exceptions\HttpException;
use App\Middleware\AuthMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorBoundaryMiddleware;
use App\Middleware\HttpsMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\RequestSizeMiddleware;
use Throwable;

/**
 * Application kernel: loads configuration, wires services, runs the
 * middleware pipeline and dispatches the matched controller.
 *
 * Request flow:
 *   CORS -> error boundary -> HTTPS policy -> rate limit -> route match
 *   -> body size limit -> authentication (route scope) -> controller
 */
final class App
{
    private string $root;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    public function run(): void
    {
        $requestId = bin2hex(random_bytes(8));
        ini_set('display_errors', '0');
        date_default_timezone_set('UTC');

        try {
            $config = Config::load($this->root);
        } catch (ConfigException $e) {
            error_log('[azurlane-companion] ' . $e->getMessage());
            $this->finalize(
                Response::error(500, 'server_not_configured', $e->getMessage(), null, $requestId),
                $requestId
            )->send();
            return;
        }

        $logger = new Logger((string) $config->get('logging.path'), (string) $config->get('logging.level'), $requestId);
        $errors = new ErrorHandler($logger, (bool) $config->get('app.debug'), $requestId);
        $errors->register();

        $basePath = $config->get('app.base_path');
        $request = Request::fromGlobals(is_string($basePath) ? $basePath : null, (int) $config->get('security.max_body_bytes'));
        $request->setAttribute('request_id', $requestId);
        $request->setAttribute('client_ip', $request->clientIp(array_map('strval', (array) $config->get('security.trusted_proxies'))));

        try {
            $container = $this->container($config, $logger, $errors);
            $router = $this->router($config);
            $response = $this->handle($request, $router, $container, $config);
        } catch (Throwable $e) {
            $response = $errors->render($e);
        }

        $this->finalize($response, $requestId)->send($request->method() !== 'HEAD');
    }

    private function container(Config $config, Logger $logger, ErrorHandler $errors): Container
    {
        $container = new Container();
        $container->set(Config::class, $config);
        $container->set(Logger::class, $logger);
        $container->set(ErrorHandler::class, $errors);
        $container->set(Container::class, $container);
        $container->factory(Database::class, static fn (): Database => new Database((array) $config->get('database')));
        return $container;
    }

    private function router(Config $config): Router
    {
        $router = new Router();
        (static function (Router $router, Config $config, string $file): void {
            require $file;
        })($router, $config, $this->root . '/routes/api.php');
        return $router;
    }

    private function handle(Request $request, Router $router, Container $container, Config $config): Response
    {
        $global = [
            $container->get(CorsMiddleware::class),
            $container->get(ErrorBoundaryMiddleware::class),
            $container->get(HttpsMiddleware::class),
            $container->get(RateLimitMiddleware::class),
        ];

        $core = function (Request $request) use ($router, $container, $config): Response {
            $match = $router->match($request->method(), $request->path());
            $request->setRouteParams($match['params']);

            $routeMiddleware = [new RequestSizeMiddleware($config, $match['options']['max_body'] ?? null)];
            if (isset($match['options']['auth'])) {
                $routeMiddleware[] = $container->get(AuthMiddleware::class)->requiring((string) $match['options']['auth']);
            }

            return Pipeline::run($routeMiddleware, $request, function (Request $request) use ($match, $container): Response {
                [$class, $method] = $match['handler'];
                $controller = $container->get($class);
                $response = $controller->{$method}($request);
                if (!$response instanceof Response) {
                    throw new HttpException(500, 'internal_error', 'Controller did not return a response.');
                }
                return $response;
            });
        };

        return Pipeline::run($global, $request, $core);
    }

    /**
     * Security headers shared by every response.
     */
    private function finalize(Response $response, string $requestId): Response
    {
        $response = $response
            ->withHeader('X-Request-Id', $requestId)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        if ($response->header('Cache-Control') === null) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        return $response;
    }
}
