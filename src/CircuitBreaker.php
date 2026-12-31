<?php

declare(strict_types=1);

namespace Rasuvaeff\CircuitBreaker;

use Psr\Clock\ClockInterface;
use Rasuvaeff\CircuitBreaker\Clock\SystemClock;

/**
 * Protects a downstream call behind a `Closed → Open → HalfOpen` state
 * machine backed by {@see Storage}.
 *
 * @api
 */
final class CircuitBreaker implements CircuitBreakerInterface
{
    private readonly string $attemptPrefix;
    private readonly ClockInterface $clock;
    private readonly ?CircuitObserver $observer;

    /** @var (\Closure(\Throwable, CircuitTransition): void)|null */
    private readonly ?\Closure $observerErrorHandler;

    private int $attemptCounter = 0;

    /**
     * @param ClockInterface|null $clock defaults to {@see SystemClock}
     * @param (callable(\Throwable, CircuitTransition): void)|null $observerErrorHandler
     *        receives an exception thrown by `$observer`; an observer failure
     *        never affects the protected call. Without a handler such
     *        exceptions are discarded silently — pass one (e.g. a logger call)
     *        to see them. A handler without an observer is a configuration
     *        error.
     */
    public function __construct(
        private readonly BreakerConfig $config,
        private readonly Storage $storage,
        ?ClockInterface $clock = null,
        ?CircuitObserver $observer = null,
        ?callable $observerErrorHandler = null,
    ) {
        if ($observer === null && $observerErrorHandler !== null) {
            throw new \InvalidArgumentException('Observer error handler requires an observer');
        }
        $this->clock = $clock ?? new SystemClock();
        $this->attemptPrefix = bin2hex(random_bytes(16));
        $this->observer = $observer;
        $this->observerErrorHandler = $observerErrorHandler === null
            ? null
            : \Closure::fromCallable($observerErrorHandler);
    }

    /**
     * Invoke `$callback` under the breaker's protection.
     *
     * Flow: `admit()` decides whether the call may proceed. `Rejected` never
     * invokes `$callback` — it either calls `$fallback` with a fresh
     * {@see CircuitOpenException} or throws it. Otherwise `$callback` runs and
     * its outcome is classified via `$config->isFailure()` and recorded with
     * exactly one `recordOutcome()` call — including when `$callback` throws,
     * which is what releases a `HalfOpen` probe slot.
     *
     * @template T
     *
     * @param callable(): T             $callback
     * @param (callable(\Throwable): T)|null $fallback invoked when the call is
     *        rejected, or when `$callback` threw and `isFailure()` classified
     *        it as a failure. An `Ignored` exception (`isFailure() === false`)
     *        never triggers `$fallback` — it is always rethrown as-is.
     *
     * @return T
     *
     * @throws CircuitOpenException when rejected and no `$fallback` is given
     * @throws \Throwable the original exception, when `$callback` threw and
     *         either it was `Ignored` or it was a `Failure` with no `$fallback`
     */
    #[\Override]
    public function call(callable $callback, ?callable $fallback = null): mixed
    {
        $key = $this->config->name();
        $now = $this->clock->now();
        $attemptId = $this->nextAttemptId();
        $admissionResult = $this->storageOperation(
            StorageOperation::Admit,
            fn(): AdmissionResult => $this->storage->admit($key, $this->config, $now, $attemptId),
        );
        $this->observe($admissionResult->transition());
        $admission = $admissionResult->admission();

        if ($admission === Admission::Rejected) {
            $record = $this->storageOperation(
                StorageOperation::Snapshot,
                fn(): StateRecord => $this->storage->snapshot($key),
            );
            $retryAfter = $this->retryAfter($record);
            $exception = new CircuitOpenException(breakerName: $key, retryAfter: $retryAfter);

            if ($fallback !== null) {
                return $fallback($exception);
            }

            throw $exception;
        }

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            try {
                $isFailure = $this->config->isFailure($e);
            } catch (\Throwable $classifierError) {
                $this->recordOutcomeFor($e, $key, Outcome::Ignored, $admission, $now, $attemptId);

                throw $classifierError;
            }

            $this->recordOutcomeFor(
                downstreamOutcome: $e,
                key: $key,
                outcome: $isFailure ? Outcome::Failure : Outcome::Ignored,
                admission: $admission,
                admittedAt: $now,
                attemptId: $attemptId,
            );

            if ($isFailure && $fallback !== null) {
                return $fallback($e);
            }

            throw $e;
        }

        try {
            $outcome = $this->config->classifyResult($result);
        } catch (\Throwable $classifierError) {
            $this->recordOutcome($key, Outcome::Ignored, $admission, $now, $attemptId);

            throw $classifierError;
        }

        $this->recordOutcome($key, $outcome, $admission, $now, $attemptId);

