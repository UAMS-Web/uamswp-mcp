<?php

declare(strict_types=1);

namespace UamswpMcp\Tests\Integration;

use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Review_Queue;
use UamswpMcp\Tests\Support\IntegrationTestCase;

/**
 * Plugin on a network: a network activation installs every site, and a site added later is
 * installed only while the plugin is active for the network.
 *
 * Runs only as a multisite (WP_MULTISITE=1), which is one of the two CI integration jobs.
 *
 * @see includes/class-plugin.php
 */
final class PluginMultisiteTest extends IntegrationTestCase
{
    public function set_up(): void
    {
        parent::set_up();

        if (! is_multisite()) {
            $this->markTestSkipped('Needs a multisite: run with WP_MULTISITE=1.');
        }
    }

    public function test_a_network_activation_installs_every_site(): void
    {
        $sites = [$this->add_site(), $this->add_site()];

        foreach ($sites as $site) {
            $this->assertFalse($this->is_installed($site), 'The site must start without the plugin installed.');
        }

        Plugin::activate(true);

        foreach ($sites as $site) {
            $this->assertTrue($this->is_installed($site));
        }

        $this->assertFalse(ms_is_switched(), 'Activation must return to the site it started on.');
    }

    public function test_a_single_site_activation_leaves_the_other_sites_alone(): void
    {
        $other = $this->add_site();

        Plugin::activate(false);

        $this->assertFalse($this->is_installed($other));
    }

    public function test_a_site_added_to_a_network_that_runs_the_plugin_is_installed(): void
    {
        update_site_option('active_sitewide_plugins', [plugin_basename(UAMSWP_MCP_FILE) => time()]);

        $this->assertTrue($this->is_installed($this->add_site()));
        $this->assertFalse(ms_is_switched(), 'The hook must return to the site it started on.');
    }

    public function test_a_site_added_while_the_plugin_is_not_network_active_is_left_alone(): void
    {
        update_site_option('active_sitewide_plugins', []);

        $this->assertFalse($this->is_installed($this->add_site()));
    }

    private function add_site(): int
    {
        $site = self::factory()->blog->create();
        $this->assertIsInt($site);

        return $site;
    }

    /**
     * Whether a site holds the plugin's settings and both of its tables.
     *
     * The tables are read with a query, because the test case creates them as temporary tables,
     * which SHOW TABLES does not list.
     */
    private function is_installed(int $site): bool
    {
        global $wpdb;

        switch_to_blog($site);
        $suppressed = $wpdb->suppress_errors(true);

        $installed = get_option(Plugin::OPTION) !== false
            && $wpdb->get_var('SELECT COUNT(*) FROM '.Audit_Log::table()) !== null
            && $wpdb->get_var('SELECT COUNT(*) FROM '.Review_Queue::table()) !== null;

        $wpdb->suppress_errors($suppressed);
        restore_current_blog();

        return $installed;
    }
}
