<?php

/**
 * Acf_Writer on a site without ACF PRO: post fields are written as a plain
 * post, and ACF field values are refused. The Integration suite always has
 * ACF PRO, so this path is tested here.
 *
 * acf_save_post() must not exist. No Unit test defines it; if one ever does,
 * these tests skip rather than test the wrong path.
 *
 * @see includes/services/class-acf-writer.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Writer;
use UamswpMcp\Tests\Support\UnitTestCase;

require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';

final class AcfWriterNoAcfTest extends UnitTestCase
{
    /**
     * Arguments each stubbed WordPress write received, by function name.
     *
     * @var array<string, array<int, mixed>>
     */
    private $calls = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('acf_save_post')) {
            $this->markTestSkipped('acf_save_post() was defined by an earlier test.');
        }

        Functions\when('wp_slash')->alias(static fn ($v) => is_array($v) ? array_map(static fn ($x) => is_string($x) ? addslashes($x) : $x, $v) : $v);
        Functions\when('is_wp_error')->alias(static fn ($v): bool => $v instanceof \WP_Error);
        Functions\when('wp_insert_post')->alias(function (array $post, bool $wp_error) {
            $this->calls['wp_insert_post'][] = [$post, $wp_error];

            return '41'; // A numeric string, so the writer's casts to int are seen.
        });
        Functions\when('wp_update_post')->alias(function (array $post, bool $wp_error) {
            $this->calls['wp_update_post'][] = [$post, $wp_error];

            return $post['ID'];
        });
        Functions\when('get_post')->alias(static fn (int $id): object => (object) [
            'ID' => $id,
            'post_type' => 'page',
            'post_status' => 'draft',
            'post_title' => 'It\'s new',
            'post_name' => 'its-new',
            'post_excerpt' => 'Short',
            'post_parent' => '3',
        ]);
        Functions\when('get_edit_post_link')->alias(static fn (int $id, string $context): string => "edit:{$id}:{$context}");
        Functions\when('get_preview_post_link')->alias(static fn (int $id): string => "preview:{$id}");
        Functions\when('get_permalink')->alias(static fn (int $id): string => "link:{$id}");
    }

    /**
     * @return void
     */
    public function test_acf_values_are_refused_and_nothing_is_written(): void
    {
        $out = (new Acf_Writer)->write(['post_type' => 'page', 'post' => ['post_title' => 'T'], 'fields' => ['plain' => 'x']]);

        $this->assertInstanceOf(\WP_Error::class, $out);
        $this->assertSame('uamswp_no_acf', $out->get_error_code());
        $this->assertSame('ACF PRO is not active; ACF fields cannot be written.', $out->get_error_message());
        $this->assertSame([], $this->calls);
    }

    /**
     * @return void
     */
    public function test_a_dry_run_writes_nothing(): void
    {
        $out = (new Acf_Writer)->write(['post_type' => 'page', 'post_id' => '7', 'post' => ['post_title' => 'T'], 'fields' => [], 'dry_run' => 1]);

        $this->assertSame(['dry_run' => true, 'post_id' => 7, 'post' => ['post_title' => 'T'], 'would_write' => [], 'warnings' => []], $out);
        $this->assertSame([], $this->calls);
    }

    /**
     * @return void
     */
    public function test_a_new_post_is_a_slashed_draft_and_the_saved_post_is_reported(): void
    {
        $after = [];

        $out = (new Acf_Writer)->write([
            'post_type' => 'page',
            'post' => ['post_title' => 'It\'s new'],
            'after_save' => static function ($id) use (&$after): void {
                $after[] = $id;
            },
        ]);

        $this->assertSame([[['post_title' => 'It\\\'s new', 'post_type' => 'page', 'post_status' => 'draft'], true]], $this->calls['wp_insert_post']);
        $this->assertSame([41], $after);
        $this->assertSame(
            [
                'post_id' => 41,
                'post_type' => 'page',
                'status' => 'draft',
                'title' => 'It\'s new',
                'slug' => 'its-new',
                'excerpt' => 'Short',
                'parent' => 3,
                'edit_url' => 'edit:41:raw',
                'preview_url' => 'preview:41',
                'permalink' => 'link:41',
                'derived' => [],
                'warnings' => [],
            ],
            $out
        );
    }

    /**
     * @return void
     */
    public function test_missing_post_fields_and_field_values_are_read_as_none(): void
    {
        $out = (new Acf_Writer)->write(['post_type' => 'page', 'post' => null, 'fields' => null]);

        $this->assertSame([[['post_type' => 'page', 'post_status' => 'draft'], true]], $this->calls['wp_insert_post']);
        $this->assertSame(41, $out['post_id']);
    }

    /**
     * @return void
     */
    public function test_a_given_status_is_kept(): void
    {
        (new Acf_Writer)->write(['post_type' => 'page', 'post' => ['post_status' => 'pending']]);

        $this->assertSame('pending', $this->calls['wp_insert_post'][0][0]['post_status']);
    }

    /**
     * @return void
     */
    public function test_an_update_writes_that_post_and_adds_no_status(): void
    {
        $out = (new Acf_Writer)->write(['post_type' => 'page', 'post_id' => 9, 'post' => ['post_title' => 'T'], 'after_save' => 'zz_not_a_function']);

        $this->assertSame([[['post_title' => 'T', 'post_type' => 'page', 'ID' => 9], true]], $this->calls['wp_update_post']);
        $this->assertArrayNotHasKey('wp_insert_post', $this->calls);
        $this->assertSame(9, $out['post_id']);
    }

    /**
     * @return void
     */
    public function test_a_refused_post_row_is_passed_on_without_the_after_save_step(): void
    {
        $refused = new \WP_Error('empty_content', 'Content, title, and excerpt are empty.');
        Functions\when('wp_insert_post')->justReturn($refused);
        $after = 0;

        $out = (new Acf_Writer)->write(['post_type' => 'page', 'after_save' => static function () use (&$after): void {
            $after++;
        }]);

        $this->assertSame($refused, $out);
        $this->assertSame(0, $after);
    }
}
