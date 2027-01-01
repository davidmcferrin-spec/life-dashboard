<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Config;
use Dashboard\Knowledge\PageService;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Settings\ToolSettings;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ForbiddenException;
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

    public function testAppendOnlyRefusesAiRewriteAndHidePaths(): void
    {
        $this->db->execute(
            'INSERT INTO pages (id, user_id, title, slug, kind, body) VALUES (91, ?, ?, ?, ?, ?)',
            [$this->user, 'Vault Changelog', 'vault-changelog', 'note', "# Vault Changelog\n\n## Alpha\n\nalpha keep\n\n## Beta\n\nbeta keep\n"]
        );
        $this->db->execute("SELECT setval(pg_get_serial_sequence('pages', 'id'), 91)");
        $this->pages->append($this->user, ['page_id' => 91, 'text' => '- seeded'], 'user', null, 'Ada');
        $refused = [
            'write_page' => fn () => $this->pages->update($this->user, 91, ['body' => 'whole'], 'ai', 'write_page', 'Ada'),
            'patch replace' => fn () => $this->pages->patch($this->user, [
                'page_id' => 91,
                'mode'    => 'replace',
                'find'    => 'alpha keep',
                'replace' => 'gone',
            ], 'ai', 'patch_page', 'Ada'),
            'find-replace' => fn () => $this->pages->findReplace($this->user, [
                'scope'   => 'page',
                'page_id' => 91,
                'find'    => 'alpha keep',
                'replace' => 'gone',
                'dry_run' => false,
            ], 'ai', 'vault_find_replace', 'Ada'),
            'replace_section' => fn () => $this->pages->patch($this->user, [
                'page_id' => 91,
                'mode'    => 'replace_section',
                'heading' => 'Alpha',
                'text'    => 'gone',
            ], 'ai', 'patch_page', 'Ada'),
            'move_section' => fn () => $this->pages->moveSection($this->user, [
                'page_id' => 91,
                'heading' => 'Beta',
                'before_heading' => 'Alpha',
            ], 'ai', 'move_section', 'Ada'),
            'reorder_sections' => fn () => $this->pages->reorderSections($this->user, [
                'page_id' => 91,
                'reverse' => true,
            ], 'ai', 'reorder_sections', 'Ada'),
            'archive' => fn () => $this->pages->archive($this->user, 91, 'ai', 'archive_page', 'Ada'),
            'restore' => fn () => $this->pages->restore($this->user, 91, (int) $this->pages->get($this->user, 91)['version'], 'ai', 'restore_page', 'Ada'),
        ];
        foreach ($refused as $path => $call) {
            try {
                $call();
                self::fail($path . ' must refuse an append-only page for an ai actor');
            } catch (ValidationException $e) {
                self::assertStringContainsString('append-only', $e->getMessage(), $path);
            }
        }
        $kept = $this->pages->get($this->user, 91);
        self::assertStringContainsString('alpha keep', (string) $kept['body']);
        self::assertFalse($kept['archived']);
        $userArchive = $this->pages->archive($this->user, 91, 'user', null, 'Ada');
        self::assertTrue($userArchive['archived']);
        $this->pages->unarchive($this->user, 91, 'user', null, 'Ada');
        $appended = $this->pages->append($this->user, [
            'page_id' => 91,
            'text'    => '- still allowed',
        ], 'ai', 'append_page', 'Ada');
        self::assertStringContainsString('- still allowed', (string) $appended['body']);
    }

    public function testVaultAdminFieldsRefuseANonAdminSave(): void
    {
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['admin', 'admin@x', 'h', 1]
        );
        $admin = (int) $this->db->lastInsertId();
        $settings = new ToolSettings($this->db);
        $guest = $settings->get($this->user, 'vault');
        self::assertNotContains('append_only_pages', array_column($guest['fields'], 'name'));
        self::assertNotContains('mcp_caller_limit', array_column($guest['fields'], 'name'));
        self::assertContains('page_read_bytes', array_column($guest['fields'], 'name'));
        try {
            $settings->save($this->user, 'vault', ['append_only_pages' => '']);
            self::fail('a non-admin must not clear append_only_pages');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('admin', $e->getMessage());
        }
        try {
            $settings->save($this->user, 'vault', ['mcp_caller_limit' => 12]);
            self::fail('a non-admin must not change mcp_caller_limit');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('admin', $e->getMessage());
        }
        $saved = $settings->save($admin, 'vault', [
            'append_only_pages' => '91',
            'mcp_caller_limit'  => 30,
            'mcp_token_limit'   => 90,
            'mcp_window'        => 45,
        ]);
        self::assertSame('91', $saved['values']['append_only_pages']);
        self::assertSame(30, $saved['values']['mcp_caller_limit']);
        $guestSave = $settings->save($this->user, 'vault', ['page_read_bytes' => 4000]);
        self::assertSame(4000, $guestSave['values']['page_read_bytes']);
    }

    public function testChangelogArchiveKeepsAConcurrentMonthlyEdit(): void
    {
        Config::overlay('APP_SECRET', 'test-archive-plan-secret');
        try {
            $source = $this->pages->create($this->user, [
                'title' => 'Week log',
                'body'  => "# Week log\n\n## 2026-12-20\n\n- new\n\n## 2026-12-10\n\n- old\n",
            ]);
            $month = $this->pages->create($this->user, [
                'title' => 'Vault Changelog 2026-12',
                'body'  => "# Vault Changelog 2026-12\n\nDays that left the changelog.\n\n- kept-before\n",
            ]);
            $preview = $this->pages->changelogArchive($this->user, [
                'page_id' => (int) $source['id'],
                'before'  => '2026-12-15',
            ], 'ai', 'changelog_archive', 'Ada');
            $this->pages->append($this->user, [
                'page_id' => (int) $month['id'],
                'text'    => '- concurrent edit',
            ], 'user', null, 'Ada');
            $moved = $this->pages->changelogArchive($this->user, [
                'page_id'    => (int) $source['id'],
                'before'     => '2026-12-15',
                'confirm'    => true,
                'plan_token' => $preview['plan_token'],
            ], 'ai', 'changelog_archive', 'Ada');
            self::assertTrue($moved['applied']);
            $archive = $this->pages->get($this->user, (int) $month['id']);
            self::assertStringContainsString('- kept-before', (string) $archive['body']);
            self::assertStringContainsString('- concurrent edit', (string) $archive['body']);
            self::assertStringContainsString('- old', (string) $archive['body']);
        } finally {
            Config::overlay('APP_SECRET', null);
        }
    }
}
