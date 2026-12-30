<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Alerts\AlertReadings;
use Dashboard\Automation\Actions;
use Dashboard\Home\HomeCoverage;
use PHPUnit\Framework\TestCase;

final class HomeCoverageTest extends TestCase
{
    public function testEveryHomeAssistantRouteHasAToolAndAnAutomation(): void
    {
        $api = (string) file_get_contents(SRC_DIR . '/Api/V1/HomeAssistantApi.php');
        preg_match_all('/\$r->(get|post)\(\s*\'(\/api\/v1\/homeassistant\/[^\']+)\'/', $api, $found, PREG_SET_ORDER);
        $routes = [];
        foreach ($found as $one) {
            $routes[] = strtoupper($one[1]) . ' ' . $one[2];
        }
        sort($routes);
        $mapped = array_keys(HomeCoverage::ROUTES);
        sort($mapped);
        self::assertSame($mapped, $routes, 'HomeCoverage::ROUTES must list every Home Assistant API route.');

        $parity = (string) file_get_contents(ROOT_DIR . '/services/lifedash/parity_tools.py');
        foreach (HomeCoverage::ROUTES as $route => $row) {
            self::assertNotSame('', $row['mcp']);
            self::assertSame(1, preg_match('/Entry\("' . preg_quote($row['mcp'], '/') . '", "(GET|POST)", "([^"]+)"/', $parity, $tool), $route . ' has no MCP tool.');
            self::assertSame($route, $tool[1] . ' ' . $tool[2], $route . ' MCP tool points at a different route.');
            if (isset($row['exclude'])) {
                self::assertNotSame('', trim($row['exclude']), $route . ' exclusion needs a comment.');
                self::assertArrayNotHasKey('action', $row, $route . ' is excluded, so it should not also name an action.');
                self::assertArrayNotHasKey('fact', $row, $route . ' is excluded, so it should not also name a fact.');
                continue;
            }
            $write = str_starts_with($route, 'POST ');
            if ($write) {
                self::assertArrayHasKey('action', $row, $route . ' needs an automation action.');
                self::assertArrayHasKey($row['action'], Actions::KINDS, $route . ' action is not an automation kind.');
                continue;
            }
            self::assertArrayHasKey('fact', $row, $route . ' needs an automation fact.');
            $key = HomeCoverage::sampleFact($row);
            [$source, $subject, $field] = AlertReadings::parts($key);
            self::assertSame('ha', $source, $route . ' fact must be a Home Assistant reading.');
            self::assertTrue(HomeCoverage::allowsSubject($subject), $route . ' fact subject is not one automations can save.');
            self::assertNotSame('', $field, $route . ' fact needs a field.');
        }
    }
}
