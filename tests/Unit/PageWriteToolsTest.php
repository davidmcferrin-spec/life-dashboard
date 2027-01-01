<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Knowledge\PageLint;
use Dashboard\Knowledge\PagePatch;
use Dashboard\Knowledge\PageService;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class PageWriteToolsTest extends TestCase
{
    public function testDateHeadingIsCreatedNewestFirstAfterTheIntro(): void
    {
        $body = "# Vault Changelog\n\nIntro stays.\n\n## 2026-12-15\n\n- older day\n\n## 2026-12-10\n\n- oldest\n";
        $newest = PagePatch::appendUnder($body, '- fresh', '2026-12-17', null, 'end', true, false);
        self::assertStringContainsString("Intro stays.\n\n## 2026-12-17\n\n- fresh\n\n## 2026-12-15", $newest['body']);
        self::assertTrue($newest['created_heading']);
        self::assertStringContainsString('- older day', $newest['body']);
        self::assertStringContainsString('- oldest', $newest['body']);

        $middle = PagePatch::appendUnder($body, '- mid', '2026-12-12', null, 'end', true, false);
        self::assertStringContainsString("## 2026-12-15\n\n- older day\n\n## 2026-12-12\n\n- mid\n\n## 2026-12-10", $middle['body']);

        $older = PagePatch::appendUnder($body, '- tail', '2026-12-01', null, 'end', true, false);
        self::assertStringContainsString("## 2026-12-10\n\n- oldest\n\n## 2026-12-01\n\n- tail", $older['body']);
    }

    public function testNewDateHeadingGoesAfterTheIntro(): void
    {
        $body = "# Notes\n\nIntro.\n\n## Log\n\nstay\n";
        $added = PagePatch::appendUnder($body, '- day', '2026-12-17', null, 'end', true, false);
        self::assertStringContainsString("Intro.\n\n## 2026-12-17\n\n- day\n\n## Log\n\nstay", $added['body']);
        self::assertLessThan(strpos($added['body'], '## Log'), strpos($added['body'], '## 2026-12-17'));

        $untitled = PagePatch::appendUnder("Intro.\n\n## Log\n\nstay\n", '- day', '2026-12-17', null, 'end', true, false);
        self::assertStringStartsWith("Intro.\n\n## 2026-12-17\n\n- day\n\n## Log", $untitled['body']);
    }

    public function testNonDateHeadingIsCreatedAtTheEnd(): void
    {
        $body = "# Notes\n\nIntro.\n\n## Log\n\nstay\n";
        $added = PagePatch::appendUnder($body, 'new bit', 'Scratch', null, 'end', true, false);
        self::assertStringEndsWith("## Scratch\n\nnew bit\n", $added['body']);
        self::assertStringContainsString("## Log\n\nstay\n\n## Scratch", $added['body']);
        self::assertSame(['Scratch'], $added['created']);
    }

    public function testDuplicateHeadingIsAnError(): void
    {
        $body = "## 2026-12-10\n\na\n\n## 2026-12-10\n\nb\n";
        try {
            PagePatch::appendUnder($body, '- again', '2026-12-10', null, 'end', true, false);
            self::fail('a duplicate heading must not be chosen');
        } catch (ValidationException $e) {
            self::assertStringContainsString('more than once', $e->getMessage());
        }
    }

    public function testPositionTopAndSubheading(): void
    {
        $body = "## 2026-12-17\n\n### Done\n\nold\n\n## 2026-12-16\n\n### Done\n\nother\n";
        $top = PagePatch::appendUnder($body, '- first', '2026-12-17', 'Done', 'top', false, false);
        self::assertStringContainsString("### Done\n\n- first\n\nold\n\n## 2026-12-16", $top['body']);
        self::assertStringContainsString("### Done\n\nother", $top['body']);
        self::assertSame(1, substr_count($top['body'], '- first'));

        $created = PagePatch::appendUnder($body, '- nest', '2026-12-17', 'Later', 'end', true, false);
        self::assertStringContainsString("### Later\n\n- nest", $created['body']);
        self::assertStringContainsString('old', $created['body']);
        self::assertStringNotContainsString("## 2026-12-16\n\n### Later", $created['body']);
    }

    public function testDedupeSkipsAnExistingLine(): void
    {
        $body = "## Log\n\n- shipped\n";
        $again = PagePatch::appendUnder($body, '- shipped', 'Log', null, 'end', false, true);
        self::assertTrue($again['skipped']);
        self::assertSame($body, $again['body']);
        $mixed = PagePatch::appendUnder($body, "- shipped\n- next", 'Log', null, 'end', false, true);
        self::assertFalse($mixed['skipped']);
        self::assertSame(1, $mixed['skipped_lines']);
        self::assertStringContainsString("- shipped\n\n- next", $mixed['body']);
        self::assertSame(1, substr_count($mixed['body'], '- shipped'));
    }

    public function testLiteralNewlineEscapeIsRejectedUnlessIntentional(): void
    {
        try {
            PagePatch::rejectEscapedNewlines("hello\\nworld", 'text');
            self::fail('a literal backslash-n must be rejected');
        } catch (ValidationException $e) {
            self::assertStringContainsString('real newline', $e->getMessage());
        }
        PagePatch::rejectEscapedNewlines("hello\nworld", 'text');
        $fenced = "```\nprint(\"\\n\")\n```";
        PagePatch::rejectEscapedNewlines($fenced, 'text');
        PagePatch::rejectEscapedNewlines("see `\\n` in code", 'text');
        $kept = PagePatch::appendUnder("## Log\n\nstay\n", "hello\\nworld", 'Log', null, 'end', false, false, true);
        self::assertStringContainsString("hello\\nworld", $kept['body']);
    }

    public function testUpdatedLineInTheIntroChangesOnASectionPatch(): void
    {
        $body = "Updated: 2026-01-02\n\n## Log\n\nold\n\nUpdated: 1999-01-01\n";
        $touched = PagePatch::touchUpdated($body, '2026-12-17');
        self::assertStringStartsWith("Updated: 2026-12-17\n\n## Log", $touched);
        self::assertStringContainsString('Updated: 1999-01-01', $touched);
        $emphasis = PagePatch::touchUpdated("**Updated:** Dec 4\n\n## Log\n", '2026-12-17');
        self::assertStringStartsWith('**Updated:** 2026-12-17', $emphasis);
        $sentence = PagePatch::touchUpdated("The log was updated on 2026-01-02.\n\n## Log\n", '2026-12-17');
        self::assertStringContainsString('2026-01-02', $sentence);
    }

    public function testSectionAndTailReads(): void
    {
        $body = "# Keep\n\nstay\n\n## Log\n\none\n\n## Tail\n\nend\n";
        self::assertStringContainsString('## Log', PagePatch::sectionText($body, 'Log'));
        self::assertStringNotContainsString('# Keep', PagePatch::sectionText($body, 'Log'));
        self::assertSame("end\n", PagePatch::tailLines($body, 1));
    }

    public function testChangelogLineAndAppendOnlyGuard(): void
    {
        self::assertSame(
            '- 2026-12-17 · Ada · Vault · added a heading',
            PagePatch::changelogLine('2026-12-17', 'Ada', 'Vault', 'added a heading')
        );
        PageService::guardFullReplace(91, 'patch_page', []);
        PageService::guardFullReplace(91, 'append_page', []);
        PageService::guardFullReplace(4, 'write_page', []);
        PageService::guardFullReplace(91, null, [], 'user');
        try {
            PageService::guardFullReplace(91, 'write_page', ['expected_version' => 3]);
            self::fail('page 91 write_page is refused even with expected_version');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            PageService::guardFullReplace(91, 'write_page', []);
            self::fail('page 91 write_page is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            PageService::guardFullReplace(91, 'dashboard', ['body' => 'whole']);
            self::fail('the generic dashboard write is refused on page 91');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            PageService::guardFullReplace(91, null, ['body' => 'whole'], 'ai');
            self::fail('a bearer update with no tool header is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            PageService::guardFullReplace(91, 'patch_page', ['body' => 'whole'], 'ai');
            self::fail('a bearer update is refused whatever the tool header');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function testMissingDateHeadingIsCreatedNewestFirstAndDedupeSkips(): void
    {
        $body = "# Vault Changelog\n\nIntro.\n\n## 2026-12-20 · Friday\n\n- new\n\n## 2026-12-10\n\n- old\n";
        $added = PagePatch::appendUnder($body, '- mid', '2026-12-15', null, 'end', false, true);
        self::assertTrue($added['created_heading']);
        self::assertStringContainsString("## 2026-12-20 · Friday\n\n- new\n\n## 2026-12-15\n\n- mid\n\n## 2026-12-10", $added['body']);
        $again = PagePatch::appendUnder($added['body'], '- mid', '2026-12-15', null, 'end', false, true);
        self::assertTrue($again['skipped']);
        $named = PagePatch::appendUnder($body, '- same day', '2026-12-20', null, 'end', false, false);
        self::assertFalse($named['created_heading']);
        self::assertStringContainsString('- same day', $named['body']);
        self::assertSame(1, substr_count($named['body'], '## 2026-12-20'));
    }

    public function testMoveAndReverseSections(): void
    {
        $body = "# Page\n\nIntro.\n\n## Alpha\n\na\n\n## Beta\n\nb\n\n## Gamma\n\nc\n";
        $moved = PagePatch::moveSection($body, 'Gamma', 'Alpha');
        self::assertLessThan(strpos($moved, '## Alpha'), strpos($moved, '## Gamma'));
        $reversed = PagePatch::reorderSections($body, null, true);
        self::assertLessThan(strpos($reversed, '## Beta'), strpos($reversed, '## Gamma'));
        self::assertLessThan(strpos($reversed, '## Alpha'), strpos($reversed, '## Beta'));
        $replaced = PagePatch::apply($body, 'replace_section', 'fresh', 'Beta');
        self::assertStringContainsString("## Beta\n\nfresh\n", $replaced);
        self::assertStringContainsString("## Alpha\n\na\n", $replaced);
    }

    public function testArchiveMovesOnlyOlderDateSections(): void
    {
        $body = "# Vault Changelog\n\nIntro.\n\n## 2026-12-20\n\n- new\n\n## 2026-12-10\n\n- old\n\n## 2026-12-10\n\n- again\n\n## Notes\n\nkeep\n\n## 2026-12-01\n\n- older\n";
        $split = PagePatch::takeOlderDates($body, '2026-12-15');
        self::assertSame(['2026-12-10', '2026-12-10', '2026-12-01'], $split['headings']);
        self::assertStringContainsString('## 2026-12-20', $split['kept']);
        self::assertStringContainsString('## Notes', $split['kept']);
        self::assertStringContainsString('keep', $split['kept']);
        self::assertStringNotContainsString('## 2026-12-10', $split['kept']);
        self::assertStringNotContainsString('## 2026-12-01', $split['kept']);
        $archive = PagePatch::insertMovedDates("# Vault Changelog archive\n\nWeeks that left the changelog.\n", $split['sections']);
        self::assertLessThan(strpos($archive, '## 2026-12-01'), strpos($archive, '## 2026-12-10'));
        self::assertStringContainsString('- older', $archive);
        self::assertStringContainsString('- again', $archive);

        $secret = 'test-archive-plan-secret';
        $token = PagePatch::signArchive(91, '2026-12-15', 4, $split['headings'], $secret);
        self::assertSame(
            ['page_id' => 91, 'before' => '2026-12-15', 'version' => 4, 'headings' => $split['headings']],
            PagePatch::openArchive($token, $secret)
        );
    }

    public function testLintFlagsIndCorruptionAndNullLinks(): void
    {
        $flags = PageLint::flags(
            "See 202 ind6-11-30 and Dec  ind4.\nA normal 2026-11-30 stays.\nInside words stay.\n[[null]]\n",
            [['title' => 'Missing page', 'id' => null], ['title' => 'Home', 'id' => 4]]
        );
        $codes = array_column($flags, 'code');
        self::assertContains('inserted_ind', $codes);
        self::assertContains('broken_wikilink', $codes);
        $blob = implode("\n", array_column($flags, 'excerpt'));
        self::assertStringContainsString('202 ind6', $blob);
        self::assertStringContainsString('Dec  ind4', $blob);
        self::assertStringContainsString('[[Missing page]]', $blob);
        self::assertStringNotContainsString('Home', $blob);
        self::assertSame([], PageLint::flags('Clean 2026-11-30 and [[Home]]', [['title' => 'Home', 'id' => 1]]));
        $fenced = PageLint::flags("```\n202 ind6-11-30\n```\n", []);
        self::assertSame([], $fenced);
    }

    public function testSliceBytesKeepsUtf8CharactersWhole(): void
    {
        $body = "aa\u{1F600}bb";
        $cut = PagePatch::sliceBytes($body, 0, 3);
        self::assertSame('aa', $cut['body']);
        self::assertTrue(mb_check_encoding($cut['body'], 'UTF-8'));
        self::assertSame(2, $cut['next_offset']);
        $mid = PagePatch::sliceBytes($body, 3, 4);
        self::assertSame("\u{1F600}", $mid['body']);
        self::assertSame(2, $mid['offset']);
        self::assertTrue(mb_check_encoding($mid['body'], 'UTF-8'));
        $tiny = PagePatch::sliceBytes($body, 2, 1);
        self::assertSame("\u{1F600}", $tiny['body']);
        self::assertSame(6, $tiny['next_offset']);
    }

    public function testReorderKeepsDuplicateHeadingsAndLevelOneText(): void
    {
        $body = "# Page\n\nIntro.\n\n## Alpha\n\na\n\n# Between\n\nkeep\n\n## Beta\n\nb\n\n## Alpha\n\nagain\n";
        $reversed = PagePatch::reorderSections($body, null, true);
        self::assertSame(strlen($body), strlen($reversed));
        self::assertSame(2, substr_count($reversed, '## Alpha'));
        self::assertStringContainsString("# Between\n\nkeep\n", $reversed);
        self::assertStringContainsString("again\n", $reversed);
        self::assertLessThan(strpos($reversed, '## Beta'), strpos($reversed, "## Alpha\n\nagain"));
        try {
            PagePatch::reorderSections($body, ['Beta', 'Alpha']);
            self::fail('an explicit order with duplicate headings is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('more than once', $e->getMessage());
        }
        $unique = "# Page\n\n## Alpha\n\na\n\n# Between\n\nkeep\n\n## Beta\n\nb\n";
        $ordered = PagePatch::reorderSections($unique, ['Beta', 'Alpha']);
        self::assertSame(strlen($unique), strlen($ordered));
        self::assertStringContainsString("# Between\n\nkeep\n", $ordered);
        self::assertLessThan(strpos($ordered, '## Alpha'), strpos($ordered, '## Beta'));
    }
}
