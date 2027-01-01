<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\DB\Database;
use Dashboard\Home\HomeSettings;
use Dashboard\Home\HomeSocket;
use Dashboard\Home\HomeStates;
use Dashboard\Support\Clock;

/**
 * The service that acts at once. It keeps one connection to Home Assistant open, looks at a trigger when its
 * entity changes, and at times, timers, and waits every few seconds. Each due run goes on in its own process,
 * so a slow step does not hold up the rest. Without it, cron/run_automations.php does all of this every 2 minutes.
 */
final class AutomationLive
{
    private const GLANCE = 5;

    private const BEAT = 30;

    /** What is watched is read again this often, so a saved automation is heard soon. */
    private const REREAD = 5;

    private const MOST_AT_ONCE = 4;

    /** It ends after this long and systemd starts it again, so nothing can pile up. */
    private const LIFE = 21_600;

    private ?HomeSocket $socket = null;

    /** @var array<string, array<string, mixed>>|null entity => its state. Null until Home Assistant sent them all. */
    private ?array $states = null;

    private string $connected = '';

    private float $retry = 0;

    private int $wait = 5;

    private int $id = 0;

    /** @var array<int, string> command id => what it was for */
    private array $told = [];

    /** @var array<string, true> */
    private array $types = [];

    /** @var array<string, true> */
    private array $watched = [];

    /** @var array<int, resource> run id => its process */
    private array $running = [];

    private bool $over = false;

    private readonly AutomationRunner $runner;

    public function __construct(private readonly Database $db, Clock $clock)
    {
        // Not connected reads as not known, so nothing acts on a state from before.
        $home = new HomeStates($db, fn (): ?array => $this->states === null ? null : array_values($this->states));
        $this->runner = AutomationRunner::fromDatabase($db, $clock, $home);
    }

