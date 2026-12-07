<?php

declare(strict_types=1);
/**
 * Optional editing of a provider's Brand organization in wp-admin.
 *
 * Find-a-Doc hides the provider's Brand tab and its physician_brandorg field with a conditional
 * rule on a tab field, which ACF's form can never satisfy, so the field is hidden and its inputs
 * disabled. On uamshealth.com 67 providers still carry values saved before that (for example
 * "arkansas-childrens"). When the site setting is on, the rule is removed from the tab and the
 * field as they load, so editors can see and change the values and the admin form saves them.
 * Find-a-Doc itself is not changed.
 *
 * The same filters apply to this plugin's writer and gate, which read field definitions through
 * ACF: with the setting on they treat the field as visible, as the admin form then does.
 */

namespace UAMSWP\MCP\Services;

use UAMSWP\MCP\Plugin;

defined('ABSPATH') || exit;

final class Brand_Org
{
    // Read when the class compiles, which line coverage does not record, so no test reaches these
    // mutants; BrandOrgTest pins both keys.
    // @pest-mutate-ignore: RemoveArrayItem
    const FIELDS = ['field_physician_brand_tab', 'field_physician_brandorg'];

    public static function hooks(): void
    {
        foreach (self::FIELDS as $key) {
            add_filter('acf/load_field/key='.$key, [self::class, 'show']);
        }
    }

    public static function enabled(): bool
    {
        return ! empty(Plugin::settings()['brandorg_editable']);
    }

    /**
     * @param  mixed  $field
     * @return mixed
     */
    public static function show($field)
    {
        if (is_array($field) && self::enabled()) {
            $field['conditional_logic'] = 0;
        }

        return $field;
    }
}
