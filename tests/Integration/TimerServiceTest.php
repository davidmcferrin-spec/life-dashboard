<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Clock\TimerService;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

final class TimerServiceTest extends PgsqlTestCase
{
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
    }

    private function at(string $time): TimerService
    {
        return new TimerService($this->db, new Clock('America/Chicago', new DateTimeImmutable('2026-11-27 ' . $time, new DateTimeZone('UTC'))));
    }

    /** @return array<string, mixed> */
    private function only(TimerService $timers): array
    {
        $rows = $timers->list($this->user)['timers'];
        self::assertCount(1, $rows);

        return $rows[0];
    }

    public function testACountdownPausesResumesAndNotifiesOnce(): void
    {
        $timer = $this->at('16:00:00')->create($this->user, ['name' => 'Eggs', 'duration_seconds' => 480, 'start' => true])['timer'];
        self::assertSame('running', $timer['state']);
        self::assertSame(480, $timer['remaining_seconds']);

        $paused = $this->at('16:03:00')->pause($this->user, $timer['id'])['timer'];
        self::assertSame(['paused', 300], [$paused['state'], $paused['remaining_seconds']]);
        self::assertSame(300, $this->only($this->at('17:00:00'))['remaining_seconds']);

        $this->at('17:00:00')->start($this->user, $timer['id']);
        self::assertSame(60, $this->only($this->at('17:04:00'))['remaining_seconds']);

        $done = $this->only($this->at('17:05:02'));
        self::assertSame(['done', true, 0], [$done['state'], $done['ringing'], $done['remaining_seconds']]);
        $this->at('17:05:03')->list($this->user);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$this->user]));

        // Hours later it still shows as finished, but it does not go off again.
        self::assertFalse($this->only($this->at('20:00:00'))['ringing']);
    }

    public function testSnoozeExtendAndStop(): void
    {
        $id = $this->at('16:00:00')->create($this->user, ['duration_seconds' => 60, 'snooze_minutes' => 3, 'notify' => false, 'start' => true])['timer']['id'];
        $longer = $this->at('16:00:30')->extend($this->user, $id, 60)['timer'];
        self::assertSame(90, $longer['remaining_seconds']);

        $again = $this->at('16:02:05')->snooze($this->user, $id)['timer'];
        self::assertSame(['running', 180], [$again['state'], $again['remaining_seconds']]);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$this->user]));

        $stopped = $this->at('16:02:10')->stop($this->user, $id);
        self::assertSame(['idle', 60, false], [$stopped['timer']['state'], $stopped['timer']['remaining_seconds'], $stopped['removed']]);

        $this->expectException(ValidationException::class);
        $this->at('16:02:11')->snooze($this->user, $id);
    }

    public function testDismissingTwiceIsFineAndClosesTheNotification(): void
    {
        $new = ['name' => 'Tea', 'duration_seconds' => 60, 'keep' => false, 'start' => true];
        $id = $this->at('16:00:00')->create($this->user, $new)['timer']['id'];
        $this->at('16:01:01')->list($this->user);
        self::assertSame(1, $this->unread());

        self::assertTrue($this->at('16:01:10')->stop($this->user, $id)['removed']);
        self::assertSame(0, $this->unread());
        self::assertSame(
            'At 10:01 AM. Dismissed at 10:01 AM.',
            $this->db->fetchScalar('SELECT body FROM notifications WHERE user_id = ?', [$this->user])
        );

        // The page, the phone, and the pod can all dismiss the same ring.
        $again = $this->at('16:01:12')->stop($this->user, $id);
        self::assertSame([null, true, true], [$again['timer'], $again['removed'], $again['already_gone']]);

        $kept = $this->at('17:00:00')->create($this->user, ['keep' => true] + $new)['timer']['id'];
        $this->at('17:01:30')->snooze($this->user, $kept);
        self::assertSame(0, $this->unread());
        $this->at('17:10:00')->list($this->user);
        self::assertSame(1, $this->unread());
        $this->at('17:10:05')->start($this->user, $kept);
        self::assertSame(0, $this->unread());
    }

    public function testAChangedTimerIsAnnouncedToOpenPages(): void
    {
        self::assertSame(1, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM pg_trigger WHERE tgname = 'trg_timers_notify' AND tgrelid = 'timers'::regclass"
        ));
    }

    private function unread(): int
    {
        return (int) $this->db->fetchScalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$this->user]);
    }

    public function testAStopwatchAndATimeOfDay(): void
    {
        $up = $this->at('16:00:00')->create($this->user, ['mode' => 'up', 'start' => true])['timer'];
        self::assertSame(['Stopwatch', null], [$up['name'], $up['ends_at']]);
        self::assertSame(75, $this->only($this->at('16:01:15'))['elapsed_seconds']);
        $this->at('16:01:15')->delete($this->user, $up['id']);

        // 16:00 UTC is 10:00 in Chicago, so 9:30 is tomorrow.
        $until = $this->at('16:00:00')->create($this->user, ['mode' => 'until', 'until_time' => '09:30', 'timezone' => 'America/Chicago', 'start' => true])['timer'];
        self::assertSame('Until 9:30 AM', $until['name']);
        self::assertSame((new DateTimeImmutable('2026-11-28 15:30:00', new DateTimeZone('UTC')))->getTimestamp() * 1000, $until['ends_at']);
        $this->expectException(ValidationException::class);
        $this->at('16:05:00')->pause($this->user, $until['id']);
    }

    public function testATimerFromAnotherDeviceIsSavedOnceAndCanBeTemporary(): void
    {
        $input = ['name' => 'Tea', 'duration_seconds' => 240, 'remaining_seconds' => 200, 'origin' => 'pod', 'external_id' => 'pod-1', 'keep' => false, 'start' => true];
        $first = $this->at('16:00:00')->create($this->user, $input)['timer'];
        $second = $this->at('16:00:05')->create($this->user, $input)['timer'];
        self::assertSame($first['id'], $second['id']);
        self::assertSame(195, $second['remaining_seconds']);

        self::assertTrue($this->at('16:01:00')->stop($this->user, $first['id'])['removed']);
        self::assertSame([], $this->at('16:01:00')->list($this->user)['timers']);
    }

    public function testALengthCannotChangeWhileItRunsAndBadInputIsNamed(): void
    {
        $timers = $this->at('16:00:00');
        $id = $timers->create($this->user, ['duration_seconds' => 60, 'start' => true])['timer']['id'];
        self::assertSame('Rest', $timers->update($this->user, $id, ['name' => 'Rest'])['timer']['name']);
        try {
            $timers->update($this->user, $id, ['duration_seconds' => 90]);
            self::fail('A running timer changed its length.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('mode', $e->fields());
        }
        try {
            $timers->create($this->user, ['duration_seconds' => 90000, 'sound' => 'library:999', 'ring_seconds' => 1]);
            self::fail('A bad timer was saved.');
        } catch (ValidationException $e) {
            self::assertEqualsCanonicalizing(['duration_seconds', 'sound', 'ring_seconds'], array_keys($e->fields()));
        }
    }

    public function testTheLimitHoldsAndAnotherPersonsTimerIsNotFound(): void
    {
        $timers = $this->at('16:00:00');
        for ($i = 0; $i < TimerService::MAX_TIMERS; $i++) {
            $last = $timers->create($this->user, ['duration_seconds' => 60])['timer']['id'];
        }
        try {
            $timers->create($this->user, ['duration_seconds' => 60]);
            self::fail('The limit was passed.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('name', $e->fields());
        }
        $this->expectException(NotFoundException::class);
        $timers->start($this->user + 1, $last);
    }
}
