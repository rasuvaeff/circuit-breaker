<?php

declare(strict_types=1);

namespace Rasuvaeff\CircuitBreaker\Tests\Support;

use Rasuvaeff\CircuitBreaker\Admission;
use Rasuvaeff\CircuitBreaker\AdmissionResult;
use Rasuvaeff\CircuitBreaker\BreakerConfig;
use Rasuvaeff\CircuitBreaker\CircuitState;
use Rasuvaeff\CircuitBreaker\CircuitTransition;
use Rasuvaeff\CircuitBreaker\Outcome;
use Rasuvaeff\CircuitBreaker\OutcomeResult;
use Rasuvaeff\CircuitBreaker\StateRecord;
use Rasuvaeff\CircuitBreaker\Storage;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * Routes every storage call through {@see Faults}.
 *
 * @internal
 */
final readonly class FaultyStorage implements Storage
{
    public function __construct(
        private Storage $inner,
        private Faults $faults,
    ) {}

    #[\Override]
    public function admit(string $key, BreakerConfig $config, \DateTimeImmutable $now, string $attemptId): AdmissionResult
    {
        return $this->faults->around('storage.admit', fn(): AdmissionResult => $this->inner->admit($key, $config, $now, $attemptId));
    }

    #[\Override]
    public function recordOutcome(
        string $key,
        Outcome $outcome,
        BreakerConfig $config,
        \DateTimeImmutable $now,
        Admission $admission,
        \DateTimeImmutable $admittedAt,
        string $attemptId,
    ): OutcomeResult {
        return $this->faults->around(
            'storage.recordOutcome',
            fn(): OutcomeResult => $this->inner->recordOutcome($key, $outcome, $config, $now, $admission, $admittedAt, $attemptId),
        );
    }

    #[\Override]
    public function snapshot(string $key): StateRecord
    {
        return $this->faults->around('storage.snapshot', fn(): StateRecord => $this->inner->snapshot($key));
    }

    #[\Override]
    public function forceState(string $key, CircuitState $state, \DateTimeImmutable $now): ?CircuitTransition
    {
        return $this->faults->around('storage.forceState', fn(): ?CircuitTransition => $this->inner->forceState($key, $state, $now));
    }
}
