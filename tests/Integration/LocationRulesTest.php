<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Automation\AutomationRules;
use Dashboard\Automation\AutomationRunner;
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
        return new AutomationRunner($this->db, $this->clock($local), $this->location($local), function (int $userId, array $action): void {
            if (($action['slug'] ?? '') === 'broken') {
                throw new \RuntimeException('Wake Hub did not answer');
            }
            $this->done[] = $action;
        }, $this->home());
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
        return (new AutomationRules($this->db, $this->home()))->save($this->user, null, $input, $can ?? static fn (): bool => true)['automation'];
    }

    private function told(): array
    {
        return array_column($this->db->fetchAll('SELECT title FROM notifications WHERE user_id = ? ORDER BY id', [$this->user]), 'title');
    }

    public function testLeavingHomeRunsARuleOnce(): void
    {
        [$home, $office] = $this->places();
        $rule = $this->rule([
            'trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home],
            'actions' => [['do' => 'home', 'entity_id' => 'light.kitchen', 'service' => 'turn_off', 'name' => 'Kitchen'], ['do' => 'todo', 'title' => 'Check the mail'], ['do' => 'notify', 'title' => 'You left']],
        ]);
        self::assertSame('I leave Home', $rule['when']);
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
        $list = (new AutomationRules($this->db))->list($this->user)['automations'][0];
        self::assertTrue($list['last_run']['ok']);
        self::assertSame('I leave Home', $list['last_run']['why']);
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM audit_events WHERE action = 'run' AND detail->>'entity' = 'automation'"));
    }

    public function testTheSamePointsSentAgainChangeNothing(): void
    {
        [$home] = $this->places();
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'cooldown_minutes' => 0, 'actions' => [['do' => 'notify', 'title' => 'Left']]]);
        $this->phone('2027-01-04 07:00', 40.0);
        self::assertSame(1, $this->phone('2027-01-04 08:00', 40.1)['ran']);
        $again = $this->phone('2027-01-04 08:00', 40.1);
        self::assertSame([0, []], [$again['stored'], $again['events']]);
        self::assertSame(['Left'], $this->told());
    }

    public function testOldPointsGoOnTheMapAndRunNothing(): void
    {
        [$home] = $this->places();
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'actions' => [['do' => 'notify', 'title' => 'Left']]]);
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
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'wait_minutes' => 10, 'actions' => [['do' => 'notify', 'title' => 'Gone']]]);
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
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'conditions' => ['after' => '22:00', 'before' => '06:00'], 'actions' => [['do' => 'notify', 'title' => 'Night']]]);
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'conditions' => ['days' => [1]], 'actions' => [['do' => 'notify', 'title' => 'Monday']]]);
        $car = $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'conditions' => ['where' => [['who' => 'car', 'place_id' => $office, 'there' => false]]], 'actions' => [['do' => 'notify', 'title' => 'Car']]]);
        self::assertSame(['the car is not at Office'], $car['only']);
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
        $this->rule(['trigger' => ['kind' => 'arrive', 'who' => 'car', 'place_id' => $home], 'actions' => [['do' => 'salvo', 'slug' => 'garage-on']]]);
        $car = static fn (string $at, float $latitude, string $state = 'not_home'): array => ['entity_id' => 'device_tracker.car', 'state' => $state, 'last_updated' => $at, 'attributes' => ['latitude' => $latitude, 'longitude' => -100.0, 'gps_accuracy' => 10]];
        // A person seen only by Wi-Fi has no position, and Home Assistant still says home.
        $this->states = [$car('2027-01-04T14:00:00+00:00', 40.1), ['entity_id' => 'person.ada', 'state' => 'home', 'last_updated' => '2027-01-04T14:00:00+00:00', 'attributes' => []]];
        self::assertSame(0, $this->runner('2027-01-04 08:01')->tick()['ran']);
        self::assertSame(['Home', 'Away'], array_column($this->location('2027-01-04 08:01')->now($this->user)['people'], 'place'));
        $this->states = [$car('2027-01-04T14:03:00+00:00', 40.0, 'home')];
        self::assertSame(1, $this->runner('2027-01-04 08:04')->tick()['ran']);
        self::assertSame([['do' => 'salvo', 'slug' => 'garage-on']], $this->done);
        self::assertSame(0, $this->runner('2027-01-04 08:06')->tick()['ran']);
        // No answer changes nothing.
        $this->states = null;
        self::assertSame(0, $this->runner('2027-01-04 08:20')->tick()['ran']);
        self::assertTrue($this->location('2027-01-04 08:20')->isAt($this->user, 'car', $home));
    }

    public function testATimeRuleRunsOnceADay(): void
    {
        $rule = $this->rule(['trigger' => ['kind' => 'time', 'at' => '17:30', 'days' => [1, 2, 3, 4, 5]], 'actions' => [['do' => 'notify', 'title' => 'Go home']]]);
        self::assertSame('it is 5:30 PM on a weekday', $rule['when']);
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
        $this->rule(['trigger' => ['kind' => 'alert_on', 'alert_id' => $alert], 'actions' => [['do' => 'salvo', 'slug' => 'freezer']], 'cooldown_minutes' => 0]);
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
        $rule = $this->rule(['trigger' => ['kind' => 'state', 'entity_id' => 'binary_sensor.den', 'is' => 'Empty'], 'wait_minutes' => 5, 'actions' => [['do' => 'salvo', 'slug' => 'den-off']]]);
        self::assertSame(['Den changes to Empty', 0], [$rule['when'], $rule['cooldown_minutes']]);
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
        $rule = $this->rule(['trigger' => ['kind' => 'arrive', 'who' => 'me', 'place_id' => $home], 'conditions' => ['state' => ['entity_id' => 'binary_sensor.den', 'is' => 'Occupied']], 'cooldown_minutes' => 0, 'actions' => [['do' => 'notify', 'title' => 'Hi']]]);
        self::assertSame(['Den is Occupied'], $rule['only']);
        $go = function (string $hour, ?array $states): int {
            $this->phone('2027-01-04 ' . $hour . ':00', 40.1);
            $this->states = $states;

            return $this->phone('2027-01-04 ' . $hour . ':30', 40.0)['ran'];
        };
        self::assertSame([1, 0, 0], [$go('08', self::room('on')), $go('09', self::room('off')), $go('10', null)]);

        // Home Assistant is down: the rule can still be turned off, and a new sensor cannot be picked.
        $rules = new AutomationRules($this->db, $this->home());
        self::assertFalse($rules->save($this->user, $rule['id'], ['enabled' => false], static fn (): bool => true)['automation']['enabled']);
        $act = [['do' => 'todo', 'title' => 'x']];
        foreach ([[null, 'binary_sensor.den', 'Empty'], [self::room('on'), 'binary_sensor.den', 'Detected'], [self::room('on'), 'binary_sensor.gone', 'Empty'], [self::room('on'), ['x'], 'Empty']] as [$states, $id, $is]) {
            $this->states = $states;
            try {
                $this->rule(['trigger' => ['kind' => 'state', 'entity_id' => $id, 'is' => $is], 'actions' => $act]);
                self::fail(json_encode([$id, $is]) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $this->states = self::room('on');
        $body = ['trigger' => ['kind' => 'state', 'entity_id' => 'binary_sensor.den', 'is' => 'Empty'], 'actions' => $act];
        foreach ([[$this->user, static fn (string $scope): bool => $scope !== 'homeassistant:read'], [$this->other, static fn (): bool => true]] as [$who, $can]) {
            try {
                $rules->save($who, null, $body, $can);
                self::fail('A rule reads Home Assistant without the right to.');
            } catch (ForbiddenException) {
            }
        }
        self::assertSame([['id' => 'binary_sensor.den', 'name' => 'Den', 'choices' => ['Occupied', 'Empty']]], $rules->options($this->user, [], $this->home())['sensors']);
    }

    public function testOneFailedActionDoesNotStopTheRest(): void
    {
        $rule = $this->rule(['trigger' => ['kind' => 'time', 'at' => '09:00'], 'name' => 'Morning', 'actions' => [['do' => 'salvo', 'slug' => 'broken'], ['do' => 'notify', 'title' => 'Up']]]);
        $ran = $this->runner('2027-01-04 08:00')->runNow($this->user, $rule['id']);
        self::assertFalse($ran['ok']);
        self::assertSame(['Wake Hub did not answer', ''], array_column($ran['results'], 'error'));
        self::assertSame(['Up', '"Morning" did not finish'], $this->told());
    }

    public function testARuleCannotUnlockAndNeedsTheScopesOfWhatItDoes(): void
    {
        $time = ['kind' => 'time', 'at' => '09:00'];
        foreach ([
            [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'unlock']],
            [['do' => 'home', 'entity_id' => 'cover.garage', 'service' => 'open_cover']],
            [['do' => 'home', 'entity_id' => 'light.a/../../x', 'service' => 'turn_on']],
            [['do' => 'home', 'entity_id' => 'shell_command.x', 'service' => 'turn_on']],
            [['do' => 'salvo', 'slug' => '../x']], [['do' => 'exec']], [['do' => ['notify']]], [], array_fill(0, 7, ['do' => 'todo', 'title' => 'x']),
        ] as $actions) {
            try {
                $this->rule(['trigger' => $time, 'actions' => $actions]);
                self::fail(json_encode($actions) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        foreach ([['kind' => 'arrive', 'who' => 'me', 'place_id' => 999], ['kind' => 'time', 'at' => '25:00'], ['kind' => 'time', 'at' => '09:00', 'days' => [8]], 'x', null] as $trigger) {
            try {
                $this->rule(['trigger' => $trigger, 'actions' => [['do' => 'todo', 'title' => 'x']]]);
                self::fail(json_encode($trigger) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $lock = [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock']];
        try {
            $this->rule(['trigger' => $time, 'actions' => $lock], static fn (string $scope): bool => $scope !== 'homeassistant:write');
            self::fail('A key with no homeassistant:write made a rule that locks.');
        } catch (ForbiddenException) {
        }
        $rules = new AutomationRules($this->db);
        try {
            $rules->save($this->other, null, ['trigger' => $time, 'actions' => $lock], static fn (): bool => true);
            self::fail('Someone who is not an admin controls Home Assistant.');
        } catch (ForbiddenException) {
        }
        $mine = $this->rule(['trigger' => $time, 'actions' => $lock]);
        self::assertSame([], $rules->list($this->other)['automations']);
        // A key that may not lock cannot switch on a rule that does.
        $this->expectException(ForbiddenException::class);
        $rules->save($this->user, $mine['id'], ['enabled' => true], static fn (string $scope): bool => $scope !== 'homeassistant:write');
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
        $rule = $this->rule(['trigger' => ['kind' => 'arrive', 'who' => 'me', 'place_id' => $gym['id']], 'actions' => [['do' => 'todo', 'title' => 'x']]]);
        try {
            $location->deletePlace($this->user, $gym['id'], true);
            self::fail('A place a rule uses was deleted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString($rule['name'], $e->fields()['place']);
        }
        (new AutomationRules($this->db))->delete($this->user, $rule['id'], true);
        $location->deletePlace($this->user, $gym['id'], true);
        self::assertSame('Away', $location->now($this->user)['people'][0]['place']);
        $this->expectException(NotFoundException::class);
        $location->deletePlace($this->other, $home, true);
    }

    public function testHomeIsAlsoInTheCityAroundIt(): void
    {
        [$home] = $this->places();
        $town = $this->location('2027-01-04 06:00')->savePlace($this->user, null, ['name' => 'Town', 'where' => self::HOME, 'radius_m' => 8047])['place']['id'];
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $town], 'actions' => [['do' => 'notify', 'title' => 'Left town']]]);
        $this->rule(['trigger' => ['kind' => 'leave', 'who' => 'me', 'place_id' => $home], 'conditions' => ['where' => [['who' => 'me', 'place_id' => $town, 'there' => true]]], 'actions' => [['do' => 'notify', 'title' => 'Out in town']]]);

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
}
