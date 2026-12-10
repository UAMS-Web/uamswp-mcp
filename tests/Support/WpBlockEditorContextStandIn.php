<?php

/**
 * WP_Block_Editor_Context for the Unit suite, which has no WordPress.
 *
 * Holds the arguments it was built with. Required inside the tests that need it, never at file
 * level: a class stays defined for the rest of the process, and BlockCompilerWithoutEditorContextTest
 * needs it absent.
 */

declare(strict_types=1);

if (! class_exists('WP_Block_Editor_Context')) {
    final class WP_Block_Editor_Context
    {
        /** @param array<string, mixed> $args */
        public function __construct(public array $args = []) {}
    }
}
