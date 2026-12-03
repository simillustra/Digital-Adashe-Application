<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Admin\AdminAuthService;
use Adashe\Application\Admin\ReportService;
use Adashe\Application\Payout\PayoutService;
use Adashe\Http\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Admin auth (login, refresh, logout, password, me) + payouts (Detailed Endpoints PRD §7) + reports. */
final class AdminController
{
    use AdminRequest;

    public function __construct(
        private readonly AdminAuthService $auth,
        private readonly PayoutService $payouts,
        private readonly ReportService $reports,
        private readonly JsonResponder $responder,
    ) {
    }

    public function login(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->login($this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function refresh(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->refresh($this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function logout(ServerRequestInterface $r): ResponseInterface
    {
        $this->auth->logout($this->admin($r), $this->ip($r), $this->ua($r));
        return $this->responder->noContent();
    }

    public function changePassword(ServerRequestInterface $r): ResponseInterface
    {
        $this->auth->changePassword($this->admin($r), $this->body($r), $this->ip($r), $this->ua($r));
        return $this->responder->data(['Message' => 'Password updated successfully.']);
    }

    public function me(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->auth->me($this->admin($r)));
    }

    public function listPayouts(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->payouts->list($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function batchRun(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->payouts->batchRun($this->admin($r), $this->ip($r), $this->ua($r)));
    }

    public function markPaid(ServerRequestInterface $r): ResponseInterface
    {
        $result = $this->payouts->markPaid($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r));
        $response = $this->responder->data($result['payout']);
        return $result['replayed'] ? $response->withHeader('Idempotent-Replayed', 'true') : $response;
    }

    public function report(ServerRequestInterface $r): ResponseInterface
    {
        $type = (string) $r->getAttribute('type');
        $rep = $this->reports->run($this->admin($r), $type, $r->getQueryParams());
        if ($rep['Format'] === 'csv') {
            return $this->responder->csv(sprintf('adashe-%s-%s.csv', $type, gmdate('Ymd')), $rep['Columns'], $rep['Rows']);
        }
        unset($rep['Format'], $rep['Columns']);
        return $this->responder->data($rep);
    }
}
