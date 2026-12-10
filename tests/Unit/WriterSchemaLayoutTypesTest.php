<?php

/**
 * Acf_Schema::LAYOUT_TYPES: each field type that carries no data is left out of the field list, the
 * deprecated-name list and the group and repeater schemas, and the writer refuses it as a sub-field.
 *
 * The file name sorts after AcfSchemaTest and AcfWriterNoAcfTest, which need acf_get_field_groups() and
 * acf_save_post() absent: Brain Monkey defines a function for the rest of the process.
 *
 * @see includes/services/class-acf-schema.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Acf_Schema;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

dataset('layout types', ['tab', 'accordion', 'message', 'acfe_dynamic_message', 'acfe_button', 'acfe_hidden']);

dataset('layout types but a tab', ['accordion', 'message', 'acfe_dynamic_message', 'acfe_button', 'acfe_hidden']);

it('lists the types that carry no data', function (): void {
    expect(Acf_Schema::LAYOUT_TYPES)->toBe(['tab', 'accordion', 'message', 'acfe_dynamic_message', 'acfe_button', 'acfe_hidden']);
});

it('leaves a layout field out of the field list', function (string $type): void {
    Functions\when('acf_get_field_groups')->justReturn(['group_a']);
    Functions\when('acf_get_fields')->justReturn([
        ['key' => 'field_x', 'name' => 'x', 'type' => $type],
        ['key' => 'field_a', 'name' => 'a', 'type' => 'text'],
    ]);

    $fields = Acf_Schema::fields_for(['post_type' => 'provider']);

    expect(array_keys($fields))->toBe(['a']);
})->with('layout types');

it('leaves a layout field out of a group schema and a repeater row schema', function (string $type): void {
    $subs = [
        ['key' => 'field_x', 'name' => 'x', 'type' => $type],
        ['key' => 'field_a', 'name' => 'a', 'type' => 'text', 'label' => 'A', 'required' => 1],
    ];
    Functions\when('wp_strip_all_tags')->alias(static fn (string $s): string => $s);

    $group = Acf_Schema::field_schema(['key' => 'field_g', 'name' => 'g', 'type' => 'group', 'label' => 'G', 'sub_fields' => $subs]);
    $repeater = Acf_Schema::field_schema(['key' => 'field_r', 'name' => 'r', 'type' => 'repeater', 'label' => 'R', 'sub_fields' => $subs]);

    expect(array_keys($group['properties']))->toBe(['a'])
        ->and(array_keys($repeater['items']['properties']))->toBe(['a'])
        ->and($repeater['items']['required'])->toBe(['a']);
})->with('layout types');

it('does not list a layout field under a deprecated tab', function (string $type): void {
    Functions\when('acf_get_field_groups')->justReturn(['group_a']);
    Functions\when('acf_get_fields')->justReturn([
        ['key' => 'field_t', 'name' => 't', 'type' => 'tab', 'label' => 'Deprecated fields'],
        ['key' => 'field_x', 'name' => 'x', 'type' => $type, 'label' => 'X'],
        ['key' => 'field_a', 'name' => 'a', 'type' => 'text', 'label' => 'A'],
    ]);

    $names = Acf_Schema::deprecated_names(['post_type' => 'provider']);

    expect($names)->toBe(['a']);
})->with('layout types but a tab');

it('refuses a layout field as a sub-field of a group the writer is given', function (string $type): void {
    Functions\when('post_type_exists')->justReturn(true);
    Patchwork\redefine([Acf_Schema::class, 'fields_for'], static fn (array $loc): array => [
        'g' => ['key' => 'field_g', 'name' => 'g', 'type' => 'group', 'sub_fields' => [
            ['key' => 'field_x', 'name' => 'x', 'type' => $type],
            ['key' => 'field_a', 'name' => 'a', 'type' => 'text'],
        ]],
    ]);
    Functions\when('acf_save_post')->justReturn(null);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('is_wp_error')->alias(static fn (mixed $v): bool => $v instanceof WP_Error);

    $out = (new Acf_Writer(new Reference_Resolver))->write(['post_type' => 'provider', 'fields' => ['g' => ['x' => 'v', 'a' => 'ok']]]);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($out->get_error_data()['errors'])->toBe([['field' => 'g.x', 'message' => 'Unknown sub-field.']]);
})->with('layout types');
