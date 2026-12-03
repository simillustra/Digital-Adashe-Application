<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Admin\AdminIdentityService;
use Adashe\Application\Admin\AdminNetworkService;
use Adashe\Http\JsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Detailed Endpoints PRD §5 (identity & KYC) and §6 (network & boards). */
final class AdminMembersController
{
    use AdminRequest;

    public function __construct(
        private readonly AdminIdentityService $identities,
        private readonly AdminNetworkService $network,
        private readonly JsonResponder $responder,
    ) {
    }

    public function listIdentities(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->identities->list($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function showIdentity(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->identities->detail($this->uuid($r)));
    }

    public function setKyc(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->identities->setKyc($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function setStatus(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->identities->setStatus($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function dashboard(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->network->dashboard());
    }

    public function listBcs(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->network->listBcs($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function showBc(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->network->bcDetail($this->uuid($r)));
    }

    public function forceAdvance(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->network->forceAdvance($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function listMatrices(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->network->listMatrices($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function showMatrix(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->network->matrixDetail($this->uuid($r)));
    }
}
