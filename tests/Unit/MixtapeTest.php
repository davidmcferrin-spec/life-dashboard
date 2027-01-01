<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Spotify\Mixtape;
use PHPUnit\Framework\TestCase;

final class MixtapeTest extends TestCase
{
    public function testCamelotNeighborsAndRelativesAreCompatible(): void
    {
        self::assertSame('8A', Mixtape::camelot(null, 'A minor'));
        self::assertSame('8A', Mixtape::camelot(null, 'A min'));
        self::assertSame('8B', Mixtape::camelot(null, 'C major'));
        self::assertSame('8B', Mixtape::camelot('8b', null));
        self::assertTrue(Mixtape::compatible('8A', '8A'));
        self::assertTrue(Mixtape::compatible('8A', '8B'));
        self::assertTrue(Mixtape::compatible('8A', '7A'));
        self::assertTrue(Mixtape::compatible('8A', '9A'));
        self::assertTrue(Mixtape::compatible('12A', '1A'));
        self::assertTrue(Mixtape::compatible('1B', '12B'));
        self::assertFalse(Mixtape::compatible('8A', '10A'));
        self::assertFalse(Mixtape::compatible('8A', '4B'));
        self::assertFalse(Mixtape::compatible('8A', null));
    }

    public function testChristmasRunsFromThanksgivingThroughJanuarySixth(): void
    {
        $window = [
            'start_anchor' => 'thanksgiving',
            'start_month' => null,
            'start_day' => null,
            'end_month' => 1,
            'end_day' => 6,
        ];
        self::assertSame('2026-11-26', Mixtape::thanksgiving(2026)->format('Y-m-d'));
        self::assertFalse(Mixtape::inWindow($window, new \DateTimeImmutable('2026-07-04')));
        self::assertFalse(Mixtape::inWindow($window, new \DateTimeImmutable('2026-11-25')));
        self::assertTrue(Mixtape::inWindow($window, new \DateTimeImmutable('2026-11-26')));
        self::assertTrue(Mixtape::inWindow($window, new \DateTimeImmutable('2026-12-25')));
        self::assertTrue(Mixtape::inWindow($window, new \DateTimeImmutable('2027-01-06')));
        self::assertFalse(Mixtape::inWindow($window, new \DateTimeImmutable('2027-01-07')));

        $summer = [
            'start_anchor' => '',
            'start_month' => 6,
            'start_day' => 1,
            'end_month' => 8,
            'end_day' => 31,
        ];
        self::assertTrue(Mixtape::inWindow($summer, new \DateTimeImmutable('2026-07-04')));
        self::assertFalse(Mixtape::inWindow($summer, new \DateTimeImmutable('2026-12-01')));
    }

    public function testPlanFollowsTheEnergyArcAndFlagsARoughJump(): void
    {
        $tracks = [
            ['uri' => 'spotify:track:low', 'energy' => 3, 'bpm' => 90, 'camelot' => '8A'],
            ['uri' => 'spotify:track:mid', 'energy' => 6, 'bpm' => 96, 'camelot' => '8A'],
            ['uri' => 'spotify:track:peak', 'energy' => 9, 'bpm' => 102, 'camelot' => '9A'],
            ['uri' => 'spotify:track:rest', 'energy' => 5, 'bpm' => 98, 'camelot' => '8B'],
            ['uri' => 'spotify:track:end', 'energy' => 4, 'bpm' => 140, 'camelot' => '1A'],
            ['uri' => 'spotify:track:bare', 'energy' => null, 'bpm' => null, 'camelot' => null],
        ];
        $plan = Mixtape::plan($tracks, Mixtape::ARC);
        self::assertContains('spotify:track:bare', array_column($plan['order'], 'uri'));
        self::assertCount(6, $plan['order']);
        self::assertSame('stored_metadata', $plan['order_signal']);
        self::assertSame(['spotify:track:bare'], array_column($plan['missing'], 'uri'));
        $rough = array_values(array_filter(
            $plan['rough'],
            static fn (array $row): bool => $row['to'] === 'spotify:track:end'
        ));
        self::assertNotSame([], $rough);
        self::assertContains('bpm', $rough[0]['reasons']);
        self::assertContains('key', $rough[0]['reasons']);
    }

    public function testPlanKeepsALockedTrackInItsSlot(): void
    {
        $plan = Mixtape::plan($this->arcTracks(), Mixtape::ARC, [
            'locks' => [['uri' => 'spotify:track:end', 'position' => 0]],
        ]);
        self::assertSame('spotify:track:end', $plan['order'][0]['uri']);
        self::assertCount(5, $plan['order']);
        self::assertSame(1, count(array_filter(
            $plan['order'],
            static fn (array $row): bool => $row['uri'] === 'spotify:track:end'
        )));
    }

    public function testPlanSwapsOneUnlockedSlot(): void
    {
        $tracks = $this->arcTracks();
        $tracks[] = ['uri' => 'spotify:track:alt', 'energy' => 6, 'bpm' => 97, 'camelot' => '8A'];
        $plan = Mixtape::plan($tracks, Mixtape::ARC, [
            'locks' => [
                ['uri' => 'spotify:track:low', 'position' => 0],
                ['uri' => 'spotify:track:peak', 'position' => 2],
                ['uri' => 'spotify:track:rest', 'position' => 3],
                ['uri' => 'spotify:track:end', 'position' => 4],
            ],
            'avoid' => ['spotify:track:mid'],
            'slots' => 5,
        ]);
        self::assertSame(
            ['spotify:track:low', 'spotify:track:alt', 'spotify:track:peak', 'spotify:track:rest', 'spotify:track:end'],
            array_column($plan['order'], 'uri')
        );
    }

