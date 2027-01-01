<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Automation\Actions;
use Dashboard\Automation\AutomationRules;
use Dashboard\Automation\Conditions;
use Dashboard\Automation\AutomationRunner;
use Dashboard\Automation\AutomationUpgrade;
use Dashboard\Automation\Facts;
use Dashboard\Config;
use Dashboard\Flight\FlightWatchRepository;
use Dashboard\Home\HomeStates;
use Dashboard\Location\LocationService;
use Dashboard\Location\TravelMap;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

final class LocationRulesTest extends PgsqlTestCase
{
    private const HOME = '40.0, -100.0';

    private const OFFICE = '40.2, -100.0';

    private int $user;

    private int $other;

    /** @var list<array<string, mixed>>|null what Home Assistant answers */
    private ?array $states = [];

    /** @var list<array<string, mixed>> salvos and Home Assistant actions that were done */
    private array $done = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        foreach (['user' => ['ada', 1], 'other' => ['bob', 0]] as $key => [$name, $admin]) {
            $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, 'h', ?)", [$name, $name . '@x', $admin]);
            $this->$key = (int) $this->db->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    private function clock(string $local): Clock
    {
        return new Clock('America/Chicago', (new \DateTimeImmutable($local, new \DateTimeZone('America/Chicago')))->setTimezone(new \DateTimeZone('UTC')));
    }

    private function location(string $local): LocationService
    {
        return new LocationService($this->db, $this->clock($local), $this->home());
    }

    private function home(): HomeStates
    {
        return new HomeStates($this->db, fn (): ?array => $this->states);
    }

    private function runner(string $local): AutomationRunner
    {
        $clock = $this->clock($local);
        $real = new Actions($this->db, $clock);

        return new AutomationRunner($this->db, Facts::fromDatabase($this->db, $clock, $this->home()), function (int $userId, array $step, string $why) use ($real): mixed {
            if (($step['slug'] ?? '') === 'broken') {
                throw new \RuntimeException('Wake Hub did not answer');
            }
            if (!in_array($step['do'], ['home', 'salvo', 'wake', 'ai'], true)) {
                return $real->run($userId, $step, $why);
            }
            $this->done[] = $step;

            return $step['do'] === 'ai' ? ['text' => 'It is warm.'] : null;
        });
    }

    /** The phone says it is somewhere at this local time, and the rules hear of it. */
    private function phone(string $local, float $latitude, float $longitude = -100.0, int $accuracy = 20): array
    {
        $at = $this->clock($local)->now()->format('Y-m-d\TH:i:s\Z');
        $added = $this->location($local)->add($this->user, ['points' => [['latitude' => $latitude, 'longitude' => $longitude, 'accuracy_m' => $accuracy, 'at' => $at]]]);

        return $added + $this->runner($local)->moved($this->user, $added['events']);
    }

    /** @return array{0: int, 1: int} home and office */
    private function places(): array
    {
        $location = $this->location('2027-01-04 06:00');

        return [
            $location->savePlace($this->user, null, ['name' => 'Home', 'kind' => 'home', 'where' => self::HOME])['place']['id'],
            $location->savePlace($this->user, null, ['name' => 'Office', 'kind' => 'office', 'where' => self::OFFICE])['place']['id'],
        ];
    }

    private function rule(array $input, ?callable $can = null): array
    {
        return $this->rules()->save($this->user, null, $input, $can ?? static fn (): bool => true)['automation'];
    }

    private function rules(string $local = '2027-01-04 06:00'): AutomationRules
    {
        return new AutomationRules($this->db, Facts::fromDatabase($this->db, $this->clock($local), $this->home()));
    }

    private function told(): array
    {
        return array_column($this->db->fetchAll('SELECT title FROM notifications WHERE user_id = ? ORDER BY id', [$this->user]), 'title');
    }

    public function testLeavingHomeRunsARuleOnce(): void
    {
        [$home, $office] = $this->places();
        $rule = $this->rule([
            'triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]],
            'steps' => [['do' => 'home', 'entity_id' => 'light.kitchen', 'service' => 'light.turn_off', 'name' => 'Kitchen', 'just_do' => true], ['do' => 'todo', 'title' => 'Check the mail', 'just_do' => true], ['do' => 'notify', 'title' => 'You left']],
        ]);
        self::assertSame(['I leave Home'], $rule['when']);
        self::assertSame(['turn off Kitchen', 'add the todo "Check the mail"', 'tell me "You left"'], $rule['does']);

        self::assertSame([], $this->phone('2027-01-04 07:00', 40.0)['events']);
        self::assertSame([], $this->done);
        $left = $this->phone('2027-01-04 08:00', 40.1);
        self::assertSame([['who' => 'me', 'kind' => 'leave', 'place_id' => $home]], $left['events']);
        self::assertSame([1, 0], [$left['ran'], $left['failed']]);
        self::assertSame('light.kitchen', $this->done[0]['entity_id']);
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM user_todo_items WHERE title = 'Check the mail' AND due_date = '2027-01-04'"));
        self::assertContains('You left', $this->told());
        self::assertSame(0, $this->phone('2027-01-04 08:05', 40.12)['ran']);

        $at = $this->phone('2027-01-04 08:30', 40.2);
        self::assertSame([['who' => 'me', 'kind' => 'arrive', 'place_id' => $office]], $at['events']);
        self::assertSame('Office', $this->location('2027-01-04 08:31')->now($this->user)['people'][0]['place']);
        $list = $this->rules()->list($this->user)['automations'][0];
        self::assertTrue($list['last_run']['ok']);
        self::assertSame('I leave Home', $list['last_run']['why']);
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM audit_events WHERE action = 'run' AND detail->>'entity' = 'automation'"));
    }

