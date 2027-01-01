<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Audit\TokenStamp;
use Dashboard\Knowledge\PageService;

final class GraphAccessTest extends PgsqlTestCase
{
    public function testGraphNodesCarryFolderAndAccessOmitsTitles(): void
    {
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        $audit = new AuditLog($this->db);
        $pages = new PageService($this->db, $audit);

        $folderId = (int) $this->db->fetchScalar(
            'INSERT INTO page_folders (user_id, name) VALUES (?, ?) RETURNING id',
            [$user, 'Research']
        );
        $pageId = (int) $this->db->fetchScalar(
            'INSERT INTO pages (user_id, title, slug, kind, body, folder_id) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
            [$user, 'Flight notes', 'flight-notes', 'project', 'See [[Home]]', $folderId]
        );
        $homeId = (int) $this->db->fetchScalar(
            'INSERT INTO pages (user_id, title, slug, kind, body) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [$user, 'Home', 'home', 'note', 'Start']
        );
        $this->db->execute(
            'INSERT INTO page_links (user_id, from_page_id, to_page_id, to_title) VALUES (?, ?, ?, ?)',
            [$user, $pageId, $homeId, 'Home']
        );

        $graph = $pages->graph($user);
        $byId = [];
        foreach ($graph['nodes'] as $node) {
            $byId[$node['id']] = $node;
        }
        self::assertSame($folderId, $byId[$pageId]['folder_id']);
        self::assertSame('Research', $byId[$pageId]['folder']);
        self::assertNotSame('', $byId[$pageId]['updated_at']);
        self::assertNull($byId[$homeId]['folder_id']);
        self::assertNotEmpty($graph['edges']);

        $audit->record($user, 'user', null, 'GET', 'page:' . $pageId, ['title' => 'Flight notes', 'verb' => 'read']);
        $audit->record(
            $user,
            'ai',
            'write_page',
            'POST',
            '/api/v1/pages/' . $homeId,
            TokenStamp::detail(3, 'Grok', 'write', ['title' => 'Home'])
        );
        $audit->record($user, 'ai', 'list_transactions', 'GET', '/api/v1/money/transactions', ['title' => 'skip']);
        $audit->record(
            $user,
            'ai',
            'update_taste_profile',
            'POST',
            '/api/v1/spotify/taste',
            TokenStamp::detail(9, 'Music Director', 'write')
        );

        $signals = $pages->graphAccess($user, 20);
        self::assertCount(4, $signals);
        $json = json_encode($signals, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Flight', $json);
        self::assertStringNotContainsString('Home', $json);
        self::assertStringNotContainsString('skip', $json);
        $verbs = [];
        foreach ($signals as $row) {
            $verbs[$row['page_id']] = $row['verb'];
            self::assertArrayNotHasKey('title', $row);
        }
        self::assertSame('read', $verbs[$pageId]);
        self::assertSame('write', $verbs[$homeId]);
        $sources = array_column($signals, 'source');
        self::assertContains('You', $sources);
        self::assertContains('Grok', $sources);
        $music = null;
        foreach ($signals as $row) {
            if (($row['area'] ?? '') === 'Music') {
                $music = $row;
            }
        }
        self::assertNotNull($music);
        self::assertSame(0, $music['page_id']);
        self::assertSame('write', $music['verb']);
        self::assertSame('Music Director', $music['source']);

        // A page found by its title has no id in the address, so the event carries it.
        $audit->record($user, 'ai', 'read_page', 'GET', '/api/v1/pages/lookup', ['verb' => 'read', 'page_id' => $homeId]);
        self::assertSame($homeId, $pages->graphAccess($user, 1)[0]['page_id']);

        $audit->record($user, 'user', null, 'GET', 'page:' . $homeId, ['verb' => 'read']);
        $this->db->execute(
            "UPDATE audit_events SET created_at = '2026-01-01 00:00:00' WHERE id = (SELECT MAX(id) FROM audit_events)"
        );
        $today = $pages->graphAccess($user, 500, '2026-01-02 00:00:00');
        self::assertCount(3, $today);
        self::assertNotContains(0, array_column($today, 'page_id'));
    }

    public function testTheWholeVaultIsListedAndAVersionKnowsItsWriter(): void
    {
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        $pages = new PageService($this->db, new AuditLog($this->db));
        $this->db->execute(
            "INSERT INTO pages (user_id, title, slug, kind, body)
             SELECT ?, 'Page ' || n, 'page-' || n, 'note', '' FROM generate_series(1, 230) AS n",
            [$user]
        );
        self::assertCount(200, $pages->list($user, limit: 999));
        self::assertCount(230, $pages->list($user, all: true));
        $first = $pages->listed($user, limit: 100, all: true, offset: 0);
        self::assertCount(100, $first['pages']);
        self::assertSame(230, $first['total']);
        self::assertSame(100, $first['next_offset']);
        $rest = $pages->listed($user, limit: 200, all: true, offset: 100);
        self::assertCount(130, $rest['pages']);
        self::assertNull($rest['next_offset']);
        self::assertSame(
            array_column($pages->list($user, all: true), 'id'),
            array_merge(array_column($first['pages'], 'id'), array_column($rest['pages'], 'id'))
        );

        $page = $pages->create($user, ['title' => 'Plan', 'body' => 'one'], 'user', editor: 'ada');
        $pages->update($user, (int) $page['id'], ['body' => 'two'], 'ai', editor: 'Claude');
        self::assertSame(['Claude', 'ada'], array_column($pages->get($user, (int) $page['id'])['revisions'], 'edited_by'));
        $this->db->execute('UPDATE page_revisions SET edited_by = NULL WHERE version = 1 AND page_id = ?', [$page['id']]);
        self::assertNull($pages->get($user, (int) $page['id'])['revisions'][1]['edited_by']);
    }
}
