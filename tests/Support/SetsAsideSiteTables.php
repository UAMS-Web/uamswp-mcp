<?php

/**
 * Keeps a site's own copies of the tables an Integration class replaces with minimal ones.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Support;

/**
 * A site that has ACF Custom Database Tables or FacetWP already has `uamswp_physicians`,
 * `uamswp_locations` or `facetwp_index`, with its own rows. A class that builds its own minimal
 * version of one must not drop the real one: call set_aside_site_tables() from
 * wpSetUpBeforeClass() before creating the class's tables, and restore_site_tables() from
 * wpTearDownAfterClass() after dropping them.
 *
 * Each existing table is renamed to `<name>__aside`, which keeps its rows, definition and
 * auto-increment value, and renamed back afterward. A leftover `__aside` table means an earlier
 * run died before restoring: the call stops rather than overwrite it, and the message says how to
 * put it back.
 */
trait SetsAsideSiteTables
{
    /** @var string[] Tables, without the prefix, this class set aside. */
    private static array $site_tables_set_aside = [];

    /**
     * @param  string[]  $tables  Table names without the prefix.
     */
    protected static function set_aside_site_tables(array $tables): void
    {
        global $wpdb;

        self::$site_tables_set_aside = [];

        foreach ($tables as $table) {
            if (self::site_table_exists("{$table}__aside")) {
                throw new \RuntimeException("{$wpdb->prefix}{$table}__aside exists: an earlier run did not restore {$wpdb->prefix}{$table}. Rename it back by hand before running again."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test message.
            }
        }

        foreach ($tables as $table) {
            if (! self::site_table_exists($table)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
            $wpdb->query("RENAME TABLE {$wpdb->prefix}{$table} TO {$wpdb->prefix}{$table}__aside");
            self::$site_tables_set_aside[] = $table;
        }
    }

    /**
     * Rename back every table set_aside_site_tables() renamed. Call after dropping the class's own.
     */
    protected static function restore_site_tables(): void
    {
        global $wpdb;

        foreach (self::$site_tables_set_aside as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
            $wpdb->query("RENAME TABLE {$wpdb->prefix}{$table}__aside TO {$wpdb->prefix}{$table}");
        }

        self::$site_tables_set_aside = [];
    }

    private static function site_table_exists(string $table): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix.$table))) !== null;
    }
}

// cspell:ignore facetwp wpdb