    public function testTheSamePointsSentAgainChangeNothing(): void
    {
        [$home] = $this->places();
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'cooldown_minutes' => 0, 'steps' => [['do' => 'notify', 'title' => 'Left']]]);
        $this->phone('2027-01-04 07:00', 40.0);
        self::assertSame(1, $this->phone('2027-01-04 08:00', 40.1)['ran']);
        $again = $this->phone('2027-01-04 08:00', 40.1);
        self::assertSame([0, []], [$again['stored'], $again['events']]);
        self::assertSame(['Left'], $this->told());
    }

    public function testOldPointsGoOnTheMapAndRunNothing(): void
    {
        [$home] = $this->places();
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'steps' => [['do' => 'notify', 'title' => 'Left']]]);
        $points = [
            ['latitude' => 40.0, 'longitude' => -100.0, 'at' => '2027-01-04T07:00:00-06:00', 'accuracy_m' => 10],
            ['latitude' => 41.0, 'longitude' => -100.0, 'at' => '2027-01-04T09:00:00-06:00', 'accuracy_m' => 10],
            ['latitude' => 41.0, 'longitude' => -100.0, 'at' => '2028-01-04T09:00:00-06:00', 'accuracy_m' => 10],
            ['latitude' => 41.5, 'longitude' => -100.0, 'at' => '2027-01-04T09:30:00-06:00', 'accuracy_m' => 9000],
        ];
        $added = $this->location('2027-01-04 12:00')->add($this->user, ['points' => $points]);
        self::assertSame(['stored' => 2, 'events' => []], $added);
        self::assertSame('Away', $this->location('2027-01-04 12:00')->now($this->user)['people'][0]['place']);
        self::assertFalse($this->location('2027-01-04 12:00')->isAt($this->user, 'me', $home));
        self::assertNull($this->location('2027-01-04 12:00')->isAt($this->user, 'car', $home));
    }

    public function testBadPointsAreRefused(): void
    {
        foreach ([[], ['points' => []], ['points' => 'x'], ['points' => [['latitude' => 91, 'longitude' => 0, 'at' => '2027-01-04T07:00:00Z']]], ['points' => [['latitude' => 1, 'longitude' => 0, 'at' => '2027-01-04 07:00']]], ['points' => ['x']]] as $body) {
            try {
                $this->location('2027-01-04 12:00')->add($this->user, $body);
                self::fail(json_encode($body) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM location_points'));
    }

    public function testAWaitIsCalledOffByComingBack(): void
    {
        [$home] = $this->places();
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home, 'for_minutes' => 10]], 'steps' => [['do' => 'notify', 'title' => 'Gone']]]);
        $this->phone('2027-01-04 07:00', 40.0);
        self::assertSame(0, $this->phone('2027-01-04 08:00', 40.1)['ran']);
        $this->phone('2027-01-04 08:04', 40.0);
        self::assertSame(0, $this->runner('2027-01-04 08:12')->tick()['ran']);
        self::assertSame(0, $this->phone('2027-01-04 09:00', 40.1)['ran']);
        self::assertSame(0, $this->runner('2027-01-04 09:08')->tick()['ran']);
        self::assertSame(1, $this->runner('2027-01-04 09:10')->tick()['ran']);
        self::assertSame(0, $this->runner('2027-01-04 09:12')->tick()['ran']);
        self::assertSame(['Gone'], $this->told());
    }

    public function testConditionsHoldARuleBack(): void
    {
        [$home, $office] = $this->places();
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'only_if' => ['kind' => 'between', 'after' => '22:00', 'before' => '06:00'], 'steps' => [['do' => 'notify', 'title' => 'Night']]]);
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'only_if' => ['kind' => 'days', 'days' => [1]], 'steps' => [['do' => 'notify', 'title' => 'Monday']]]);
        $car = $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'only_if' => ['kind' => 'place', 'who' => 'car', 'place_id' => $office, 'there' => false], 'steps' => [['do' => 'notify', 'title' => 'Car']]]);
        self::assertSame('the car is not at Office', $car['only']);
        $this->phone('2027-01-04 07:00', 40.0);
        $this->phone('2027-01-04 08:00', 40.1);
        // It is Monday morning, and nobody knows where the car is.
        self::assertSame(['Monday'], $this->told());
        $this->phone('2027-01-05 01:00', 40.0);
        $this->phone('2027-01-05 02:00', 40.1);
        self::assertSame(['Monday', 'Night'], $this->told());
    }

    public function testHomeAssistantMovesTheCarAndThePerson(): void
    {
        [$home] = $this->places();
        ToolPrefs::save($this->db, $this->user, 'location', ['person_entity' => 'person.ada', 'car_entity' => 'device_tracker.car']);
        $this->rule(['triggers' => [['kind' => 'arrive', 'who' => 'car', 'place_id' => $home]], 'steps' => [['do' => 'salvo', 'slug' => 'garage-on', 'just_do' => true]]]);
        $car = static fn (string $at, float $latitude, string $state = 'not_home'): array => ['entity_id' => 'device_tracker.car', 'state' => $state, 'last_updated' => $at, 'attributes' => ['latitude' => $latitude, 'longitude' => -100.0, 'gps_accuracy' => 10]];
        // A person seen only by Wi-Fi has no position, and Home Assistant still says home.
        $this->states = [$car('2027-01-04T14:00:00+00:00', 40.1), ['entity_id' => 'person.ada', 'state' => 'home', 'last_updated' => '2027-01-04T14:00:00+00:00', 'attributes' => []]];
        self::assertSame(0, $this->runner('2027-01-04 08:01')->tick()['ran']);
        self::assertSame(['Home', 'Away', null], array_column($this->location('2027-01-04 08:01')->now($this->user)['people'], 'place'));
        $this->states = [$car('2027-01-04T14:03:00+00:00', 40.0, 'home')];
        self::assertSame(1, $this->runner('2027-01-04 08:04')->tick()['ran']);
        self::assertSame([['do' => 'salvo', 'slug' => 'garage-on', 'just_do' => true]], $this->done);
        self::assertSame(0, $this->runner('2027-01-04 08:06')->tick()['ran']);
        // No answer changes nothing.
        $this->states = null;
        self::assertSame(0, $this->runner('2027-01-04 08:20')->tick()['ran']);
        self::assertTrue($this->location('2027-01-04 08:20')->isAt($this->user, 'car', $home));
    }

    public function testATimeRuleRunsOnceADay(): void
    {
        $rule = $this->rule(['triggers' => [['kind' => 'time', 'at' => '17:30', 'days' => [1, 2, 3, 4, 5]]], 'steps' => [['do' => 'notify', 'title' => 'Go home']]]);
        self::assertSame(['it is 5:30 PM on a weekday'], $rule['when']);
        $this->db->execute("UPDATE automations SET saved_at = '2027-01-01 00:00:00'");
        self::assertSame(0, $this->runner('2027-01-04 17:29')->tick()['ran']);
        self::assertSame(1, $this->runner('2027-01-04 17:31')->tick()['ran']);
        self::assertSame(0, $this->runner('2027-01-04 17:33')->tick()['ran']);
        // Half an hour late is too late, and Saturday is not a weekday.
        self::assertSame(0, $this->runner('2027-01-05 18:00')->tick()['ran']);
        self::assertSame(0, $this->runner('2027-01-09 17:31')->tick()['ran']);
        // One saved after its time today waits for tomorrow.
        $this->db->execute("UPDATE automations SET saved_at = '2027-01-06 23:32:00'");
        self::assertSame(0, $this->runner('2027-01-06 17:34')->tick()['ran']);
    }

    public function testAnAlertCanSetOffARule(): void
    {
        $this->db->execute("INSERT INTO alert_rules (user_id, name, reading, reading_label, test, threshold) VALUES (?, 'Freezer warm', 'x', 'Freezer', 'above', 1)", [$this->user]);
        $alert = (int) $this->db->lastInsertId();
        $this->db->execute("UPDATE alert_rules SET state = 'firing' WHERE id = ?", [$alert]);
        $this->rule(['triggers' => [['kind' => 'alert', 'alert_id' => $alert]], 'steps' => [['do' => 'salvo', 'slug' => 'freezer', 'just_do' => true]], 'cooldown_minutes' => 0]);
        self::assertSame(0, $this->runner('2027-01-04 08:00')->tick()['ran']);
        $this->db->execute("UPDATE alert_rules SET state = 'ok' WHERE id = ?", [$alert]);
        self::assertSame(0, $this->runner('2027-01-04 08:02')->tick()['ran']);
        $this->db->execute("UPDATE alert_rules SET state = 'firing' WHERE id = ?", [$alert]);
        self::assertSame(1, $this->runner('2027-01-04 08:04')->tick()['ran']);
        self::assertSame(0, $this->runner('2027-01-04 08:06')->tick()['ran']);
    }

    /** @return list<array<string, mixed>> */
    private static function room(string $state): array
    {
        return [['entity_id' => 'binary_sensor.den', 'state' => $state, 'attributes' => ['friendly_name' => 'Den', 'device_class' => 'occupancy']]];
    }

    public function testARoomSensorSetsOffARule(): void
    {
        $this->states = self::room('on');
        $rule = $this->rule(['triggers' => [['kind' => 'reading', 'key' => 'ha|binary_sensor.den|state', 'value' => 'Empty', 'for_minutes' => 5]], 'steps' => [['do' => 'salvo', 'slug' => 'den-off', 'just_do' => true]]]);
        self::assertSame(['Den is Empty for 5 minutes', 0], [$rule['when'][0], $rule['cooldown_minutes']]);
        $tick = fn (string $at, ?array $states): int => [$this->states = $states, $this->runner('2027-01-04 ' . $at)->tick()['ran']][1];
        self::assertSame(0, $tick('08:00', self::room('off')), 'the first look only learns');
        self::assertSame(0, $tick('08:02', self::room('on')));
        self::assertSame(0, $tick('08:04', self::room('off')));
        self::assertSame(0, $tick('08:06', self::room('on')), 'back before the wait was over');
        self::assertSame(0, $tick('08:12', self::room('off')));
        // No answer when the wait is over does not lose the rule, and does not run it.
        self::assertSame(0, $tick('08:18', null));
        self::assertSame(0, $tick('08:20', self::room('unavailable')));
        self::assertSame(1, $tick('08:22', self::room('off')));
        self::assertSame(0, $tick('08:24', self::room('off')));
        self::assertSame(0, $tick('08:26', self::room('on')));
        self::assertSame(0, $tick('08:28', self::room('off')));
        self::assertSame(1, $tick('08:34', self::room('off')), 'leaving again soon after counts');
        self::assertCount(2, $this->done);
        // Someone who is no longer an admin does not read Home Assistant through an old rule.
        $tick('08:36', self::room('on'));
        $tick('08:38', self::room('off'));
        $this->db->execute('UPDATE users SET is_admin = 0 WHERE id = ?', [$this->user]);
        self::assertSame(0, $tick('08:44', self::room('off')));
    }

    public function testARoomCanBeAConditionAndIsCheckedWhenPicked(): void
    {
        [$home] = $this->places();
        $this->states = self::room('on');
        $rule = $this->rule(['triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $home]], 'only_if' => ['kind' => 'reading', 'key' => 'ha|binary_sensor.den|state', 'value' => 'Occupied'], 'cooldown_minutes' => 0, 'steps' => [['do' => 'notify', 'title' => 'Hi']]]);
        self::assertSame('Den is Occupied', $rule['only']);
        $go = function (string $hour, ?array $states): int {
            $this->phone('2027-01-04 ' . $hour . ':00', 40.1);
            $this->states = $states;

            return $this->phone('2027-01-04 ' . $hour . ':30', 40.0)['ran'];
        };
        self::assertSame([1, 0, 0], [$go('08', self::room('on')), $go('09', self::room('off')), $go('10', null)]);

        // Home Assistant is down: the rule can still be turned off, and a new sensor cannot be picked.
        $rules = $this->rules();
        self::assertFalse($rules->save($this->user, $rule['id'], ['enabled' => false], static fn (): bool => true)['automation']['enabled']);
        $act = [['do' => 'todo', 'title' => 'x']];
        foreach ([[null, 'binary_sensor.den', 'Empty'], [self::room('on'), 'binary_sensor.den', 'Detected'], [self::room('on'), 'binary_sensor.gone', 'Empty'], [self::room('on'), ['x'], 'Empty']] as [$states, $id, $is]) {
            $this->states = $states;
            try {
                $this->rule(['triggers' => [['kind' => 'reading', 'key' => is_string($id) ? 'ha|' . $id . '|state' : $id, 'value' => $is]], 'steps' => $act]);
                self::fail(json_encode([$id, $is]) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $this->states = self::room('on');
        $body = ['triggers' => [['kind' => 'reading', 'key' => 'ha|binary_sensor.den|state', 'value' => 'Empty']], 'steps' => $act];
        foreach ([[$this->user, static fn (string $scope): bool => $scope !== 'homeassistant:read'], [$this->other, static fn (): bool => true]] as [$who, $can]) {
            try {
                $rules->save($who, null, $body, $can);
                self::fail('A rule reads Home Assistant without the right to.');
            } catch (ForbiddenException) {
            }
        }
        $entity = $this->rules()->options($this->user, static fn (): bool => true)['entities'][0];
        self::assertSame(['binary_sensor.den', 'Den', ['Occupied', 'Empty'], 'Occupied'], [$entity['id'], $entity['name'], $entity['choices'], $entity['now']]);
    }

    public function testOneFailedActionDoesNotStopTheRest(): void
    {
        $rule = $this->rule(['triggers' => [['kind' => 'time', 'at' => '09:00']], 'name' => 'Morning', 'steps' => [['do' => 'salvo', 'slug' => 'broken', 'just_do' => true], ['do' => 'notify', 'title' => 'Up']]]);
        $ran = $this->runner('2027-01-04 08:00')->runNow($this->user, $rule['id'], true);
        self::assertFalse($ran['ok']);
        self::assertSame(['Wake Hub did not answer', ''], array_column($ran['results'], 'error'));
        self::assertSame(['Up', '"Morning" did not finish'], $this->told());
    }

    public function testStepsAreCheckedAndNeedTheScopesOfWhatTheyDo(): void
    {
        $this->states = self::room('on');
        $todo = ['do' => 'todo', 'title' => 'x'];
        $den = ['kind' => 'reading', 'key' => 'ha|binary_sensor.den|state', 'value' => 'Empty'];
        foreach ([
            [['do' => 'home', 'entity_id' => 'light.a/../../x', 'service' => 'light.turn_on']],
            [['do' => 'home', 'entity_id' => '{trigger.value}', 'service' => 'light.turn_on']],
            [['do' => 'home', 'service' => 'lock.unlock', 'data' => ['entity_id' => '{trigger.value}']]],
            [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'data' => ['code' => '1234']]],
            [['do' => 'salvo', 'slug' => '../x']], [['do' => 'exec']], [['do' => ['notify']]], [],
            [['do' => 'wait']], [['do' => 'repeat', 'times' => 51, 'steps' => [$todo]]], [['do' => 'block', 'block_id' => 9]],
            [['do' => 'if', 'cases' => [['when' => ['kind' => 'nope'], 'steps' => [$todo]]]]], [['do' => 'if', 'cases' => [['when' => $den, 'steps' => []]]]],
            [['do' => 'notify', 'title' => 'x', 'web' => false, 'phone' => false]],
            [['do' => 'ai', 'ask' => 'x', 'save_as' => 'trigger']],
            [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/money/transactions']], [['do' => 'api', 'method' => 'GET', 'path' => '/api/v1/settings/system']],
            [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/system/deploy']], [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/tokens']], [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/todos/../tokens']],
            [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/fs/write']], [['do' => 'api', 'method' => 'POST', 'path' => '/api/v1/automations']],
            array_fill(0, 61, $todo),
        ] as $steps) {
            try {
                $this->rule(['steps' => $steps]);
                self::fail(json_encode($steps) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        foreach ([['kind' => 'arrive', 'who' => 'me', 'place_id' => 999], ['kind' => 'time', 'at' => '25:00'], ['kind' => 'time', 'at' => '09:00', 'days' => [8]], ['kind' => 'sun', 'is' => 'set'], ['kind' => 'every', 'minutes' => 1], ['kind' => 'event', 'type' => 'state_changed'], 'x', null] as $trigger) {
            try {
                $this->rule(['triggers' => [$trigger], 'steps' => [$todo]]);
                self::fail(json_encode($trigger) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $lock = [['do' => 'if', 'cases' => [['when' => $den, 'steps' => [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'name' => 'Front door', 'confirm' => true]]]]]];
        self::assertSame(['(if Den is Empty: unlock Front door (asks first))'], $this->rule(['steps' => $lock])['does']);
        $rules = $this->rules();
        $block = $rules->saveBlock($this->user, null, ['name' => 'Door', 'steps' => $lock], static fn (): bool => true)['block'];
        $few = static fn (string $scope): bool => $scope !== 'homeassistant:write';
        $mine = $this->rule(['steps' => $lock]);
        // A key that may not lock cannot reach a lock in an if, in a block, by switching one on, or through a text.
        foreach ([
            fn () => $this->rule(['steps' => $lock], $few),
            fn () => $this->rule(['steps' => [['do' => 'block', 'block_id' => $block['id']]]], $few),
            fn () => $rules->save($this->user, $mine['id'], ['enabled' => true], $few),
            fn () => $rules->allowed($this->user, $mine['id'], $few),
            fn () => $rules->saveBlock($this->user, $block['id'], ['about' => 'x'], $few),
            fn () => $this->rule(['steps' => [['do' => 'notify', 'title' => '{ha|binary_sensor.den|state}']]], static fn (string $scope): bool => $scope !== 'homeassistant:read'),
            fn () => $this->rule(['steps' => [['do' => 'api', 'method' => 'GET', 'path' => '/api/v1/health/water']]], static fn (string $scope): bool => $scope !== 'health:read'),
            fn () => $rules->save($this->other, null, ['steps' => $lock], static fn (): bool => true),
            fn () => $rules->save($this->other, null, ['steps' => [['do' => 'api', 'method' => 'GET', 'path' => '/api/v1/todos']]], static fn (): bool => true),
        ] as $i => $try) {
            try {
                $try();
                self::fail('Case ' . $i . ' was allowed.');
            } catch (ForbiddenException) {
            }
        }
        self::assertSame([], $rules->list($this->other)['automations']);
    }

    public function testPlaces(): void
    {
        [$home] = $this->places();
        $location = $this->location('2027-01-04 08:00');
        foreach ([['name' => 'home', 'where' => self::HOME], ['name' => 'Two', 'kind' => 'home', 'where' => self::HOME], ['name' => 'X'], ['name' => 'X', 'where' => 'Main Street'], ['name' => 'X', 'here' => true], ['name' => 'X', 'where' => self::HOME, 'radius_m' => 5]] as $bad) {
            try {
                $location->savePlace($this->user, null, $bad);
                self::fail(json_encode($bad) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $this->phone('2027-01-04 07:00', 41.0);
        $gym = $location->savePlace($this->user, null, ['name' => 'Gym', 'here' => true])['place'];
        self::assertSame(41.0, $gym['latitude']);
        self::assertSame('Gym', $location->now($this->user)['people'][0]['place']);
        $rule = $this->rule(['triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $gym['id']]], 'steps' => [['do' => 'todo', 'title' => 'x']]]);
        try {
            $location->deletePlace($this->user, $gym['id'], true);
            self::fail('A place a rule uses was deleted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString($rule['name'], $e->fields()['place']);
        }
        $this->rules()->delete($this->user, $rule['id'], true);
        $location->deletePlace($this->user, $gym['id'], true);
        self::assertSame('Away', $location->now($this->user)['people'][0]['place']);
        $this->expectException(NotFoundException::class);
        $location->deletePlace($this->other, $home, true);
    }

    public function testHomeIsAlsoInTheCityAroundIt(): void
    {
        [$home] = $this->places();
        $town = $this->location('2027-01-04 06:00')->savePlace($this->user, null, ['name' => 'Town', 'where' => self::HOME, 'radius_m' => 8047])['place']['id'];
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $town]], 'steps' => [['do' => 'notify', 'title' => 'Left town']]]);
        $this->rule(['triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]], 'only_if' => ['kind' => 'place', 'who' => 'me', 'place_id' => $town], 'steps' => [['do' => 'notify', 'title' => 'Out in town']]]);

        $this->phone('2027-01-04 07:00', 40.0);
        $me = $this->location('2027-01-04 07:01')->now($this->user)['people'][0];
        self::assertSame(['Home', ['Town']], [$me['place'], $me['also']]);

        // Out of the house and still in town: only home was left.
        self::assertSame([['who' => 'me', 'kind' => 'leave', 'place_id' => $home]], $this->phone('2027-01-04 08:00', 40.03)['events']);
        $me = $this->location('2027-01-04 08:01')->now($this->user)['people'][0];
        self::assertSame(['Town', []], [$me['place'], $me['also']]);
        // Home again does not leave or enter the town.
        self::assertSame([['who' => 'me', 'kind' => 'arrive', 'place_id' => $home]], $this->phone('2027-01-04 09:00', 40.0)['events']);
        self::assertSame([$home, $town], array_column($this->phone('2027-01-04 10:00', 40.1)['events'], 'place_id'));
        self::assertSame(['Out in town', 'Left town'], $this->told());
        self::assertSame('Away', $this->location('2027-01-04 10:01')->now($this->user)['people'][0]['place']);
    }

    public function testARowFromBeforePlacesOverlappedRunsNothingByItself(): void
    {
        [$home] = $this->places();
        $this->phone('2027-01-04 07:00', 40.0);
        $town = $this->location('2027-01-04 07:01')->savePlace($this->user, null, ['name' => 'Town', 'where' => self::HOME, 'radius_m' => 8047])['place']['id'];
        $this->db->execute('UPDATE location_now SET inside = NULL');
        self::assertTrue($this->location('2027-01-04 07:02')->isAt($this->user, 'me', $home));
        self::assertSame([], $this->phone('2027-01-04 08:00', 40.0)['events']);
        self::assertTrue($this->location('2027-01-04 08:01')->isAt($this->user, 'me', $town));
    }

    public function testACityIsAPlaceOfItsSize(): void
    {
        $location = $this->location('2027-01-04 08:00');
        $city = $location->savePlace($this->user, null, ['name' => 'Work trips', 'where' => 'Nashville, TN'])['place'];
        self::assertSame([36.166, -86.784, 24140], [$city['latitude'], $city['longitude'], $city['radius_m']]);
        self::assertSame(160934, $location->savePlace($this->user, $city['id'], ['radius_m' => 160934])['place']['radius_m']);
        foreach (['where' => ['where' => 'Springfield'], 'radius_m' => ['radius_m' => 160935]] as $field => $bad) {
            try {
                $location->savePlace($this->user, $city['id'], $bad);
                self::fail($field . ' was accepted');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->fields());
            }
        }
    }

    public function testHistoryIsPrunedAndForgotten(): void
    {
        $this->phone('2027-01-04 07:00', 40.0);
        $this->phone('2027-01-10 07:00', 41.0);
        $location = $this->location('2027-02-05 08:00');
        ToolPrefs::save($this->db, $this->user, 'location', ['keep_days' => 0]);
        self::assertSame(0, $location->prune($this->user));
        ToolPrefs::save($this->db, $this->user, 'location', ['keep_days' => 30]);
        self::assertSame(1, $location->prune($this->user));
        self::assertSame(0, $location->forget($this->user, '2027-01-10', true)['deleted']);
        try {
            $location->forget($this->user, null, false);
            self::fail('Forgetting needs confirm.');
        } catch (ValidationException) {
        }
        self::assertSame(1, $location->forget($this->user, null, true)['deleted']);
        self::assertFalse($location->now($this->user)['people'][0]['known']);
    }

    public function testTheMapHasFlightsHotelsAndThePhone(): void
    {
        $map = new TravelMap($this->db, $this->clock('2027-01-20 08:00'));
        $map->addFlight($this->user, ['origin' => 'khsv', 'dest' => 'BNA', 'flown_on' => '2026-12-30', 'ident' => 'aa 12']);
        $map->addFlight($this->user, ['origin' => 'HSV', 'dest' => 'BNA', 'flown_on' => '2026-12-30', 'ident' => 'AA12']);
        $map->addFlight($this->user, ['origin' => 'BNA', 'dest' => 'LHR', 'flown_on' => '2027-01-02']);
        $stay = $map->saveStay($this->user, null, ['name' => 'Inn', 'airport' => 'bna', 'check_in' => '2026-12-30', 'check_out' => '2027-01-02'])['stay'];
        self::assertSame(['airport', 3], [$stay['placed_by'], $stay['nights']]);
        $this->phone('2026-12-31 02:00', 36.2, -86.7);
        $this->phone('2026-12-31 14:00', 35.0, -86.0);

        $all = $map->read($this->user, null);
        self::assertSame([2027, 2026], $all['years']);
        self::assertSame(['flights' => 2, 'airports' => 3, 'countries' => 2, 'nights' => 3], array_diff_key($all['totals'], ['miles' => 0]));
        self::assertEqualsWithDelta(4300, $all['totals']['miles'], 150);
        self::assertSame('phone', $all['stays'][0]['placed_by']);
        self::assertEqualsWithDelta(36.2, $all['stays'][0]['latitude'], 0.001);
        self::assertCount(2, $all['visited']);
        self::assertSame([1, 2], [$map->read($this->user, 2027)['totals']['nights'], $map->read($this->user, 2026)['totals']['nights']]);
        self::assertSame('typed', $map->saveStay($this->user, $stay['id'], ['where' => '36.1, -86.8'])['stay']['placed_by']);
        self::assertSame('typed', $map->saveStay($this->user, $stay['id'], ['city' => 'Nashville'])['stay']['placed_by']);
        self::assertSame('phone', $map->saveStay($this->user, $stay['id'], ['where' => ''])['stay']['placed_by']);
        self::assertSame(0, $map->read($this->other, null)['totals']['flights']);

        foreach ([['origin' => 'HSV', 'dest' => 'HSV', 'flown_on' => '2027-01-01'], ['origin' => 'HSV', 'dest' => 'QQQQ', 'flown_on' => '2027-01-01'], ['origin' => 'HSV', 'dest' => 'BNA', 'flown_on' => 'soon']] as $bad) {
            try {
                $map->addFlight($this->user, $bad);
                self::fail(json_encode($bad) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $this->expectException(NotFoundException::class);
        $map->deleteStay($this->other, $stay['id'], true);
    }

    public function testAFinishedFlightIsKeptWhenItsWatchGoes(): void
    {
        $add = fn (string $ident, string $from, string $to, string $at, string $status) => $this->db->execute(
            'INSERT INTO user_flight_watches (user_id, ident, origin_icao, dest_icao, departure_at, status_label, is_complete, completed_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?)',
            [$this->user, $ident, $from, $to, $at, $status, '2027-01-04 20:00:00']
        );
        $add('AA1', 'KHSV', 'KBNA', '2027-01-04 09:00:00', 'Landed');
        $add('AA2', 'KBNA', 'KHSV', '2027-01-04 10:00:00', 'Cancelled');
        $add('AA100', 'KJFK', 'EGLL', '2027-01-04 14:30:00', 'Landed');
        self::assertSame(3, (new FlightWatchRepository($this->db))->deleteExpiredBefore('2027-01-05 08:00:00'));
        self::assertSame([['ident' => 'AA1', 'origin' => 'HSV', 'dest' => 'BNA', 'flown_on' => '2027-01-04']], $this->db->fetchAll('SELECT ident, origin, dest, flown_on FROM travel_flights'));
    }

    /** @param list<array<string, mixed>> $steps */
    private function flow(array $steps, array $more = []): int
    {
        return $this->rule(['steps' => $steps, 'cooldown_minutes' => 0] + $more)['id'];
    }

    /** @return list<string> */
    private static function did(array $run): array
    {
        return array_column($run['results'], 'does');
    }

    public function testItAsksFirstUnlessItIsToldToJustDoIt(): void
    {
        $unlock = ['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'name' => 'Front door', 'confirm' => true];
        $id = $this->flow([['do' => 'notify', 'title' => 'Here'], $unlock, ['do' => 'salvo', 'slug' => 'porch'], ['do' => 'salvo', 'slug' => 'hall', 'just_do' => true]], ['name' => 'Door', 'triggers' => [['kind' => 'time', 'at' => '08:00']], 'ask_minutes' => 30]);
        $this->db->execute("UPDATE automations SET saved_at = '2027-01-01 00:00:00'");
        self::assertSame(1, $this->runner('2027-01-04 08:01')->tick()['started']);
        self::assertSame([], $this->done);
        $ask = $this->rules()->asks($this->user)[0];
        self::assertSame('unlock Front door, then run the Wake Hub salvo porch', $ask['says']);
        $note = $this->db->fetchOne('SELECT title, urgent, ask_id FROM notifications WHERE ask_id IS NOT NULL');
        self::assertSame(['OK to unlock Front door, then run the Wake Hub salvo porch?', $ask['id']], [$note['title'], (int) $note['ask_id']]);
        self::assertSame(0, $this->runner('2027-01-04 08:10')->tick()['ran']);
        try {
            $this->runner('2027-01-04 08:11')->answer($this->other, $ask['id'], true);
            self::fail('Someone else answered.');
        } catch (NotFoundException) {
        }
        $said = $this->runner('2027-01-04 08:12')->answer($this->user, $ask['id'], true);
        self::assertSame(['yes', 'done'], [$said['answer'], $said['run']['status']]);
        self::assertSame(['lock.unlock', 'porch', 'hall'], [$this->done[0]['service'], $this->done[1]['slug'], $this->done[2]['slug']]);
        $again = $this->runner('2027-01-04 08:13')->answer($this->user, $ask['id'], false);
        self::assertSame([true, 'yes'], [$again['again'], $again['answer']]);
        self::assertCount(3, $this->done);

        // No answer means no, and so does no.
        $this->runner('2027-01-05 08:01')->tick();
        $late = $this->rules()->asks($this->user)[0]['id'];
        $this->runner('2027-01-05 08:32')->tick();
        self::assertSame([], $this->rules()->asks($this->user));
        self::assertSame('late', $this->runner('2027-01-05 08:33')->answer($this->user, $late, true)['answer']);
        self::assertSame('stopped', $this->rules()->runs($this->user)['runs'][0]['status']);
        $this->runner('2027-01-06 08:01')->tick();
        self::assertSame('stopped', $this->runner('2027-01-06 08:02')->answer($this->user, $this->rules()->asks($this->user)[0]['id'], false)['run']['status']);
        self::assertCount(3, $this->done);
        // The person who presses Run has said yes. An assistant that runs it has not.
        self::assertSame('done', $this->runner('2027-01-06 09:00')->runNow($this->user, $id, true)['status']);
        self::assertSame('asking', $this->runner('2027-01-06 09:01')->runNow($this->user, $id, false)['status']);
        self::assertCount(6, $this->done);
        // Nothing of what a run held stays.
        self::assertSame(0, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM automation_runs WHERE ended_at IS NOT NULL AND (vars IS NOT NULL OR program IS NOT NULL)"));
    }

    public function testADecisionTree(): void
    {
        $this->states = [['entity_id' => 'sensor.office', 'state' => '78', 'attributes' => ['friendly_name' => 'Office', 'unit_of_measurement' => '°F', 'device_class' => 'temperature']]];
        $warm = static fn (int $over): array => ['kind' => 'reading', 'key' => 'ha|sensor.office|state', 'op' => 'over', 'value' => $over];
        $say = static fn (string $title): array => ['do' => 'notify', 'title' => $title];
        $id = $this->flow([
            ['do' => 'if', 'cases' => [
                ['when' => $warm(80), 'steps' => [$say('hot')]],
                ['when' => ['kind' => 'all', 'of' => [$warm(75), ['kind' => 'not', 'of' => [['kind' => 'days', 'days' => [7]]]]]], 'steps' => [
                    ['do' => 'if', 'cases' => [['when' => ['kind' => 'between', 'after' => '08:00', 'before' => '20:00'], 'steps' => [$say('warm by day, {ha|sensor.office|state}')]]], 'else' => [$say('warm by night')]],
                ]],
            ], 'else' => [$say('fine')]],
            $say('end at {now.time}'),
        ]);
        $go = fn (string $at) => $this->runner($at)->runNow($this->user, $id, true);
        $go('2027-01-04 09:00');
        $go('2027-01-04 21:00');
        $go('2027-01-10 09:00');
        self::assertSame(['warm by day, 78°F', 'end at 9:00 AM', 'warm by night', 'end at 9:00 PM', 'fine', 'end at 9:00 AM'], $this->told());
        // Not knowing is not the same as otherwise.
        $this->states = null;
        $lost = $go('2027-01-04 09:00');
        self::assertSame('failed', $lost['status']);
        self::assertNotContains('fine', array_slice($this->told(), 6));

        $this->states = [['entity_id' => 'sensor.office', 'state' => '85', 'attributes' => ['friendly_name' => 'Office']]];
        $try = $this->runner('2027-01-04 09:00')->rehearse($this->user, $this->rules()->find($this->user, $id));
        self::assertSame(['if', 'act', 'act'], array_column($try['path'], 'kind'));
        self::assertSame('tell me "hot"', $try['path'][1]['says']);
        self::assertCount(7, $this->told(), 'a dry run says nothing');
    }

    public function testWaitsRepeatsAndBlocks(): void
    {
        $can = static fn (): bool => true;
        $rules = $this->rules();
        $inner = $rules->saveBlock($this->user, null, ['name' => 'Blink', 'steps' => [['do' => 'repeat', 'times' => 2, 'steps' => [['do' => 'salvo', 'slug' => 'blink', 'just_do' => true], ['do' => 'wait', 'seconds' => 60]]]]], $can)['block'];
        $outer = $rules->saveBlock($this->user, null, ['name' => 'Goodnight', 'steps' => [['do' => 'notify', 'title' => 'Night, {with.who}'], ['do' => 'block', 'block_id' => $inner['id']]]], $can)['block'];
        $id = $this->flow([['do' => 'block', 'block_id' => $outer['id'], 'with' => ['who' => 'all']], ['do' => 'ai', 'ask' => 'Is it warm?'], ['do' => 'notify', 'title' => '{ai.text} {with.who}']]);
        try {
            $rules->saveBlock($this->user, $inner['id'], ['steps' => [['do' => 'block', 'block_id' => $outer['id']]]], $can);
            self::fail('A block uses itself.');
        } catch (ValidationException) {
        }
        try {
            $rules->deleteBlock($this->user, $outer['id'], true);
            self::fail('A block that is used was deleted.');
        } catch (ValidationException) {
        }
        $run = $this->runner('2027-01-04 08:00')->runNow($this->user, $id, true);
        self::assertSame('waiting', $run['status']);
        // An edit does not change the one that is going.
        $rules->saveBlock($this->user, $inner['id'], ['steps' => [['do' => 'notify', 'title' => 'Changed']]], $can);
        self::assertSame(0, $this->runner('2027-01-04 08:00:30')->tick()['ran']);
        self::assertSame(1, $this->runner('2027-01-04 08:01')->tick()['ran']);
        self::assertSame(1, $this->runner('2027-01-04 08:02')->tick()['ran']);
        self::assertSame(['blink', 'blink', null], array_map(static fn (array $one): ?string => $one['slug'] ?? null, $this->done));
        // Outside the block, its own value is gone.
        self::assertSame(['Night, all', 'It is warm. {with.who}'], array_map(static fn (string $one): string => str_replace('unknown', '{with.who}', $one), $this->told()));
        self::assertSame('done', $rules->runs($this->user)['runs'][0]['status']);
    }

    public function testWaitUntilAndSettingItOffAgain(): void
    {
        $this->states = self::room('on');
        $empty = ['kind' => 'reading', 'key' => 'ha|binary_sensor.den|state', 'value' => 'Empty'];
        $id = $this->flow([['do' => 'until', 'when' => $empty, 'seconds' => 300], ['do' => 'notify', 'title' => 'Empty']], ['triggers' => [['kind' => 'every', 'minutes' => 5]], 'again' => 'restart']);
        $this->runner('2027-01-04 08:00')->tick();
        self::assertSame(1, $this->runner('2027-01-04 08:05')->tick()['started']);
        $this->runner('2027-01-04 08:10')->tick();
        self::assertSame(['waiting', 'stopped'], array_column($this->rules()->runs($this->user)['runs'], 'status'));
        $this->states = self::room('off');
        $this->runner('2027-01-04 08:11')->tick();
        self::assertSame(['Empty'], $this->told());
        $this->states = self::room('on');
        $this->db->execute("UPDATE automations SET again = 'skip'");
        $this->runner('2027-01-04 08:15')->tick();
        self::assertSame(0, $this->runner('2027-01-04 08:20')->tick()['started'], 'the one that waits goes on');
        self::assertSame(['Empty'], $this->told(), 'and stops when the time is up');
        $stop = $this->runner('2027-01-04 08:26')->runNow($this->user, $id, true);
        self::assertSame('stopped', $this->runner('2027-01-04 08:27')->stop($this->user, $stop['id'])['run']['status']);
    }

    public function testAnyOfSeveralTriggers(): void
    {
        $this->places();
        $this->states = [['entity_id' => 'sensor.office', 'state' => '70', 'attributes' => ['friendly_name' => 'Office', 'unit_of_measurement' => '°F']]];
        $office = ['kind' => 'reading', 'key' => 'ha|sensor.office|state'];
        $saved = $this->rules()->save($this->user, null, ['cooldown_minutes' => 0, 'steps' => [['do' => 'notify', 'title' => 'Got {trigger.value}']], 'triggers' => [
            $office + ['op' => 'over', 'value' => 75], $office + ['op' => 'changes'], ['kind' => 'sun', 'is' => 'set', 'offset_minutes' => -30], ['kind' => 'timer', 'match' => 'tea'],
            ['kind' => 'calendar', 'match' => 'standup', 'before_minutes' => 10], ['kind' => 'webhook'], ['kind' => 'event', 'type' => 'tag_scanned', 'data' => ['tag_id' => 'abc']],
        ]], static fn (): bool => true);
        self::assertSame(['Office is over 75 °F', 'Office changes', 'it is 30 minutes before the sun sets', 'the timer "tea" finishes', 'an event with "standup" starts in 10 minutes', 'its web address is called', 'Home Assistant sends tag_scanned'], $saved['automation']['when']);
        self::assertStringNotContainsString(substr($saved['hook'], 7), json_encode($this->db->fetchAll('SELECT * FROM automations')));
        $this->db->execute("UPDATE automations SET saved_at = '2027-01-01 00:00:00'");
        $this->db->execute("INSERT INTO timers (user_id, name, mode, duration_seconds, timezone, state, started_ms, ends_ms) VALUES (?, 'Tea time', 'down', 60, 'America/Chicago', 'running', ?, ?)", [$this->user, 1000 * $this->clock('2027-01-04 08:00')->now()->getTimestamp(), 1000 * $this->clock('2027-01-04 08:01')->now()->getTimestamp()]);
        $this->db->execute("INSERT INTO calendar_sources (user_id, name, url, host) VALUES (?, 'Work', 'x', 'x')", [$this->user]);
        $this->db->execute("INSERT INTO calendar_events (source_id, title, starts_at, ends_at, first_day, last_day) VALUES (?, 'Daily standup', '2027-01-04 14:14:00', '2027-01-04 14:30:00', '2027-01-04', '2027-01-04')", [(int) $this->db->lastInsertId()]);
        $tick = function (string $at, ?string $state = null): array {
            $this->states[0]['state'] = $state ?? $this->states[0]['state'];
            $before = count($this->told());
            $this->runner('2027-01-04 ' . $at)->tick();

            return array_values(array_filter(array_slice($this->told(), $before), static fn (string $one): bool => str_starts_with($one, 'Got')));
        };
        self::assertSame([], $tick('08:00'));
        self::assertSame(['Got Tea time'], $tick('08:02'));
        self::assertSame(['Got Daily standup'], $tick('08:05'));
        self::assertSame([], $tick('08:07'));
        // Over 75 and changed are two triggers, and one run that is still going would be enough.
        self::assertSame(['Got 78'], array_unique($tick('08:09', '78')));
        self::assertSame([], $tick('08:10', 'unavailable'));
        self::assertSame([], $tick('08:11', '78'));
        self::assertSame([], $tick('16:00'));
        self::assertCount(1, $tick('17:03'));
        $runner = $this->runner('2027-01-04 17:05');
        self::assertFalse($runner->hook(str_repeat('0', 48), []));
        self::assertTrue($runner->hook(substr($saved['hook'], 7), ['value' => 'x']));
        self::assertSame([0, 1], [$runner->event('tag_scanned', ['tag_id' => 'other']), $this->after($runner)->event('tag_scanned', ['tag_id' => 'ABC'])]);
        self::assertSame(['tag_scanned'], $runner->eventTypes());
        self::assertSame(['sensor.office'], $runner->entities());
        $new = $this->rules()->save($this->user, $saved['automation']['id'], ['new_hook' => true], static fn (): bool => true);
        self::assertNotSame($saved['hook'], $new['hook']);
        self::assertFalse($runner->hook(substr($saved['hook'], 7), []));
        self::assertArrayNotHasKey('hook', $this->rules()->save($this->user, $saved['automation']['id'], ['name' => 'Many'], static fn (): bool => true));
    }

    private function after(AutomationRunner $runner): AutomationRunner
    {
        foreach ($runner->due() as $id) {
            $runner->advance($id);
        }

        return $runner;
    }

    public function testOneThatGoesInCirclesIsTurnedOffAndOneCutOffIsNotDoneTwice(): void
    {
        $saved = $this->rules()->save($this->user, null, ['name' => 'Loop', 'triggers' => [['kind' => 'webhook']], 'cooldown_minutes' => 0, 'steps' => [['do' => 'salvo', 'slug' => 'x', 'just_do' => true]]], static fn (): bool => true);
        $runner = $this->runner('2027-01-04 08:00');
        for ($i = 0; $i < 35; $i++) {
            $runner->hook(substr($saved['hook'], 7), []);
            $this->after($runner);
        }
        self::assertCount(30, $this->done);
        self::assertSame(['"Loop" was turned off'], $this->told());

        $id = $this->flow([['do' => 'salvo', 'slug' => 'y', 'just_do' => true]]);
        $run = $this->runner('2027-01-04 09:00')->runNow($this->user, $id, true);
        $this->db->execute("UPDATE automation_runs SET status = 'ready', program = '[{\"op\":\"stop\"}]', vars = '{}', leased_at = '2027-01-04 15:00:00' WHERE id = ?", [$run['id']]);
        self::assertSame([], $this->runner('2027-01-04 09:05')->due());
        self::assertSame(0, $this->runner('2027-01-04 09:11')->tick()['ran']);
        self::assertSame('failed', $this->rules()->runs($this->user, 1)['runs'][0]['status']);
        self::assertCount(31, $this->done);
    }

    public function testRulesFromBeforeGoOnAsTheyWere(): void
    {
        [$home] = $this->places();
        $this->db->execute(
            'INSERT INTO automations (user_id, name, trigger, conditions, actions, wait_minutes, cooldown_minutes) VALUES (?, ?, ?::jsonb, ?::jsonb, ?::jsonb, 10, 0)',
            [$this->user, 'Old', json_encode(['kind' => 'leave', 'who' => 'me', 'place_id' => $home]), json_encode(['days' => [1], 'after' => '07:00', 'before' => '20:00']), json_encode([['do' => 'home', 'entity_id' => 'light.kitchen', 'service' => 'turn_off', 'name' => 'Kitchen'], ['do' => 'notify', 'title' => 'Off', 'body' => '', 'web' => true, 'phone' => true, 'urgent' => false, 'pod' => false]])]
        );
        self::assertSame([], $this->rules()->list($this->user)['automations']);
        self::assertSame([1, 0], [AutomationUpgrade::run($this->db), AutomationUpgrade::run($this->db)]);
        $rule = $this->rules()->list($this->user)['automations'][0];
        self::assertSame([['I leave Home and stay away for 10 minutes'], 'it is between 7:00 AM and 8:00 PM and it is on Mon', ['turn off Kitchen', 'tell me "Off"']], [$rule['when'], $rule['only'], $rule['does']]);
        // What was moved is also what the checks accept.
        $this->rules()->save($this->user, $rule['id'], ['steps' => $rule['steps'], 'triggers' => $rule['triggers'], 'only_if' => $rule['only_if']], static fn (): bool => true);
        $this->phone('2027-01-04 08:00', 40.0);
        $this->phone('2027-01-04 08:10', 40.1);
        self::assertSame(1, $this->runner('2027-01-04 08:20')->tick()['ran']);
        self::assertSame('light.turn_off', $this->done[0]['service']);
    }

    public function testThePhoneRunsOnlyWhatWasPickedForItAndOnce(): void
    {
        $free = $this->flow([['do' => 'salvo', 'slug' => 'porch', 'just_do' => true]], ['name' => 'Porch', 'on_phone' => true]);
        $door = $this->flow([['do' => 'if', 'cases' => [['when' => ['kind' => 'days', 'days' => []], 'steps' => [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'name' => 'Front door', 'confirm' => true]]]]]], ['name' => 'Door', 'on_phone' => true]);
        $hidden = $this->flow([['do' => 'salvo', 'slug' => 'hall', 'just_do' => true]], ['name' => 'Hall']);
        self::assertSame([['Door', true], ['Porch', false]], array_map(static fn (array $one): array => [$one['name'], $one['asks']], $this->rules()->onPhone($this->user)));
        self::assertSame([], $this->rules()->onPhone($this->other));

        $runner = $this->runner('2027-01-04 08:00');
        $first = $runner->fromPhone($this->user, $free, 'tap-00000001', false);
        self::assertSame([false, 'done', 'Run from the phone'], [$first['again'], $first['run']['status'], $first['run']['why']]);
        self::assertTrue($runner->fromPhone($this->user, $free, 'tap-00000001', false)['again']);
        self::assertSame(['porch'], array_column($this->done, 'slug'));

        foreach ([[$this->user, $hidden], [$this->other, $free]] as [$who, $id]) {
            try {
                $runner->fromPhone($who, $id, 'tap-00000002', true);
                self::fail('It ran.');
            } catch (NotFoundException) {
            }
        }
        try {
            $runner->fromPhone($this->user, $door, 'tap-00000003', false);
            self::fail('It ran without a yes.');
        } catch (\Dashboard\Support\ConflictException $e) {
            self::assertSame('needs_yes', $e->codeName);
        }
        self::assertNotSame('asking', $runner->fromPhone($this->user, $door, 'tap-00000003', true)['run']['status']);

        // Saving something else leaves the pick as it was.
        $this->rules()->save($this->user, $free, ['name' => 'Front porch'], static fn (): bool => true);
        self::assertContains('Front porch', array_column($this->rules()->onPhone($this->user), 'name'));
    }

    public function testNightStartsAndEndsAsManyMinutesFromTheSunAsAsked(): void
    {
        $this->places();
        $facts = fn (int $at): Facts => Facts::fromDatabase($this->db, new Clock('America/Chicago', new \DateTimeImmutable('@' . $at)), $this->home());
        [$rise, $set] = $facts($this->clock('2027-01-04 12:00')->now()->getTimestamp())->sun($this->user);
        $night = ['kind' => 'sun', 'is' => 'down', 'sunset_offset' => -5, 'sunrise_offset' => 5];
        $holds = fn (array $one, int $at): ?bool => \Dashboard\Automation\Conditions::holds($one, $facts($at), $this->user, static fn (): string => '');
        $early = ['sunrise_offset' => -10] + $night;
        foreach ([[$night, $set - 301, false], [$night, $set - 299, true], [$night, $rise + 299, true], [$night, $rise + 301, false], [$early, $rise - 601, true], [$early, $rise - 599, false],
            [['is' => 'up'] + $night, $set - 301, true], [['is' => 'up'] + $night, $set - 299, false], [['kind' => 'sun', 'is' => 'down'], $set - 1, false], [['kind' => 'sun', 'is' => 'down'], $set, true]] as $i => [$one, $at, $want]) {
            self::assertSame($want, $holds($one, $at), 'case ' . $i);
        }
        // A day that ends late can end after midnight, and it is still that day.
        $this->db->execute("UPDATE places SET longitude = longitude - 60 WHERE kind = 'home'");
        [, $late] = $facts($this->clock('2027-06-20 12:00')->now()->getTimestamp())->sun($this->user);
        self::assertTrue($holds(['kind' => 'sun', 'is' => 'up', 'sunset_offset' => 240], $late + 239 * 60));

        $input = ['triggers' => [], 'steps' => [['do' => 'notify', 'title' => 'x']]];
        self::assertSame('it is between 5 minutes before sunset and 5 minutes after sunrise', $this->rule($input + ['only_if' => $night])['only']);
        self::assertSame('it is between sunrise and sunset', $this->rule($input + ['only_if' => ['kind' => 'sun', 'is' => 'up']])['only']);
        $this->expectException(ValidationException::class);
        $this->rule($input + ['only_if' => ['sunset_offset' => 241] + $night]);
    }

    public function testArrivalIsKeptApartFromWhenTrackingStarted(): void
    {
        [$home] = $this->places();
        $this->phone('2027-01-04 07:00', 40.0);
        $first = $this->location('2027-01-04 07:01')->now($this->user)['people'][0];
        self::assertSame('Home', $first['place']);
        self::assertNull($first['arrived_at']);
        self::assertNotNull($first['tracking_started_at']);
        self::assertSame($first['since'], $first['tracking_started_at']);
        $started = $first['tracking_started_at'];
        $this->phone('2027-01-04 08:00', 40.1);
        $away = $this->location('2027-01-04 08:01')->now($this->user)['people'][0];
        self::assertSame('Away', $away['place']);
        self::assertNotNull($away['arrived_at']);
        self::assertSame($started, $away['tracking_started_at']);
        self::assertNotSame($away['arrived_at'], $away['tracking_started_at']);
        $this->phone('2027-01-04 09:00', 40.0);
        $back = $this->location('2027-01-04 09:01')->now($this->user)['people'][0];
        self::assertSame('Home', $back['place']);
        self::assertNotNull($back['arrived_at']);
        self::assertSame($started, $back['tracking_started_at']);
        self::assertNotSame($away['arrived_at'], $back['arrived_at']);
        $held = $this->location('2027-01-04 09:20')->heldFor($this->user, 'me', $home, true);
        self::assertNotNull($held);
        self::assertGreaterThanOrEqual(19 * 60, $held);
    }

    public function testTheFirstReadingDoesNotCountAsAnArrival(): void
    {
        [$home] = $this->places();
        $this->phone('2027-01-04 07:00', 40.0);
        self::assertNull($this->location('2027-01-04 07:20')->heldFor($this->user, 'me', $home, true));
        self::assertNull($this->location('2027-01-04 07:20')->now($this->user)['people'][0]['arrived_at']);
    }

    public function testPlaceDurationAndBothHomeAreTriggersAndConditions(): void
    {
        [$home] = $this->places();
        ToolPrefs::save($this->db, $this->user, 'location', ['partner_entity' => 'person.sam']);
        $stay = $this->rule([
            'triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $home, 'for_minutes' => 10]],
            'only_if' => ['kind' => 'place', 'who' => 'me', 'place_id' => $home, 'there' => true, 'for_minutes' => 10],
            'steps' => [['do' => 'notify', 'title' => 'Home a while']],
        ]);
        $both = $this->rule([
            'triggers' => [['kind' => 'both_home', 'for_minutes' => 5]],
            'only_if' => ['kind' => 'both_away', 'for_minutes' => 0],
            'steps' => [['do' => 'notify', 'title' => 'Both in']],
        ]);
        self::assertStringContainsString('10 minutes', $stay['when'][0]);
        self::assertSame(['we are both home for 5 minutes'], $both['when']);
        self::assertStringContainsString('10 minutes', $stay['only']);

        $this->phone('2027-01-04 07:00', 40.0);
        $this->states = [['entity_id' => 'person.sam', 'state' => 'home', 'last_updated' => '2027-01-04T13:00:00+00:00', 'attributes' => []]];
        $this->location('2027-01-04 07:01')->poll($this->user);
        self::assertSame(['Home', null, 'Home'], array_column($this->location('2027-01-04 07:01')->now($this->user)['people'], 'place'));
        self::assertTrue($this->location('2027-01-04 07:01')->bothAtHome($this->user, true));

        $this->phone('2027-01-04 08:00', 40.1);
        $this->phone('2027-01-04 08:20', 40.0);
        self::assertFalse($this->heldAtHome($home, '2027-01-04 08:21'));
        self::assertTrue($this->heldAtHome($home, '2027-01-04 08:31'));
        $try = $this->runner('2027-01-04 08:21')->rehearse($this->user, $this->rules('2027-01-04 08:21')->find($this->user, $stay['id']));
        self::assertFalse($try['would_run']);
        $later = $this->runner('2027-01-04 08:31')->rehearse($this->user, $this->rules('2027-01-04 08:31')->find($this->user, $stay['id']));
        self::assertTrue($later['would_run']);
        self::assertSame([], $this->told());
    }

    private function heldAtHome(int $home, string $local): bool
    {
        $facts = Facts::fromDatabase($this->db, $this->clock($local), $this->home());
        $is = Conditions::holds(
            ['kind' => 'place', 'who' => 'me', 'place_id' => $home, 'there' => true, 'for_minutes' => 10],
            $facts,
            $this->user,
            static fn (): mixed => null
        );

        return $is === true;
    }

    public function testADryRunReportsWhatWouldRunAndDoesNothing(): void
    {
        [$home] = $this->places();
        $rule = $this->rule([
            'enabled' => false,
            'triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $home]],
            'steps' => [['do' => 'notify', 'title' => 'Home now']],
        ]);
        $this->phone('2027-01-04 07:00', 40.1);
        $away = $this->runner('2027-01-04 07:01')->rehearse($this->user, $this->rules()->find($this->user, $rule['id']));
        self::assertFalse($away['triggers'][0]['is']);
        self::assertFalse($away['would_run']);
        $this->phone('2027-01-04 08:00', 40.0);
        $homeNow = $this->runner('2027-01-04 08:01')->rehearse($this->user, $this->rules()->find($this->user, $rule['id']));
        self::assertTrue($homeNow['triggers'][0]['is']);
        self::assertTrue($homeNow['would_run']);
        self::assertSame('tell me "Home now"', $homeNow['path'][0]['says']);
        self::assertSame([], $this->told());
        $this->runner('2027-01-04 08:01')->runNow($this->user, $rule['id'], true);
        self::assertSame(['Home now'], $this->told());
    }

    public function testFireIsRefusedWithoutConfirm(): void
    {
        [$home] = $this->places();
        $rule = $this->rule([
            'enabled' => false,
            'triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $home]],
            'steps' => [['do' => 'notify', 'title' => 'Home now']],
        ]);
        $this->phone('2027-01-04 08:00', 40.0);
        try {
            $this->runner('2027-01-04 08:01')->test($this->user, ['id' => $rule['id'], 'fire' => true], static fn (): bool => true, true);
            self::fail('fire ran without confirm');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertSame([], $this->told());
    }

    public function testFireRejectsBodyOverridesAndUsesTheSavedAutomation(): void
    {
        [$home] = $this->places();
        $rule = $this->rule([
            'enabled' => false,
            'triggers' => [['kind' => 'arrive', 'who' => 'me', 'place_id' => $home]],
            'steps' => [['do' => 'notify', 'title' => 'Saved home']],
        ]);
        $this->phone('2027-01-04 07:00', 40.1);
        try {
            $this->runner('2027-01-04 07:01')->test($this->user, [
                'id' => $rule['id'],
                'fire' => true,
                'confirm' => true,
                'triggers' => [['kind' => 'leave', 'who' => 'me', 'place_id' => $home]],
                'steps' => [['do' => 'notify', 'title' => 'Override']],
            ], static fn (): bool => true, true);
            self::fail('fire accepted body overrides');
        } catch (ValidationException $e) {
            self::assertTrue(isset($e->fields()['triggers']) || isset($e->fields()['steps']));
        }
        self::assertSame([], $this->told());
        $saved = $this->runner('2027-01-04 07:01')->test($this->user, [
            'id' => $rule['id'],
            'fire' => true,
            'confirm' => true,
        ], static fn (): bool => true, true);
        self::assertFalse($saved['would_run']);
        self::assertFalse($saved['fired']);
        self::assertSame([], $this->told());
    }

    public function testFireRefusesATokenThatCannotReadTheTrigger(): void
    {
        $rule = $this->rule([
            'enabled' => false,
            'triggers' => [['kind' => 'reading', 'key' => 'health|steps|today', 'op' => 'over', 'value' => 1000]],
            'steps' => [['do' => 'notify', 'title' => 'Walked']],
        ]);
        $few = static fn (string $scope): bool => $scope !== 'health:read';
        try {
            $this->runner('2027-01-04 08:01')->test($this->user, ['id' => $rule['id']], $few, true);
            self::fail('dry run read health without health:read');
        } catch (ForbiddenException) {
        }
        try {
            $this->runner('2027-01-04 08:01')->test($this->user, [
                'id' => $rule['id'],
                'fire' => true,
                'confirm' => true,
            ], $few, true);
            self::fail('fire read health without health:read');
        } catch (ForbiddenException) {
        }
        self::assertSame([], $this->told());
    }
}
