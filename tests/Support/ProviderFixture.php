<?php

/**
 * A provider saved through Acf_Writer the way the admin form saves one, for Integration tests
 * that need a real provider record: ClinicalWriterTest and ProviderGateTest.
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Support;

use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Acf_Writer;

/**
 * Needs ACF PRO and Find-a-Doc in the test install, and a user who may create providers.
 */
trait ProviderFixture
{
    /**
     * Run $fn, collecting PHP warnings and notices raised in Find-a-Doc's files.
     *
     * Find-a-Doc's provider save handler raises PHP warnings of its own on every save, from the
     * admin form too (for example $degree_list is appended to before it is set). Find-a-Doc is not
     * changed by this project, so warnings from its files are tolerated; any other warning still
     * fails the test.
     *
     * @return array{0: mixed, 1: string[]} What $fn returned, and the Find-a-Doc warnings.
     */
    protected static function tolerating_fad_warnings(callable $fn): array
    {
        $fad_warnings = [];
        $previous = set_error_handler(
            static function ($no, $str, $file, $line) use (&$fad_warnings, &$previous) {
                if (in_array($no, [E_WARNING, E_NOTICE], true) && stripos($file, 'Find-a-Doc') !== false) {
                    $fad_warnings[] = basename($file).":{$line} {$str}";

                    return true;
                }

                return $previous ? $previous($no, $str, $file, $line) : false;
            }
        );
        try {
            $out = $fn();
        } finally {
            restore_error_handler();
        }

        return [$out, $fad_warnings];
    }

    /**
     * Save a published-ready provider with every field the admin form requires, at one location
     * that has a region and a portal (the provider's region and portal are copied from it).
     *
     * @return array{result: mixed, warnings: string[], location: int, region: int, portal: int}
     *         The writer's result (an array with post_id, or a WP_Error), the Find-a-Doc warnings,
     *         and the IDs of the location and its region and portal terms.
     */
    protected static function provider_through_writer(): array
    {
        $location = self::factory()->post->create(['post_type' => 'location', 'post_title' => 'Test Clinic', 'post_status' => 'publish']);
        $region = wp_insert_term('Central', 'region', ['slug' => 'central']);
        $portal = wp_insert_term('UAMS MyChart', 'portal', ['slug' => 'uams-mychart']);
        update_field('location_region', $region['term_id'], $location);
        update_field('location_portal', $portal['term_id'], $location);
        $title = wp_insert_term('Cardiology', 'clinical_title');
        $sl = wp_insert_term('Heart', 'service_line');
        $pt = wp_insert_term('Adults', 'patient_type');
        $aff = wp_insert_term('UAMS Medical Center', 'affiliation');
        wp_insert_term('English', 'language', ['slug' => 'english']);
        $gmb = wp_insert_term('Cardiologist', 'gmb_cat_provider');
        $deg = wp_insert_term('M.D.', 'degree');

        [$result, $warnings] = self::tolerating_fad_warnings(
            static fn () => (new Acf_Writer)->write(
                [
                    'post_type' => 'provider',
                    'post' => ['post_title' => 'Jane Q Doe, MD'],
                    'fields' => [
                        'physician_first_name' => 'Jane',
                        'physician_middle_name' => 'Q',
                        'physician_last_name' => 'Doe',
                        'physician_degree' => [$deg['term_id']],
                        'physician_gender' => 'female',
                        'physician_languages' => ['english'],
                        'physician_eligible_appointments' => '1',
                        'physician_primary_care' => '0',
                        'physician_accepting_patients' => '1',
                        'physician_referral_required' => '0',
                        'physician_second_opinion' => '0',
                        'physician_title' => $title['term_id'],
                        'physician_service_line' => $sl['term_id'],
                        'physician_npi' => 1234567893,
                        'physician_pid' => 42,
                        'physician_patient_types' => [$pt['term_id']],
                        'physician_locations' => ['Test Clinic'],
                        'physician_affiliation' => [$aff['term_id']],
                        'physician_gmb_exclude' => '0',
                        'physician_gmb_cat' => $gmb['term_id'],
                    ],
                    'reject' => Clinical_Types::rejected_fields('provider'),
                    'always_post' => Clinical_Types::types()['provider']['form_posts'],
                ]
            )
        );

        return [
            'result' => $result,
            'warnings' => $warnings,
            'location' => $location,
            'region' => (int) $region['term_id'],
            'portal' => (int) $portal['term_id'],
        ];
    }
}
