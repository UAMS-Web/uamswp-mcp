<?php

/**
 * FacetWP's FWP() for the Integration suite, whose test install does not have
 * FacetWP. The plugin asks FacetWP to re-index a post after a clinical write
 * and after an undo; this records the IDs instead, in FWP()->indexer->indexed.
 *
 * A function lasts for the whole run, and PHPUnit loads every test file before
 * it runs any, so once a test file requires this, FWP() exists for every
 * test. That is harmless: the stand-in only records.
 */

declare(strict_types=1);

if (! function_exists('FWP')) {
    final class FacetWpStandInIndexer
    {
        /** @var int[] post IDs, in the order asked */
        public array $indexed = [];

        public function index($post_id): void
        {
            $this->indexed[] = (int) $post_id;
        }
    }

    final class FacetWpStandIn
    {
        public FacetWpStandInIndexer $indexer;

        public function __construct()
        {
            $this->indexer = new FacetWpStandInIndexer;
        }
    }

    function FWP(): FacetWpStandIn
    {
        static $fwp = null;
        $fwp ??= new FacetWpStandIn;

        return $fwp;
    }
}
