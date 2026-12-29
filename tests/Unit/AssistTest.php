<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Assist\AssistConfig;
use Dashboard\Assist\AssistService;
use Dashboard\Assist\AssistSettings;
use Dashboard\Assist\CommandBrief;
use Dashboard\Assist\CommandRouter;
use Dashboard\Assist\FactAccess;
use Dashboard\Assist\FactSource;
use Dashboard\Assist\FactTopics;
use Dashboard\Assist\LiveFacts;
use Dashboard\Assist\ModelCaller;
use Dashboard\Assist\ModelTransport;
use Dashboard\Assist\ProviderChain;
use Dashboard\Assist\ResolvedProviders;
use Dashboard\Assist\SlotStore;
use Dashboard\Assist\SpeechBridge;
use Dashboard\Assist\TurnStore;
use Dashboard\CloudStorage\CredentialCrypto;
use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Deploy\DeployService;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class AssistTest extends TestCase
{
    /** @var list<string> */
    private array $overlays = [];

    protected function tearDown(): void
    {
        foreach ($this->overlays as $key) {
            Config::overlay($key, null);
        }
    }

    public function testShortcutsMatchRoutineQuestionsAndLeaveTheRest(): void
    {
        self::assertSame(['id' => 'now_playing', 'query' => ''], CommandRouter::match("What's playing?"));
        self::assertSame(['id' => 'now_playing', 'query' => ''], CommandRouter::match('what is playing on spotify'));
        self::assertSame(['id' => 'now_playing', 'query' => ''], CommandRouter::match('/playing'));
        self::assertSame(['id' => 'host', 'query' => ''], CommandRouter::match('host status'));
        self::assertSame(['id' => 'homelab', 'query' => ''], CommandRouter::match('/unraid'));
        self::assertSame(['id' => 'todos_open', 'query' => ''], CommandRouter::match('show open todos'));
        self::assertSame(['id' => 'todos_overdue', 'query' => ''], CommandRouter::match("what's overdue"));
        self::assertSame(['id' => 'dashboard', 'query' => ''], CommandRouter::match('/status'));
        self::assertSame(['id' => 'vault', 'query' => 'coding rules'], CommandRouter::match('vault: coding rules'));
        self::assertSame(['id' => 'vault', 'query' => 'coding rules'], CommandRouter::match('/vault coding rules'));
        self::assertNull(CommandRouter::match('play my jazz playlist'));
        self::assertNull(CommandRouter::match('add a todo to call the bank'));
        self::assertNull(CommandRouter::match('why is unraid slow'));
        self::assertNull(CommandRouter::match('/playing jazz'));
        self::assertNull(CommandRouter::match('/unknown'));
    }

    public function testBriefsAreSpeakable(): void
    {
        $playing = CommandBrief::speak('now_playing', [
            'spotify' => ['connected' => true, 'is_playing' => true, 'name' => 'Red', 'artists' => ['Ada']],
            'jellyfin' => ['titles' => []],
            'plex' => ['titles' => ['News']],
        ]);
        self::assertStringContainsString('Spotify is playing Red by Ada.', $playing);
        self::assertStringContainsString('Plex is playing News.', $playing);
        self::assertSame('Nothing is playing.', CommandBrief::speak('now_playing', [
            'spotify' => ['connected' => false],
            'jellyfin' => ['titles' => []],
            'plex' => ['titles' => []],
        ]));
        self::assertSame('Host vault, CPU 12 percent, memory 40 percent.', CommandBrief::speak('host', [
            'ok' => true,
            'hostname' => 'vault',
            'cpu_percent' => 12.2,
            'memory_percent' => 40,
        ]));
        self::assertSame('Unraid tower is online, array STARTED.', CommandBrief::speak('homelab', [
            'unraid' => ['configured' => true, 'online' => true, 'hostname' => 'tower', 'array' => 'STARTED'],
        ]));
        self::assertSame('No open todos.', CommandBrief::speak('todos_open', ['count' => 0, 'items' => []]));
        self::assertSame('1 overdue todo: Call due 2026-01-02.', CommandBrief::speak('todos_overdue', [
            'count' => 1,
            'items' => [['title' => 'Call', 'due_date' => '2026-01-02']],
        ]));
        self::assertSame('No vault pages matched taxes.', CommandBrief::speak('vault', ['q' => 'taxes', 'count' => 0, 'hits' => []]));
    }

    public function testProviderChainRecordsTheFallbackReason(): void
    {
        $chain = new ProviderChain();
        $first = $chain->run([
            ['id' => 'ollama', 'label' => 'Ollama'],
            ['id' => 'grok', 'label' => 'Grok'],
        ], static function (array $provider): array {
            if ($provider['id'] === 'ollama') {
                return ['ok' => false, 'text' => '', 'reason' => 'rate_limited'];
            }

            return ['ok' => true, 'text' => 'hello', 'reason' => 'ok'];
        });
        self::assertTrue($first['ok']);
        self::assertSame('Grok', $first['provider']);
        self::assertSame('Ollama: rate_limited', $first['fallback_reason']);

        $primary = $chain->run([
            ['id' => 'ollama', 'label' => 'Ollama'],
        ], static fn (): array => ['ok' => true, 'text' => 'local', 'reason' => 'ok']);
        self::assertNull($primary['fallback_reason']);
        self::assertSame('Ollama', $primary['provider']);

        $down = $chain->run([
            ['id' => 'ollama', 'label' => 'Ollama'],
            ['id' => 'grok', 'label' => 'Grok'],
        ], static fn (): array => ['ok' => false, 'text' => '', 'reason' => 'offline']);
        self::assertFalse($down['ok']);
        self::assertNull($down['provider']);
        self::assertSame('Ollama: offline; Grok: offline', $down['fallback_reason']);
        self::assertSame('No provider is enabled.', $chain->run([], static fn (): array => ['ok' => true, 'text' => '', 'reason' => 'ok'])['fallback_reason']);
    }

    public function testCallerClassifiesRateLimitsAndSkipsAFullSlot(): void
    {
        self::assertSame('rate_limited', ModelCaller::reason(429, ''));
        self::assertSame('offline', ModelCaller::reason(0, ''));
        self::assertSame('error', ModelCaller::reason(500, ''));
        self::assertSame('empty', ModelCaller::reason(200, '  '));
        self::assertSame('ok', ModelCaller::reason(200, 'hi'));
        self::assertSame('https://example.test/v1/chat/completions', ModelCaller::chatUrl('https://example.test/v1/'));

        $transport = new AssistFakeTransport();
        $slots = new AssistMemorySlots(false);
        $caller = new ModelCaller($transport, $slots, $this->providers());
        $busy = $caller->complete(['id' => 'ollama', 'label' => 'Ollama'], 'hello');
        self::assertSame('busy', $busy['reason']);
        self::assertSame([], $transport->urls);

        $slots->open = true;
        $transport->script = [
            ['status' => 429, 'json' => null, 'raw' => '', 'content_type' => 'application/json', 'error' => 'HTTP 429'],
        ];
        $limited = $caller->complete(['id' => 'ollama', 'label' => 'Ollama'], 'hello');
        self::assertSame('rate_limited', $limited['reason']);
        self::assertSame(0, $slots->held);
        self::assertStringEndsWith('/api/generate', $transport->urls[0]);

        $transport->script = [[
            'status' => 200,
            'json' => ['choices' => [['message' => ['content' => 'from grok']]]],
            'raw' => '{}',
            'content_type' => 'application/json',
            'error' => '',
        ]];
        $ok = $caller->complete(['id' => 'grok', 'label' => 'Grok'], 'hello');
        self::assertTrue($ok['ok']);
        self::assertSame('from grok', $ok['text']);
        self::assertSame('Bearer grok-secret', $transport->headers[1]['Authorization'] ?? null);
        self::assertStringNotContainsString('grok-secret', $transport->errors[0] ?? '');
    }

    public function testAskUsesTheShortcutBeforeAnyProvider(): void
    {
        $this->overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new AssistSettingsDatabase();
        (new AssistSettings($db))->save([
            'enabled' => ['ollama' => '1', 'grok' => '1'],
            'grok_model' => 'grok-test',
        ], 1);
        $facts = new AssistFakeFacts();
        $turns = new AssistMemoryTurns();
        $transport = new AssistFakeTransport();
        $service = new AssistService($db, $facts, $transport, new AssistMemorySlots(true), $turns, $this->providers());
        $reply = $service->ask(4, "What's playing?", 'voice');
        self::assertTrue($reply['matched']);
        self::assertSame('shortcut', $reply['route']);
        self::assertSame('now_playing', $reply['shortcut']);
        self::assertNull($reply['provider']);
        self::assertSame('voice', $turns->rows[0]['channel']);
        self::assertSame([], $transport->urls);

        $model = $service->ask(4, 'Draft a note about the garden', 'command');
        self::assertFalse($model['matched']);
        self::assertSame('model', $model['route']);
        self::assertSame('Grok', $model['provider']);
        self::assertSame('Ollama: rate_limited', $model['fallback_reason']);
        self::assertSame('from grok', $model['text']);
    }

    public function testAPlainLookupIsAnsweredFromTheDashboard(): void
    {
        foreach ([
            "what's my net worth? it's in the dashboard" => 'net_worth',
            'What’s my net worth' => 'net_worth',
            'net worth' => 'net_worth',
            'how much do I owe' => 'debts',
            'how much debt do i have?' => 'debts',
            'what bills are due this week' => 'bills',
            'when is my next trip?' => 'trip',
            'what do I need to pack' => 'packing',
            "show me the packing list" => 'packing',
            'list my sinking funds' => 'envelopes',
            'how many steps today' => 'health',
            "what's on my shopping list" => 'shopping',
        ] as $question => $topic) {
            self::assertSame(['id' => 'facts', 'query' => $topic], CommandRouter::match($question), $question);
        }
        foreach (['how do I increase my net worth', 'what is a sinking fund', "what's my net worth? and should I refinance", 'draft a packing list for a beach trip', 'write a note about sleep'] as $question) {
            self::assertNull(CommandRouter::match($question), $question);
        }
    }

    public function testAboutPicksTopicsForAModel(): void
    {
        self::assertContains('net_worth', FactTopics::about('How do I increase my net worth?'));
        self::assertContains('trip', FactTopics::about('Can I fly out earlier for my trip?'));
        self::assertSame([], FactTopics::about('Tell me a joke about compilers'));
        self::assertLessThanOrEqual(5, count(FactTopics::about('money debt bills food trip pack sleep habits shopping today')));
    }

    public function testFactsGoToTheLocalModelAndNotToAnOutsideOne(): void
    {
        $this->overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new AssistSettingsDatabase();
        (new AssistSettings($db))->save(['enabled' => ['ollama' => '1', 'grok' => '1'], 'grok_model' => 'grok-test'], 1);
        $transport = new AssistFakeTransport();
        $service = new AssistService($db, new AssistFakeFacts(), $transport, new AssistMemorySlots(true), new AssistMemoryTurns(), $this->providers());
        $service->ask(4, 'How do I increase my net worth?');
        self::assertCount(2, $transport->bodies);
        self::assertStringContainsString('SAMPLE FACT', $transport->bodies[0]);
        self::assertStringNotContainsString('SAMPLE FACT', $transport->bodies[1]);
        self::assertStringContainsString('not shared with you', $transport->bodies[1]);

        // Nothing answered, so the facts are shown instead of an empty reply.
        $reply = $service->ask(4, 'How do I increase my net worth?');
        self::assertFalse($reply['ok']);
        self::assertStringContainsString('SAMPLE FACT', $reply['text']);

        // A prompt that already has its facts is sent as it is.
        $transport->bodies = [];
        $service->ask(4, 'net worth', 'command', null, false);
        self::assertStringNotContainsString('SAMPLE FACT', $transport->bodies[0]);
        self::assertStringNotContainsString('"system"', $transport->bodies[0]);
    }

    public function testSettingsKeepTokensEncryptedAndOutOfThePage(): void
    {
        $secret = 'openai-live-token-77zz';
        $this->overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new AssistSettingsDatabase();
        $settings = new AssistSettings($db);
        $settings->save([
            'local_concurrency' => '2',
            'position' => ['grok' => '1', 'ollama' => '2', 'openai' => '3'],
            'enabled' => ['ollama' => '1', 'openai' => '1'],
            'openai_url' => 'https://models.example/v1',
            'openai_model' => 'local-chat',
            'openai_token' => $secret,
            'stt_url' => 'http://127.0.0.1:9/inference',
            'stt_prefer' => 'server',
        ], 1);

        $stored = CredentialCrypto::decryptJson($db->rows[AssistConfig::KEY]);
        self::assertSame($secret, $stored['openai_token']);
        self::assertSame(2, $stored['local_concurrency']);
        self::assertSame(['grok', 'ollama', 'openai'], $stored['order']);
        $view = $settings->get()->view();
        self::assertSame('77zz', $view['openai_token_hint']);
        self::assertStringNotContainsString($secret, json_encode($view, JSON_THROW_ON_ERROR));
        self::assertNotEmpty($db->audits);

        $settings->save(['openai_token' => ''], 1);
        $again = CredentialCrypto::decryptJson($db->rows[AssistConfig::KEY]);
        self::assertSame($secret, $again['openai_token']);
        $settings->save([
            'openai_url' => 'https://models.example/other',
            'stt_url' => 'http://127.0.0.1:9/listen',
            'tts_url' => 'http://127.0.0.1:9/speak',
            'tts_token' => 'tts-kept-token',
        ], 1);
        $moved = CredentialCrypto::decryptJson($db->rows[AssistConfig::KEY]);
        self::assertSame('', $moved['openai_token']);
        self::assertSame('', $moved['stt_token']);
        self::assertSame('tts-kept-token', $moved['tts_token']);
        self::assertSame($secret, $again['openai_token']);
        $settings->save(['enabled_present' => '1'], 1);
        self::assertSame(['ollama' => false, 'grok' => false, 'openai' => false], $settings->get()->enabled);

        try {
            $settings->save(['local_concurrency' => 9], 1);
            self::fail('A concurrency above 4 should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('local_concurrency', $e->fields());
        }

        $html = $this->renderPage($view);
        self::assertStringNotContainsString($secret, $html);
        self::assertStringContainsString('Local model concurrency', $html);
        self::assertStringContainsString('name="position[ollama]"', $html);
    }

    public function testTokenSettingsSaveNeedsMcpUpdates(): void
    {
        AssistSettings::assertChange(null, false);
        AssistSettings::assertChange(0, false);
        AssistSettings::assertChange(4, true);
        try {
            AssistSettings::assertChange(4, false);
            self::fail('A token should not save Assist settings while MCP updates are off.');
        } catch (ForbiddenException $e) {
            self::assertSame(DeployService::MCP_DISABLED, $e->getMessage());
        }
    }

    public function testSpeechReadsTextAndTranscriptFields(): void
    {
        self::assertSame('hello', SpeechBridge::transcript(['text' => ' hello ']));
        self::assertSame('from whisper', SpeechBridge::transcript(['transcript' => 'from whisper']));
        self::assertSame('', SpeechBridge::transcript(null));
    }

    public function testShortcutsStayInsideTheCallerScope(): void
    {
        $db = new AssistNoQueryDatabase();
        $service = new AssistService($db, new LiveFacts($db), null, null, new AssistMemoryTurns());
        $member = FactAccess::session(false);

        $host = $service->command(3, 'host status', 'command', $member);
        self::assertTrue($host['data']['denied']);
        self::assertNull($host['data']['hostname']);
        self::assertNull($host['data']['cpu_percent']);
        self::assertStringContainsString('admin session', $host['text']);

        $lab = $service->ask(3, '/unraid', 'command', $member);
        self::assertTrue($lab['data']['unraid']['denied']);
        self::assertSame('', $lab['data']['unraid']['hostname']);
        self::assertStringContainsString('admin session', $lab['text']);

        $playing = $service->command(3, "What's playing?", 'command', $member);
        self::assertTrue($playing['data']['jellyfin']['denied']);
        self::assertTrue($playing['data']['plex']['denied']);
        self::assertSame([], $playing['data']['jellyfin']['titles']);
        self::assertSame([], $playing['data']['plex']['titles']);
        self::assertStringContainsString('Jellyfin requires an admin session.', $playing['text']);
        self::assertStringContainsString('Plex requires an admin session.', $playing['text']);

        $dash = $service->command(3, '/status', 'command', $member);
        self::assertTrue($dash['data']['host']['denied']);
        self::assertTrue($dash['data']['homelab']['unraid']['denied']);
        self::assertTrue($dash['data']['now_playing']['jellyfin']['denied']);
        self::assertTrue($dash['data']['now_playing']['plex']['denied']);
        self::assertArrayNotHasKey('denied', $dash['data']['todos_open']);
        self::assertStringContainsString('admin session', $dash['text']);

        $star = FactAccess::token(['*', 'assist:read']);
        $blocked = $service->ask(3, '/status', 'command', $star);
        self::assertStringContainsString('Host status requires system:read.', $blocked['text']);
        self::assertStringContainsString('Unraid requires the unraid scope.', $blocked['text']);
        self::assertStringContainsString('Jellyfin requires the jellyfin scope.', $blocked['text']);
        self::assertStringContainsString('Plex requires the plex scope.', $blocked['text']);
        self::assertArrayNotHasKey('denied', $blocked['data']['todos_open']);
        self::assertArrayNotHasKey('denied', $blocked['data']['now_playing']['spotify']);

        $narrow = FactAccess::token(['assist:read']);
        $todos = $service->command(3, 'show open todos', 'command', $narrow);
        self::assertTrue($todos['data']['denied']);
        self::assertSame([], $todos['data']['items']);
        self::assertStringContainsString('todos scope', $todos['text']);
        $vault = $service->command(3, 'vault: coding rules', 'command', $narrow);
        self::assertTrue($vault['data']['denied']);
        self::assertSame([], $vault['data']['hits']);
        self::assertStringContainsString('pages scope', $vault['text']);

        $admin = $service->command(3, 'host status', 'command', FactAccess::session(true));
        self::assertArrayNotHasKey('denied', $admin['data']);
        self::assertStringContainsString('not available', $admin['text']);

        $scoped = FactAccess::token(['system:read', 'unraid:write', 'jellyfin:read', 'plex:read']);
        $opened = $service->command(3, '/status', 'command', $scoped);
        self::assertArrayNotHasKey('denied', $opened['data']['host']);
        self::assertArrayNotHasKey('denied', $opened['data']['homelab']['unraid']);
        self::assertArrayNotHasKey('denied', $opened['data']['now_playing']['jellyfin']);
        self::assertArrayNotHasKey('denied', $opened['data']['now_playing']['plex']);
    }

    public function testAssistScopeAndNav(): void
    {
        self::assertContains('assist', Scope::AREAS);
        self::assertSame('assist:read', Scope::forPath('/api/v1/assist/commands', false));
        self::assertSame('assist:write', Scope::forPath('/api/v1/assist/ask', true));
        self::assertContains('assist', Scope::auditEntityAllow(['assist:read'], null));
        $adminKeys = [];
        foreach (\Dashboard\Settings\SettingsHub::sections(true) as $group) {
            foreach ($group['rows'] as $row) {
                $adminKeys[$row['key']] = $row['href'];
            }
        }
        $memberKeys = [];
        foreach (\Dashboard\Settings\SettingsHub::sections(false) as $group) {
            foreach ($group['rows'] as $row) {
                $memberKeys[$row['key']] = $row['href'];
            }
        }
        self::assertSame('/settings/assist', $adminKeys['assist']);
        self::assertArrayNotHasKey('assist', $memberKeys);
    }

    /**
     * @param array<string, mixed> $view
     */
    private function renderPage(array $view): string
    {
        $runner = sys_get_temp_dir() . '/assist-render-' . bin2hex(random_bytes(4)) . '.php';
        $viewFile = sys_get_temp_dir() . '/assist-view-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($viewFile, json_encode($view, JSON_THROW_ON_ERROR));
        $root = ROOT_DIR;
        $code = <<<PHP
<?php
declare(strict_types=1);
require '{$root}/tests/bootstrap.php';
\$view = json_decode((string) file_get_contents('{$viewFile}'), true);
if (!is_array(\$view)) {
    fwrite(STDERR, "view json\\n");
    exit(1);
}
\$_SERVER['REQUEST_URI'] = '/settings/assist';
\$_SESSION = [];
\$user = ['id' => 1, 'username' => 'ada', 'is_admin' => 1];
\$assist = \$view;
\$grok = ['api_url' => '', 'secret_hint' => ''];
\$assistTurns = [];
\$themePref = 'jarvis';
\$starfieldPref = false;
\$clockFormat = '12h';
\$jarvisAccent = '#1aa6a6';
\$themeLocalOnly = true;
\$assistCsrf = 'test-csrf';
require '{$root}/templates/settings/assist.php';
PHP;
        file_put_contents($runner, $code);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner);
        $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptor, $pipes);
        self::assertIsResource($process);
        $html = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        unlink($runner);
        unlink($viewFile);
        self::assertSame(0, $status, (string) $errors);

        return (string) $html;
    }

    private function providers(): ResolvedProviders
    {
        return new ResolvedProviders(
            1,
            'http://127.0.0.1:11434',
            'local-chat',
            'https://example.test/v1',
            'grok-test',
            'grok-secret',
            '',
            '',
            '',
        );
    }

    private function overlay(string $key, string $value): void
    {
        Config::overlay($key, $value);
        $this->overlays[] = $key;
    }
}

