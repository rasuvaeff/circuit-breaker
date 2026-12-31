<?php

declare(strict_types=1);

namespace Rasuvaeff\CircuitBreaker\Tests;

use Rasuvaeff\CircuitBreaker\BreakerConfig;
use Rasuvaeff\CircuitBreaker\CircuitBreaker;
use Rasuvaeff\CircuitBreaker\CircuitObserver;
use Rasuvaeff\CircuitBreaker\CircuitOpenException;
use Rasuvaeff\CircuitBreaker\CircuitTransition;
use Rasuvaeff\CircuitBreaker\Clock\FakeClock;
use Rasuvaeff\CircuitBreaker\InMemoryStorage;
use Rasuvaeff\CircuitBreaker\StorageFailure;
use Rasuvaeff\CircuitBreaker\Tests\Support\FaultyStorage;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Fails every call of the storage, the observer and its error handler, one by
 * one and in pairs, while the breaker trips, rejects and recovers.
 */
#[Test]
#[Covers(CircuitBreaker::class)]
final class CircuitBreakerFaultSweepTest
{
    public function onlyAStorageFailureChangesTheOutcomeOfACall(): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults): void {
            $clock = new FakeClock(new \DateTimeImmutable('2026-01-01'));
            $breaker = self::breaker($faults, $clock);

            foreach ([['down', 0], ['rejected', 1_000], ['ok', 30_000], ['ok', 0]] as [$expected, $wait]) {
                $clock->advanceMs($wait);
                $fired = \count($faults->fired());

                try {
                    $outcome = self::call($breaker, fails: $expected === 'down');
                } catch (StorageFailure) {
                    if (preg_grep('/^storage\./', \array_slice($faults->fired(), $fired)) === []) {
                        throw new SimulationViolation('StorageFailure although the storage answered');
                    }

                    return; // the state is unknown from here on
                }

                if ($outcome !== $expected) {
                    throw new SimulationViolation(\sprintf('expected "%s", got "%s"', $expected, $outcome));
                }
            }
        });

        Assert::same($report->operations, ['storage.admit', 'storage.recordOutcome', 'observer', 'storage.snapshot', 'error handler']);
    }

    private static function call(CircuitBreaker $breaker, bool $fails): string
    {
        $ran = 0;

        try {
            $outcome = $breaker->call(static function () use ($fails, &$ran): string {
                ++$ran;

                return $fails ? throw new \DomainException('down') : 'ok';
            });
        } catch (\DomainException) {
            $outcome = 'down';
        } catch (CircuitOpenException) {
            $outcome = 'rejected';
        }

        if ($ran !== ($outcome === 'rejected' ? 0 : 1)) {
            throw new SimulationViolation(\sprintf('the callback ran %d times for "%s"', $ran, $outcome));
        }

        return $outcome;
    }

    private static function breaker(Faults $faults, FakeClock $clock): CircuitBreaker
    {
        return new CircuitBreaker(
            config: BreakerConfig::forRemoteApi(
                name: 'sweep',
                failures: 1,
                window: 1,
                within: Duration::seconds(60),
                cooldown: Duration::seconds(30),
                isFailure: static fn(\Throwable $e): bool => $e instanceof \DomainException,
            ),
            storage: new FaultyStorage(new InMemoryStorage(), $faults),
            clock: $clock,
            observer: new readonly class ($faults) implements CircuitObserver {
                public function __construct(private Faults $faults) {}

                #[\Override]
                public function onTransition(CircuitTransition $transition): void
                {
                    $this->faults->around('observer', static fn(): null => null);
                }
            },
            observerErrorHandler: static function (\Throwable $e, CircuitTransition $transition) use ($faults): void {
                $faults->around('error handler', static fn(): null => null);
            },
        );
    }
}
