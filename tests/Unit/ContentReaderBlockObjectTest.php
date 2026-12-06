<?php

/**
 * A block that parse_blocks() hands back as an ArrayAccess object: the outline once read it as an
 * array, and since the level 10 change (#64, #85) it is refused.
 *
 * @see includes/services/class-content-reader.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Content_Reader;

beforeEach(function (): void {
    Functions\when('wp_strip_all_tags')->alias(static fn ($text): string => strip_tags((string) $text));
    Functions\when('has_blocks')->justReturn(true);
});

it('outlines a list of blocks that are arrays', function (): void {
    Functions\when('parse_blocks')->justReturn([['blockName' => 'core/spacer', 'innerHTML' => '', 'innerBlocks' => []]]);

    expect(Content_Reader::content_summary('<!-- wp:spacer /-->', false)['outline'])->toBe([['block' => 'core/spacer', 'depth' => 0]]);
});

it('refuses a block that is an ArrayAccess object', function (): void {
    Functions\when('parse_blocks')->justReturn([new ArrayObject(['blockName' => 'core/spacer', 'innerHTML' => '', 'innerBlocks' => []])]);

    expect(static fn () => Content_Reader::content_summary('<!-- wp:spacer /-->', false))
        ->toThrow(Error::class, 'Cannot use object of type ArrayObject as array');
});
