<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\BowelLog;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

final class BowelLogTest extends PgsqlTestCase
{
    private int $user;

    private BowelLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        // 10 AM on Friday, November 27 in Chicago.
        $this->log = new BowelLog($this->db, new Clock('America/Chicago', new DateTimeImmutable('2026-11-27 16:00:00', new DateTimeZone('UTC'))));
    }

    public function testOneTapIsNowAndARetryIsTheSameEntry(): void
    {
        $first = $this->log->add($this->user, ['bristol_type' => 4, 'client_id' => 'phone-tap-1']);
        self::assertSame(['2026-11-27', '10:00 AM', 4, 'Smooth and soft', [], null, 'manual'], array_map(
            static fn (string $key): mixed => $first['entry'][$key],
            ['date', 'time', 'bristol_type', 'type_label', 'tags', 'notes', 'source']
        ));
        $retry = $this->log->add($this->user, ['bristol_type' => 4, 'client_id' => 'phone-tap-1']);
        self::assertTrue($retry['repeated']);
        self::assertSame($first['entry']['id'], $retry['entry']['id']);
        self::assertSame('mcp', $this->log->add($this->user, ['bristol_type' => '3'], 'mcp')['entry']['source']);
        self::assertSame(['removed' => true], $this->log->undo($this->user, ['client_id' => 'phone-tap-1']));
        self::assertSame(['removed' => false], $this->log->undo($this->user, ['client_id' => 'phone-tap-1']));
        self::assertCount(1, $this->log->list($this->user)['entries']);
    }

    public function testAnEntryCanBeChangedAndOnlyByItsOwner(): void
    {
        $id = $this->log->add($this->user, ['bristol_type' => 2, 'notes' => 'after lunch'])['entry']['id'];
        $entry = $this->log->update($this->user, $id, ['logged_at' => '2026-11-26T21:30', 'tags' => ['strained', 'blood', 'strained']])['entry'];
        self::assertSame(['2026-11-26', '9:30 PM', ['strained', 'blood'], 'after lunch'], [$entry['date'], $entry['time'], $entry['tags'], $entry['notes']]);
        self::assertNull($this->log->update($this->user, $id, ['notes' => ''])['entry']['notes']);
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('bob', 'b@x', 'h')");
        $other = (int) $this->db->lastInsertId();
        self::assertSame([], $this->log->list($other)['entries']);
        try {
            $this->log->delete($other, $id);
            self::fail('Another person removed the entry.');
        } catch (NotFoundException) {
        }
        self::assertSame(['removed' => true], $this->log->delete($this->user, $id));
    }

    public function testBadInputIsRefused(): void
    {
        foreach ([['bristol_type' => 8], [], ['bristol_type' => 4, 'tags' => ['fast']], ['bristol_type' => 4, 'logged_at' => '2026-11-27T12:00'], ['bristol_type' => 4, 'client_id' => 'x'], ['bristol_type' => 4, 'notes' => str_repeat('a', 1001)]] as $input) {
            try {
                $this->log->add($this->user, $input);
                self::fail('Accepted ' . json_encode($input));
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->fields());
            }
        }
    }

    public function testTheSummaryCountsLocalDaysAndFlagsGently(): void
    {
        self::assertSame(['days' => 7, 'last' => null, 'days_since_last' => null, 'count' => 0, 'average_type' => null, 'flags' => []], $this->log->summary($this->user));
        $this->log->add($this->user, ['bristol_type' => 1, 'logged_at' => '2026-11-20T23:30']);
        $this->log->add($this->user, ['bristol_type' => 2, 'logged_at' => '2026-11-21T00:30', 'tags' => ['blood']]);
        $this->log->add($this->user, ['bristol_type' => 5, 'logged_at' => '2026-11-24T09:00']);
        $week = $this->log->summary($this->user);
        self::assertSame([2, 3.5, 3.04], [$week['count'], $week['average_type'], $week['days_since_last']]);
        // 3 days and an hour.
        self::assertSame(['blood', 'gap'], array_column($week['flags'], 'key'));
        self::assertSame(3, $this->log->summary($this->user, 30)['count']);
        $list = $this->log->list($this->user);
        self::assertSame(['2026-10-29', '2026-11-27'], [$list['from'], $list['to']]);
        self::assertSame([], $list['gaps'], 'Two missed days are not a gap.');
        self::assertSame(['2026-11-21'], array_column($this->log->list($this->user, '2026-11-21', '2026-11-22')['entries'], 'date'));
    }
}
