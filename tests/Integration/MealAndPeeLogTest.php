<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthBoard;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthSources;
use Dashboard\Health\MealEstimator;
use Dashboard\Health\PeeLog;
use Dashboard\Ollama\OllamaService;
use Dashboard\Support\Clock;
use Dashboard\Support\ConflictException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

/** The pee log, the meal log, and the app each number came from. */
final class MealAndPeeLogTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        // 8 PM on Friday, November 27 in Chicago.
        $this->svc = new Services($this->db, new Clock('America/Chicago', new DateTimeImmutable('2026-11-28 02:00:00', new DateTimeZone('UTC'))));
    }

    /** @param list<array<string, mixed>> $records */
    private function phone(array $records): void
    {
        (new HealthIngest($this->db, $this->svc->clock, $this->svc->health))->ingest($this->user, ['source' => 'health_connect', 'records' => $records]);
    }

    public function testANightTripIsOneDuringTheSleepThePhoneSent(): void
    {
        $this->phone([['type' => 'sleep', 'id' => 's1', 'start' => '2026-11-27T05:00:00Z', 'end' => '2026-11-27T13:30:00Z', 'zone_offset_minutes' => -360, 'stages' => []]]);
        $log = new PeeLog($this->db, $this->svc->clock);
        foreach (['2026-11-26T22:30', '2026-11-27T03:10', '2026-11-27T07:00', '2026-11-27T07:45', '2026-11-27T12:00'] as $at) {
            $log->add($this->user, ['logged_at' => $at]);
        }
        $this->svc->mealLog->add($this->user, ['description' => 'Soup']);
        $first = $log->add($this->user, ['client_id' => 'phone-tap-1', 'color' => 4, 'amount' => 'large', 'tags' => ['urgent']]);
        self::assertSame($first['entry']['id'], $log->add($this->user, ['client_id' => 'phone-tap-1'])['entry']['id']);
        self::assertSame(['Dark yellow', 'large', '8:00 PM'], [$first['entry']['color_label'], $first['entry']['amount'], $first['entry']['time']]);
        $sum = $log->summary($this->user);
        self::assertSame([5, 2, 1.0, 8.0, 0.0], [$sum['today'], $sum['last_night'], $sum['average_per_day'], $sum['longest_gap_hours'], $sum['hours_since_last']]);
        $days = array_column($log->list($this->user)['days'], null, 'date');
        self::assertSame([5, 2], [$days['2026-11-27']['count'], $days['2026-11-27']['night']]);
        self::assertSame(0, $days['2026-11-26']['night']);

        $id = $first['entry']['id'];
        self::assertNull($log->update($this->user, $id, ['color' => null, 'amount' => ''])['entry']['color']);
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('bob', 'b@x', 'h')");
        try {
            $log->delete((int) $this->db->lastInsertId(), $id);
            self::fail('Another person removed the entry.');
        } catch (NotFoundException) {
        }
        foreach ([['color' => 9], ['amount' => 'huge'], ['tags' => ['strained']], ['logged_at' => '2026-11-29T10:00']] as $bad) {
            try {
                $log->add($this->user, $bad);
                self::fail('Accepted ' . json_encode($bad));
            } catch (ValidationException) {
            }
        }
    }

    public function testAMealKeepsItsTimeAndCountsOnceItsNumbersAreConfirmed(): void
    {
        $protein = fn (): ?float => $this->svc->fitness->today($this->user)['log']['protein_g'];
        $meal = $this->svc->mealLog->add($this->user, ['description' => 'Chicken bowl', 'eaten_at' => '2026-11-27T12:15', 'nutrition' => ['kcal' => 610, 'protein_g' => 42, 'from' => 'ai']])['meal'];
        self::assertSame(['12:15 PM', 'lunch', '2026-11-27'], [$meal['time'], $meal['meal_type'], $meal['date']]);
        self::assertTrue($meal['nutrition']['estimated']);
        self::assertNull($protein(), 'An estimate is not counted.');
        $day = $this->svc->mealLog->list($this->user, null, null)['days'][0];
        self::assertSame([null, 42.0], [$day['total']['protein_g'], $day['estimated']['protein_g']]);

        $this->svc->mealLog->update($this->user, $meal['id'], ['confirmed' => true]);
        self::assertSame(42.0, $protein());
        $today = $this->svc->fitness->today($this->user);
        self::assertSame('Typed in', $today['log']['sources']['protein_g']);

        // Again for dinner. Its numbers were confirmed, and its type comes from the clock.
        $again = $this->svc->mealLog->add($this->user, ['repeat_id' => $meal['id'], 'client_id' => 'phone-tap-2'])['meal'];
        self::assertSame(['Chicken bowl', 'dinner', '8:00 PM'], [$again['description'], $again['meal_type'], $again['time']]);
        self::assertTrue($this->svc->mealLog->add($this->user, ['repeat_id' => $meal['id'], 'client_id' => 'phone-tap-2'])['repeated']);
        self::assertSame(84.0, $protein());
        self::assertSame([['Chicken bowl', 2]], array_map(static fn (array $one): array => [$one['description'], $one['times']], $this->svc->mealLog->recent($this->user)['meals']));

        // Moved to the day before, then removed.
        $this->svc->mealLog->update($this->user, $again['id'], ['eaten_at' => '2026-11-26T19:00']);
        self::assertSame(42.0, $protein());
        self::assertSame(['removed' => true], $this->svc->mealLog->delete($this->user, $meal['id']));
        self::assertNull($protein());
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM health_points WHERE metric = 'meal'"));
        self::assertNull($this->svc->mealLog->add($this->user, ['description' => 'Toast', 'date' => '2026-11-25', 'meal_type' => 'breakfast'])['meal']['time']);
    }

    public function testAMealAnAppSentTooIsCountedOnce(): void
    {
        $this->phone([['type' => 'nutrition', 'id' => 'n1', 'start' => '2026-11-27T18:20:00Z', 'end' => '2026-11-27T18:21:00Z', 'zone_offset_minutes' => -360, 'origin_pkg' => 'com.myfitnesspal.android', 'kcal' => 600, 'protein' => 40]]);
        $this->svc->mealLog->add($this->user, ['description' => 'The same lunch', 'eaten_at' => '2026-11-27T12:15', 'nutrition' => ['protein_g' => 42]]);
        $log = $this->svc->fitness->today($this->user)['log'];
        self::assertSame([40.0, 'MyFitnessPal'], [$log['protein_g'], $log['sources']['protein_g']]);
        $this->svc->mealLog->add($this->user, ['description' => 'Shake', 'eaten_at' => '2026-11-27T16:30', 'nutrition' => ['protein_g' => 25]]);
        self::assertSame(65.0, $this->svc->fitness->today($this->user)['log']['protein_g']);
    }

    public function testARecipeBringsItsProteinAndAReadingSitsByItsMeal(): void
    {
        $recipe = (int) $this->db->fetchScalar('INSERT INTO pantry_recipes (user_id, name, servings, protein_g) VALUES (?, ?, 4, 31.5) RETURNING id', [$this->user, 'Turkey chili']);
        $this->svc->mealLog->add($this->user, ['recipe_id' => $recipe, 'servings' => 2, 'eaten_at' => '2026-11-27T12:00']);
        $this->svc->mealLog->add($this->user, ['description' => 'Apple', 'eaten_at' => '2026-11-27T15:00']);
        $this->phone([
            ['type' => 'blood_glucose', 'id' => 'g1', 'start' => '2026-11-27T19:30:00Z', 'zone_offset_minutes' => -360, 'origin_pkg' => 'com.ketomojo.app', 'mg_dl' => 118],
            ['type' => 'blood_glucose', 'id' => 'g2', 'start' => '2026-11-28T01:50:00Z', 'zone_offset_minutes' => -360, 'origin_pkg' => 'com.ketomojo.app', 'mg_dl' => 92],
        ]);
        [$apple, $chili] = $this->svc->mealLog->list($this->user, null, null)['meals'];
        self::assertSame(['Turkey chili', 63.0, false], [$chili['description'], (float) $chili['nutrition']['protein_g'], $chili['nutrition']['estimated']]);
        self::assertEquals([['mg_dl' => 118.0, 'minutes_after' => 90, 'from' => 'Keto-Mojo']], $chili['glucose']);
        self::assertSame([], $apple['glucose'], 'Nearly five hours later is not about the apple.');
    }

    public function testEachNumberSaysWhichAppItCameFrom(): void
    {
        $this->phone([
            ['type' => 'weight', 'id' => 'w1', 'start' => '2026-11-27T13:00:00Z', 'zone_offset_minutes' => -360, 'origin_pkg' => 'com.withings.wiscale2', 'kg' => 80],
            ['type' => 'resting_heart_rate', 'id' => 'r1', 'start' => '2026-11-27T13:00:00Z', 'zone_offset_minutes' => -360, 'bpm' => 60],
        ]);
        (new \Dashboard\Health\HealthReadings($this->db, $this->svc->clock, new HealthIngest($this->db, $this->svc->clock, $this->svc->health)))->logGlucose($this->user, ['mg_dl' => 95, 'taken_at' => '2026-11-27T12:00']);
        $board = new HealthBoard($this->db, $this->svc->clock);
        $from = array_column($board->board($this->user)['cards'], 'from', 'metric');
        self::assertSame(['Withings', 'Health Connect', 'Typed in'], [$from['body'], $from['resting_hr'], $from['glucose']]);
        $read = array_column($board->day($this->user, '2026-11-27', false)['readings'], null, 'kind');
        self::assertSame(['Withings', '176.4 lb'], [$read['weight']['from'], $read['weight']['text']]);
        self::assertSame('Withings', $this->svc->fitness->today($this->user)['log']['sources']['weight']);
        self::assertSame(['Withings'], $this->svc->fitness->trends($this->user)['weight']['from']);
        $seen = HealthSources::seen($this->db, $this->user);
        self::assertSame([['package' => 'com.withings.wiscale2', 'name' => 'Withings']], $seen['body']);
        self::assertSame([], $seen['glucose']);

        // The phone sends the reading again, now with its app.
        $this->phone([['type' => 'resting_heart_rate', 'id' => 'r1', 'start' => '2026-11-27T13:00:00Z', 'zone_offset_minutes' => -360, 'origin_pkg' => 'com.sec.android.app.shealth', 'bpm' => 60]]);
        self::assertSame('Samsung Health', array_column($board->board($this->user)['cards'], 'from', 'metric')['resting_hr']);
    }

    public function testNoAnswerFromTheLocalModelIsSaidPlainly(): void
    {
        $client = new \Dashboard\Ollama\OllamaClient();
        (new OllamaService($this->db, null, $client))->save(['base_url' => 'http://127.0.0.1:9']);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The local AI did not answer');
        (new MealEstimator(new OllamaService($this->db, null, $client)))->estimate('Two eggs');
    }
}
