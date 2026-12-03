<?php

/**
 * Block_Compiler::inline(): inline Markdown to HTML, escaping first.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\UnitTestCase;

final class InlineMarkdownTest extends UnitTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Real escaping, not a pass-through: the escape test below depends on it.
        Functions\when('esc_html')->alias(static function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        });
    }

    /**
     * @return void
     */
    public function test_links_bold_italic_code(): void
    {
        $out = Block_Compiler::inline('See [UAMS](https://uams.edu) for **bold** and *em* and `code`.');
        $this->assertSame('See <a href="https://uams.edu">UAMS</a> for <strong>bold</strong> and <em>em</em> and <code>code</code>.', $out);
    }

    /**
     * @return void
     */
    public function test_html_is_escaped_before_markdown(): void
    {
        $out = Block_Compiler::inline('<script>x</script> **ok**');
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertStringContainsString('<strong>ok</strong>', $out);
    }
}
