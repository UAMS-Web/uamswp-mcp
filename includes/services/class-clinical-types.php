<?php

declare(strict_types=1);
/**
 * The Find-a-Doc type table and the helpers that read it: per-type configuration, the relationship
 * field on each side of every (from, to) pair, and which relationship fields the plugin mirrors.
 *
 * Read by the Clinical abilities and by the services that gate and queue clinical writes, so it
 * lives in the services layer: a service never depends on an ability.
 */

namespace UAMSWP\MCP\Services;

defined('ABSPATH') || exit;

final class Clinical_Types
{
    /**
     * Per-type configuration. "derived" fields are computed by Find-a-Doc on save and are
     * rejected as input; "caps" name the capability family; "notes" go into descriptions.
     *
     * @return array<string, array{label: string, derived: list<string>, notes: string, slugs: array<string, list<string>>, form_posts?: list<string>, no_parent?: bool, warn?: list<string>}>
     */
    public static function types(): array
    {
        return [
            'provider' => [
                'label' => 'provider',
                'derived' => ['physician_full_name', 'physician_asp_filter', 'physician_region', 'physician_portal'],
                // Read straight from $_POST['acf'] by Find-a-Doc's physician_save_post(), which warns when one is missing.
                'form_posts' => ['physician_first_name', 'physician_middle_name', 'physician_last_name', 'physician_pedigree', 'physician_degree', 'physician_expertise', 'physician_conditions_cpt', 'physician_treatments_cpt', 'physician_locations'],
                'notes' => 'Title is the display name. physician_full_name, region, and portal are derived from name parts and the first linked location. physician_locations and physician_expertise are synced to the other side automatically. Provider profiles are gated by the *_physicians capabilities.',
                'slugs' => [
                    'portal' => ['uams-mychart', 'ach-mychart', 'baptist-health-mychart'],
                    'language' => ['english'],
                ],
            ],
            'location' => [
                'label' => 'location',
                'derived' => [],
                'notes' => 'post_parent is derived from location_parent + location_parent_id; do not pass parent. physician_locations and location_expertise sync to the other side. Alerts, closings, and modified hours are accepted but flagged as high-visibility.',
                'slugs' => [
                    'region' => ['central', 'northeast', 'northwest', 'southeast', 'southwest'],
                    'portal' => ['uams-mychart'],
                ],
                'no_parent' => true,
                'warn' => ['location_alert_modification', 'location_alert_heading', 'location_alert_body', 'location_closing', 'location_modified_hours', 'location_hidden'],
            ],
            'expertise' => [
                'label' => 'area of expertise',
                'derived' => [],
                'notes' => 'Excerpt (post_excerpt) and featured image are required. expertise_associated, physician_expertise, and location_expertise sync bidirectionally.',
                'slugs' => [],
            ],
            'condition' => [
                'label' => 'condition',
                'derived' => [],
                'notes' => 'medline_code_type + medline_code_id drive MedlinePlus content. Relationships to providers, locations, expertise, treatments, and clinical resources are two-way (ACF Extended): saving one side updates the other.',
                'slugs' => [],
            ],
            'treatment' => [
                'label' => 'treatment or procedure',
                'derived' => [],
                'notes' => 'Same pattern as conditions.',
                'slugs' => [],
            ],
            'clinical-resource' => [
                'label' => 'clinical resource',
                'derived' => ['clinical_resource_asp_filter'],
                'notes' => 'clinical_resource_type (text|infographic|video|doc|provider_spotlight) drives which fields are required. For provider_spotlight the plugin sets the title ("Get to Know …") and slug itself; any title you pass is overwritten.',
                'slugs' => [],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function rejected_fields(string $type): array
    {
        $t = self::types()[$type] ?? null;
        if (! $t) {
            return [];
        }

        return array_values(array_unique(array_merge($t['derived'], Acf_Schema::deprecated_names(['post_type' => $type]))));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function load_bearing_slugs(string $type): array
    {
        return self::types()[$type]['slugs'] ?? [];
    }

    /**
     * Does saving this relationship field also update the other record? Find-a-Doc's own code
     * syncs physician_locations and expertise_associated; most other relationship fields are
     * two-way through ACF Extended (acfe_bidirectional) or ACF's own bidirectional setting.
     *
     * @param  array<mixed>  $field
     */
    public static function mirrored(array $field): bool
    {
        // The default only has to be a string that is not one of the two names, so replacing '' with another string changes nothing.
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        if (in_array($field['name'] ?? '', ['physician_locations', 'expertise_associated'], true)) {
            return true;
        }

        $acfe = $field['acfe_bidirectional'] ?? null;

        return (is_array($acfe) && ! empty($acfe['acfe_bidirectional_enabled'])) || ! empty($field['bidirectional']);
    }

    /** Relationship field on the "from" side for each (from_type, to_type) pair. */
    /**
     * @return array<string, array<string, string>>
     */
    public static function edge_fields(): array
    {
        return [
            'provider' => [
                'location' => 'physician_locations',
                'expertise' => 'physician_expertise',
                'condition' => 'physician_conditions_cpt',
                'treatment' => 'physician_treatments_cpt',
                'clinical-resource' => 'physician_clinical_resources',
            ],
            'location' => [
                'provider' => 'physician_locations',
                'expertise' => 'location_expertise',
                'condition' => 'location_conditions_cpt',
                'treatment' => 'location_treatments_cpt',
                'clinical-resource' => 'location_clinical_resources',
            ],
            'expertise' => [
                'provider' => 'physician_expertise',
                'location' => 'location_expertise',
                'expertise' => 'expertise_associated',
                'condition' => 'expertise_conditions_cpt',
                'treatment' => 'expertise_treatments_cpt',
                'clinical-resource' => 'expertise_clinical_resources',
            ],
            'condition' => [
                'treatment' => 'condition_treatments',
                'expertise' => 'condition_expertise',
                'location' => 'condition_locations',
                'provider' => 'condition_physicians',
                'clinical-resource' => 'condition_clinical_resources',
            ],
            'treatment' => [
                'condition' => 'treatment_conditions',
                'expertise' => 'treatment_procedure_expertise',
                'location' => 'treatment_procedure_locations',
                'provider' => 'treatment_procedure_physicians',
                'clinical-resource' => 'treatment_procedure_clinical_resources',
            ],
            'clinical-resource' => [
                'provider' => 'clinical_resource_providers',
                'location' => 'clinical_resource_locations',
                'expertise' => 'clinical_resource_aoe',
                'condition' => 'clinical_resource_conditions',
                'treatment' => 'clinical_resource_treatments',
                'clinical-resource' => 'clinical_resource_related',
            ],
        ];
    }
}