final class AssistFakeTransport implements ModelTransport
{
    /** @var list<array{status: int, json: array<string, mixed>|null, error: string, raw: string, content_type: string}> */
    public array $script = [[
        'status' => 429,
        'json' => null,
        'error' => 'HTTP 429',
        'raw' => '',
        'content_type' => 'application/json',
    ], [
        'status' => 200,
        'json' => ['choices' => [['message' => ['content' => 'from grok']]]],
        'error' => '',
        'raw' => '{}',
        'content_type' => 'application/json',
    ]];

    /** @var list<string> */
    public array $urls = [];

    /** @var list<array<string, string>> */
    public array $headers = [];

    /** @var list<string> */
    public array $bodies = [];

    /** @var list<string> */
    public array $errors = [];

    public function post(string $url, array $headers, string $body, int $timeout, string $secret): array
    {
        $this->urls[] = $url;
        $this->headers[] = $headers;
        $this->bodies[] = $body;
        $next = array_shift($this->script);
        if ($next === null) {
            $next = ['status' => 0, 'json' => null, 'error' => 'offline', 'raw' => '', 'content_type' => ''];
        }
        $this->errors[] = $next['error'];

        return $next;
    }
}

final class AssistMemorySlots implements SlotStore
{
    public int $held = 0;

    public function __construct(public bool $open) {}