    public function run(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function (): void {
                    $this->over = true;
                });
            }
        }
        $end = microtime(true) + self::LIFE;
        $glance = $beat = $reread = 0.0;
        while (!$this->over && microtime(true) < $end) {
            $now = microtime(true);
            if ($now >= $reread) {
                $reread = $now + self::REREAD;
                $this->watch();
            }
            if ($now >= $beat) {
                $beat = $now + self::BEAT;
                $this->beat();
            }
            if ($now >= $glance) {
                $glance = $now + self::GLANCE;
                $this->runner->glance();
            }
            $this->go();
            $this->hear();
        }
        $this->drop();
        foreach ($this->running as $process) {
            proc_close($process);
        }
    }

    private function watch(): void
    {
        $this->watched = array_fill_keys($this->runner->entities(), true);
        foreach ($this->db->fetchAll('SELECT id FROM users WHERE is_admin = 1') as $row) {
            $settings = \Dashboard\Settings\ToolPrefs::read($this->db, (int) $row['id'], 'location');
            foreach (['person_entity', 'car_entity', 'partner_entity'] as $key) {
                if (($settings[$key] ?? '') !== '') {
                    $this->watched[(string) $settings[$key]] = true;
                }
            }
        }
        $connection = (new HomeSettings($this->db))->connection();
        $want = $connection === null ? '' : hash('sha256', $connection['base'] . "\0" . $connection['token']);
        if ($this->socket !== null && $want !== $this->connected) {
            $this->drop();
            $this->retry = 0;
        }
        if ($this->socket === null && $connection !== null && microtime(true) >= $this->retry) {
            try {
                $this->socket = HomeSocket::connect($connection['base'], $connection['token']);
                $this->connected = $want;
                $this->types = [];
                $this->told = [];
                $this->id = 0;
                // Changes first, so none is lost while the full list is on its way.
                $this->tell('changes', ['type' => 'subscribe_events', 'event_type' => 'state_changed']);
                $this->tell('states', ['type' => 'get_states']);
                $this->wait = 5;
                $this->say('Connected to Home Assistant.');
            } catch (\RuntimeException $e) {
                $this->lost($e);
            }
        }
        if ($this->socket !== null) {
            try {
                foreach ($this->runner->eventTypes() as $type) {
                    if (!isset($this->types[$type])) {
                        $this->types[$type] = true;
                        $this->tell('event', ['type' => 'subscribe_events', 'event_type' => $type]);
                    }
                }
            } catch (\RuntimeException $e) {
                $this->lost($e);
            }
        }
    }

    /** @param array<string, mixed> $command */
    private function tell(string $for, array $command): void
    {
        $this->told[++$this->id] = $for;
        $this->socket?->tell(['id' => $this->id] + $command);
    }

    /** What Home Assistant says, for up to a second. */
    private function hear(): void
    {
        if ($this->socket === null) {
            usleep(1_000_000);

            return;
        }
        $until = microtime(true) + 1;
        try {
            do {
                $message = $this->socket->next(max(0.0, $until - microtime(true)));
                if ($message !== null) {
                    $this->take($message);
                }
            } while ($message !== null && microtime(true) < $until);
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            $this->lost($e);
        }
    }

    /** @param array<string, mixed> $message */
    private function take(array $message): void
    {
        $for = $this->told[$message['id'] ?? 0] ?? '';
        if (($message['type'] ?? '') === 'result') {
            if (($message['success'] ?? false) !== true) {
                $this->say('Home Assistant refused to send ' . ($for === '' ? 'something' : $for) . '.');
            }
            if ($for === 'states' && is_array($message['result'] ?? null)) {
                // A change that came before the list is newer than the list.
                $this->states = ($this->states ?? []) + array_column(array_map(self::slim(...), $message['result']), null, 'entity_id');
                $this->beat();
                $this->runner->glance();
            }

            return;
        }
        $event = $message['event'] ?? null;
        if (!is_array($event)) {
            return;
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        if ($for !== 'changes') {
            $this->runner->event((string) ($event['event_type'] ?? ''), $data);

            return;
        }
        $id = (string) ($data['entity_id'] ?? '');
        if ($id === '') {
            return;
        }
        if ($this->states !== null) {
            if (is_array($data['new_state'] ?? null)) {
                $this->states[$id] = self::slim($data['new_state']);
            } else {
                unset($this->states[$id]);
            }
        }
        if ($this->states !== null && isset($this->watched[$id])) {
            $this->runner->followed($id);
            $this->runner->glance($id);
            $this->go();
        }
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function slim(array $state): array
    {
        return ['entity_id' => $state['entity_id'] ?? '', 'state' => $state['state'] ?? '', 'attributes' => $state['attributes'] ?? []];
    }

    /** Start a process for each due run, a few at a time. */
    private function go(): void
    {
        foreach ($this->running as $id => $process) {
            if (!proc_get_status($process)['running']) {
                proc_close($process);
                unset($this->running[$id]);
            }
        }
        foreach ($this->runner->due() as $id) {
            if (count($this->running) >= self::MOST_AT_ONCE) {
                return;
            }
            if (isset($this->running[$id])) {
                continue;
            }
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/cron/run_automations.php', '--run=' . $id], [['file', '/dev/null', 'r'], STDOUT, STDERR], $pipes);
            if (is_resource($process)) {
                $this->running[$id] = $process;
            }
        }
    }

    private function beat(): void
    {
        $this->db->execute(
            "INSERT INTO automation_live (id, beat_at, home) VALUES (1, now() AT TIME ZONE 'UTC', ?::int::boolean) ON CONFLICT (id) DO UPDATE SET beat_at = excluded.beat_at, home = excluded.home",
            [(int) ($this->states !== null)]
        );
    }

    private function lost(\RuntimeException $e): void
    {
        $this->say('Home Assistant: ' . $e->getMessage() . ' Trying again in ' . $this->wait . ' seconds.');
        $this->drop();
        $this->retry = microtime(true) + $this->wait;
        $this->wait = min(300, $this->wait * 2);
        $this->beat();
    }

    private function drop(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $this->states = null;
    }

    private function say(string $text): void
    {
        echo $text . PHP_EOL;
    }
}
