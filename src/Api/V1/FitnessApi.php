<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Router\Router;
use Dashboard\Tracking\Services;

/** Fitness profile, 30-day cycle, challenge log, and coach flags. */
final class FitnessApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/fitness/profile', fn () => $this->run(fn (int $u) => $this->svc->fitness->profile($u)));
        $r->post('/api/v1/fitness/profile', fn () => $this->run(fn (int $u) => $this->svc->fitness->saveProfile($u, $this->runner->body()), 200, true));
        $r->get('/api/v1/fitness/program', fn () => $this->run(function (int $u): array {
            $cycle = $_GET['cycle_id'] ?? '';

            return $this->svc->fitness->program($u, $cycle === '' ? null : (int) $cycle);
        }));
        $r->post('/api/v1/fitness/program', fn () => $this->run(fn (int $u) => $this->svc->fitness->replaceProgram($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/fitness/program/change', fn () => $this->run(fn (int $u) => $this->svc->fitness->changeProgram($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/fitness/program/cycle', fn () => $this->run(fn (int $u) => $this->svc->fitness->newCycle($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/fitness/log', fn () => $this->run(fn (int $u) => $this->svc->fitness->logDay($u, $this->runner->body()), 200, true));
        $r->get('/api/v1/fitness/days', fn () => $this->run(fn (int $u) => $this->svc->fitness->days($u, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''))));
        $r->get('/api/v1/fitness/grid', fn () => $this->run(fn (int $u) => $this->svc->fitness->grid($u)));
        $r->post('/api/v1/fitness/benchmarks', fn () => $this->run(fn (int $u) => $this->svc->fitness->saveBenchmark($u, $this->runner->body()), 200, true));
        $r->get('/api/v1/fitness/benchmarks', fn () => $this->run(function (int $u): array {
            $cycle = $_GET['cycle_id'] ?? '';

            return $this->svc->fitness->benchmarks($u, $cycle === '' ? null : (int) $cycle);
        }));
        $r->get('/api/v1/fitness/trends', fn () => $this->run(fn (int $u) => $this->svc->fitness->trends($u)));
        $r->get('/api/v1/fitness/today', fn () => $this->run(fn (int $u) => $this->svc->fitness->today($u)));
        $r->post('/api/v1/fitness/flags', fn () => $this->run(fn (int $u) => $this->svc->fitness->addFlag($u, $this->runner->body()), 201, true));
        $r->get('/api/v1/fitness/flags', fn () => $this->run(function (int $u): array {
            $days = (int) ($_GET['days'] ?? 3);

            return $this->svc->fitness->flags(
                $u,
                isset($_GET['since']) ? (string) $_GET['since'] : null,
                isset($_GET['topic']) ? (string) $_GET['topic'] : null,
                isset($_GET['recent_topic']) ? (string) $_GET['recent_topic'] : null,
                $days === 0 ? 3 : $days
            );
        }));
        $r->get('/api/v1/fitness/workouts/seen', fn () => $this->run(fn (int $u) => $this->svc->fitness->workoutSeen($u, (string) ($_GET['workout_id'] ?? ''))));
        $r->post('/api/v1/fitness/workouts/seen', fn () => $this->run(function (int $u): array {
            $body = $this->runner->body();

            return $this->svc->fitness->markWorkout($u, (string) ($body['workout_id'] ?? ''));
        }, 200, true));
        $r->get('/api/v1/fitness/widget', fn () => $this->run(fn (int $u) => $this->svc->fitness->widget($u)));
    }

    /**
     * @param callable(int): mixed $fn
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false): void
    {
        $this->runner->run($fn, $status, $mutating);
    }
}
