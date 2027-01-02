<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Agents\AgentName;
use Dashboard\Home\HomeStatus;
use Dashboard\Router\Router;
use Dashboard\Tracking\Services;

/** Morning brief, link graph, health, and home status. */
final class PlatformApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->post('/api/v1/brief', fn () => $this->run(fn (int $u) => $this->compose($u), 201, true));
        $r->get('/api/v1/brief/history', fn () => $this->run(fn (int $u) => $this->svc->briefs->history($u)));
        $r->get('/api/v1/brief/schedule', fn () => $this->run(fn (int $u) => $this->svc->briefs->schedule($u)));
        $r->post('/api/v1/brief/schedule', fn () => $this->run(function (int $u): array {
            return $this->svc->briefs->saveSchedule($u, $this->runner->body());
        }, 200, true));

        $r->get('/api/v1/graph', fn () => $this->run(function (int $u): array {
            $limit = (int) ($_GET['limit'] ?? 40);

            return $this->svc->graph->query($u, (string) ($_GET['q'] ?? ''), $limit === 0 ? 40 : $limit, []);
        }));
        $r->get('/api/v1/graph/neighbors', fn () => $this->run(function (int $u): array {
            $kind = (string) ($_GET['kind'] ?? '');
            $ref = (int) ($_GET['ref'] ?? 0);

            return $this->svc->graph->neighbors($u, $kind, $ref, []);
        }));
        $r->post('/api/v1/graph/sync', fn () => $this->run(fn (int $u) => $this->svc->graph->sync($u), 200, true));
        $r->post('/api/v1/graph/edges', fn () => $this->run(function (int $u): array {
            $b = $this->runner->body();

            return $this->svc->graph->link(
                $u,
                (string) ($b['from_kind'] ?? ''),
                (int) ($b['from_ref'] ?? 0),
                (string) ($b['to_kind'] ?? ''),
                (int) ($b['to_ref'] ?? 0)
            );
        }, 201, true));

        $r->get('/api/v1/health/status', fn () => $this->run(fn (int $u) => $this->svc->health->status($u)));
        $r->get('/api/v1/health/readiness', fn () => $this->run(fn (int $u) => $this->svc->health->readiness($u, self::str('day'))));
        $r->get('/api/v1/health/sleep', fn () => $this->run(fn (int $u) => $this->svc->health->sleep(
            $u,
            self::str('from') ?? '',
            self::str('to') ?? '',
            self::str('limit'),
            self::str('offset'),
            self::str('cursor')
        )));
        $r->get('/api/v1/health/workouts/hidden', fn () => $this->run(function (int $u): array {
            $this->requireAdmin($u, 'Hidden workouts require an admin.');

            return (new \Dashboard\Health\WorkoutDedupe($this->svc->db, $this->svc->clock, $this->svc->health, $this->svc->audit))
                ->hidden($u, ['source' => self::str('source'), 'run' => self::str('run')]);
        }));
        $r->get('/api/v1/health/workouts', fn () => $this->run(fn (int $u) => $this->svc->health->workouts(
            $u,
            self::str('from') ?? '',
            self::str('to') ?? '',
            self::str('include_superseded') === '1' || self::str('include_superseded') === 'true',
            self::str('limit'),
            self::str('offset'),
            self::str('cursor')
        )));
        $r->post('/api/v1/health/workouts/dedupe', fn () => $this->run(function (int $u): array {
            $this->requireAdmin($u, 'Workout dedupe requires an admin.');

            return (new \Dashboard\Health\WorkoutDedupe($this->svc->db, $this->svc->clock, $this->svc->health, $this->svc->audit))
                ->run($u, $this->runner->body(), false, $this->runner->actor()->kind, $this->runner->actor()->tool);
        }, 200, true));
        $r->post('/api/v1/health/workouts/restore', fn () => $this->run(function (int $u): array {
            $this->requireAdmin($u, 'Workout restore requires an admin.');

            return (new \Dashboard\Health\WorkoutDedupe($this->svc->db, $this->svc->clock, $this->svc->health, $this->svc->audit))
                ->restore($u, $this->runner->body(), $this->runner->actor()->kind, $this->runner->actor()->tool);
        }, 200, true));
        $r->get('/api/v1/health/workouts/dedupe-settings', fn () => $this->run(function (int $u): array {
            $this->requireAdmin($u, 'Workout dedupe settings require an admin.');

            return (new \Dashboard\Health\WorkoutDedupe($this->svc->db, $this->svc->clock))->settings($u);
        }));
        $r->post('/api/v1/health/workouts/dedupe-settings', fn () => $this->run(function (int $u): array {
            $this->requireAdmin($u, 'Workout dedupe settings require an admin.');

            return (new \Dashboard\Health\WorkoutDedupe($this->svc->db, $this->svc->clock, $this->svc->health, $this->svc->audit))
                ->saveSettings($u, $this->runner->body(), $this->runner->actor()->kind, $this->runner->actor()->tool);
        }, 200, true));
        $r->get('/api/v1/health/metrics', fn () => $this->run(fn (int $u) => $this->svc->health->metrics(
            $u,
            self::str('metric') ?? '',
            self::str('from') ?? '',
            self::str('to') ?? '',
            self::str('limit'),
            self::str('offset'),
            self::str('cursor'),
            self::str('include_hidden') === '1' || self::str('include_hidden') === 'true'
        )));
        $r->get('/api/v1/health/brief', fn () => $this->run(fn (int $u) => $this->svc->health->brief($u)));
        $r->post('/api/v1/health/sync', fn () => $this->run(fn (int $u) => $this->svc->health->sync($u), 200, true));
        $r->post('/api/v1/health/workouts', fn () => $this->run(fn (int $u) => $this->svc->health->logWorkout($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/meals', fn () => $this->run(fn (int $u) => $this->svc->health->logMeal($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/body', fn () => $this->run(fn (int $u) => $this->svc->health->logBody($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/meal-log', fn () => $this->run(fn (int $u) => $this->svc->mealLog->add($u, $this->runner->body(), $this->runner->actor()->source()), 201, true));
        $r->post('/api/v1/health/meal-log/estimate', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\MealEstimator(new \Dashboard\Ollama\OllamaService($this->svc->db)))->estimate($this->runner->body()['description'] ?? null), 200, true));
        $r->get('/api/v1/health/meal-log/recent', fn () => $this->run(fn (int $u) => $this->svc->mealLog->recent($u, (int) (self::str('limit') ?? '8'))));
        $r->post('/api/v1/health/meal-log/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->svc->mealLog->update($u, self::id($p), $this->runner->body(), $this->runner->actor()->source()), 200, true));
        $r->post('/api/v1/health/meal-log/{id}/delete', fn (array $p) => $this->run(fn (int $u) => $this->svc->mealLog->delete($u, self::id($p)), 200, true));
        $r->get('/api/v1/health/meal-log', fn () => $this->run(fn (int $u) => $this->svc->mealLog->list($u, self::str('from'), self::str('to'), self::str('limit'), self::str('offset'), self::str('cursor'))));
        $r->post('/api/v1/health/blood-pressure', fn () => $this->run(fn (int $u) => $this->svc->healthLog->logBloodPressure($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/blood-pressure/{id}/update', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $actor = $this->runner->actor();

            return $this->svc->healthLog->updateBloodPressure(
                $u,
                self::id($p),
                $this->runner->body(),
                $actor->kind === 'ai' ? 'ai' : 'user',
                $actor->tool ?? 'update_blood_pressure'
            );
        }, 200, true));
        $r->get('/api/v1/health/blood-pressure', fn () => $this->run(fn (int $u) => $this->svc->healthLog->listBloodPressure(
            $u,
            self::str('from'),
            self::str('to'),
            self::str('limit'),
            self::str('offset'),
            self::str('cursor'),
            self::str('include_hidden') === '1' || self::str('include_hidden') === 'true'
        )));
        $r->post('/api/v1/health/import', fn () => $this->run(function (int $u): array {
            $body = $this->runner->body();
            $body['import'] = true;
            if (!isset($body['source']) || trim((string) $body['source']) === '') {
                throw \Dashboard\Support\ValidationException::withFields(['source' => 'Source is required.']);
            }
            if (\Dashboard\Health\HealthIngest::normalizeSource($body['source']) === 'manual') {
                throw \Dashboard\Support\ValidationException::withFields(['source' => 'Bulk import is for device data. Log a manual reading on its own write.']);
            }

            return (new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock, $this->svc->health))->ingest($u, $body);
        }, 200, true));
        $r->get('/api/v1/health/samples', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthReadings($this->svc->db, $this->svc->clock, new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock, $this->svc->health)))
            ->listSamples($u, self::str('kind'), self::str('from'), self::str('to'), self::str('limit'), self::str('offset'), self::str('cursor'), self::str('include_hidden') === '1' || self::str('include_hidden') === 'true')));
        $r->post('/api/v1/health/readings/hide', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthHide($this->svc->db, $this->svc->clock, new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock, $this->svc->health)))
            ->hide($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/health/readings/restore', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthHide($this->svc->db, $this->svc->clock, new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock, $this->svc->health)))
            ->restore($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/health/glucose', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthReadings($this->svc->db, $this->svc->clock))->logGlucose($u, $this->runner->body()), 201, true));
        $r->get('/api/v1/health/glucose', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthReadings($this->svc->db, $this->svc->clock))
            ->listGlucose($u, self::str('from'), self::str('to'), self::str('limit'), self::str('offset'), self::str('cursor'), self::str('include_hidden') === '1' || self::str('include_hidden') === 'true')));
        $r->post('/api/v1/health/sleep-nights', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthReadings($this->svc->db, $this->svc->clock))->logSleepNight($u, $this->runner->body()), 201, true));
        $r->get('/api/v1/health/sleep-nights', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthReadings($this->svc->db, $this->svc->clock))
            ->listSleepNights($u, self::str('from'), self::str('to'), self::str('limit'), self::str('offset'), self::str('cursor'), self::str('include_hidden') === '1' || self::str('include_hidden') === 'true')));
        $r->post('/api/v1/health/medications', fn () => $this->run(fn (int $u) => $this->svc->healthLog->addMedication($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/medications/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->svc->healthLog->updateMedication($u, self::id($p), $this->runner->body()), 200, true));
        $r->get('/api/v1/health/medications', fn () => $this->run(function (int $u): array {
            $active = self::str('active');
            $flag = $active === null ? null : $active === '1' || $active === 'true';

            return $this->svc->healthLog->listMedications($u, $flag, self::str('limit'), self::str('offset'), self::str('cursor'));
        }));
        $r->post('/api/v1/health/medications/{id}/doses', fn (array $p) => $this->run(fn (int $u) => $this->svc->healthLog->logDose($u, self::id($p), $this->runner->body()), 201, true));
        $r->post('/api/v1/health/appointments', fn () => $this->run(fn (int $u) => $this->svc->healthLog->addAppointment($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/health/appointments/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->svc->healthLog->updateAppointment($u, self::id($p), $this->runner->body()), 200, true));
        $r->get('/api/v1/health/appointments', fn () => $this->run(function (int $u): array {
            $upcoming = self::str('upcoming');

            return $this->svc->healthLog->listAppointments(
                $u,
                $upcoming === '1' || $upcoming === 'true',
                self::str('from'),
                self::str('to'),
                self::str('limit'),
                self::str('offset'),
                self::str('cursor')
            );
        }));

        $r->get('/api/v1/health/setup', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthSummary($this->svc->db, $this->svc->clock))->setup($u)));
        $r->get('/api/v1/health/summary', fn () => $this->run(function (int $u): array {
            $days = (int) (self::str('days') ?? '30');

            return (new \Dashboard\Health\HealthSummary($this->svc->db, $this->svc->clock))->summary(
                $u,
                $days,
                self::str('limit'),
                self::str('offset'),
                self::str('cursor')
            );
        }));
        $r->get('/api/v1/health/history', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthHistory($this->svc->db, $this->svc->clock))
            ->read($u, self::str('metric') ?? 'steps', \Dashboard\Health\HealthHistory::range(self::str('days')))));
        $r->get('/api/v1/health/latest', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthDays($this->svc->db, $this->svc->clock))->latest($u)));
        $r->get('/api/v1/health/days', fn () => $this->run(function (int $u): array {
            $limit = (int) (self::str('limit') ?? '30');

            return (new \Dashboard\Health\HealthDays($this->svc->db, $this->svc->clock))->listDays($u, $limit, self::str('before'));
        }));
        $r->get('/api/v1/health/day/{date}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $asOf = self::str('as_of');

            $hidden = self::str('include_hidden');

            return (new \Dashboard\Health\HealthDays($this->svc->db, $this->svc->clock))->oneDay(
                $u,
                (string) ($p['date'] ?? ''),
                $asOf === '1' || $asOf === 'true',
                self::str('include_superseded') === '1' || self::str('include_superseded') === 'true',
                $hidden === '1' || $hidden === 'true'
            );
        }));
        $r->get('/api/v1/health/board', fn () => $this->run(function (int $u): array {
            $days = (int) (self::str('days') ?? '30');

            return (new \Dashboard\Health\HealthBoard($this->svc->db, $this->svc->clock))->board($u, $days);
        }));
        $r->get('/api/v1/health/board/days', fn () => $this->run(function (int $u): array {
            $limit = (int) (self::str('limit') ?? '12');

            return (new \Dashboard\Health\HealthBoard($this->svc->db, $this->svc->clock))->days($u, $limit, self::str('before'));
        }));
        $r->get('/api/v1/health/board/day/{date}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $asOf = self::str('as_of');

            $hidden = self::str('include_hidden');

            return (new \Dashboard\Health\HealthBoard($this->svc->db, $this->svc->clock))->day(
                $u,
                (string) ($p['date'] ?? ''),
                $asOf === '1' || $asOf === 'true',
                $hidden === '1' || $hidden === 'true'
            );
        }));
        $r->get('/api/v1/health/status-summary', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthBoard($this->svc->db, $this->svc->clock))->statusSummary($u)));
        $r->get('/api/v1/health/display', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthBoard($this->svc->db, $this->svc->clock))->display($u) + ['source_apps' => \Dashboard\Health\HealthSources::seen($this->svc->db, $u)]));
        $r->post('/api/v1/health/display', fn () => $this->run(function (int $u): array {
            return (new \Dashboard\Health\HealthDisplay($this->svc->db))->save($u, $this->runner->body());
        }, 200, true));
        $r->get('/api/v1/health/water', fn () => $this->run(fn (int $u) => $this->drinks()->today($u)));
        $r->post('/api/v1/health/water', fn () => $this->run(function (int $u): array {
            $added = (new \Dashboard\Health\WaterLog($this->svc))->add($u, $this->runner->body());

            return $added + ['drinks' => $this->drinks()->today($u)['drinks']];
        }, 200, true));
        $r->get('/api/v1/health/water/drinks', fn () => $this->run(fn (int $u) => $this->drinks()->history($u, (int) (self::str('days') ?? '30'))));
        $r->post('/api/v1/health/water/drinks', fn () => $this->run(fn (int $u) => $this->drinks()->add($u, $this->runner->body(), $this->logSource()), 200, true));
        $r->post('/api/v1/health/water/drinks/undo', fn () => $this->run(fn (int $u) => $this->drinks()->undo($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/health/water/drinks/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->drinks()->update($u, self::id($p), $this->runner->body()), 200, true));
        $r->post('/api/v1/health/water/drinks/{id}/delete', fn (array $p) => $this->run(fn (int $u) => $this->drinks()->delete($u, self::id($p)), 200, true));
        $r->get('/api/v1/health/bowel', fn () => $this->run(fn (int $u) => $this->bowel()->list($u, self::str('from'), self::str('to'))));
        $r->get('/api/v1/health/bowel/summary', fn () => $this->run(fn (int $u) => $this->bowel()->summary($u, (int) (self::str('days') ?? '7'))));
        $r->get('/api/v1/health/bowel/latest', fn () => $this->run(fn (int $u) => $this->bowel()->latest($u)));
        $r->post('/api/v1/health/bowel', fn () => $this->run(fn (int $u) => $this->bowel()->add($u, $this->runner->body(), $this->logSource()), 200, true));
        $r->post('/api/v1/health/bowel/undo', fn () => $this->run(fn (int $u) => $this->bowel()->undo($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/health/bowel/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->bowel()->update($u, self::id($p), $this->runner->body()), 200, true));
        $r->post('/api/v1/health/bowel/{id}/delete', fn (array $p) => $this->run(fn (int $u) => $this->bowel()->delete($u, self::id($p)), 200, true));
        $r->get('/api/v1/health/pee', fn () => $this->run(fn (int $u) => $this->pee()->list($u, self::str('from'), self::str('to'))));
        $r->get('/api/v1/health/pee/summary', fn () => $this->run(fn (int $u) => $this->pee()->summary($u, (int) (self::str('days') ?? '7'))));
        $r->post('/api/v1/health/pee', fn () => $this->run(fn (int $u) => $this->pee()->add($u, $this->runner->body(), $this->logSource()), 200, true));
        $r->post('/api/v1/health/pee/{id}/update', fn (array $p) => $this->run(fn (int $u) => $this->pee()->update($u, self::id($p), $this->runner->body()), 200, true));
        $r->post('/api/v1/health/pee/{id}/delete', fn (array $p) => $this->run(fn (int $u) => $this->pee()->delete($u, self::id($p)), 200, true));
        $r->get('/api/v1/health/trends', fn () => $this->run(function (int $u): array {
            $days = (int) (self::str('days') ?? '30');

            return (new \Dashboard\Health\HealthSummary($this->svc->db, $this->svc->clock))->summary(
                $u,
                $days,
                self::str('limit'),
                self::str('offset'),
                self::str('cursor')
            );
        }));
        $r->get('/api/v1/health/ingest', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock))->status($u)));
        $r->post('/api/v1/health/ingest', fn () => $this->run(function (int $u): array {
            $ingest = new \Dashboard\Health\HealthIngest($this->svc->db, $this->svc->clock);
            // An import that fails is not the phone failing.
            $remember = function (string $text) use ($ingest, $u): void {
                if (!\Dashboard\Health\HealthIngest::isImport($this->runner->body())) {
                    $ingest->rememberError($u, $text);
                }
            };
            try {
                $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
                if ($length > \Dashboard\Health\HealthIngest::MAX_BYTES) {
                    throw \Dashboard\Support\ValidationException::withFields(['body' => 'The batch is larger than 1 MB.']);
                }

                $body = $this->runner->body();
                if (isset($body['source']) && \Dashboard\Health\HealthIngest::normalizeSource($body['source']) === 'manual') {
                    throw \Dashboard\Support\ValidationException::withFields(['source' => 'Bulk writes are for device data. Log a manual reading on its own write.']);
                }

                return $ingest->ingest($u, $body);
            } catch (\Dashboard\Support\ValidationException $e) {
                try {
                    $remember($e->getMessage());
                } catch (\Throwable) {
                }
                throw $e;
            } catch (\Throwable $e) {
                // last_error lets the Health page show the setup card after a failed ingest.
                try {
                    $remember('Health ingest failed.');
                } catch (\Throwable) {
                }
                throw $e;
            }
        }, 200, true));
        $r->get('/api/v1/strava/status', fn () => $this->run(fn () => (new \Dashboard\Health\StravaSettings($this->svc->db))->view()));
        $r->get('/api/v1/strava/activities', fn () => $this->run(function (int $u): array {
            $days = \Dashboard\Health\HealthHistory::range(self::str('days'));
            $from = $days === 0 ? '1970-01-01' : (new \DateTimeImmutable($this->svc->clock->today()))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
            $summary = new \Dashboard\Health\HealthSummary($this->svc->db, $this->svc->clock);

            return $summary->activities($u, $from, self::str('limit') ?? 12, self::str('offset'), self::str('cursor')) + ['week' => $summary->week($u)];
        }));
        $r->post('/api/v1/strava/sync', fn () => $this->run(fn (int $u) => (new \Dashboard\Health\StravaService($this->svc->db, $this->svc->clock))->sync($u), 200, true));
        $r->post('/api/v1/strava/history', fn () => $this->run(function (int $u): array {
            $before = $this->runner->body()['before'] ?? null;
            if ($before !== null && !is_int($before)) {
                throw new \Dashboard\Support\ValidationException('before is a time in seconds, from the last answer.');
            }

            return (new \Dashboard\Health\StravaService($this->svc->db, $this->svc->clock))->history($u, $before);
        }, 200, true));
        $r->post('/api/v1/strava/disconnect', fn () => $this->run(function (int $u): array {
            $confirm = ($this->runner->body()['confirm'] ?? false) === true;

            return (new \Dashboard\Health\StravaService($this->svc->db, $this->svc->clock))->disconnect($u, $confirm);
        }, 200, true));
        $r->post('/api/v1/strava/subscription/delete', fn () => $this->run(function (int $u): array {
            $confirm = ($this->runner->body()['confirm'] ?? false) === true;

            return (new \Dashboard\Health\StravaService($this->svc->db, $this->svc->clock))->deleteSubscription($u, $confirm);
        }, 200, true));

        $r->get('/api/v1/home/status', fn () => $this->run(fn () => (new HomeStatus($this->svc->db))->status()));
        $r->get('/api/v1/mail/status', fn () => $this->run(fn () => [
            'connected' => false,
            'detail'    => 'Mail is not connected on this server.',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function compose(int $userId): array
    {
        $out = $this->svc->briefs->compose($userId);
        $agent = $this->briefAgent();
        if ($agent !== null) {
            $out['open_handoffs'] = $this->svc->handoffs->openForAgent($userId, $agent);
        }

        return $out;
    }

    /** Open handoffs on a morning brief belong to the calling key, and only when that key can read them. */
    private function briefAgent(): ?string
    {
        if ($this->runner->actor()->kind !== 'ai') {
            return null;
        }
        $granted = $this->runner->grantedScopes();
        if (is_array($granted) && !Scope::allows($granted, 'handoffs:read')) {
            return null;
        }

        return AgentName::identity(true, $this->runner->tokenName(), '');
    }

    private static function str(string $name): ?string
    {
        $value = $_GET[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, string> $params */
    private static function id(array $params): int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new \Dashboard\Support\NotFoundException('Not found.');
        }

        return $id;
    }

    private function requireAdmin(int $userId, string $message): void
    {
        $flag = $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]);
        if ((int) $flag !== 1) {
            throw new \Dashboard\Support\ForbiddenException($message);
        }
    }

    private function drinks(): \Dashboard\Health\DrinkLog
    {
        return new \Dashboard\Health\DrinkLog($this->svc);
    }

    private function bowel(): \Dashboard\Health\BowelLog
    {
        return new \Dashboard\Health\BowelLog($this->svc->db, $this->svc->clock);
    }

    private function pee(): \Dashboard\Health\PeeLog
    {
        return new \Dashboard\Health\PeeLog($this->svc->db, $this->svc->clock);
    }

    /** A person's own tap, on a page or the phone, is manual. The phone sends a client id with each tap. */
    private function logSource(): string
    {
        return $this->runner->actor()->kind === 'ai' && !isset($this->runner->body()['client_id']) ? 'mcp' : 'manual';
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false): void
    {
        $this->runner->run($fn, $status, $mutating);
    }
}
