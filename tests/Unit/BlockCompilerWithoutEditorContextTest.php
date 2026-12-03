<?php

/**
 * Block_Compiler::allowed_blocks() without WP_Block_Editor_Context (before
 * WordPress 5.8): every block allowed. The Integration suite cannot reach this:
 * its WordPress is current.
 *
 * @see includes/services/class-block-compiler.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\UnitTestCase;

final class BlockCompilerWithoutEditorContextTest extends UnitTestCase
{
    public function test_every_block_is_allowed_before_wordpress_58(): void
    {
        $this->assertFalse(class_exists('WP_Block_Editor_Context'), 'the Unit suite has no WordPress');

        $compiler = new Block_Compiler;

        $this->assertTrue($compiler->allowed_blocks(null, 'page'));
        $this->assertTrue($compiler->allowed_blocks(12, 'page', 'templates/marketing.php'));
    }
}
