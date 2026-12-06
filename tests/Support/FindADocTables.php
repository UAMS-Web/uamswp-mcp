<?php

/**
 * The two custom tables Find-a-Doc reads when a provider or location is deleted, for Integration
 * tests that delete one on an install without ACF Custom Database Tables.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Support;

/**
 * Find-a-Doc 2.4.0 unlinks a deleted provider or location from the other table's
 * `physician_locations` column and removes its own row, through `uamswp_physicians` and
 * `uamswp_locations`. Without those tables each delete prints a WordPress database error, which
 * makes the test risky, and the suite exits 1 on a risky test.
 *
 * Call create_find_a_doc_tables() from wpSetUpBeforeClass() and drop_find_a_doc_tables() from
 * wpTearDownAfterClass(). A table the install already has is left as it is and never dropped, so
 * a site with ACF Custom Database Tables runs the same tests against its real tables.
 *
 * The tables are real, not WordPress' per-test temporary ones: a temporary table is created only
 * while a test runs, and WordPress drops it with the test. Each test's rows are still rolled back
 * with its transaction.
 */
trait FindADocTables
{
    /** @var string[] The tables this class created, without the prefix. */
    private static array $find_a_doc_tables_created = [];

    /**
     * Create each table the install lacks, with the columns the delete cleanup reads.
     */
    protected static function create_find_a_doc_tables(): void
    {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();
        self::$find_a_doc_tables_created = [];

        foreach (['uamswp_physicians', 'uamswp_locations'] as $table) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix.$table))) !== null) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name and a test table.
            $wpdb->query("CREATE TABLE {$wpdb->prefix}{$table} ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, post_id BIGINT UNSIGNED NOT NULL, physician_locations LONGTEXT NULL, PRIMARY KEY (id) ) ENGINE=InnoDB {$charset}");
            self::$find_a_doc_tables_created[] = $table;
        }
    }

    /**
     * Drop the tables create_find_a_doc_tables() created, and no others.
     */
    protected static function drop_find_a_doc_tables(): void
    {
        global $wpdb;

        foreach (self::$find_a_doc_tables_created as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}");
        }

        self::$find_a_doc_tables_created = [];
    }
}

// cspell:ignore LONGTEXT InnoDB wpdb
