<?php

/**
 * Brand_Org: the filters that make a provider's Brand organization editable in wp-admin.
 *
 * @see includes/services/class-brand-org.php
 */

declare(strict_types=1);

use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Brand_Org;

use function Brain\Monkey\Functions\when;

/**
 * Answer get_option() for the plugin's settings with the given saved values.
 *
 * @param  mixed  $saved
 */
function brand_org_settings($saved): void
{
    when('get_option')->alias(
        static fn (string $name, mixed $default = false): mixed => $name === Plugin::OPTION ? $saved : $default
    );
}

it('filters the Brand tab and the Brand organization field as each loads', function (): void {
    Brand_Org::hooks();

    expect(has_filter('acf/load_field/key=field_physician_brand_tab', [Brand_Org::class, 'show']))->toBe(10)
        ->and(has_filter('acf/load_field/key=field_physician_brandorg', [Brand_Org::class, 'show']))->toBe(10)
        ->and(Brand_Org::FIELDS)->toBe(['field_physician_brand_tab', 'field_physician_brandorg']);
});

it('is enabled only when the site setting is on', function (mixed $saved, bool $enabled): void {
    brand_org_settings($saved);

    expect(Brand_Org::enabled())->toBe($enabled);
})->with([
    'on' => [['brandorg_editable' => true], true],
    'on, saved as 1' => [['brandorg_editable' => '1'], true],
    'off' => [['brandorg_editable' => false], false],
    'off, saved as 0' => [['brandorg_editable' => '0'], false],
    'never saved (the default is off)' => [[], false],
]);

it('removes the conditional rule from a field when enabled, keeping the rest of the field', function (): void {
    brand_org_settings(['brandorg_editable' => true]);
    $field = [
        'key' => 'field_physician_brandorg',
        'conditional_logic' => [[['field' => 'field_x', 'operator' => '==', 'value' => '1']]],
        'label' => 'Brand organization',
    ];

    expect(Brand_Org::show($field))->toBe([
        'key' => 'field_physician_brandorg',
        'conditional_logic' => 0,
        'label' => 'Brand organization',
    ]);
});

it('leaves the field as loaded when disabled', function (): void {
    brand_org_settings(['brandorg_editable' => false]);
    $field = ['key' => 'field_physician_brand_tab', 'conditional_logic' => [['rule']]];

    expect(Brand_Org::show($field))->toBe($field);
});

it('passes a value that is not a field through unchanged, even when enabled', function (mixed $value): void {
    brand_org_settings(['brandorg_editable' => true]);

    expect(Brand_Org::show($value))->toBe($value);
})->with([
    'false (ACF found no field)' => [false],
    'null' => [null],
    'a string' => ['field_physician_brandorg'],
]);
