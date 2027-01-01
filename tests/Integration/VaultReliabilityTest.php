<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Knowledge\PageService;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ValidationException;

final class VaultReliabilityTest extends PgsqlTestCase
{
    private int $user;

    private PageService $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->pages = new PageService($this->db, new AuditLog($this->db));
    }

    public function testAppendReturnBodyKeepsIdentityAndHeading(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Log',
            'body'  => "# Log\n\n## Day\n\n- first\n",
        ]);
        $written = $this->pages->append($this->user, [
            'page_id'       => (int) $page['id'],
            'text'          => '- second',
            'under_heading' => 'Day',
            'return_body'   => true,
        ], 'ai', 'append_page', 'Ada');
        self::assertSame((int) $page['id'], (int) $written['id']);
        self::assertGreaterThan(0, (int) $written['version']);
        self::assertNotSame('', (string) $written['updated_at']);
        self::assertSame('Day', $written['heading']);
        self::assertSame('- second', $written['snippet']);
        self::assertStringContainsString('- second', (string) $written['body']);
        self::assertNotSame('', (string) $written['body']);
    }

    public function testMissingDateHeadingIsNewestFirst(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Vault Changelog copy',
            'body'  => "# Vault Changelog\n\nIntro.\n\n## 2026-12-20\n\n- new\n\n## 2026-12-10\n\n- old\n",
        ]);
        $written = $this->pages->append($this->user, [
            'page_id'       => (int) $page['id'],
            'text'          => '- mid',
            'under_heading' => '2026-12-15',
            'create_heading'=> true,
            'dedupe'        => true,
        ], 'ai', 'append_page', 'Ada');
        $body = (string) $written['body'];
        self::assertLessThan(strpos($body, '## 2026-12-10'), strpos($body, '## 2026-12-15'));
        self::assertGreaterThan(strpos($body, '## 2026-12-20'), strpos($body, '## 2026-12-15'));
        $again = $this->pages->append($this->user, [
            'page_id'       => (int) $page['id'],
            'text'          => '- mid',
            'under_heading' => '2026-12-15',
            'dedupe'        => true,
            'return_body'   => false,
        ], 'ai', 'changelog_add', 'Ada');
        self::assertTrue($again['skipped']);
        self::assertSame('- mid', $again['snippet']);
        self::assertArrayHasKey('updated_at', $again);
    }

    public function testChangedSinceIncludesFolderAndFolderDeleteKeepsUpdatedAt(): void
    {
        $folder = $this->pages->createFolder($this->user, 'Health', null);
        $page = $this->pages->create($this->user, [
            'title'     => 'Pulse',
            'body'      => 'ok',
            'folder_id' => $folder['id'],
        ], 'ai', 'write_page', 'Grok');
        $before = (string) $page['updated_at'];
        $rows = $this->pages->changedSince($this->user, '2020-01-01');
        self::assertSame(['id', 'title', 'folder', 'updated_at', 'last_editor'], array_keys($rows[0]));
        self::assertSame('Pulse', $rows[0]['title']);
        self::assertSame('Health', $rows[0]['folder']);
        self::assertSame('Grok', $rows[0]['last_editor']);
        $this->pages->deleteFolder($this->user, (int) $folder['id'], true);
        $after = $this->pages->get($this->user, (int) $page['id']);
        self::assertSame($before, (string) $after['updated_at']);
        self::assertNull($after['folder_id']);
    }

    public function testExpectedVersionConflictsOnAppendAndPatch(): void
    {
        $page = $this->pages->create($this->user, ['title' => 'Notes', 'body' => "## Log\n\nold\n"]);
        $id = (int) $page['id'];
        $version = (int) $page['version'];
        $this->pages->append($this->user, ['page_id' => $id, 'text' => 'one'], 'ai', 'append_page', 'Ada');
        try {
            $this->pages->append($this->user, [
                'page_id'          => $id,
                'text'             => 'two',
                'expected_version' => $version,
            ], 'ai', 'append_page', 'Ada');
            self::fail('a stale append must not write');
        } catch (ConflictException $e) {
            self::assertSame('stale_write', $e->codeName);
        }
        $fresh = $this->pages->get($this->user, $id);
        try {
            $this->pages->patch($this->user, [
                'page_id'          => $id,
                'mode'             => 'replace_section',
                'heading'          => 'Log',
                'text'             => 'fresh',
                'expected_version' => $version,
            ], 'ai', 'patch_page', 'Ada');
            self::fail('a stale patch must not write');
        } catch (ConflictException $e) {
            self::assertSame('stale_write', $e->codeName);
        }
        self::assertStringContainsString('one', (string) $this->pages->get($this->user, $id)['body']);
        self::assertSame((int) $fresh['version'], (int) $this->pages->get($this->user, $id)['version']);
    }

    public function testMetaAndSectionOmitTheRestOfThePage(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Manual',
            'body'  => "# Manual\n\nIntro stays.\n\n## Setup\n\ndo this\n\n## Tail\n\nend\n",
        ]);
        $meta = $this->pages->meta($this->user, (int) $page['id'], null, null);
        self::assertSame((int) $page['version'], $meta['version']);
        self::assertGreaterThan(10, $meta['size']);
        self::assertSame('Setup', $meta['headings'][1]['text']);
        self::assertArrayNotHasKey('body', $meta);
        $section = $this->pages->getSection($this->user, ['page_id' => (int) $page['id'], 'heading' => 'Setup']);
        self::assertStringContainsString('do this', $section['body']);
        self::assertStringNotContainsString('Intro stays', $section['body']);
        self::assertSame((int) $page['version'], $section['version']);
    }

    public function testPrefixWikilinkAndBrokenLinks(): void
    {
        $log = $this->pages->create($this->user, [
            'title' => 'Coder - Director — Log',
            'body'  => 'notes',
        ]);
        $from = $this->pages->create($this->user, [
            'title' => 'Index',
            'body'  => "See [[Coder - Director]] and [[Missing Page]].\n",
        ]);
        $resolved = $this->pages->resolveLink($this->user, '[[Coder - Director]]');
        self::assertSame((int) $log['id'], $resolved['page_id']);
        self::assertTrue($resolved['prefix']);
        $broken = $this->pages->brokenLinks($this->user, (int) $from['id']);
        self::assertSame(['Missing Page'], $broken['pages'][0]['links']);
    }

    public function testMoveAndReplaceOneSection(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Order',
            'body'  => "# Order\n\n## Alpha\n\na\n\n## Beta\n\nb\n\n## Gamma\n\nc\n",
        ]);
        $id = (int) $page['id'];
        $moved = $this->pages->moveSection($this->user, [
            'page_id' => $id,
            'heading' => 'Gamma',
            'before_heading' => 'Alpha',
        ], 'ai', 'move_section', 'Ada');
        self::assertLessThan(strpos((string) $moved['body'], '## Alpha'), strpos((string) $moved['body'], '## Gamma'));
        $reversed = $this->pages->reorderSections($this->user, [
            'page_id' => $id,
            'reverse' => true,
        ], 'ai', 'reorder_sections', 'Ada');
        $order = (string) $reversed['body'];
        self::assertLessThan(strpos($order, '## Alpha'), strpos($order, '## Beta'));
        self::assertLessThan(strpos($order, '## Gamma'), strpos($order, '## Alpha'));
        $replaced = $this->pages->patch($this->user, [
            'page_id' => $id,
            'mode'    => 'replace_section',
            'heading' => 'Beta',
            'text'    => 'fresh',
        ], 'ai', 'patch_page', 'Ada');
        self::assertStringContainsString("## Beta\n\nfresh\n", (string) $replaced['body']);
        self::assertStringContainsString('## Alpha', (string) $replaced['body']);
    }

    public function testAppendOnlySettingRefusesAFullWrite(): void
    {
        $page = $this->pages->create($this->user, ['title' => 'Locked log', 'body' => "- a\n"]);
        ToolPrefs::save($this->db, $this->user, 'vault', ['append_only_pages' => (string) $page['id']]);
        try {
            $this->pages->update($this->user, (int) $page['id'], ['body' => 'whole'], 'ai', 'write_page', 'Ada');
            self::fail('an append-only page must refuse write_page');
        } catch (ValidationException $e) {
            self::assertStringContainsString('append-only', $e->getMessage());
        }
        $appended = $this->pages->append($this->user, [
            'page_id' => (int) $page['id'],
            'text'    => '- b',
        ], 'ai', 'append_page', 'Ada');
        self::assertStringContainsString('- b', (string) $appended['body']);
    }

    public function testSearchSnippetAndLimitStayOnTheMatchingPage(): void
    {
        $this->pages->create($this->user, ['title' => 'Kitchen', 'body' => 'unrelated notes about tea']);
        $hit = $this->pages->create($this->user, [
            'title' => 'Health notes',
            'body'  => 'The word tequila appears once in this health page.',
        ]);
        $found = $this->pages->list($this->user, 'tequila', 20);
        self::assertCount(1, $found);
        self::assertSame((int) $hit['id'], (int) $found[0]['id']);
        self::assertStringContainsString('tequila', (string) $found[0]['snippet']);
        self::assertArrayHasKey('rank', $found[0]);
    }

    public function testLargeReadTruncatesWithANotice(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Long',
            'body'  => str_repeat("line of text\n", 2000),
        ]);
        $cut = $this->pages->get($this->user, (int) $page['id'], ['truncate' => true, 'max_bytes' => 2000]);
        self::assertTrue($cut['truncated']);
        self::assertNotSame('', (string) $cut['body']);
        self::assertNotNull($cut['next_offset']);
        self::assertStringContainsString('truncated', (string) $cut['notice']);
        $full = $this->pages->get($this->user, (int) $page['id']);
        self::assertGreaterThan(strlen((string) $cut['body']), strlen((string) $full['body']));
    }
}
