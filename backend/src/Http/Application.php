<?php
declare(strict_types=1);

namespace Adashe\Http;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Auth\AuthService;
use Adashe\Application\Auth\AuthValidator;
use Adashe\Http\Controller\AuthController;
use Adashe\Http\Middleware\AuthenticateMiddleware;
use Adashe\Http\Middleware\ErrorHandlerMiddleware;
use Adashe\Http\Middleware\JsonBodyMiddleware;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Adashe\Http\Middleware\RequestIdMiddleware;
use Adashe\Http\Middleware\SecurityHeadersMiddleware;
use Adashe\Infrastructure\Clock\SystemClock;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\AuthSessionRepository;
use Adashe\Infrastructure\Persistence\NotificationRepository;
use Adashe\Infrastructure\Persistence\PasswordResetTokenRepository;
use Adashe\Infrastructure\Persistence\PersonalIdentityRepository;
use Adashe\Infrastructure\Queue\DeferredQueue;
use Adashe\Infrastructure\Queue\JobInterface;
use Adashe\Infrastructure\Queue\QueueInterface;
use Adashe\Infrastructure\Queue\SyncQueue;
use Adashe\Infrastructure\RateLimit\DatabaseRateLimiter;
use Adashe\Infrastructure\RateLimit\RateLimiterInterface;
use Adashe\Infrastructure\Security\JwtService;
use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Notifications\NotificationService;
use Adashe\Notifications\Notifier;
use Adashe\Notifications\PhpMailAdapter;
use Adashe\Notifications\SendNotificationJob;
use Adashe\Notifications\TemplateRenderer;
use Closure;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Composition root: builds every service from Config (no DI container) and
 * declares the routes. Tests pass overrides (PDO, clock, mail transport,
 * queue, rate limiter) to run the real stack in-process.
 */
final class Application implements RequestHandlerInterface
{
    public readonly Router $router;
    public readonly QueueInterface $queue;
    public readonly Notifier $notifier;
    private readonly RequestHandlerInterface $pipeline;

