<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Admin\BenefitService;
use Adashe\Application\Admin\RiskService;
use Adashe\Application\Admin\SecurityIncidentService;
use Adashe\Http\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Detailed Endpoints PRD §8 — risk fund & claims, benefits & benefit claims, security incidents. */
final class AdminOperationsController
{
    use AdminRequest;

    public function __construct(
        private readonly RiskService $risk,
        private readonly BenefitService $benefits,
        private readonly SecurityIncidentService $incidents,
        private readonly JsonResponder $responder,
    ) {
    }

    public function riskFund(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->risk->fund());
    }

    public function allocate(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->risk->allocate($this->admin($r), $this->body($r), $this->ip($r), $this->ua($r)), 201);
    }

    public function riskClaims(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->risk->claims($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function updateRiskClaim(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->risk->updateClaim($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function benefits(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->benefits->items($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function createBenefit(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->benefits->createItem($this->admin($r), $this->body($r), $this->ip($r), $this->ua($r)), 201);
    }

    public function benefitClaims(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->benefits->claims($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function updateBenefitClaim(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->benefits->updateClaim($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function incidents(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->incidents->list($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function createIncident(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->incidents->create($this->admin($r), $this->body($r), $this->ip($r), $this->ua($r)), 201);
    }

    public function updateIncident(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->incidents->update($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }
}