    public function testPlanCanIgnoreKeyCompatibility(): void
    {
        $plan = Mixtape::plan($this->arcTracks(), Mixtape::ARC, ['key' => false]);
        self::assertSame(
            ['spotify:track:low', 'spotify:track:mid', 'spotify:track:peak', 'spotify:track:rest', 'spotify:track:end'],
            array_column($plan['order'], 'uri')
        );
        $rough = array_values(array_filter(
            $plan['rough'],
            static fn (array $row): bool => $row['to'] === 'spotify:track:end'
        ));
        self::assertNotSame([], $rough);
        self::assertContains('bpm', $rough[0]['reasons']);
        self::assertNotContains('key', $rough[0]['reasons']);
    }

    public function testPlanFitsATargetLengthWithoutDroppingALock(): void
    {
        $tracks = $this->arcTracks();
        foreach ($tracks as $i => $track) {
            $tracks[$i]['duration_ms'] = 600000;
        }
        $open = Mixtape::plan($tracks, Mixtape::ARC, ['target_ms' => 1500000]);
        self::assertSame(
            ['spotify:track:low', 'spotify:track:mid'],
            array_column($open['order'], 'uri')
        );

        $held = Mixtape::plan($tracks, Mixtape::ARC, [
            'target_ms' => 1500000,
            'locks' => [['uri' => 'spotify:track:end', 'position' => 4]],
        ]);
        self::assertSame(
            ['spotify:track:low', 'spotify:track:end'],
            array_column($held['order'], 'uri')
        );
        self::assertLessThanOrEqual(1500000, array_sum(array_column($held['order'], 'duration_ms')));

        $untimed = Mixtape::plan($this->arcTracks(), Mixtape::ARC, ['target_ms' => 1000]);
        self::assertCount(5, $untimed['order']);
    }

    public function testPlanSkipsADislikedTitleArtistAndTrack(): void
    {
        $tracks = $this->arcTracks();
        $tracks[2]['name'] = 'The Christmas Shoes';
        $tracks[2]['artists'] = ['Newsong'];
        $tracks[1]['artists'] = ['Blocked Band'];
        $byTitle = Mixtape::plan($tracks, Mixtape::ARC, [
            'dislikes' => ['titles' => ['Christmas Shoes']],
        ]);
        self::assertNotContains('spotify:track:peak', array_column($byTitle['order'], 'uri'));
        self::assertSame(['spotify:track:peak'], array_column($byTitle['blocked'], 'uri'));
        self::assertSame('dislike', $byTitle['blocked'][0]['reason']);

        $byArtist = Mixtape::plan($tracks, Mixtape::ARC, [
            'dislikes' => ['artists' => ['blocked band']],
        ]);
        self::assertNotContains('spotify:track:mid', array_column($byArtist['order'], 'uri'));

        $byUri = Mixtape::plan($tracks, Mixtape::ARC, [
            'dislikes' => ['tracks' => ['peak']],
            'locks' => [['uri' => 'spotify:track:peak', 'position' => 2]],
        ]);
        self::assertNotContains('spotify:track:peak', array_column($byUri['order'], 'uri'));
        self::assertSame([], array_column(Mixtape::plan($tracks, Mixtape::ARC)['blocked'], 'uri'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function testPlanFallsBackWhenEnergyIsMissing(): void
    {
        $stored = Mixtape::plan([
            ['uri' => 'spotify:track:a', 'mood_tags' => ['calm']],
            ['uri' => 'spotify:track:b', 'bpm' => 120],
        ], Mixtape::ARC);
        self::assertSame('stored_metadata', $stored['order_signal']);
        self::assertCount(2, $stored['order']);

        $genre = Mixtape::plan([
            ['uri' => 'spotify:track:c', 'genre_tags' => ['ambient'], 'year' => 1972],
            ['uri' => 'spotify:track:d', 'genre_tags' => ['dance'], 'year' => 2018],
        ], Mixtape::ARC);
        self::assertSame('genre_year', $genre['order_signal']);
        self::assertCount(2, $genre['order']);

        $neutral = Mixtape::plan([
            ['uri' => 'spotify:track:e'],
            ['uri' => 'spotify:track:f'],
        ], Mixtape::ARC);
        self::assertSame('neutral', $neutral['order_signal']);
        self::assertSame(['spotify:track:e', 'spotify:track:f'], array_column($neutral['order'], 'uri'));
    }

    private function arcTracks(): array
    {
        return [
            ['uri' => 'spotify:track:low', 'energy' => 3, 'bpm' => 90, 'camelot' => '8A'],
            ['uri' => 'spotify:track:mid', 'energy' => 6, 'bpm' => 96, 'camelot' => '8A'],
            ['uri' => 'spotify:track:peak', 'energy' => 9, 'bpm' => 102, 'camelot' => '9A'],
            ['uri' => 'spotify:track:rest', 'energy' => 5, 'bpm' => 98, 'camelot' => '8B'],
            ['uri' => 'spotify:track:end', 'energy' => 4, 'bpm' => 140, 'camelot' => '1A'],
        ];
    }
}
