<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Alerts\AlertRules;
use Dashboard\Alerts\JobWatch;
use Dashboard\Alerts\PhoneChoices;
use Dashboard\Brief\BriefText;
use Dashboard\Calendar\CalendarService;
use Dashboard\Config;
use Dashboard\Documents\DocumentService;
use Dashboard\Home\HomeBriefing;
use Dashboard\Home\HomeStates;
use Dashboard\Notification\NotificationService;
use Dashboard\Settings\BackupSettings;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\System\SystemHealthService;
use Dashboard\Tracking\Services;
use Dashboard\WakeHub\WakeHubService;

final class AgendaTest extends PgsqlTestCase
{
    /** An address that needs no lookup to be seen as public. */
    private const URL = 'https://1.1.1.1/secret/basic.ics';

    private int $user;

    private int $other;

    /** @var array<string, string|\Throwable> what each address answers */
    private array $web = [];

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

    private function calendar(string $local = '2027-01-04 08:30'): CalendarService
    {
        return new CalendarService($this->db, $this->clock($local), function (string $url): string {
            $answer = $this->web[$url] ?? new \RuntimeException('The calendar did not answer.');

            return $answer instanceof \Throwable ? throw $answer : $answer;
        });
    }

    private static function ics(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\n" . implode('', array_map(static fn (string $one): string => "BEGIN:VEVENT\r\n" . $one . "\r\nEND:VEVENT\r\n", $events)) . "END:VCALENDAR\r\n";
    }

    public function testSeveralCalendarsAreReadTogetherAndTheAddressStaysSecret(): void
    {
        $this->web = [
            self::URL => self::ics("UID:a\r\nSUMMARY:Standup\r\nDTSTART;TZID=America/Chicago:20270104T090000\r\nDURATION:PT30M\r\nRRULE:FREQ=DAILY;COUNT=2"),
            self::URL . '?2' => self::ics("UID:b\r\nSUMMARY:School closed\r\nDTSTART;VALUE=DATE:20270104\r\nDTEND;VALUE=DATE:20270106"),
        ];
        $calendar = $this->calendar();
        $work = $calendar->add($this->user, ['name' => 'Work', 'url' => str_replace('https', 'webcal', self::URL)])['calendar'];
        $calendar->add($this->user, ['name' => 'Family', 'url' => self::URL . '?2', 'color' => 'green', 'show_home' => false]);
        self::assertSame([2, null, '1.1.1.1'], [$work['events'], $work['error'], $work['host']]);
        self::assertStringNotContainsString('secret', (string) json_encode($calendar->sources($this->user)));
        self::assertStringNotContainsString('secret', (string) $this->db->fetchScalar('SELECT url FROM calendar_sources WHERE id = ?', [$work['id']]));

        $day = $calendar->events($this->user, null, '2027-01-04')['events'];
        self::assertSame(['School closed', 'Standup'], array_column($day, 'title'));
        self::assertSame(['2027-01-04', '2027-01-05', null], [$day[0]['first_day'], $day[0]['last_day'], $day[0]['starts_at']]);
        self::assertSame('2027-01-04T09:00:00-06:00', $day[1]['starts_at']);
        self::assertCount(1, $calendar->events($this->user, null, '2027-01-04', true)['events']);
        self::assertSame([], $calendar->events($this->other, null, null)['events']);
        $this->expectException(NotFoundException::class);
        $calendar->update($this->other, $work['id'], ['name' => 'Mine']);
    }

    public function testACalendarThatFailsKeepsItsEventsAndSaysWhy(): void
    {
        $this->web[self::URL] = self::ics("UID:a\r\nSUMMARY:Standup\r\nDTSTART:20270104T150000Z");
        $calendar = $this->calendar();
        $id = $calendar->add($this->user, ['name' => 'Work', 'url' => self::URL])['calendar']['id'];
        $this->web[self::URL] = '<html>Sign in</html>';
        self::assertSame(['checked' => 1, 'failed' => 1], $calendar->syncAll());
        $read = $calendar->events($this->user, null, null);
        self::assertCount(1, $read['events']);
        self::assertStringStartsWith('Work: That address did not answer with a calendar.', $read['problems'][0]);

        $this->web[self::URL] = self::ics();
        self::assertSame(['checked' => 1, 'failed' => 0], $calendar->syncAll($this->user));
        self::assertSame([[], []], [$calendar->events($this->user, null, null)['events'], $calendar->events($this->user, null, null)['problems']]);
        $calendar->update($this->user, $id, ['enabled' => false]);
        self::assertSame(['checked' => 0, 'failed' => 0], $calendar->syncAll());
        try {
            $calendar->delete($this->user, $id, false);
            self::fail('A removal needs confirm.');
        } catch (ValidationException) {
        }
        $calendar->delete($this->user, $id, true);
        self::assertSame([], $calendar->sources($this->user)['calendars']);
    }

