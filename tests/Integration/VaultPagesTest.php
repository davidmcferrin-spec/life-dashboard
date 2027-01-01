<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Config;
use Dashboard\Knowledge\PageService;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ValidationException;

final class VaultPagesTest extends PgsqlTestCase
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

    public function testRenameRewritesLinksAndKeepsTheOldRevision(): void
    {
        $home = $this->pages->create($this->user, ['title' => 'Home', 'body' => 'start']);
        $trip = $this->pages->create($this->user, [
            'title' => 'Trip',
            'body' => "See [[Home|the house]] and [[Home#Door]].\n```\n[[Home]]\n```\n",
        ]);
        $renamed = $this->pages->update($this->user, (int) $home['id'], ['title' => 'House']);
        self::assertSame('House', $renamed['title']);

        $linked = $this->pages->get($this->user, (int) $trip['id']);
        self::assertStringContainsString('[[House|the house]]', $linked['body']);
        self::assertStringContainsString('[[House#Door]]', $linked['body']);
        self::assertStringContainsString("```\n[[Home]]\n```", $linked['body']);
        $byTitle = [];
        foreach ($linked['links'] as $link) {
            $byTitle[$link['title']] = $link;
        }
        self::assertSame((int) $home['id'], $byTitle['House']['id']);
        self::assertArrayNotHasKey('Home', $byTitle);
        self::assertSame('Trip', $renamed['backlinks'][0]['title']);

        $old = $this->db->fetchOne(
            'SELECT body FROM page_revisions WHERE page_id = ? AND version = 1',
            [(int) $trip['id']]
        );
        self::assertIsArray($old);
        self::assertStringContainsString('[[Home|the house]]', (string) $old['body']);
        $versions = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM page_revisions WHERE page_id = ?',
            [(int) $trip['id']]
        );
        self::assertSame(2, $versions);
    }

    public function testNestFavoriteRecentAndUnlinkedMention(): void
    {
        $home = $this->pages->create($this->user, ['title' => 'Home', 'body' => 'base']);
        $child = $this->pages->create($this->user, [
            'title' => 'Kitchen',
            'body' => 'Inside Home the kitchen.',
            'parent_id' => $home['id'],
        ]);
        self::assertSame((int) $home['id'], $child['parent_id']);
        self::assertSame('Kitchen', $this->pages->children($this->user, (int) $home['id'])[0]['title']);

        $grand = $this->pages->create($this->user, ['title' => 'Sink', 'body' => '']);
        $moved = $this->pages->setParent($this->user, (int) $grand['id'], (int) $child['id']);
        self::assertSame((int) $child['id'], $moved['parent_id']);
        try {
            $this->pages->setParent($this->user, (int) $home['id'], (int) $grand['id']);
            self::fail('a page cannot sit under its descendant');
        } catch (ValidationException $e) {
            self::assertStringContainsString('subpage', $e->getMessage());
        }

        $fav = $this->pages->setFavorite($this->user, (int) $home['id'], true);
        self::assertTrue($fav['favorite']);
        self::assertSame('Home', $this->pages->favorites($this->user)[0]['title']);
        $clear = $this->pages->setFavorite($this->user, (int) $home['id'], false);
        self::assertFalse($clear['favorite']);

        $this->pages->touch($this->user, (int) $child['id']);
        self::assertSame('Kitchen', $this->pages->opened($this->user, 5)[0]['title']);

        $mentions = $this->pages->mentionsFor($this->user, (int) $home['id']);
        self::assertSame('Kitchen', $mentions[0]['title']);

        $resolved = $this->pages->resolveLink($this->user, '[[Home#Door|house]]');
        self::assertSame((int) $home['id'], $resolved['page_id']);
        self::assertSame('Door', $resolved['heading']);
        self::assertSame('house', $resolved['alias']);
        self::assertNull($this->pages->resolveLink($this->user, '[[Missing page]]')['page_id']);

        $this->db->execute(
            "DELETE FROM settings_registry WHERE scope = 'user' AND user_id = ? AND setting_key = 'vault_link_index'",
            [$this->user]
        );
        $codePage = $this->pages->create($this->user, [
            'title' => 'Sample',
            'body' => "Real [[Home]]\n```\n[[Fence Only]]\n```\n",
        ]);
        $this->db->execute(
            "UPDATE pages SET updated_at = TIMESTAMP '2026-01-01 00:00:00', last_opened_at = NULL WHERE user_id = ?",
            [$this->user]
        );
        $this->db->execute(
            "UPDATE pages SET updated_at = TIMESTAMP '2026-11-23 05:00:00', last_opened_at = TIMESTAMP '2026-11-23 04:00:00' WHERE id = ?",
            [(int) $child['id']]
        );
        $this->db->execute(
            "UPDATE pages SET updated_at = TIMESTAMP '2026-11-23 06:00:00', last_opened_at = NULL WHERE id = ?",
            [(int) $codePage['id']]
        );
        self::assertSame('Sample', $this->pages->opened($this->user, 5)[0]['title']);
        $this->db->execute(
            "UPDATE pages SET last_opened_at = TIMESTAMP '2026-11-23 07:00:00' WHERE id = ?",
            [(int) $child['id']]
        );
        self::assertSame('Kitchen', $this->pages->opened($this->user, 5)[0]['title']);
        $before = (string) $this->db->fetchScalar('SELECT body FROM pages WHERE id = ?', [(int) $codePage['id']]);
        $revisions = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM page_revisions WHERE page_id = ?',
            [(int) $codePage['id']]
        );
        $this->db->execute(
            'INSERT INTO page_links (user_id, from_page_id, to_title) VALUES (?, ?, ?)',
            [$this->user, (int) $codePage['id'], 'Fence Only']
        );
        $this->db->execute(
            "DELETE FROM settings_registry WHERE scope = 'user' AND user_id = ? AND setting_key = 'vault_link_index'",
            [$this->user]
        );
        $repaired = $this->pages->get($this->user, (int) $codePage['id']);
        $titles = array_column($repaired['links'], 'title');
        self::assertContains('Home', $titles);
        self::assertNotContains('Fence Only', $titles);
        self::assertSame($before, (string) $repaired['body']);
        self::assertSame($revisions, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM page_revisions WHERE page_id = ?',
            [(int) $codePage['id']]
        ));

        $this->pages->archive($this->user, (int) $child['id']);
        $lifted = $this->pages->get($this->user, (int) $grand['id']);
        self::assertSame((int) $home['id'], $lifted['parent_id']);
    }

    public function testAppendKeepsConcurrentLinesAndStaleWriteDoesNotOverwrite(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Vault Changelog',
            'body'  => "# Log\n\n- first\n",
        ]);
        $id = (int) $page['id'];
        $readVersion = (int) $page['version'];
        $first = $this->pages->append($this->user, [
            'page_id'       => $id,
            'text'          => '- bot a',
            'under_heading' => 'Log',
        ], 'ai', 'append_page', 'Ada');
        $second = $this->pages->append($this->user, [
            'page_id'       => $id,
            'text'          => '- bot b',
            'under_heading' => 'Log',
        ], 'ai', 'append_page', 'Bea');
        self::assertStringContainsString('- first', $second['body']);
        self::assertStringContainsString('- bot a', $second['body']);
        self::assertStringContainsString('- bot b', $second['body']);
        self::assertGreaterThan((int) $first['version'], (int) $second['version']);
        $revisions = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [$id]);
        self::assertSame(3, $revisions);

        try {
            $this->pages->update($this->user, $id, [
                'body'             => 'replaced the log',
                'expected_version' => $readVersion,
            ], 'ai', 'write_page', 'Ada');
            self::fail('a stale version must not overwrite the page');
        } catch (ConflictException $e) {
            self::assertSame('stale_write', $e->codeName);
            self::assertSame((int) $second['version'], $e->extra['version']);
            self::assertSame($second['updated_at'], $e->extra['updated_at']);
        }
        $kept = $this->pages->get($this->user, $id);
        self::assertStringContainsString('- bot b', $kept['body']);
        self::assertStringNotContainsString('replaced the log', $kept['body']);

        $matched = $this->pages->update($this->user, $id, [
            'body'                => $kept['body'] . "\n- kept\n",
            'expected_version'    => $kept['version'],
            'expected_updated_at' => $kept['updated_at'],
        ], 'ai', 'write_page', 'Ada');
        self::assertStringContainsString('- bot a', $matched['body']);
        self::assertStringContainsString('- kept', $matched['body']);

        $tail = $this->pages->append($this->user, ['page_id' => $id, 'text' => '- end'], 'ai', 'append_page', 'Ada');
        self::assertStringContainsString("- kept\n\n- end", $tail['body']);

        $replaced = $this->pages->update($this->user, $id, ['body' => 'whole body']);
        self::assertSame('whole body', $replaced['body']);
    }

    public function testChangelogArchiveMovesOlderDatesOnlyWhenConfirmed(): void
    {
        Config::overlay('APP_SECRET', 'test-archive-plan-secret');
        try {
            $folder = $this->pages->createFolder($this->user, 'Vault', null);
            $page = $this->pages->create($this->user, [
                'title'     => 'Week log',
                'folder_id' => $folder['id'],
                'body'      => "# Week log\n\nIntro.\n\n## 2026-12-20\n\n- new\n\n## 2026-12-10\n\n- old\n\n## Notes\n\nkeep\n",
            ]);
            $id = (int) $page['id'];
            $preview = $this->pages->changelogArchive($this->user, [
                'page_id' => $id,
                'before'  => '2026-12-15',
            ], 'ai', 'changelog_archive', 'Ada');
            self::assertTrue($preview['dry_run']);
            self::assertSame(['2026-12-10'], $preview['headings']);
            self::assertStringContainsString('## 2026-12-10', (string) $this->pages->get($this->user, $id)['body']);

            $this->pages->append($this->user, ['page_id' => $id, 'text' => '- bump'], 'ai', 'append_page', 'Ada');
            $stale = $this->pages->changelogArchive($this->user, [
                'page_id'    => $id,
                'before'     => '2026-12-15',
                'confirm'    => true,
                'plan_token' => $preview['plan_token'],
            ], 'ai', 'changelog_archive', 'Ada');
            self::assertTrue($stale['skipped']);
            self::assertSame('version_changed', $stale['reason']);
            self::assertStringContainsString('## 2026-12-10', (string) $this->pages->get($this->user, $id)['body']);

            $again = $this->pages->changelogArchive($this->user, [
                'page_id' => $id,
                'before'  => '2026-12-15',
            ], 'ai', 'changelog_archive', 'Ada');
            $moved = $this->pages->changelogArchive($this->user, [
                'page_id'    => $id,
                'before'     => '2026-12-15',
                'confirm'    => true,
                'plan_token' => $again['plan_token'],
            ], 'ai', 'changelog_archive', 'Ada');
            self::assertTrue($moved['applied']);
            $kept = $this->pages->get($this->user, $id);
            self::assertStringContainsString('## 2026-12-20', (string) $kept['body']);
            self::assertStringContainsString('## Notes', (string) $kept['body']);
            self::assertStringNotContainsString('## 2026-12-10', (string) $kept['body']);
            $archive = $this->pages->get($this->user, (int) $moved['archive_id']);
            self::assertSame('Vault Changelog 2026-12', $archive['title']);
            self::assertSame($kept['folder_id'], $archive['folder_id']);
            self::assertSame($id, $archive['parent_id']);
            self::assertStringContainsString('- old', (string) $archive['body']);
            self::assertStringContainsString('[[Vault Changelog 2026-12]]', (string) $kept['body']);
            self::assertStringContainsString('- old', (string) $archive['body']);
            $audit = $this->db->fetchOne(
                "SELECT action FROM audit_events WHERE user_id = ? AND action = 'page.changelog_archive'",
                [$this->user]
            );
            self::assertNotNull($audit);
        } finally {
            Config::overlay('APP_SECRET', null);
        }
    }
}
