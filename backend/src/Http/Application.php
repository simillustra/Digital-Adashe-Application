<?php
declare(strict_types=1);

namespace Adashe\Http;

use Adashe\Application\Admin\AdminAuthService;
use Adashe\Application\Admin\AdminContext;
use Adashe\Application\Admin\AdminIdentityService;
use Adashe\Application\Admin\AdminNetworkService;
use Adashe\Application\Admin\AuditLogService;
use Adashe\Application\Admin\BenefitService;
use Adashe\Application\Admin\ReportService;
use Adashe\Application\Admin\RiskService;
use Adashe\Application\Admin\SecurityIncidentService;
use Adashe\Application\Admin\SettingsService;
use Adashe\Application\Admin\StaffService;
use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Auth\AuthService;
use Adashe\Application\Auth\AuthValidator;
use Adashe\Application\Board\BoardContributionService;
use Adashe\Application\Board\DeclaredPaymentGate;
use Adashe\Application\Board\PaymentIntentGate;
use Adashe\Application\Payment\ContributionQuoteService;
use Adashe\Application\Payment\PayInAdapterRegistry;
use Adashe\Application\Payment\PaymentService;
use Adashe\Http\Controller\PaymentController;
use Adashe\Infrastructure\Payment\FlutterwavePayInAdapter;
use Adashe\Infrastructure\Payment\HttpTransport;
use Adashe\Infrastructure\Payment\PaystackPayInAdapter;
use Adashe\Infrastructure\Payment\SimulatedPayInTransport;
use Adashe\Infrastructure\Payment\StreamHttpTransport;
use Adashe\Infrastructure\Persistence\LedgerRepository;
use Adashe\Infrastructure\Persistence\PaymentIntentRepository;
use Adashe\Application\Board\BoardProgressionJob;
use Adashe\Application\Member\MemberBenefitService;
use Adashe\Application\Member\MemberReadService;
use Adashe\Application\Member\ProfileService;
use Adashe\Application\Board\CommissionService;
use Adashe\Application\Board\PlacementService;
use Adashe\Application\Board\ProgressionService;
use Adashe\Application\Board\ReferralService;
use Adashe\Application\Board\ReinsertionService;
use Adashe\Application\Payout\PayoutService;
use Adashe\Http\Controller\AdminController;
use Adashe\Http\Controller\AdminMembersController;
use Adashe\Http\Controller\AdminOperationsController;
use Adashe\Http\Controller\AdminSystemController;
use Adashe\Http\Controller\SystemController;
use Adashe\Http\Controller\AuthController;
use Adashe\Http\Controller\BoardContributionController;
use Adashe\Http\Controller\MemberController;
use Adashe\Http\Middleware\AdminAuthenticateMiddleware;
use Adashe\Http\Middleware\AuthenticateMiddleware;
use Adashe\Http\Middleware\ClientIpMiddleware;
use Adashe\Http\Middleware\ErrorHandlerMiddleware;
use Adashe\Http\Middleware\JsonBodyMiddleware;
use Adashe\Http\Middleware\RateLimitMiddleware;
use Adashe\Http\Middleware\RequestIdMiddleware;
use Adashe\Http\Middleware\RequirePermissionMiddleware;
use Adashe\Http\Middleware\SecurityHeadersMiddleware;
use Adashe\Infrastructure\Clock\SystemClock;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\AuthSessionRepository;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use Adashe\Infrastructure\Persistence\IdempotencyRepository;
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
    public readonly ProgressionService $progression;
    public readonly PaymentService $payments;
    private readonly RequestHandlerInterface $pipeline;

    /**
     * @param array{pdo?:PDO,clock?:ClockInterface,mail_transport?:Closure,queue?:'sync'|'deferred',
     *              rate_limiter?:RateLimiterInterface,error_logger?:Closure,adapters?:list<\Adashe\Notifications\NotificationAdapterInterface>,
     *              contribution_gate?:\Adashe\Application\Board\ContributionGate,payin_http?:HttpTransport} $overrides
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
        $progression = null;
        $jobLogger = $overrides['error_logger'] ?? static fn(string $line) => error_log($line);
        $runner = static function (JobInterface $job) use (&$notifier, &$progression, $jobLogger): void {
            if ($job instanceof SendNotificationJob) {
                $notifier->handle($job);
            } elseif ($job instanceof BoardProgressionJob) {
                // A failed progression run must not fail the request that queued it (the BC is already
                // committed). It is logged; `composer progression:sweep` re-evaluates anything left behind.
                try {
                    $progression->onPlaced($job->boardContributionId);
                } catch (\Throwable $e) {
                    $jobLogger(sprintf('[adashe] job=BoardProgressionJob bc=%d %s: %s at %s:%d',
                        $job->boardContributionId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
                }
            }
        };
        $queueMode = $overrides['queue'] ?? $config->string('QUEUE_DRIVER', 'deferred');
        $this->queue = $queueMode === 'sync' ? new SyncQueue($runner) : new DeferredQueue($runner);
        $notifier = new Notifier($notificationRepo, $this->queue, $service, $clock);
        $this->notifier = $notifier;
        $bcRepository = new BoardContributionRepository($pdo);
        $commissions = new CommissionService($pdo, $audit);
        $reinsertions = new ReinsertionService($pdo, $bcRepository, new ReferralService($bcRepository),
            new PlacementService($bcRepository, $audit), $clock);
        $progression = new ProgressionService($pdo, $bcRepository, $notifier, $commissions, $reinsertions);
        $this->progression = $progression;

        // --- application
        $auth = new AuthService(
            $pdo, $identities, $sessions, new PasswordResetTokenRepository($pdo), $audit, $hasher, $jwt, $notifier, $clock,
            $config->int('JWT_REFRESH_TTL', 2592000),     // PRD: refresh 30 d
            $config->int('PASSWORD_RESET_TTL_MINUTES', 60),
            $config->string('PASSWORD_RESET_URL', $config->string('APP_URL', 'http://localhost:8080') . '/reset-password'),
        );
        $controller = new AuthController($auth, $responder);

        // --- Phase 3B: contribution payment gate + pay-in (Payments PRD §2–§3, Domain Rules §2)
        $appEnv = strtolower($config->string('APP_ENV', 'production'));
        $devOnly = in_array($appEnv, ['local', 'testing'], true);
        $gateMode = strtoupper($config->string('PAYMENT_GATE', 'PAYMENT_INTENT'));
        if (!in_array($gateMode, ['PAYMENT_INTENT', 'DECLARED'], true)) {
            throw new \RuntimeException("PAYMENT_GATE must be PAYMENT_INTENT or DECLARED, got $gateMode.");
        }
        if ($gateMode === 'DECLARED' && !$devOnly) {
            throw new \RuntimeException('PAYMENT_GATE=DECLARED (self-declared payments) is only allowed with APP_ENV=local or testing.');
        }
        $intentRepository = new PaymentIntentRepository($pdo);
        $ledgerRepository = new LedgerRepository($pdo);
        $bcService = new BoardContributionService($pdo, $bcRepository, new IdempotencyRepository($pdo), $audit, $notifier, $clock,
            queue: $this->queue,
            // Production: PaymentIntentGate (a provider-confirmed payment_intent). Tests may inject a gate.
            gate: $overrides['contribution_gate'] ?? ($gateMode === 'DECLARED'
                ? new DeclaredPaymentGate($bcRepository)
                : new PaymentIntentGate($intentRepository, $ledgerRepository)));
        $bcController = new BoardContributionController($bcService, $responder);

        $payinHttp = $overrides['payin_http'] ?? null;
        if ($payinHttp === null && $config->bool('PAYIN_HTTP_SIMULATOR', false)) {
            if (!$devOnly) {
                throw new \RuntimeException('PAYIN_HTTP_SIMULATOR is only allowed with APP_ENV=local or testing.');
            }
            $store = $config->optional('PAYIN_SIMULATOR_STORE');
            $payinHttp = new SimulatedPayInTransport($clock, $store === '' ? null : $store, $config->bool('PAYIN_SIMULATOR_AUTO_APPROVE', false));
        }
        $payinHttp ??= new StreamHttpTransport();
        // A provider is enabled when its secrets are in the environment (never in git, Payments PRD §2.4).
        $payinAdapters = [];
        if ($config->optional('PAYSTACK_SECRET_KEY') !== '') {
            $payinAdapters[] = new PaystackPayInAdapter($config->optional('PAYSTACK_SECRET_KEY'), $payinHttp,
                $config->string('PAYSTACK_BASE_URL', 'https://api.paystack.co'));
        }
        if ($config->optional('FLUTTERWAVE_SECRET_KEY') !== '' && $config->optional('FLUTTERWAVE_SECRET_HASH') !== '') {
            $payinAdapters[] = new FlutterwavePayInAdapter($config->optional('FLUTTERWAVE_SECRET_KEY'), $config->optional('FLUTTERWAVE_SECRET_HASH'),
                $payinHttp, $config->string('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com/v3'));
        }
        $callback = $config->optional('PAYIN_CALLBACK_URL');
        $this->payments = new PaymentService($pdo, $intentRepository, $ledgerRepository, $bcRepository, $bcService,
            new PayInAdapterRegistry($payinAdapters), new ContributionQuoteService($pdo), $audit, $notifier, $clock,
            $this->queue, $callback === '' ? null : $callback);
        $paymentController = new PaymentController($this->payments, $responder);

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

        // Board Contributions (Detailed Endpoints PRD §3–§4) — Phase 3
        $uuid = '{uuid:[0-9a-fA-F-]{36}}';
        $this->router->add('POST', '/api/v1/board-contributions', $bcController->create(...), [$authenticate, $perUser]);
        $this->router->add('GET', "/api/v1/board-contributions/$uuid", $bcController->show(...), [$authenticate, $perUser]);
        $this->router->add('GET', "/api/v1/board-contributions/$uuid/status", $bcController->status(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/board-contributions', $bcController->mine(...), [$authenticate, $perUser]);

        // Contribution pay-in (Payments PRD §7.1) — Phase 3B, ADDITIVE to api-v1.0.
        // initiate is throttled like the auth endpoints (PRD §10 "Rate limit … initiate"); webhooks per source IP.
        $perUserPayIn = new RateLimitMiddleware($limiter, 'payments.initiate', $authLimit, 60,
            fn(ServerRequestInterface $r) => ['user:' . $r->getAttribute(AuthContext::ATTRIBUTE)->personalIdentityId]);
        $perIpWebhook = new RateLimitMiddleware($limiter, 'webhooks.payin', $config->int('RATE_LIMIT_WEBHOOK_PER_MINUTE', 300), 60,
            fn(ServerRequestInterface $r) => ['ip:' . RateLimitMiddleware::clientIp($r)]);
        $this->router->add('POST', '/api/v1/payments/contribution/quote', $paymentController->quote(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/payments/contribution/initiate', $paymentController->initiate(...), [$authenticate, $perUserPayIn]);
        $this->router->add('GET', "/api/v1/payments/intents/$uuid", $paymentController->show(...), [$authenticate, $perUser]);
        $this->router->add('POST', "/api/v1/payments/intents/$uuid/verify", $paymentController->verify(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/webhooks/payin/{provider:[a-z_]{2,30}}', $paymentController->webhook(...), [$perIpWebhook]);

        // Member endpoints for the member web (Phase 7) — ADDITIVE to api-v1.0 (PHASE7_NOTES §1).
        // Detailed Endpoints PRD §3–§4 + API-First PRD §4 catalogue (GET/PATCH /me); password + benefits by owner decision.
        $member = new MemberController(
            new ProfileService($pdo, $identities, $hasher, $audit, $clock),
            new MemberReadService($pdo, $bcRepository, $audit, $clock),
            new MemberBenefitService($pdo, $audit, $clock),
            $responder,
        );
        // Password checks are throttled like the auth endpoints (10/min), per member.
        $perUserPassword = new RateLimitMiddleware($limiter, 'auth.password', $authLimit, 60,
            fn(ServerRequestInterface $r) => ['user:' . $r->getAttribute(AuthContext::ATTRIBUTE)->personalIdentityId]);
        $this->router->add('GET', '/api/v1/me', $member->me(...), [$authenticate, $perUser]);
        $this->router->add('PATCH', '/api/v1/me', $member->updateMe(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/me/password', $member->changePassword(...), [$authenticate, $perUserPassword]);
        $this->router->add('GET', '/api/v1/me/wallet', $member->wallet(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/wallet/transactions', $member->transactions(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/payouts', $member->payouts(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/notifications', $member->notifications(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/me/notifications/read-all', $member->markAllRead(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/me/notifications/{id:[1-9][0-9]{0,18}}/read', $member->markRead(...), [$authenticate, $perUser]);
        $this->router->add('GET', "/api/v1/board-contributions/$uuid/tree", $member->tree(...), [$authenticate, $perUser]);
        $this->router->add('GET', "/api/v1/board-contributions/$uuid/history", $member->history(...), [$authenticate, $perUser]);
        $this->router->add('GET', "/api/v1/board-contributions/$uuid/referrals", $member->referrals(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/benefits', $member->benefitCatalogue(...), [$authenticate, $perUser]);
        $this->router->add('GET', '/api/v1/me/benefit-claims', $member->benefitClaims(...), [$authenticate, $perUser]);
        $this->router->add('POST', '/api/v1/me/benefit-claims', $member->submitBenefitClaim(...), [$authenticate, $perUser]);

        // ------------------------------------------------------------------ Admin (Phases 4–5)
        // Separate JWT audience: member tokens never work here, admin tokens never work on member routes.
        $adminJwt = new JwtService(
            $config->string('JWT_SECRET'),
            $config->string('JWT_ISSUER', $config->string('APP_URL', 'http://localhost:8080')),
            $config->string('JWT_ADMIN_AUDIENCE', 'digital-adashe-admin'),
            $config->int('JWT_ACCESS_TTL', 900),
            $clock,
        );
        $adminController = new AdminController(
            new AdminAuthService($pdo, $hasher, $adminJwt, $audit, $clock, $config->int('JWT_REFRESH_TTL', 2592000)),
            new PayoutService($pdo, $audit, $notifier, $clock),
            new ReportService($pdo),
            $responder,
        );
        $membersController = new AdminMembersController(
            new AdminIdentityService($pdo, $audit, $notifier, $clock),
            new AdminNetworkService($pdo, $audit, $progression, $clock),
            $responder,
        );
        $alertTo = array_values(array_filter(array_map('trim', explode(',', $config->string('SECURITY_ALERT_EMAILS', ''))),
            fn(string $e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
        $operationsController = new AdminOperationsController(
            new RiskService($pdo, $audit, $clock),
            new BenefitService($pdo, $audit, $notifier, $clock),
            new SecurityIncidentService($pdo, $audit, $notifier, $clock, $alertTo),
            $responder,
        );
        $systemAdminController = new AdminSystemController(
            new StaffService($pdo, $hasher, $audit, $clock),
            new AuditLogService($pdo, $audit),
            new SettingsService($pdo, $audit, $clock),
            $pdo, $queueMode, $responder,
        );

        $adminAuth = new AdminAuthenticateMiddleware($adminJwt, $pdo, $clock);
        $perAdmin = new RateLimitMiddleware($limiter, 'admin', $apiLimit, 60,
            fn(ServerRequestInterface $r) => ['admin:' . $r->getAttribute(AdminContext::ATTRIBUTE)->adminUserId]);
        $adminLoginLimit = new RateLimitMiddleware($limiter, 'admin.login', $authLimit, 60, function (ServerRequestInterface $r): array {
            $keys = ['ip:' . RateLimitMiddleware::clientIp($r)];
            $body = $r->getParsedBody();
            if (is_array($body) && is_string($body['Email'] ?? null) && $body['Email'] !== '') {
                $keys[] = 'email:' . strtolower(trim($body['Email']));
            }
            return $keys;
        });
        // Every admin route: admin token → RBAC permission (Admin\Permissions) → per-admin rate limit.
        $admin = function (string $method, string $path, \Closure $handler, ?string $permission) use ($adminAuth, $perAdmin): void {
            $mw = [$adminAuth];
            if ($permission !== null) {
                $mw[] = new RequirePermissionMiddleware($permission);
            }
            $mw[] = $perAdmin;
            $this->router->add($method, $path, $handler, $mw);
        };

        // Staff auth (no permission needed beyond a valid admin session)
        $this->router->add('POST', '/api/v1/admin/auth/login', $adminController->login(...), [$adminLoginLimit]);
        $this->router->add('POST', '/api/v1/admin/auth/refresh', $adminController->refresh(...), [$perIp('admin.refresh')]);
        $admin('POST', '/api/v1/admin/auth/logout', $adminController->logout(...), null);
        $admin('POST', '/api/v1/admin/auth/password', $adminController->changePassword(...), null);
        $admin('GET', '/api/v1/admin/auth/me', $adminController->me(...), null);

        // §5 Identity & KYC
        $admin('GET', '/api/v1/admin/personal-identities', $membersController->listIdentities(...), 'identity.read');
        $admin('GET', "/api/v1/admin/personal-identities/$uuid", $membersController->showIdentity(...), 'identity.read');
        $admin('PATCH', "/api/v1/admin/personal-identities/$uuid/kyc", $membersController->setKyc(...), 'identity.kyc.approve');
        $admin('PATCH', "/api/v1/admin/personal-identities/$uuid/status", $membersController->setStatus(...), 'identity.status.write');

        // §6 Network & boards
        $admin('GET', '/api/v1/admin/dashboard', $membersController->dashboard(...), 'dashboard.read');
        $admin('GET', '/api/v1/admin/board-contributions', $membersController->listBcs(...), 'network.read');
        $admin('GET', "/api/v1/admin/board-contributions/$uuid", $membersController->showBc(...), 'network.read');
        $admin('POST', "/api/v1/admin/board-contributions/$uuid/force-advance", $membersController->forceAdvance(...), 'network.force_advance');
        $admin('GET', '/api/v1/admin/matrices', $membersController->listMatrices(...), 'network.read');
        $admin('GET', "/api/v1/admin/matrices/$uuid", $membersController->showMatrix(...), 'network.read');

        // §7 Payouts & finance
        $admin('GET', '/api/v1/admin/payouts', $adminController->listPayouts(...), 'payout.read');
        $admin('POST', '/api/v1/admin/payouts/batch-run', $adminController->batchRun(...), 'payout.batch_run');
        $admin('POST', "/api/v1/admin/payouts/$uuid/mark-paid", $adminController->markPaid(...), 'payout.mark_paid');
        // One route for all report types; ReportService checks report.finance / report.risk / report.security per type.
        $admin('GET', '/api/v1/admin/reports/{type:[a-z]+}', $adminController->report(...), null);

        // §8 Risk, benefits & security
        $admin('GET', '/api/v1/admin/risk-fund', $operationsController->riskFund(...), 'risk.read');
        $admin('POST', '/api/v1/admin/risk-fund/allocate', $operationsController->allocate(...), 'risk.write');
        $admin('GET', '/api/v1/admin/risk-claims', $operationsController->riskClaims(...), 'risk.read');
        $admin('PATCH', "/api/v1/admin/risk-claims/$uuid", $operationsController->updateRiskClaim(...), 'risk.write');
        $admin('GET', '/api/v1/admin/benefits', $operationsController->benefits(...), 'benefit.read');
        $admin('POST', '/api/v1/admin/benefits', $operationsController->createBenefit(...), 'benefit.write');
        $admin('GET', '/api/v1/admin/benefit-claims', $operationsController->benefitClaims(...), 'benefit.read');
        $admin('PATCH', "/api/v1/admin/benefit-claims/$uuid", $operationsController->updateBenefitClaim(...), 'benefit.write');
        $admin('GET', '/api/v1/admin/security-incidents', $operationsController->incidents(...), 'security.read');
        $admin('POST', '/api/v1/admin/security-incidents', $operationsController->createIncident(...), 'security.write');
        $admin('PATCH', "/api/v1/admin/security-incidents/$uuid", $operationsController->updateIncident(...), 'security.write');

        // Teams (Admin Web PRD §2.3, §10)
        $admin('GET', '/api/v1/admin/staff-users', $systemAdminController->listStaff(...), 'staff.read');
        $admin('POST', '/api/v1/admin/staff-users', $systemAdminController->inviteStaff(...), 'staff.write');
        $admin('GET', "/api/v1/admin/staff-users/$uuid", $systemAdminController->showStaff(...), 'staff.read');
        $admin('PATCH', "/api/v1/admin/staff-users/$uuid", $systemAdminController->updateStaff(...), 'staff.write');
        $admin('POST', "/api/v1/admin/staff-users/$uuid/reset-password", $systemAdminController->resetStaffPassword(...), 'staff.write');
        $admin('GET', '/api/v1/admin/roles', $systemAdminController->roles(...), 'role.read');

        // System (§9, Admin Web §11)
        $admin('GET', '/api/v1/admin/audit-logs', $systemAdminController->auditLogs(...), 'audit.read');
        $admin('GET', '/api/v1/admin/settings', $systemAdminController->listSettings(...), 'settings.read');
        $admin('PATCH', '/api/v1/admin/settings/{key:[A-Za-z0-9_]{1,100}}', $systemAdminController->updateSetting(...), 'settings.write');
        $admin('GET', '/api/v1/health/queue', $systemAdminController->queueHealth(...), 'system.health_queue');

        // Public: health + dev-only Swagger UI (Phase 5)
        $system = new SystemController($pdo, $responder, $clock, $queueMode, dirname(__DIR__, 2) . '/openapi/openapi.yaml',
            // Phase 9: Swagger UI and the raw spec are never served in production, whatever DOCS_ENABLED says.
            !$config->isProduction() && $config->bool('DOCS_ENABLED', true));
        $this->router->add('GET', '/api/v1/health', $system->health(...), []);   // no DB-backed limiter: must answer 503 when the DB is down
        $this->router->add('GET', '/api/docs', $system->docs(...), []);
        $this->router->add('GET', '/api/docs/openapi.yaml', $system->openApi(...), []);
        $this->router->add('GET', '/api/docs/swagger-init.js', $system->swaggerInit(...), []);

        $this->pipeline = new Pipeline([
            new RequestIdMiddleware(),
            new SecurityHeadersMiddleware($config->isProduction() && str_starts_with($config->string('APP_URL', ''), 'https://')),
            new ErrorHandlerMiddleware($responder, $overrides['error_logger'] ?? null),
            new ClientIpMiddleware($config->optional('TRUSTED_PROXIES')),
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
