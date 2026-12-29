<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\ToolSettings;

final class PrivacySettingsTest extends PgsqlTestCase
{
    public function testThePickedItemsAreSavedOneAtATimeAndAllCanBeCleared(): void
    {
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $user = (int) $this->db->lastInsertId();
        $prefs = new PreferenceService($this->db);
        $settings = new ToolSettings($this->db);
        self::assertSame(['money'], $prefs->getPrivacyItems($user));

        // The MCP tool can send one field. The others stay.
        $settings->save($user, 'home', ['privacy_calls' => true]);
        self::assertSame(['money', 'calls'], $prefs->getPrivacyItems($user));
        $settings->save($user, 'home', ['clock_format' => '24h']);
        self::assertSame(['money', 'calls'], $prefs->getPrivacyItems($user));

        $settings->save($user, 'home', ['privacy_money' => false, 'privacy_assistant' => false, 'privacy_calls' => false]);
        self::assertSame([], $prefs->getPrivacyItems($user));
        $prefs->setPrivacyItems($user, ['money', 'nonsense']);
        self::assertSame(['money'], $prefs->getPrivacyItems($user));
    }

    public function testASavedCopyOfTheOldStartingChoiceKeepsTheAssistant(): void
    {
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $user = (int) $this->db->lastInsertId();
        $prefs = new PreferenceService($this->db);
        $prefs->setPrivacyItems($user, ['money', 'assistant', 'calls']);
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0094_privacy_keeps_the_assistant.sql'));
        self::assertSame(['money', 'calls'], $prefs->getPrivacyItems($user));
    }
}