        return $result;
    }

    /**
     * Best-effort, side-effect-free check of whether a call would currently be
     * admitted. `Closed` and `HalfOpen` always report `true` — `HalfOpen`
     * probe-slot availability cannot be checked without occupying a slot, so
     * this is optimistic; `call()` may still reject it. `Open` reports `true`
     * only once the cooldown has elapsed.
     */
    #[\Override]
    public function canCall(): bool
    {
        $record = $this->storageOperation(
            StorageOperation::Snapshot,
            fn(): StateRecord => $this->storage->snapshot($this->config->name()),
        );

        return match ($record->state()) {
            CircuitState::Closed, CircuitState::HalfOpen => true,
            CircuitState::Open => $this->clock->now() >= $record->openedAt()->modify(
                sprintf('+%d microseconds', $this->config->cooldown()->toMicros()),
            ),
        };
    }

    /**
     * Current state, as of the last recorded outcome. Does not apply the lazy
     * `Open` → `HalfOpen` cooldown transition — that only happens inside
     * `call()`'s `admit()` step.
     */
    #[\Override]
    public function state(): CircuitState
    {
        return $this->storageOperation(
            StorageOperation::Snapshot,
            fn(): StateRecord => $this->storage->snapshot($this->config->name()),
        )->state();
    }

    #[\Override]
    public function metrics(): Metrics
    {
        return Metrics::fromStateRecord($this->storageOperation(
            StorageOperation::Snapshot,
            fn(): StateRecord => $this->storage->snapshot($this->config->name()),
        ));
    }

    /**
     * Force an immediate transition to `Open` (e.g. ahead of a planned
     * upstream downtime), resetting all counters.
     */
    #[\Override]
    public function forceOpen(): void
    {
        $transition = $this->storageOperation(
            StorageOperation::ForceState,
            fn(): ?CircuitTransition => $this->storage->forceState(
                $this->config->name(),
                CircuitState::Open,
                $this->clock->now(),
            ),
        );
        $this->observe($transition);
    }

    /**
     * Force an immediate transition to `Closed` (reset), resetting all
     * counters.
     */
    #[\Override]
    public function forceClosed(): void
    {
        $transition = $this->storageOperation(
            StorageOperation::ForceState,
            fn(): ?CircuitTransition => $this->storage->forceState(
                $this->config->name(),
                CircuitState::Closed,
                $this->clock->now(),
            ),
        );
        $this->observe($transition);
    }

    /**
     * Read the current state and hand it to the observer, if the observer
     * implements {@see CircuitSnapshotObserver}; otherwise a no-op that does
     * not touch storage.
     *
     * {@see CircuitObserver::onTransition()} only fires on a state change, so
     * a gauge fed by it has no series until the first trip. Call this once
     * after wiring (or on every metrics scrape, which also keeps per-process
     * gauges of a shared-storage breaker in sync with other workers). Unlike
     * the constructor it reads storage, so it is deliberately explicit.
     *
     * An exception thrown by the observer propagates unchanged — the caller
     * of this method is the one who decides how to report it.
     *
     * @throws StorageFailure when the storage backend fails
     */
    public function publishState(): void
    {
        $observer = $this->observer;
        if (!$observer instanceof CircuitSnapshotObserver) {
            return;
        }

        $observer->onSnapshot($this->config->name(), $this->metrics());
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function storageOperation(StorageOperation $operationName, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\Throwable $e) {
            throw new StorageFailure($operationName->value, $this->config->name(), $e);
        }
    }

    /** @return non-empty-string */
    private function nextAttemptId(): string
    {
        return $this->attemptPrefix . ':' . ++$this->attemptCounter;
    }

    private function retryAfter(StateRecord $record): \DateTimeImmutable
    {
        $now = $this->clock->now();

        return match ($record->state()) {
            CircuitState::Open => max(
                $now,
                $record->openedAt()->modify(
                    sprintf('+%d microseconds', $this->config->cooldown()->toMicros()),
                ),
            ),
            CircuitState::HalfOpen => $now->modify(
                sprintf('+%d microseconds', $this->config->probeTimeout()->toMicros()),
            ),
            CircuitState::Closed => $now,
        };
    }

    /**
     * @param non-empty-string $key
     * @param non-empty-string $attemptId
     */
    private function recordOutcome(
        string $key,
        Outcome $outcome,
        Admission $admission,
        \DateTimeImmutable $admittedAt,
        string $attemptId,
    ): void {
        /** @var non-empty-string $key */
        /** @var non-empty-string $attemptId */
        $result = $this->storageOperation(
            StorageOperation::RecordOutcome,
            fn(): OutcomeResult => $this->storage->recordOutcome(
                $key,
                $outcome,
                $this->config,
                $this->clock->now(),
                $admission,
                $admittedAt,
                $attemptId,
            ),
        );
        $this->observe($result->transition());
    }

    /**
     * Same as {@see recordOutcome()}, for the path where the callback has
     * already thrown `$downstreamOutcome`: a {@see StorageFailure} raised
     * while recording that outcome would otherwise erase the downstream
     * exception entirely — re-wrap it with the downstream exception attached.
     *
     * @param non-empty-string $key
     * @param non-empty-string $attemptId
     */
    private function recordOutcomeFor(
        \Throwable $downstreamOutcome,
        string $key,
        Outcome $outcome,
        Admission $admission,
        \DateTimeImmutable $admittedAt,
        string $attemptId,
    ): void {
        try {
            $this->recordOutcome($key, $outcome, $admission, $admittedAt, $attemptId);
        } catch (StorageFailure $storageFailure) {
            /** @var \Throwable $storageCause */
            $storageCause = $storageFailure->getPrevious();

            throw new StorageFailure(
                operation: $storageFailure->operation,
                breakerName: $storageFailure->breakerName,
                previous: $storageCause,
                downstreamOutcome: $downstreamOutcome,
            );
        }
    }

    private function observe(?CircuitTransition $transition): void
    {
        if ($transition === null || $this->observer === null) {
            return;
        }

        try {
            $this->observer->onTransition($transition);
        } catch (\Throwable $e) {
            $handler = $this->observerErrorHandler;
            if ($handler !== null) {
                try {
                    $handler($e, $transition);
                } catch (\Throwable) {
                    // The transition is committed and the call has its outcome: a broken logger must not replace it.
                }
            }
        }
    }
}
