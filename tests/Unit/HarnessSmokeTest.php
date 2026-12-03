<?php

/**
 * First unit test pinning harness load for UAMSWP MCP.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use UamswpMcp\Tests\Support\UnitTestCase;

final class HarnessSmokeTest extends UnitTestCase
{
    /**
     * @return void
     */
    public function test_harness_loads_plugin_surface(): void
    {
        $this->assertFileExists(dirname(__DIR__, 2).'/uamswp-mcp.php');
        $this->assertTrue(true);
    }
}
