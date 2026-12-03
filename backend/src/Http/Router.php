<?php
declare(strict_types=1);

namespace Adashe\Http;

use Adashe\Http\Exception\ApiException;
use Closure;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function FastRoute\simpleDispatcher;

/**
 * FastRoute-backed router. Each route carries its own middleware
 * (authentication, rate limits) so protection is declared next to the route.
 */
final class Router implements RequestHandlerInterface
{
    /** @var list<array{string,string,Closure,list<MiddlewareInterface>}> */
    private array $routes = [];
    private ?Dispatcher $dispatcher = null;

    /**
     * @param Closure(ServerRequestInterface):ResponseInterface $handler
     * @param list<MiddlewareInterface> $middleware
     */
    public function add(string $method, string $path, Closure $handler, array $middleware = []): void
    {
        $this->routes[] = [$method, $path, $handler, $middleware];
        $this->dispatcher = null;
    }

    /**
     * Every route with how it is protected (used by the OpenAPI parity test and the role-matrix test).
     * auth: 'admin' | 'member' | 'public'; permission: the RBAC permission an admin route requires.
     * @return list<array{method:string,path:string,auth:string,permission:?string}>
     */
    public function routeList(): array
    {
        return array_map(function ($r): array {
            $auth = 'public';
            $permission = null;
            foreach ($r[3] as $m) {
                if ($m instanceof Middleware\AdminAuthenticateMiddleware) {
                    $auth = 'admin';
                } elseif ($m instanceof Middleware\AuthenticateMiddleware) {
                    $auth = 'member';
                } elseif ($m instanceof Middleware\RequirePermissionMiddleware) {
                    $permission = $m->permission;
                }
            }
            return ['method' => $r[0], 'path' => $r[1], 'auth' => $auth, 'permission' => $permission];
        }, $this->routes);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->dispatcher ??= simpleDispatcher(function (RouteCollector $rc): void {
            foreach ($this->routes as $i => [$method, $path]) {
                $rc->addRoute($method, $path, $i);
            }
        });

        $path = '/' . trim($request->getUri()->getPath(), '/');
        $result = $this->dispatcher->dispatch($request->getMethod(), $path);

        switch ($result[0]) {
            case Dispatcher::NOT_FOUND:
                throw ApiException::notFound('Route not found.');
            case Dispatcher::METHOD_NOT_ALLOWED:
                throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.', [],
                    ['Allow' => implode(', ', $result[1])]);
        }

        [, $index, $vars] = $result;
        [, , $handler, $middleware] = $this->routes[$index];
        foreach ($vars as $k => $v) {
            $request = $request->withAttribute((string) $k, $v);
        }
        return (new Pipeline($middleware, new CallableHandler($handler)))->handle($request);
    }
}
