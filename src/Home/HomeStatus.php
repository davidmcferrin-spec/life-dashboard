<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\DB\Database;
use Dashboard\Homelab\HomelabException;

/**
 * A short, fact-backed read of Home Assistant.
 * When the URL or token is missing, the result says so and invents no states.
 */
final class HomeStatus
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $settings = new HomeSettings($this->db);
        $view = $settings->view();
        $read = HomeRead::fromSettings($settings);
        if ($read === null) {
            return [
                'configured' => false,
                'reachable'  => false,
                'detail'     => 'Home Assistant is not connected. Add the URL and token in Settings.',
                'people'     => [],
                'zones'      => [],
                'travel'     => [],
            ];
        }
        try {
            $read->ping();
        } catch (HomelabException $e) {
            return [
                'configured' => true,
                'base_url'   => $view['base_url'],
                'reachable'  => false,
                'detail'     => $e->getMessage(),
                'people'     => [],
                'zones'      => [],
                'travel'     => [],
            ];
        }
        try {
            $summary = (new HomeAssistant($this->db, new \Dashboard\Support\Clock('UTC')))->summary();
        } catch (HomelabException $e) {
            return [
                'configured' => true,
                'base_url'   => $view['base_url'],
                'reachable'  => true,
                'detail'     => $e->getMessage(),
                'people'     => [],
                'zones'      => [],
                'travel'     => [],
            ];
        }

        return [
            'configured'   => true,
            'base_url'     => $view['base_url'],
            'reachable'    => true,
            'entity_count' => $summary['entity_count'],
            'people'       => $summary['people'],
            'zones'        => $summary['zones'],
            'travel'       => $summary['travel'],
            'detail'       => 'Home Assistant answered.',
        ];
    }
}
