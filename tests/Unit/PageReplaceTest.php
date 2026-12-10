<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Auth\OAuthRules;
use Dashboard\Knowledge\PageReplace;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class PageReplaceTest extends TestCase
{
    private const SECRET = 'test-secret-value-16';

    public function testLiteralReplaceHonorsOccurrenceAndDoesNotTreatDotsAsRegex(): void
    {
        $body = "a.b axb a.b";
        $first = PageReplace::apply($body, $this->spec('a.b', 'Z', false, 'first'));
        self::assertSame(1, $first['count']);
        self::assertSame('Z axb a.b', $first['body']);
        self::assertSame('a.b', $first['changes'][0]['match']);

        $all = PageReplace::apply($body, $this->spec('a.b', 'Z', false, 'all'));
        self::assertSame(2, $all['count']);
        self::assertSame('Z axb Z', $all['body']);
        self::assertSame(2, $all['changes'][1]['index']);

        $second = PageReplace::apply($body, $this->spec('a.b', 'Z', false, '2'));
        self::assertSame('a.b axb Z', $second['body']);
        self::assertSame(1, $second['count']);
    }

    public function testRegexReplaceAndExpectCount(): void
    {
        $body = 'a.b axb a.b';
        $all = PageReplace::apply($body, $this->spec('a.b', 'Z', true, 'all', 3));
        self::assertSame('Z Z Z', $all['body']);
        self::assertSame(3, $all['found']);

        $kept = PageReplace::apply('id 12 and 34', $this->spec('(\d+)', 'n$1', true, 'first', 2));
        self::assertSame('id n12 and 34', $kept['body']);
        self::assertSame(1, $kept['count']);
        $both = PageReplace::apply('id 12 and 34', $this->spec('(\d+)', 'n${1}', true, 'all'));
        self::assertSame('id n12 and n34', $both['body']);
        self::assertSame(2, $both['count']);
        $slashed = PageReplace::apply('id 12 and 34', $this->spec('(\d+)', 'n\\1', true, '2'));
        self::assertSame('id 12 and n34', $slashed['body']);
        self::assertSame(1, $slashed['count']);

        try {
            PageReplace::apply($body, $this->spec('a.b', 'Z', true, 'all', 1));
            self::fail('a different match count writes nothing');
        } catch (ValidationException $e) {
            self::assertStringContainsString('found 3', $e->getMessage());
            self::assertArrayHasKey('expect_count', $e->fields());
        }
    }

    public function testLookaroundAndWordBoundariesChangeTheBody(): void
    {
        $price = 'price: 10 and price: 20';
        $all = PageReplace::apply($price, $this->spec('(?<=price: )(\d+)', 'n$1', true, 'all'));
        self::assertSame('price: n10 and price: n20', $all['body']);
        self::assertSame(2, $all['count']);
        self::assertSame(2, count($all['changes']));
        self::assertNotSame($price, $all['body']);

        $first = PageReplace::apply($price, $this->spec('(?<=price: )(\d+)', 'n$1', true, 'first'));
        self::assertSame('price: n10 and price: 20', $first['body']);
        self::assertSame(1, $first['count']);

        $second = PageReplace::apply($price, $this->spec('(?<=price: )(\d+)', 'n${1}', true, '2'));
        self::assertSame('price: 10 and price: n20', $second['body']);
        self::assertSame(1, $second['count']);

        $ahead = 'foo bar and foo baz';
        $marked = PageReplace::apply($ahead, $this->spec('foo(?= bar)', 'FOO', true, 'all'));
        self::assertSame('FOO bar and foo baz', $marked['body']);
        self::assertSame(1, $marked['count']);
        self::assertNotSame($ahead, $marked['body']);

        $twice = 'foo bar foo bar';
        self::assertSame('FOO bar foo bar', PageReplace::apply($twice, $this->spec('foo(?= bar)', 'FOO', true, 'first'))['body']);
        $indexed = PageReplace::apply($twice, $this->spec('foo(?= bar)', 'FOO', true, '2'));
        self::assertSame('foo bar FOO bar', $indexed['body']);
        self::assertSame(1, $indexed['count']);

        $words = 'cat catalog cat';
        $dogs = PageReplace::apply($words, $this->spec('\bcat\b', 'dog', true, 'all'));
        self::assertSame('dog catalog dog', $dogs['body']);
        self::assertSame(2, $dogs['count']);
        self::assertNotSame($words, $dogs['body']);
        self::assertSame('dog catalog cat', PageReplace::apply($words, $this->spec('\bcat\b', 'dog', true, 'first'))['body']);
        $secondCat = PageReplace::apply($words, $this->spec('\bcat\b', 'dog', true, '2'));
        self::assertSame('cat catalog dog', $secondCat['body']);
        self::assertSame(1, $secondCat['count']);

        $plan = [
            'scope' => 'page',
            'page_id' => 4,
            'folder_id' => null,
            'include_subfolders' => false,
            'find' => '(?<=price: )(\d+)',
            'replace' => 'n$1',
            'regex' => true,
            'occurrence' => 'all',
            'heading' => null,
            'expect_count' => null,
            'pages' => [['id' => 4, 'version' => 1, 'count' => $all['count']]],
        ];
        $opened = PageReplace::open(PageReplace::sign($plan, self::SECRET), self::SECRET);
        self::assertSame($all['count'], $opened['pages'][0]['count']);
        self::assertSame(2, $opened['pages'][0]['count']);
    }

    public function testHeadingLimitsTheMatchAndZeroMatchesThrow(): void
    {
        $body = "# Keep\n\nalpha\n\n## Log\n\nalpha\n";
        $changed = PageReplace::apply($body, $this->spec('alpha', 'beta', false, 'all', null, 'Log'));
        self::assertStringContainsString("# Keep\n\nalpha\n", $changed['body']);
        self::assertStringContainsString("## Log\n\nbeta\n", $changed['body']);
        self::assertSame(1, $changed['count']);

        try {
            PageReplace::apply('nothing here', $this->spec('missing', 'x'));
            self::fail('zero matches must not return a body');
        } catch (ValidationException $e) {
            self::assertStringContainsString('No matches', $e->getMessage());
        }
    }

    public function testEmptyReplaceDeletesAndPastOccurrenceWritesNothing(): void
    {
        $gone = PageReplace::apply('keep drop keep', $this->spec('drop ', '', false, 'first'));
        self::assertSame('keep keep', $gone['body']);
        try {
            PageReplace::apply('one', $this->spec('one', 'two', false, '3'));
            self::fail('an occurrence past the end writes nothing');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('occurrence', $e->fields());
        }
    }

    public function testBadPatternsAreRejected(): void
    {
        try {
            PageReplace::apply('aaaa', $this->spec('(a+)+', 'z', true));
            self::fail('a nested quantifier is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('backtrack', $e->getMessage());
        }
        try {
            PageReplace::apply('abc', $this->spec('(', 'z', true));
            self::fail('a broken pattern is an error');
        } catch (ValidationException $e) {
            self::assertStringContainsString('not valid', $e->getMessage());
        }
        $started = hrtime(true);
        $bomb = str_repeat('a?', 18) . str_repeat('a', 18);
        try {
            PageReplace::apply(str_repeat('a', 18), $this->spec($bomb, 'z', true));
            self::fail('a pattern that explodes is refused');
        } catch (ValidationException $e) {
            self::assertLessThan(1_000_000_000, hrtime(true) - $started);
            self::assertStringContainsString('too long', $e->getMessage());
        }
    }

    public function testCapsAndPlanToken(): void
    {
        try {
            PageReplace::assertBudget(PageReplace::MAX_PAGES + 1, 1);
            self::fail('too many pages is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('50', $e->getMessage());
        }
        try {
            PageReplace::apply(str_repeat('a', PageReplace::MAX_MATCHES + 1), $this->spec('a', 'b'));
            self::fail('too many matches is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }

        $plan = [
            'scope' => 'folder',
            'page_id' => null,
            'folder_id' => 4,
            'include_subfolders' => false,
            'find' => 'alpha',
            'replace' => 'beta',
            'regex' => false,
            'occurrence' => 'all',
            'heading' => null,
            'expect_count' => null,
            'pages' => [['id' => 9, 'version' => 2, 'count' => 1]],
        ];
        $token = PageReplace::sign($plan, self::SECRET);
        $opened = PageReplace::open($token, self::SECRET);
        self::assertTrue(PageReplace::matchesRequest($opened, $plan));
        self::assertSame(2, $opened['pages'][0]['version']);
        $other = $plan;
        $other['find'] = 'gamma';
        self::assertFalse(PageReplace::matchesRequest($opened, $other));
        try {
            PageReplace::open(substr($token, 0, -4) . 'xxxx', self::SECRET);
            self::fail('a tampered plan token is refused');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('plan_token', $e->fields());
        }
    }

    public function testBulkScopeIsNotImpliedByReadWriteOrPagesWrite(): void
    {
        self::assertSame('pages:write', PageReplace::requiredScope('page'));
        self::assertSame('pages:write', PageReplace::requiredScope('folder'));
        self::assertSame('pages:bulk', PageReplace::requiredScope('vault'));
        self::assertSame(['pages:bulk'], Scope::normalize(['pages:bulk']));
        self::assertSame(['*'], Scope::normalize(['*']));
        self::assertSame(['*', 'pages:bulk'], Scope::normalize(['*', 'pages:bulk']));
        $coreWrite = [];
        $coreRead = [];
        foreach (Scope::CORE as $area) {
            $coreWrite[] = $area . ':write';
            $coreRead[] = $area . ':read';
        }
        foreach ([$coreRead, $coreWrite, ['*'], ['pages:write'], ['read'], ['write']] as $granted) {
            $normalized = in_array($granted[0], ['read', 'write'], true) ? Scope::normalize($granted) : $granted;
            self::assertFalse(Scope::allows($normalized, 'pages:bulk'));
        }
        self::assertTrue(Scope::allows(['pages:bulk'], 'pages:bulk'));
        self::assertFalse(Scope::allows(['pages:bulk'], 'pages:write'));
        self::assertFalse(Scope::allows(['pages:write'], 'pages:bulk'));
        self::assertFalse(OAuthRules::withinAllowed('pages:bulk', ['*']));
        self::assertTrue(OAuthRules::withinAllowed('pages:bulk', ['*', 'pages:bulk']));
        self::assertContains('pages:bulk', OAuthRules::known(false));
    }

    /**
     * @return array{find: string, replace: string, regex: bool, occurrence: string, expect_count: ?int, heading: ?string}
     */
    private function spec(string $find, string $replace, bool $regex = false, string $occurrence = 'all', ?int $expect = null, ?string $heading = null): array
    {
        return PageReplace::spec([
            'find' => $find,
            'replace' => $replace,
            'regex' => $regex,
            'occurrence' => $occurrence,
            'expect_count' => $expect,
            'heading' => $heading,
        ]);
    }
}
