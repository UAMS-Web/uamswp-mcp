<?php

/**
 * The two Relevanssi functions the plugin calls after an undo, for the
 * Integration suite, whose test install does not have Relevanssi. They record
 * the call instead of indexing, in $GLOBALS['relevanssi_stand_in_indexed'].
 *
 * Like FacetWpStandIn.php, once a test file requires this the functions exist
 * for the whole run. Nothing in the plugin or the test site's other plugins
 * changes behavior when they exist; only the UAMS 2020 theme's search template
 * checks for Relevanssi, and the tests never load it.
 */

declare(strict_types=1);

require_once __DIR__.'/RelevanssiIndexDocStandIn.php';

if (! function_exists('relevanssi_get_custom_fields')) {
    /** @return string[] */
    function relevanssi_get_custom_fields(): array
    {
        return ['zz_stand_in_field'];
    }
}