    public function testAnAddressOnThisNetworkIsRefused(): void
    {
        foreach (['http://1.1.1.1/a.ics', 'https://192.168.1.5/a.ics', 'https://localhost/a.ics', 'file:///etc/passwd', ''] as $url) {
            try {
                $this->calendar()->add($this->user, ['name' => 'X', 'url' => $url]);
                self::fail($url . ' was accepted');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('url', $e->fields());
            }
        }
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM calendar_sources'));
    }

    public function testHomeAndTheMorningBriefShowTheDay(): void
    {
        $this->web[self::URL] = self::ics(
            "UID:a\r\nSUMMARY:Breakfast\r\nDTSTART;TZID=America/Chicago:20270104T070000\r\nDURATION:PT30M",
            "UID:b\r\nSUMMARY:Standup\r\nDTSTART;TZID=America/Chicago:20270104T090000\r\nDURATION:PT30M",
            "UID:c\r\nSUMMARY:Dentist\r\nDTSTART;TZID=America/Chicago:20270105T100000"
        );
        $this->calendar()->add($this->user, ['name' => 'Work', 'url' => self::URL]);
        $clock = $this->clock('2027-01-04 08:30');
        (new DocumentService($this->db, $clock))->add($this->user, ['name' => 'Car tag', 'kind' => 'vehicle', 'expires_on' => '2027-01-08']);
        (new DocumentService($this->db, $clock))->add($this->user, ['name' => 'Old policy', 'kind' => 'insurance', 'expires_on' => '2027-01-02']);
        $svc = new Services($this->db, $clock);
        $brief = (new HomeBriefing($this->db, $clock, $svc))->assemble($this->user);
        self::assertSame(['9:00 AM Standup', 'Tomorrow 10:00 AM Dentist', 'Fri, Jan 8 Car tag expires'], array_map(static fn (array $row): string => $row['when'] . ' ' . $row['title'], $brief['coming']));
        $day = $this->calendar()->events($this->user, null, '2027-01-04')['events'];
        self::assertStringContainsString('Calendar: 7:00 AM Breakfast; 9:00 AM Standup.', BriefText::render(['calendar' => ['connected' => true, 'events' => $day]]));
        self::assertContains('Old policy has expired', array_column($brief['needs'], 'title'));
    }

    public function testDocumentRemindersAreSaidOnceAtEachStep(): void
    {
        $add = $this->clock('2027-01-01 09:00');
        $id = (new DocumentService($this->db, $add))->add($this->user, ['name' => 'Passport', 'kind' => 'id', 'expires_on' => '2027-02-10', 'place' => 'Safe'])['document']['id'];
        $told = [];
        foreach (['2027-01-10 09:00', '2027-01-11 07:59', '2027-01-11 08:01', '2027-01-20 09:00', '2027-02-04 09:00', '2027-02-05 09:00', '2027-02-10 09:00', '2027-02-11 09:00', '2027-03-01 09:00'] as $at) {
            $service = new DocumentService($this->db, $this->clock($at));
            if ($service->remind() > 0) {
                $told[] = $at;
            }
            self::assertSame(0, $service->remind());
        }
        self::assertSame(['2027-01-11 08:01', '2027-02-04 09:00', '2027-02-10 09:00'], $told);
        $notes = (new NotificationService($this->db))->list($this->user)['notifications'];
        self::assertSame(['Passport expires today', 'Passport expires in 6 days', 'Passport expires in 30 days'], array_column($notes, 'title'));

        $later = new DocumentService($this->db, $this->clock('2027-03-02 09:00'));
        self::assertSame('expired', $later->list($this->user)['documents'][0]['state']);
        $later->update($this->user, $id, ['expires_on' => '2037-02-10']);
        self::assertSame('ok', $later->list($this->user)['documents'][0]['state']);
        self::assertSame(0, $later->remind());
    }

