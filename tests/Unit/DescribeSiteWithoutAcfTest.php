<?php

/**
 * Discovery::describe_site() without ACF: no theme options and no ACF version,
 * rather than an error. The Integration suite cannot reach this: its test site
 * has ACF PRO.
 *
 * Brain Monkey's get_field() stand-in, once another Unit test defines it
 * (ReviewPageTest does), lasts for the process. Pest runs the files in name
 * order, so this file's name keeps it ahead of that one; if get_field() exists
 * anyway, the test skips.
 *
 * @see includes/abilities/class-discovery.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Block_Compiler;
use UamswpMcp\Tests\Support\UnitTestCase;

final class DescribeSiteWithoutAcfTest extends UnitTestCase
{
    public function test_describe_site_without_acf_has_no_theme_options_or_acf_version(): void
    {
        if (function_exists('get_field') || function_exists('acf_get_setting')) {
            $this->markTestSkipped('get_field() or acf_get_setting() was defined by an earlier test.');
        }

        // A Plugin that has not booted: describe_site() reads only integration().
        $plugin = (new \ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        $set = \Closure::bind(static function (?Plugin $p): void {
            Plugin::$instance = $p;
        }, null, Plugin::class);
        $set($plugin);
        \Patchwork\redefine([Registry::class, 'active_categories'], static fn (): array => ['uamswp-discovery']);
        \Patchwork\redefine([Block_Compiler::class, 'acf_block_names'], static fn (): array => ['cta']);
        $theme = new class
        {
            public function get(string $what): string
            {
                return ['Name' => 'UAMS 2020', 'Version' => '9'][$what];
            }

            /** @return array<string, string> */
            public function get_page_templates($post, string $type): array
            {
                return ['templates/marketing.php' => 'Marketing'];
            }
        };
        Functions\when('wp_get_theme')->justReturn($theme);
        Functions\when('get_bloginfo')->alias(static fn (string $what): string => ['name' => 'UAMS Health', 'version' => '7.1'][$what]);
        Functions\when('home_url')->justReturn('https://example.test');
        Functions\when('get_current_blog_id')->justReturn(1);
        Functions\when('wp_get_current_user')->justReturn((object) ['ID' => 5, 'user_login' => 'ann', 'roles' => ['administrator']]);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('post_type_exists')->justReturn(false);

        try {
            $out = Discovery::describe_site();
        } finally {
            $set(null);
        }

        $this->assertSame([], $out['theme_options']);
        $this->assertNull($out['site']['acf']);
        $this->assertSame('UAMS 2020 9', $out['site']['theme']);
        $this->assertSame(['default' => 'Default (Gutenberg)', 'templates/marketing.php' => 'Marketing'], $out['page_templates']);
        $this->assertSame(['clinical' => false, 'kb' => false, 'people' => false], $out['integrations']);
    }
}
