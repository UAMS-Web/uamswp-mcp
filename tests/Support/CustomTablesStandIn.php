<?php

/**
 * ACF Custom Database Tables' save intercept, for the Integration suite, whose
 * test install does not have that plugin.
 *
 * The real plugin hooks ACFCustomDatabaseTables\Intercept\ACFUpdateFieldIntercept
 * to acf/pre_update_value while it is active; Provider_Gate::custom_tables_write()
 * looks for that. A test hooks this stand-in to say "the plugin is active" and
 * leaves it off to say "the plugin has been turned off". It returns ACF's first
 * argument unchanged, so ACF still saves the value as usual.
 */

declare(strict_types=1);

namespace ACFCustomDatabaseTables\Intercept;

if (! class_exists(ACFUpdateFieldIntercept::class)) {
    final class ACFUpdateFieldIntercept
    {
        /**
         * @param  mixed  $check  null, so ACF goes on to save the value itself.
         * @return mixed
         */
        public function _update_value($check)
        {
            return $check;
        }
    }
}