    /**
     * @param array{pdo?:PDO,clock?:ClockInterface,mail_transport?:Closure,queue?:'sync'|'deferred',
     *              rate_limiter?:RateLimiterInterface,error_logger?:Closure,adapters?:list<\Adashe\Notifications\NotificationAdapterInterface>} $overrides
     */
    public function __construct(private readonly Config $config, array $overrides = [])
    {
        $clock = $overrides['clock'] ?? new SystemClock();
        $pdo = $overrides['pdo'] ?? ConnectionFactory::create($config);
        $responder = new JsonResponder();

        // --- infrastructure
        $identities = new PersonalIdentityRepository($pdo);
        $sessions = new AuthSessionRepository($pdo);
        $audit = new AuditLogger($pdo);
        $limiter = $overrides['rate_limiter'] ?? new DatabaseRateLimiter($pdo, $clock);
        $jwt = new JwtService(
            $config->string('JWT_SECRET'),
            $config->string('JWT_ISSUER', $config->string('APP_URL', 'http://localhost:8080')),
            $config->string('JWT_AUDIENCE', 'digital-adashe-api'),
            $config->int('JWT_ACCESS_TTL', 900),          // PRD: access 15 m
            $clock,
        );
        $hasher = new PasswordHasher(
            $config->int('ARGON2_MEMORY_COST', 65536),
            $config->int('ARGON2_TIME_COST', 4),
            $config->int('ARGON2_THREADS', 1),
        );

        // --- notifications (API-First PRD §2)
        $fromName = $config->string('MAIL_FROM_NAME', 'Digital Adashe Cooperative');
        $fromAddr = $config->string('MAIL_FROM', 'noreply@digitaladashe.ng');
        $adapters = $overrides['adapters'] ?? [
            new PhpMailAdapter(
                new TemplateRenderer(dirname(__DIR__, 2) . '/resources/templates'),
                $config->bool('NOTIFY_EMAIL_ENABLED', true),
                sprintf('"%s" <%s>', str_replace('"', '', $fromName), $fromAddr),
                $config->string('MAIL_REPLY', 'support@digitaladashe.ng'),
                $overrides['mail_transport'] ?? null,
            ),
        ];
        $notificationRepo = new NotificationRepository($pdo);
        $service = new NotificationService($adapters);

        $notifier = null;
        $runner = static function (JobInterface $job) use (&$notifier): void {
            if ($job instanceof SendNotificationJob) {
                $notifier->handle($job);
            }
        };
        $queueMode = $overrides['queue'] ?? $config->string('QUEUE_DRIVER', 'deferred');
        $this->queue = $queueMode === 'sync' ? new SyncQueue($runner) : new DeferredQueue($runner);
        $notifier = new Notifier($notificationRepo, $this->queue, $service, $clock);
        $this->notifier = $notifier;

        // --- application
        $auth = new AuthService(
            $pdo, $identities, $sessions, new PasswordResetTokenRepository($pdo), $audit, $hasher, $jwt, $notifier, $clock,
            $config->int('JWT_REFRESH_TTL', 2592000),     // PRD: refresh 30 d
            $config->int('PASSWORD_RESET_TTL_MINUTES', 60),
            $config->string('PASSWORD_RESET_URL', $config->string('APP_URL', 'http://localhost:8080') . '/reset-password'),
        );
        $controller = new AuthController($auth, $responder);

        // --- routes (Detailed Endpoints PRD §2) with their protections
        $authLimit = $config->int('RATE_LIMIT_AUTH_PER_MINUTE', 10);   // REQ-SEC-03
        $apiLimit = $config->int('RATE_LIMIT_API_PER_MINUTE', 120);    // REQ-SEC-03
        $perIp = fn(string $scope) => new RateLimitMiddleware($limiter, $scope, $authLimit, 60,
            fn(ServerRequestInterface $r) => ['ip:' . RateLimitMiddleware::clientIp($r)]);
        $perIpAndPhone = fn(string $scope) => new RateLimitMiddleware($limiter, $scope, $authLimit, 60,
            function (ServerRequestInterface $r): array {
                $keys = ['ip:' . RateLimitMiddleware::clientIp($r)];
                $body = $r->getParsedBody();
                if (is_array($body) && is_string($body['Phone'] ?? null) && $body['Phone'] !== '') {
                    $keys[] = 'phone:' . AuthValidator::normalisePhone($body['Phone']);
                }
                return $keys;
            });
        $authenticate = new AuthenticateMiddleware($jwt, $sessions, $identities);
        $perUser = new RateLimitMiddleware($limiter, 'api', $apiLimit, 60,
            fn(ServerRequestInterface $r) => ['user:' . $r->getAttribute(AuthContext::ATTRIBUTE)->personalIdentityId]);

        $this->router = new Router();
        $this->router->add('POST', '/api/v1/auth/register', $controller->register(...), [$perIp('auth.register')]);
        $this->router->add('POST', '/api/v1/auth/login', $controller->login(...), [$perIpAndPhone('auth.login')]);
        $this->router->add('POST', '/api/v1/auth/refresh', $controller->refresh(...), [$perIp('auth.refresh')]);
        $this->router->add('POST', '/api/v1/auth/logout', $controller->logout(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/auth/password/forgot', $controller->forgot(...), [$perIpAndPhone('auth.forgot')]);
        $this->router->add('POST', '/api/v1/auth/password/reset', $controller->reset(...), [$perIp('auth.reset')]);
        $this->router->add('GET', '/api/v1/auth/me', $controller->me(...), [$authenticate, $perUser]);

        $this->pipeline = new Pipeline([
            new RequestIdMiddleware(),
            new SecurityHeadersMiddleware(),
            new ErrorHandlerMiddleware($responder, $overrides['error_logger'] ?? null),
            new JsonBodyMiddleware(),
        ], $this->router);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->pipeline->handle($request);
    }

    /** Run jobs queued during the request (called after the response is sent). */
    public function runDeferredJobs(): void
    {
        if ($this->queue instanceof DeferredQueue) {
            $this->queue->runPending();
        }
    }
}