    public function tryAcquire(int $cap): bool
    {
        if (!$this->open) {
            return false;
        }
        $this->held++;

        return true;
    }

    public function release(): void
    {
        $this->held = max(0, $this->held - 1);
    }
}

final class AssistNoQueryDatabase extends Database
{
    public function __construct() {}

    public function query(string $sql, array $params = []): \PDOStatement
    {
        throw new \RuntimeException('query');
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        throw new \RuntimeException('query');
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        throw new \RuntimeException('query');
    }

    public function fetchScalar(string $sql, array $params = []): mixed
    {
        throw new \RuntimeException('query');
    }

    public function execute(string $sql, array $params = []): int
    {
        throw new \RuntimeException('query');
    }

    public function pdo(): \PDO
    {
        throw new \RuntimeException('query');
    }

    public function transaction(callable $callback): mixed
    {
        throw new \RuntimeException('query');
    }

    public function lastInsertId(): string
    {
        throw new \RuntimeException('query');
    }

    public function tableExists(string $table): bool
    {
        throw new \RuntimeException('query');
    }
}

final class AssistFakeFacts implements FactSource
{
    public function load(int $userId, array $match, FactAccess $access): array
    {
        if ($match['id'] === 'facts') {
            return ['lines' => ['SAMPLE FACT']];
        }

        return [
            'spotify' => ['connected' => true, 'is_playing' => false, 'name' => null, 'artists' => []],
            'jellyfin' => ['titles' => []],
            'plex' => ['titles' => []],
        ];
    }
}

