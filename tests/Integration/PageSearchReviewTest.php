<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiV1;
use Dashboard\Audit\AuditLog;
use Dashboard\Auth\Auth;
use Dashboard\Knowledge\PageService;
use Dashboard\Ollama\OllamaSettings;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

final class PageSearchReviewTest extends PgsqlTestCase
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

    public function testBearerWholeVaultStopsAtTwoThousand(): void
    {
        $this->db->execute(
            "INSERT INTO pages (user_id, title, slug, kind, body)
             SELECT ?, 'Page ' || n, 'page-' || n, 'note', '' FROM generate_series(1, 2001) AS n",
            [$this->user]
        );
        $svc = new Services($this->db, new Clock('America/Chicago'));
        $token = $svc->tokens->create($this->user, 'Claude', ['pages:read']);
        $listed = $this->dispatch((string) $token['token'], '/api/v1/pages?all=1', $svc);
        self::assertSame(200, $listed->status);
        self::assertCount(2000, $listed->payload['pages']);
        self::assertSame(2001, $listed->payload['total']);
        self::assertSame(2000, $listed->payload['next_offset']);
        self::assertTrue($listed->payload['truncated']);
        $rest = $this->dispatch((string) $token['token'], '/api/v1/pages?all=1&limit=2000&offset=2000', $svc);
        self::assertCount(1, $rest->payload['pages']);
        self::assertNull($rest->payload['next_offset']);
        self::assertFalse($rest->payload['truncated']);
    }

    public function testSearchSnippetsStayOnTheReturnedWindow(): void
    {
        $long = str_repeat('padding ', 400) . 'the secret marmalade jar sits here ' . str_repeat('tail ', 400);
        $this->pages->create($this->user, ['title' => 'Pantry', 'body' => $long]);
        $this->pages->create($this->user, ['title' => 'Other', 'body' => 'marmalade is mentioned on this page too']);
        $first = $this->pages->listed($this->user, 'marmalade', 1, all: true);
        self::assertCount(1, $first['pages']);
        self::assertArrayNotHasKey('body', $first['pages'][0]);
        self::assertStringContainsString('marmalade', (string) $first['pages'][0]['snippet']);
        self::assertLessThan(strlen($long), strlen((string) $first['pages'][0]['snippet']));
        self::assertSame(2, $first['total']);
        self::assertSame(1, $first['next_offset']);
        $second = $this->pages->listed($this->user, 'marmalade', 1, all: true, offset: 1);
        self::assertCount(1, $second['pages']);
        self::assertArrayNotHasKey('body', $second['pages'][0]);
        self::assertStringContainsString('marmalade', (string) $second['pages'][0]['snippet']);
        self::assertNull($second['next_offset']);
        self::assertNotSame($first['pages'][0]['id'], $second['pages'][0]['id']);
    }

    public function testLexicalSearchRanksTitleThenPhraseThenBodyWords(): void
    {
        $exact = (int) $this->pages->create($this->user, ['title' => 'Home IPTV', 'body' => 'channels'])['id'];
        $phrase = (int) $this->pages->create($this->user, ['title' => 'Home IPTV setup', 'body' => 'channels'])['id'];
        $bodyPhrase = (int) $this->pages->create($this->user, ['title' => 'Living room', 'body' => 'The Home IPTV box sits here'])['id'];
        $bodyWords = (int) $this->pages->create($this->user, ['title' => 'Notes', 'body' => 'home repairs and the iptv remote'])['id'];
        $found = $this->pages->listed($this->user, 'Home IPTV', 10);
        self::assertSame([$exact, $phrase, $bodyPhrase, $bodyWords], array_column($found['pages'], 'id'));
        self::assertGreaterThan($found['pages'][1]['rank'], $found['pages'][0]['rank']);
        self::assertGreaterThan($found['pages'][2]['rank'], $found['pages'][1]['rank']);
        self::assertGreaterThan($found['pages'][3]['rank'], $found['pages'][2]['rank']);
    }

    public function testSearchQueriesWithSpecialCharactersStayLiteral(): void
    {
        $quoted = (int) $this->pages->create($this->user, ['title' => 'Quote', 'body' => 'He said "marmalade" today'])['id'];
        $percent = (int) $this->pages->create($this->user, ['title' => 'Percent', 'body' => 'Save 50% on rice'])['id'];
        $under = (int) $this->pages->create($this->user, ['title' => 'Under', 'body' => 'file_name_here'])['id'];
        $slash = (int) $this->pages->create($this->user, ['title' => 'Slash', 'body' => 'path\\to\\jar'])['id'];
        $uni = (int) $this->pages->create($this->user, ['title' => 'Cafe', 'body' => 'café crème brûlée'])['id'];
        $this->pages->create($this->user, ['title' => 'Other', 'body' => 'plain rice and milk']);

        self::assertSame([$quoted], array_column($this->pages->listed($this->user, '"marmalade"', 10)['pages'], 'id'));
        self::assertContains($percent, array_column($this->pages->listed($this->user, '50%', 10)['pages'], 'id'));
        self::assertNotContains($under, array_column($this->pages->listed($this->user, '50%', 10)['pages'], 'id'));
        self::assertSame([$under], array_column($this->pages->listed($this->user, 'file_name_here', 10)['pages'], 'id'));
        self::assertContains($slash, array_column($this->pages->listed($this->user, 'path\\to\\jar', 10)['pages'], 'id'));
        self::assertSame([$uni], array_column($this->pages->listed($this->user, 'crème', 10)['pages'], 'id'));
        self::assertSame([], $this->pages->listed($this->user, '%_%', 10)['pages']);
    }

    public function testSearchReportsTheNextPageAndAStableTotal(): void
    {
        for ($n = 1; $n <= 5; $n++) {
            $this->pages->create($this->user, ['title' => 'Note ' . $n, 'body' => 'shared widget phrase']);
        }
        $tied = [];
        foreach (['Alpha', 'Beta'] as $title) {
            $tied[] = (int) $this->pages->create($this->user, ['title' => $title, 'body' => 'tiebreak widget'])['id'];
        }
        $this->db->execute(
            "UPDATE pages SET updated_at = '2026-11-01 12:00:00' WHERE id IN (?, ?)",
            $tied
        );

        $first = $this->pages->listed($this->user, 'widget', 2);
        self::assertCount(2, $first['pages']);
        self::assertSame(7, $first['total']);
        self::assertFalse($first['total_is_estimate']);
        self::assertSame(2, $first['next_offset']);
        $second = $this->pages->listed($this->user, 'widget', 2, offset: 2);
        self::assertSame(4, $second['next_offset']);
        $walked = array_merge(
            array_column($first['pages'], 'id'),
            array_column($second['pages'], 'id'),
            array_column($this->pages->listed($this->user, 'widget', 2, offset: 4)['pages'], 'id'),
            array_column($this->pages->listed($this->user, 'widget', 2, offset: 6)['pages'], 'id')
        );
        self::assertCount(7, $walked);
        self::assertSame($walked, array_values(array_unique($walked)));

        $again = $this->pages->listed($this->user, 'widget', 7);
        self::assertSame(array_column($again['pages'], 'id'), $walked);
        $tieOrder = array_values(array_filter(
            array_column($again['pages'], 'id'),
            static fn (int $id): bool => in_array($id, $tied, true)
        ));
        self::assertSame([max($tied), min($tied)], $tieOrder);

        $this->assertSemanticPagesWalkForward();
    }

    private function assertSemanticPagesWalkForward(): void
    {
        $router = sys_get_temp_dir() . '/lifedash-embed-router.php';
        file_put_contents($router, "<?php\nheader('Content-Type: application/json');\necho json_encode(['embedding' => [1, 0, 0]]);\n");
        $port = 18000 + random_int(0, 1000);
        $proc = proc_open(
            ['php', '-S', '127.0.0.1:' . $port, $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertNotFalse($proc);
        try {
            $ready = false;
            for ($i = 0; $i < 40; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if (is_resource($fp)) {
                    fclose($fp);
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            self::assertTrue($ready);
            $vectors = [
                'Near one' => [1, 0, 0],
                'Near two' => [0.9, 0.1, 0],
                'Near three' => [0.8, 0.2, 0],
                'Far' => [0, 1, 0],
            ];
            $ids = [];
            foreach ($vectors as $title => $vector) {
                $ids[$title] = (int) $this->pages->create($this->user, ['title' => $title, 'body' => 'unrelated kitchen notes'])['id'];
            }
            (new OllamaSettings($this->db))->save('http://127.0.0.1:' . $port, '', 'nomic-embed-text');
            foreach ($vectors as $title => $vector) {
                $this->db->execute(
                    'INSERT INTO page_embeddings (page_id, user_id, model, embedding) VALUES (?, ?, ?, ?)
                     ON CONFLICT (page_id) DO UPDATE SET embedding = EXCLUDED.embedding, model = EXCLUDED.model',
                    [$ids[$title], $this->user, 'nomic-embed-text', json_encode($vector, JSON_THROW_ON_ERROR)]
                );
            }
            $first = $this->pages->listed($this->user, 'zzzxqvsemantic', 2);
            self::assertCount(2, $first['pages']);
            self::assertSame(3, $first['total']);
            self::assertSame(2, $first['next_offset']);
            $rest = $this->pages->listed($this->user, 'zzzxqvsemantic', 2, offset: 2);
            self::assertCount(1, $rest['pages']);
            self::assertNull($rest['next_offset']);
            self::assertSame('Near three', $rest['pages'][0]['title']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($router);
        }
    }

    private function dispatch(string $token, string $path, Services $svc): CapturedResponse
    {
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
            'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
            'HTTP_X_LIFEDASH_TOOL' => $_SERVER['HTTP_X_LIFEDASH_TOOL'] ?? null,
        ];
        $query = parse_url($path, PHP_URL_QUERY);
        $savedGet = $_GET ?? [];
        $_GET = [];
        if (is_string($query) && $query !== '') {
            parse_str($query, $_GET);
        }
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'search_pages';
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $svc))->register($router);
            $router->dispatch();
            self::fail('The page list did not answer.');
        } catch (CapturedResponse $response) {
            return $response;
        } finally {
            $_GET = $savedGet;
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
            if ($capture === false) {
                putenv('LIFEDASH_TEST_CAPTURE');
            } else {
                putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
            }
        }
    }
}