    public function testADocumentIsChecked(): void
    {
        $service = new DocumentService($this->db, $this->clock('2027-01-01 09:00'));
        foreach (['name' => ['name' => ' '], 'link' => ['name' => 'A', 'link' => 'javascript:alert(1)'], 'kind' => ['name' => 'A', 'kind' => 'x'],
            'expires_on' => ['name' => 'A', 'issued_on' => '2027-01-02', 'expires_on' => '2027-01-01'], 'remind_days' => ['name' => 'A', 'remind_days' => 900]] as $field => $input) {
            try {
                $service->add($this->user, $input);
                self::fail($field . ' was accepted');
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->fields()));
            }
        }
        $id = $service->add($this->user, ['name' => 'Receipt', 'kind' => 'receipt'])['document']['id'];
        self::assertSame('none', $service->list($this->user)['documents'][0]['state']);
        $this->expectException(NotFoundException::class);
        $service->delete($this->other, $id, true);
    }

    public function testABackupThatFailsIsToldOnceAndSoIsItsEnd(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'backup');
        $now = strtotime('2027-01-04T12:00:00Z');
        $write = static fn (int $at, bool $ok, bool $offsite, string $message = '') => file_put_contents($file, json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z', $at), 'ok' => $ok, 'offsite' => $offsite, 'message' => $message]));
        $quiet = $this->createStub(SystemHealthService::class);
        $jobs = [
            'feeds' => ['label' => 'Feeds', 'last_run_at' => gmdate('Y-m-d H:i:s', $now - 600), 'stale_minutes' => 60, 'failures' => 1],
            'reddit' => ['label' => 'Reddit', 'last_run_at' => null, 'stale_minutes' => 60, 'failures' => 0],
            'stocksheet' => ['label' => 'Sheet', 'last_run_at' => gmdate('Y-m-d H:i:s', $now - 70 * 3600), 'stale_minutes' => 1800, 'failures' => 0],
        ];
        $quiet->method('getCronJobs')->willReturnCallback(static function () use (&$jobs): array {
            return $jobs;
        });
        $watch = new JobWatch($this->db, $quiet, new NotificationService($this->db), $file);
        $titles = fn (int $user): array => array_reverse(array_column((new NotificationService($this->db))->list($user)['notifications'], 'title'));
        try {
            $write($now - 3600, true, true);
            self::assertSame(['told' => 0, 'over' => 0], $watch->run($now), 'one failure, a job that never ran, and a weekend are not problems');
            $write($now, false, true, 'pg_dump failed');
            self::assertSame(0, $watch->run($now)['told']);
            self::assertFalse(JobWatch::active($this->db));
            self::assertSame(1, $watch->run($now + 300)['told']);
            self::assertSame(0, $watch->run($now + 600)['told']);
            self::assertTrue(JobWatch::active($this->db));
            $write($now + 900, true, true);
            self::assertSame(1, $watch->run($now + 1200)['over']);
            self::assertSame(['Nightly backup failed', 'Nightly backup works again'], $titles($this->user));
            self::assertSame([], $titles($this->other), 'only an admin is told');

            $jobs = [];
            $watch->run($now + 200000);
            $watch->run($now + 200300);
            self::assertSame('Nightly backup has stopped running', $titles($this->user)[2]);
            $write($now + 200400, true, false, 'local only');
            $watch->run($now + 200600);
            $watch->run($now + 200900);
            self::assertSame('Nightly backup has no copy off this server', $titles($this->user)[3]);
            $latest = (new NotificationService($this->db))->list($this->user)['notifications'][0];
            self::assertSame('/settings/backups', $latest['href']);
            self::assertStringNotContainsString('.env', $latest['body']);
            (new BackupSettings($this->db))->save(['where' => 'here'], $this->user);
            self::assertSame('ok', $watch->states($now + 200900)[0]['state'], 'keeping it here was a choice');
        } finally {
            unlink($file);
        }
    }

    public function testBackupAndDocumentNoticesCanBeSentElsewhere(): void
    {
        $rows = array_column(PhoneChoices::fromDatabase($this->db)->list($this->user)['choices'], null, 'key');
        self::assertSame([true, 'notify', false], [$rows['kind:job']['web'], $rows['kind:job']['level'], $rows['kind:job']['pod']]);
        PhoneChoices::fromDatabase($this->db)->set($this->user, ['key' => 'kind:document', 'web' => false, 'level' => 'off', 'pod' => true]);
        $rows = array_column(PhoneChoices::fromDatabase($this->db)->list($this->user)['choices'], null, 'key');
        self::assertSame([false, 'off', true], [$rows['kind:document']['web'], $rows['kind:document']['level'], $rows['kind:document']['pod']]);
    }

    public function testAHomeAssistantSensorCanBeWatched(): void
    {
        $states = [['entity_id' => 'sensor.freezer', 'state' => '-18', 'attributes' => ['friendly_name' => 'Freezer', 'unit_of_measurement' => '°C']]];
        $asked = 0;
        $rules = new AlertRules($this->db, WakeHubService::fromDatabase($this->db), new NotificationService($this->db), new HomeStates($this->db, static function () use (&$states, &$asked): ?array {
            $asked++;

            return $states;
        }));
        $key = 'ha|sensor.freezer|state';
        self::assertNotContains($key, array_column($rules->catalog($this->other, false)['readings'], 'key'));
        self::assertContains($key, array_column($rules->catalog($this->user, true)['readings'], 'key'));
        $rule = $rules->create($this->user, ['reading' => $key, 'test' => 'above', 'threshold' => 10, 'unit' => '°F'], true)['alert'];
        self::assertSame('Freezer over 10 °F', $rule['name']);
        $asked = 0;
        $rules->run();
        self::assertSame(1, $asked);
        $states[0]['state'] = '-5';
        $rules->run();
        self::assertSame('firing', $rules->list($this->user)['alerts'][0]['state']);
        $states = null;
        $rules->run();
        self::assertFalse($rules->list($this->user)['alerts'][0]['readable']);
    }
}
