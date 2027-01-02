<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Config;
use Dashboard\Notification\NotificationService;
use Dashboard\Notification\PushRelay;
use Dashboard\Phone\PhoneLive;
use Dashboard\Phone\PhoneService;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class PhoneTest extends PgsqlTestCase
{
    /** One transparent pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private int $user;

    private Services $svc;

    /** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, string>}> */
    private array $posts = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'ada@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services($this->db, new Clock('America/Chicago', new \DateTimeImmutable('2027-01-04 20:05', new \DateTimeZone('UTC'))));
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    private function phone(): PhoneService
    {
        return new PhoneService($this->db, $this->svc->clock, $this->svc->todos, $this->svc->shopping, $this->svc->pages, $this->svc->mealLog);
    }

    /** @param array<string, mixed> $input */
    private function tap(string $uid, string $kind, array $input): bool
    {
        return $this->phone()->tap($this->user, ['client_id' => $uid, 'kind' => $kind] + $input, 'user', null)['again'];
    }

    private function relay(): PushRelay
    {
        return new PushRelay($this->db, function (string $url, string $json, array $headers): int {
            $this->posts[] = [$url, json_decode($json, true), $headers];

            return $this->status;
        });
    }

    public function testATapSentTwiceCountsOnce(): void
    {
        self::assertFalse($this->tap('tap-00000001', 'todo', ['text' => 'Renew the lease']));
        self::assertTrue($this->tap('tap-00000001', 'todo', ['text' => 'Renew the lease']));
        $this->tap('tap-00000002', 'shopping', ['text' => 'Oat milk']);
        $lists = $this->phone()->lists($this->user);
        self::assertSame(['Renew the lease'], array_column($lists['todos'], 'title'));
        self::assertSame(['Oat milk'], array_column($lists['shopping'], 'title'));
        self::assertNotSame('', $lists['shopping'][0]['list']);

        $this->tap('tap-00000003', 'todo_done', ['id' => $lists['todos'][0]['id']]);
        $this->tap('tap-00000004', 'shopping_check', ['id' => $lists['shopping'][0]['id']]);
        $after = $this->phone()->lists($this->user);
        self::assertSame([[], []], [$after['todos'], $after['shopping']]);
        $this->tap('tap-00000005', 'todo_done', ['id' => $lists['todos'][0]['id'], 'done' => false]);
        self::assertCount(1, $this->phone()->lists($this->user)['todos']);
        // One deleted meanwhile must not stay in the phone's queue for good.
        self::assertFalse($this->tap('tap-00000006', 'todo_done', ['id' => 999999]));
        self::assertFalse($this->tap('tap-00000007', 'shopping_check', ['id' => 999999]));
    }

    public function testAPeeAndAMealAreOneTapAndCanBeTakenBack(): void
    {
        $this->tap('tap-00000001', 'pee', ['logged_at' => '2027-01-04T19:00:00Z']);
        $this->tap('tap-00000001', 'pee', ['logged_at' => '2027-01-04T19:00:00Z']);
        $this->tap('tap-00000002', 'meal', ['text' => 'Turkey chili', 'logged_at' => '2027-01-04T18:30:00Z']);
        $lists = $this->phone()->lists($this->user);
        self::assertSame(['today' => 1, 'last' => '2027-01-04T13:00:00-06:00'], $lists['pee']);
        self::assertSame(['Turkey chili'], array_column($lists['meals'], 'title'));

        $this->tap('tap-00000003', 'meal', ['id' => $lists['meals'][0]['id']]);
        $meals = $this->svc->mealLog->list($this->user, null, null)['meals'];
        self::assertSame(['Turkey chili', 'Turkey chili'], array_column($meals, 'description'));
        self::assertSame(['2:05 PM', '12:30 PM'], array_column($meals, 'time'));

        $this->tap('tap-00000004', 'undo', ['tap' => 'tap-00000003']);
        $this->tap('tap-00000005', 'undo', ['tap' => 'tap-00000001']);
        self::assertCount(1, $this->svc->mealLog->list($this->user, null, null)['meals']);
        self::assertSame(0, $this->phone()->lists($this->user)['pee']['today']);
        // One taken back before it got here stays out.
        $this->tap('tap-00000006', 'undo', ['tap' => 'tap-00000007']);
        self::assertTrue($this->tap('tap-00000007', 'pee', []));
        self::assertSame(0, $this->phone()->lists($this->user)['pee']['today']);

        $this->expectException(ValidationException::class);
        $this->tap('tap-00000008', 'meal', ['id' => 999999]);
    }

    public function testASharedNoteAndPhotoLandOnOneVaultPage(): void
    {
        $this->tap('tap-00000001', 'note', ['text' => "# Not a heading\nhttps://example.com/a"]);
        $this->tap('tap-00000002', 'note', ['text' => 'Look', 'filename' => 'photo.png', 'content_base64' => self::PNG]);
        $this->tap('tap-00000002', 'note', ['text' => 'Look', 'filename' => 'photo.png', 'content_base64' => self::PNG]);
        $page = $this->svc->pages->find($this->user, null, PhoneService::PAGE, null);
        self::assertSame(1, substr_count($page['body'], '2027-01-04'));
        self::assertStringContainsString("**2:05 PM** \\# Not a heading\nhttps://example.com/a", $page['body']);
        self::assertSame(1, substr_count($page['body'], '](/api/v1/pages/images/'));
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM page_images'));
    }

    public function testBadTapsAreRefusedAndCanBeSentAgain(): void
    {
        foreach ([['short', 'todo', ['text' => 'x']], ['tap-00000001', 'delete_page', ['text' => 'x']], ['tap-00000001', 'todo', []], ['tap-00000001', 'note', ['text' => ' ']], ['tap-00000001', 'todo_done', ['id' => 'x']], ['tap-00000001', 'note', ['filename' => 'a.png', 'content_base64' => base64_encode('no image')]]] as [$uid, $kind, $input]) {
            try {
                $this->tap($uid, $kind, $input);
                self::fail(json_encode([$kind, $input]) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM phone_taps'));
    }

    public function testOnlyUrgentPhoneAlertsArePushedAtOnce(): void
    {
        $relay = $this->relay();
        $notes = new NotificationService($this->db, $relay);
        self::assertFalse($notes->create($this->user, 'Before it is set', '', null, 'alert', true)['pushed']);
        $view = $relay->save($this->user, ['url' => 'http://192.168.1.9:8090/', 'topic' => 'alerts', 'token' => 'tk_secretvalue123', 'enabled' => true]);
        self::assertSame(['http://192.168.1.9:8090', true, true], [$view['url'], $view['enabled'], $view['details']]);
        self::assertStringNotContainsString('secretvalue', json_encode($view));
        self::assertStringNotContainsString('secretvalue', json_encode($this->db->fetchAll('SELECT * FROM system_settings')));

        self::assertTrue($notes->create($this->user, 'Freezer warm', 'It is 20 °F.', null, 'alert', true)['pushed']);
        self::assertFalse($notes->create($this->user, 'Not urgent', '', null, 'alert', false)['pushed']);
        self::assertFalse($notes->create($this->user, 'Not for the phone', '', null, 'alert', true, false)['pushed']);
        self::assertSame([['http://192.168.1.9:8090', ['topic' => 'alerts', 'title' => 'Freezer warm', 'message' => 'It is 20 °F.', 'priority' => 5], ['Content-Type' => 'application/json', 'Authorization' => 'Bearer tk_secretvalue123']]], $this->posts);
        self::assertTrue($notes->list($this->user, 'phone')['notifications'][1]['pushed']);

        $relay->save($this->user, ['details' => false]);
        $notes->create($this->user, 'Freezer warm', 'It is 20 °F.', null, 'alert', true);
        self::assertStringNotContainsString('Freezer', json_encode($this->posts[1]));
        // A relay that is down does not stop the notification, and the phone then pops it up itself.
        $this->status = 0;
        self::assertFalse($notes->create($this->user, 'Still told', '', null, 'alert', true)['pushed']);
    }

    public function testTheRelayTokenStaysWithItsServer(): void
    {
        $relay = $this->relay();
        $relay->save($this->user, ['url' => 'https://one.example', 'topic' => 'a', 'token' => 'tk_1234567890']);
        $relay->save($this->user, ['url' => 'https://one.example', 'topic' => 'b', 'token' => '']);
        $relay->test($this->user);
        self::assertArrayHasKey('Authorization', $this->posts[0][2]);
        $relay->save($this->user, ['url' => 'https://two.example']);
        $relay->test($this->user);
        self::assertArrayNotHasKey('Authorization', $this->posts[1][2]);
        foreach ([['url' => 'ftp://x'], ['topic' => 'a/b'], ['token' => "a\nb"], ['url' => '', 'enabled' => true], ['url' => 5]] as $bad) {
            try {
                $relay->save($this->user, $bad);
                self::fail(json_encode($bad) . ' was accepted');
            } catch (ValidationException) {
            }
        }
        $this->status = 403;
        $this->expectException(ValidationException::class);
        $relay->test($this->user);
    }

    public function testTheHeldQuestionIsAnsweredWhenSomethingChanges(): void
    {
        $live = new PhoneLive($this->db);
        $notes = new NotificationService($this->db);
        $first = $live->wait($this->user, 'token:1', '', 0.2);
        self::assertTrue($first['changed']);
        self::assertSame(['mark' => $first['mark'], 'changed' => false], $live->wait($this->user, 'token:1', $first['mark'], 0.2));

        $notes->create($this->user, 'Only on the web', phone: false);
        self::assertFalse($live->wait($this->user, 'token:1', $first['mark'], 0.2)['changed']);

        $note = $notes->create($this->user, 'Garage is open');
        $second = $live->wait($this->user, 'token:1', $first['mark'], 0.2);
        self::assertTrue($second['changed']);
        $notes->markRead($this->user, (int) $note['id']);
        self::assertTrue($live->wait($this->user, 'token:1', $second['mark'], 0.2)['changed']);
    }
}
