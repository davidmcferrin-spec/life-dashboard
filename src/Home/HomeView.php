<?php

declare(strict_types=1);

namespace Dashboard\Home;

/**
 * The Home panels as HTML, for the page's own background refresh.
 *
 * It renders the same template as the page, so a panel looks the same whether it came
 * with the page or a minute later. The script swaps only the [data-live] parts that changed.
 */
final class HomeView
{
    /** @param array<string, mixed> $homeBrief HomeBriefing::assemble() */
    public static function html(array $homeBrief): string
    {
        ob_start();
        try {
            require VIEWS_DIR . '/partials/home-briefing.php';
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return (string) ob_get_clean();
    }
}
