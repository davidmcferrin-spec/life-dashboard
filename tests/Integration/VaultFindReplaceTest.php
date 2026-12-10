<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Config;
use Dashboard\Knowledge\PageService;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ValidationException;

final class VaultFindReplaceTest extends PgsqlTestCase
{
    private int $user;

    private PageService $pages;

    private AuditLog $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'integration-secret-16');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->audit = new AuditLog($this->db);
        $this->pages = new PageService($this->db, $this->audit);
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testReplaceLocksARevisionAndRefusesAStaleVersion(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'alpha title',
            'body'  => "# Keep\n\nalpha\n\n## Log\n\nalpha row\n",
        ]);
        $id = (int) $page['id'];
        $version = (int) $page['version'];
        $replaced = $this->pages->replace($this->user, [
            'page_id'          => $id,
            'mode'             => 'replace',
            'find'             => 'alpha',
            'replace'          => 'beta',
            'heading'          => 'Log',
            'occurrence'       => 'all',
            'expected_version' => $version,
        ], 'ai', 'patch_page', 'Ada');
        self::assertSame('alpha title', $replaced['page']['title']);
        self::assertStringContainsString("# Keep\n\nalpha\n", $replaced['page']['body']);
        self::assertStringContainsString('beta row', $replaced['page']['body']);
        self::assertSame(1, $replaced['matches']);
        self::assertSame($version + 1, $replaced['version']);
        self::assertNotSame('', $replaced['changes'][0]['snippet']);
        $revisions = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [$id]);
        self::assertSame(2, $revisions);

        try {
            $this->pages->replace($this->user, [
                'page_id'          => $id,
                'find'             => 'beta',
                'replace'          => 'gone',
                'expected_version' => $version,
            ], 'ai', 'patch_page', 'Bea');
            self::fail('a stale version must not overwrite the page');
        } catch (ConflictException $e) {
            self::assertSame('stale_write', $e->codeName);
        }
        $kept = $this->pages->get($this->user, $id);
        self::assertStringContainsString('beta row', $kept['body']);
        self::assertStringNotContainsString('gone', $kept['body']);

        $before = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [$id]);
        try {
            $this->pages->replace($this->user, [
                'page_id' => $id,
                'find'    => 'not-here',
                'replace' => 'nope',
            ], 'ai', 'patch_page', 'Ada');
            self::fail('zero matches must not write');
        } catch (ValidationException $e) {
            self::assertStringContainsString('No matches', $e->getMessage());
        }
        self::assertSame($before, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [$id]));

        $this->pages->archive($this->user, $id);
        try {
            $this->pages->replace($this->user, [
                'page_id' => $id,
                'find'    => 'beta',
                'replace' => 'nope',
            ]);
            self::fail('an archived page is not changed');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Archived', $e->getMessage());
        }
    }

    public function testVaultApplySkipsAChangedPageAndWritesOneAuditRow(): void
    {
        $folder = (int) $this->db->fetchScalar(
            'INSERT INTO page_folders (user_id, name) VALUES (?, ?) RETURNING id',
            [$this->user, 'Notes']
        );
        $stable = $this->pages->create($this->user, [
            'title'     => 'Stable',
            'body'      => 'marker stay',
            'folder_id' => $folder,
        ]);
        $moving = $this->pages->create($this->user, [
            'title'     => 'Moving',
            'body'      => 'marker move',
            'folder_id' => $folder,
        ]);
        $other = $this->pages->create($this->user, [
            'title' => 'Outside',
            'body'  => 'marker outside',
        ]);
        $archived = $this->pages->create($this->user, [
            'title'     => 'Old',
            'body'      => 'marker old',
            'folder_id' => $folder,
        ]);
        $this->pages->archive($this->user, (int) $archived['id']);

        $preview = $this->pages->findReplace($this->user, [
            'scope'     => 'folder',
            'folder_id' => $folder,
            'find'      => 'marker',
            'replace'   => 'kept',
            'dry_run'   => true,
        ], 'ai', 'vault_find_replace', 'Ada');
        self::assertTrue($preview['dry_run']);
        self::assertSame(2, $preview['pages']);
        self::assertNotContains((int) $other['id'], $preview['page_ids']);
        self::assertNotContains((int) $archived['id'], $preview['page_ids']);
        self::assertSame(0, $this->auditCount('page.find_replace'));
        $token = (string) $preview['plan_token'];

        $this->pages->update($this->user, (int) $moving['id'], ['body' => 'marker moved by the other bot']);

        try {
            $this->pages->findReplace($this->user, [
                'scope'      => 'folder',
                'folder_id'  => $folder,
                'find'       => 'marker',
                'replace'    => 'other',
                'dry_run'    => false,
                'confirm'    => true,
                'plan_token' => $token,
            ], 'ai', 'vault_find_replace', 'Ada');
            self::fail('a plan token for a different replacement is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('plan_token', $e->getMessage());
        }
        self::assertStringContainsString('marker stay', (string) $this->pages->get($this->user, (int) $stable['id'])['body']);

        $applied = $this->pages->findReplace($this->user, [
            'scope'      => 'folder',
            'folder_id'  => $folder,
            'find'       => 'marker',
            'replace'    => 'kept',
            'dry_run'    => false,
            'confirm'    => true,
            'plan_token' => $token,
        ], 'ai', 'vault_find_replace', 'Ada');
        self::assertSame(1, $applied['pages']);
        self::assertSame([(int) $stable['id']], $applied['page_ids']);
        self::assertSame('version_changed', $applied['skipped'][0]['reason']);
        self::assertStringContainsString('kept stay', (string) $this->pages->get($this->user, (int) $stable['id'])['body']);
        self::assertStringContainsString('marker moved by the other bot', (string) $this->pages->get($this->user, (int) $moving['id'])['body']);
        self::assertStringContainsString('marker outside', (string) $this->pages->get($this->user, (int) $other['id'])['body']);
        self::assertStringContainsString('marker old', (string) $this->pages->get($this->user, (int) $archived['id'])['body']);

        self::assertSame(1, $this->auditCount('page.find_replace'));
        $row = $this->db->fetchOne(
            "SELECT detail::text AS detail FROM audit_events WHERE user_id = ? AND action = 'page.find_replace'",
            [$this->user]
        );
        $detail = (string) $row['detail'];
        self::assertStringContainsString('folder', $detail);
        self::assertStringContainsString('page_ids', $detail);
        self::assertStringContainsString((string) $stable['id'], $detail);
        self::assertStringNotContainsString('marker', $detail);
        self::assertStringNotContainsString('kept stay', $detail);
        $updates = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE action = 'page.update' AND resource = ?",
            ['page:' . $stable['id']]
        );
        self::assertSame(0, $updates);
    }

    public function testTooManyMatchesWritesNothing(): void
    {
        $page = $this->pages->create($this->user, [
            'title' => 'Cap',
            'body'  => str_repeat('a', 501),
        ]);
        $before = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [(int) $page['id']]);
        try {
            $this->pages->findReplace($this->user, [
                'scope'   => 'vault',
                'find'    => 'a',
                'replace' => 'b',
                'dry_run' => true,
            ]);
            self::fail('a search over the match cap is refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }
        self::assertSame($before, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_revisions WHERE page_id = ?', [(int) $page['id']]));
        self::assertSame(0, $this->auditCount('page.find_replace'));
    }

    private function auditCount(string $action): int
    {
        return (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND action = ?',
            [$this->user, $action]
        );
    }
}
