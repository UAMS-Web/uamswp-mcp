<?php

/**
 * Clinical_Types: the Find-a-Doc type table and the helpers that read it (#109).
 *
 * The table was in Abilities\Clinical, which the services Provider_Gate and Review_Queue imported,
 * so the two layers depended on each other. It is pure data plus four small readers, so it runs in
 * the Unit suite with no WordPress; rejected_fields() also reads Acf_Schema::deprecated_names(),
 * which these tests give ACF stand-ins for. A function Brain Monkey defines lasts for the process,
 * so every test that reads deprecated fields defines acf_get_field_groups() for itself.
 *
 * @see includes/services/class-clinical-types.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Clinical_Types;

it('lists the six content types', function (): void {
    expect(array_keys(Clinical_Types::types()))->toBe(
        ['provider', 'location', 'expertise', 'condition', 'treatment', 'clinical-resource']
    );
});

it('gives every type a label, derived fields, notes and slugs', function (): void {
    foreach (Clinical_Types::types() as $type => $cfg) {
        expect($cfg['label'])->toBeString()->not->toBe('', $type)
            ->and($cfg['derived'])->toBeArray()
            ->and($cfg['notes'])->toBeString()->not->toBe('', $type)
            ->and($cfg['slugs'])->toBeArray();
    }
});

it('names the fields Find-a-Doc derives on save, and no others', function (): void {
    $derived = array_map(static fn (array $cfg): array => $cfg['derived'], Clinical_Types::types());

    expect($derived['provider'])->toBe(['physician_full_name', 'physician_asp_filter', 'physician_region', 'physician_portal'])
        ->and($derived['clinical-resource'])->toBe(['clinical_resource_asp_filter'])
        ->and($derived['location'])->toBe([])
        ->and($derived['expertise'])->toBe([])
        ->and($derived['condition'])->toBe([])
        ->and($derived['treatment'])->toBe([]);
});

it('marks the location as having no parent and the provider as posting nine form fields', function (): void {
    $types = Clinical_Types::types();

    expect($types['location']['no_parent'] ?? false)->toBeTrue()
        ->and($types['provider'])->not->toHaveKey('no_parent')
        ->and($types['provider']['form_posts'] ?? [])->toHaveCount(9)
        ->and($types['location']['warn'] ?? [])->toContain('location_hidden');
});

it('has an edge field for every pair a type links to, never a type to itself except expertise and clinical-resource', function (): void {
    $edges = Clinical_Types::edge_fields();

    expect(array_keys($edges))->toBe(array_keys(Clinical_Types::types()));

    foreach ($edges as $from => $to) {
        foreach ($to as $to_type => $field) {
            expect(array_key_exists($to_type, Clinical_Types::types()))->toBeTrue()
                ->and($field)->toBeString()->not->toBe('');
        }

        expect(array_key_exists($from, $to))->toBe(in_array($from, ['expertise', 'clinical-resource'], true));
    }
});

it('reads the relationship field on the from side of a pair', function (): void {
    $edges = Clinical_Types::edge_fields();

    expect($edges['provider']['location'])->toBe('physician_locations')
        ->and($edges['location']['provider'])->toBe('physician_locations')
        ->and($edges['expertise']['expertise'])->toBe('expertise_associated')
        ->and($edges['clinical-resource']['clinical-resource'])->toBe('clinical_resource_related');
});

it('says a field is mirrored by name, by ACF Extended, or by the ACF bidirectional setting', function (array $field, bool $expected): void {
    expect(Clinical_Types::mirrored($field))->toBe($expected);
})->with([
    'physician_locations by name' => [['name' => 'physician_locations'], true],
    'expertise_associated by name' => [['name' => 'expertise_associated'], true],
    'ACF Extended enabled' => [['name' => 'x', 'acfe_bidirectional' => ['acfe_bidirectional_enabled' => 1]], true],
    'ACF Extended present but off' => [['name' => 'x', 'acfe_bidirectional' => ['acfe_bidirectional_enabled' => 0]], false],
    'ACF Extended not an array' => [['name' => 'x', 'acfe_bidirectional' => 'yes'], false],
    'ACF bidirectional setting' => [['name' => 'x', 'bidirectional' => 1], true],
    'no setting' => [['name' => 'x'], false],
    'no name' => [[], false],
]);

it('returns the load-bearing slugs of a type, and none for an unknown type', function (): void {
    expect(Clinical_Types::load_bearing_slugs('provider'))->toBe([
        'portal' => ['uams-mychart', 'ach-mychart', 'baptist-health-mychart'],
        'language' => ['english'],
    ])
        ->and(Clinical_Types::load_bearing_slugs('expertise'))->toBe([])
        ->and(Clinical_Types::load_bearing_slugs('nonsense'))->toBe([]);
});

it('rejects the derived fields and nothing else when ACF holds no deprecated fields', function (): void {
    // The deprecated fields are read for this type's post type, not for every field group.
    Functions\expect('acf_get_field_groups')->once()->with(['post_type' => 'provider'])->andReturn([]);

    expect(Clinical_Types::rejected_fields('provider'))
        ->toBe(['physician_full_name', 'physician_asp_filter', 'physician_region', 'physician_portal']);
});

it('rejects nothing for a type with no derived fields and no deprecated ones', function (): void {
    Functions\expect('acf_get_field_groups')->once()->with(['post_type' => 'expertise'])->andReturn([]);

    expect(Clinical_Types::rejected_fields('expertise'))->toBe([]);
});

it('rejects an unknown type as nothing, without asking ACF', function (): void {
    Functions\expect('acf_get_field_groups')->never();

    expect(Clinical_Types::rejected_fields('nonsense'))->toBe([]);
});

it('adds the fields under a Deprecated tab to the rejected list, once each', function (): void {
    Functions\when('acf_get_field_groups')->justReturn([['key' => 'group_clinical_types_test']]);
    Functions\when('acf_get_fields')->justReturn([
        ['type' => 'text', 'name' => 'kept', 'label' => 'Kept'],
        ['type' => 'tab', 'name' => '', 'label' => 'Deprecated fields'],
        ['type' => 'text', 'name' => 'physician_full_name', 'label' => 'Duplicate of a derived field'],
        ['type' => 'text', 'name' => 'old_name', 'label' => 'Old'],
    ]);

    // array_unique() leaves a hole at key 4; the list must come back re-indexed.
    expect(Clinical_Types::rejected_fields('provider'))
        ->toBe(['physician_full_name', 'physician_asp_filter', 'physician_region', 'physician_portal', 'old_name']);
});

it('holds exactly these slugs, form posts and warnings per type', function (): void {
    $pick = static fn (array $cfg): array => array_intersect_key($cfg, array_flip(['slugs', 'form_posts', 'warn', 'no_parent']));

    expect(array_map($pick, Clinical_Types::types()))->toBe([
        'provider' => [
            'form_posts' => [
                'physician_first_name', 'physician_middle_name', 'physician_last_name', 'physician_pedigree',
                'physician_degree', 'physician_expertise', 'physician_conditions_cpt', 'physician_treatments_cpt',
                'physician_locations',
            ],
            'slugs' => ['portal' => ['uams-mychart', 'ach-mychart', 'baptist-health-mychart'], 'language' => ['english']],
        ],
        'location' => [
            'slugs' => [
                'region' => ['central', 'northeast', 'northwest', 'southeast', 'southwest'],
                'portal' => ['uams-mychart'],
            ],
            'no_parent' => true,
            'warn' => [
                'location_alert_modification', 'location_alert_heading', 'location_alert_body',
                'location_closing', 'location_modified_hours', 'location_hidden',
            ],
        ],
        'expertise' => ['slugs' => []],
        'condition' => ['slugs' => []],
        'treatment' => ['slugs' => []],
        'clinical-resource' => ['slugs' => []],
    ]);
});

it('holds exactly this edge table', function (): void {
    expect(Clinical_Types::edge_fields())->toBe([
        'provider' => [
            'location' => 'physician_locations', 'expertise' => 'physician_expertise',
            'condition' => 'physician_conditions_cpt', 'treatment' => 'physician_treatments_cpt',
            'clinical-resource' => 'physician_clinical_resources',
        ],
        'location' => [
            'provider' => 'physician_locations', 'expertise' => 'location_expertise',
            'condition' => 'location_conditions_cpt', 'treatment' => 'location_treatments_cpt',
            'clinical-resource' => 'location_clinical_resources',
        ],
        'expertise' => [
            'provider' => 'physician_expertise', 'location' => 'location_expertise',
            'expertise' => 'expertise_associated', 'condition' => 'expertise_conditions_cpt',
            'treatment' => 'expertise_treatments_cpt', 'clinical-resource' => 'expertise_clinical_resources',
        ],
        'condition' => [
            'treatment' => 'condition_treatments', 'expertise' => 'condition_expertise',
            'location' => 'condition_locations', 'provider' => 'condition_physicians',
            'clinical-resource' => 'condition_clinical_resources',
        ],
        'treatment' => [
            'condition' => 'treatment_conditions', 'expertise' => 'treatment_procedure_expertise',
            'location' => 'treatment_procedure_locations', 'provider' => 'treatment_procedure_physicians',
            'clinical-resource' => 'treatment_procedure_clinical_resources',
        ],
        'clinical-resource' => [
            'provider' => 'clinical_resource_providers', 'location' => 'clinical_resource_locations',
            'expertise' => 'clinical_resource_aoe', 'condition' => 'clinical_resource_conditions',
            'treatment' => 'clinical_resource_treatments', 'clinical-resource' => 'clinical_resource_related',
        ],
    ]);
});
