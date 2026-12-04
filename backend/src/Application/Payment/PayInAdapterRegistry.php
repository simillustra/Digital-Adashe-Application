<?php
declare(strict_types=1);

namespace Adashe\Application\Payment;

/** The enabled pay-in adapters by name (Payments PRD §2.4: providers are enabled by configuration). */
final class PayInAdapterRegistry
{
    /** @var array<string,PayInAdapterInterface> */
    private array $adapters = [];

    /** @param iterable<PayInAdapterInterface> $adapters */
    public function __construct(iterable $adapters)
    {
        foreach ($adapters as $a) {
            $this->adapters[$a->getName()] = $a;
        }
    }

    public function get(string $name): ?PayInAdapterInterface
    {
        return $this->adapters[strtolower($name)] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->adapters);
    }
}