final class AssistMemoryTurns implements TurnStore
{
    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function write(
        int $userId,
        string $channel,
        string $query,
        string $route,
        ?string $shortcut,
        ?string $provider,
        ?string $fallbackReason,
    ): void {
        $this->rows[] = [
            'channel' => $channel,
            'route' => $route,
            'shortcut' => $shortcut,
            'provider' => $provider,
            'fallback_reason' => $fallbackReason,
        ];
    }

    public function recent(int $userId, int $limit): array
    {
        return $this->rows;
    }
}

final class AssistSettingsDatabase extends Database
{
    public function __construct()
    {
    }

    /** @var array<string, string> */
    public array $rows = [];

    /** @var list<array<int|string, mixed>> */
    public array $audits = [];

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $key = (string) ($params[0] ?? '');
        if (!isset($this->rows[$key])) {
            return null;
        }
        if (str_contains($sql, 'settings_registry') || str_contains($sql, 'value_encrypted')) {
            return ['value_type' => 'secret', 'value_text' => null, 'value_encrypted' => $this->rows[$key]];
        }

        return ['id' => 1];
    }

    public function execute(string $sql, array $params = []): int
    {
        if (str_contains($sql, 'audit_events')) {
            $this->audits[] = $params;

            return 1;
        }
        if (str_contains($sql, 'settings_registry') && str_starts_with(ltrim($sql), 'INSERT')) {
            $this->rows[(string) $params[0]] = (string) ($params[4] ?? $params[1]);

            return 1;
        }
        if (str_contains($sql, 'settings_registry') && str_starts_with(ltrim($sql), 'DELETE')) {
            unset($this->rows[(string) ($params[0] ?? '')]);

            return 1;
        }

        return 0;
    }
}
