<?php

/**
 * Content: the page and post ability definitions, the shared writer, set-status and trash-content,
 * with every WordPress function a Brain Monkey stub and every service redefined.
 *
 * The definitions are pinned against tests/Unit/fixtures/content-definitions.json, a snapshot of what
 * definitions() returned when this slice began, with each callable replaced by a marker; the callables
 * are exercised below. Each write() test pins the exact arguments Acf_Writer receives.
 *
 * @see includes/abilities/class-content.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Content;
use UAMSWP\MCP\Services\Acf_Writer;
use UAMSWP\MCP\Services\Block_Compiler;
use UAMSWP\MCP\Services\Clinical_Types;
use UAMSWP\MCP\Services\Content_Reader;
use UAMSWP\MCP\Services\Media;
use UAMSWP\MCP\Services\Reference_Resolver;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

/**
 * A snapshot of an ability set with every callable replaced by a marker.
 *
 * @param  array<mixed>  $value
 * @return array<mixed>
 */
function content_mark(array $value): array
{
    $out = [];
    foreach ($value as $key => $item) {
        if ($item instanceof Closure) {
            $out[$key] = '__closure__';
        } elseif (is_array($item) && count($item) === 2 && is_string($item[0] ?? null) && is_string($item[1] ?? null) && class_exists($item[0]) && method_exists($item[0], $item[1])) {
            $out[$key] = '__callable__:'.$item[0].'::'.$item[1];
        } elseif (is_array($item)) {
            $out[$key] = content_mark($item);
        } else {
            $out[$key] = $item;
        }
    }

    return $out;
}

it('defines the page, post, media, status and trash abilities as they were pinned', function (): void {
    $pinned = json_decode((string) file_get_contents(__DIR__.'/fixtures/content-definitions.json'), true);

    expect(content_mark(Content::definitions()))->toBe($pinned);
});

it('checks the edit_pages capability to create a page and edit_posts to create a post', function (): void {
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap) use (&$asked): bool {
        $asked[] = $cap;

        return true;
    });
    $defs = Content::definitions();

    $defs['create-page']['permission']();
    $defs['create-post']['permission']();

    expect($asked)->toBe(['edit_pages', 'edit_posts']);
});

it('checks the record to update one and the type capability when no id is given', function (): void {
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $defs = Content::definitions();

    $defs['update-page']['permission'](['post_id' => '4']);
    $defs['update-page']['permission'](['post_id' => 0]);
    $defs['update-post']['permission'](['post_id' => '5']);
    $defs['update-post']['permission']([]);

    expect($asked)->toBe([
        ['edit_post', [4]],
        ['edit_pages', []],
        ['edit_post', [5]],
        ['edit_posts', []],
    ]);
});

it('hands each create and update ability to write() with its type and post id', function (): void {
    $calls = [];
    Patchwork\redefine([Content::class, 'write'], static function (string $type, int $id, array $in) use (&$calls): array {
        $calls[] = [$type, $id, $in];

        return ['ok' => true];
    });
    $defs = Content::definitions();

    $defs['create-page']['execute'](['title' => 'a']);
    $defs['update-page']['execute'](['post_id' => '3', 'title' => 'b']);
    $defs['create-post']['execute'](['title' => 'c']);
    $defs['update-post']['execute'](['post_id' => '4', 'title' => 'd']);

    expect($calls)->toBe([
        ['page', 0, ['title' => 'a']],
        ['page', 3, ['post_id' => '3', 'title' => 'b']],
        ['post', 0, ['title' => 'c']],
        ['post', 4, ['post_id' => '4', 'title' => 'd']],
    ]);
});

it('lets a user sideload media only with the upload capability', function (): void {
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap) use (&$asked): bool {
        $asked[] = $cap;

        return false;
    });

    $out = Content::definitions()['media-from-url']['permission']();

    expect($out)->toBeFalse()->and($asked)->toBe(['upload_files']);
});

it('sideloads media from the url, or only says it would on a dry run', function (): void {
    $seen = [];
    Patchwork\redefine([Media::class, 'from_url'], static function (array $in) use (&$seen): array {
        $seen[] = $in;

        return ['attachment_id' => 5];
    });
    $execute = Content::definitions()['media-from-url']['execute'];

    $real = $execute(['url' => 'https://x.test/a.png', 'alt' => 'a']);
    $dry = $execute(['url' => 'https://x.test/a.png', 'dry_run' => true]);
    $not_dry = $execute(['url' => 'https://x.test/b.png', 'dry_run' => false]);

    expect($real)->toBe(['attachment_id' => 5])
        ->and($dry)->toBe(['dry_run' => true, 'would_download' => 'https://x.test/a.png'])
        ->and($not_dry)->toBe(['attachment_id' => 5])
        ->and($seen)->toBe([
            ['url' => 'https://x.test/a.png', 'alt' => 'a'],
            ['url' => 'https://x.test/b.png', 'dry_run' => false],
        ]);
});

it('lets a user change a status only for a named post they may edit', function (): void {
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $permission = Content::definitions()['set-status']['permission'];

    $named = $permission(['post_id' => '8']);
    $none = $permission(['post_id' => 0]);
    $absent = $permission([]);

    expect($named)->toBeTrue()->and($none)->toBeFalse()->and($absent)->toBeFalse()
        ->and($asked)->toBe([['edit_post', [8]]]);
});

it('lets a user trash only a named post they may delete', function (): void {
    $asked = [];
    Functions\when('current_user_can')->alias(static function (string $cap, mixed ...$args) use (&$asked): bool {
        $asked[] = [$cap, $args];

        return true;
    });
    $permission = Content::definitions()['trash-content']['permission'];

    $named = $permission(['post_id' => '8']);
    $none = $permission(['post_id' => 0]);
    $absent = $permission([]);

    expect($named)->toBeTrue()->and($none)->toBeFalse()->and($absent)->toBeFalse()
        ->and($asked)->toBe([['delete_post', [8]]]);
});

it('refuses to trash without confirm, before anything else', function (): void {
    $trashed = 0;
    Functions\when('wp_trash_post')->alias(static function () use (&$trashed): bool {
        $trashed++;

        return true;
    });
    $execute = Content::definitions()['trash-content']['execute'];

    $out = $execute(['post_id' => 3, 'dry_run' => true]);
    $falsy = $execute(['post_id' => 3, 'confirm' => false]);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($out->get_error_code())->toBe('uamswp_confirm')
        ->and($out->get_error_message())->toBe('confirm: true is required to trash content.')
        ->and($falsy->get_error_code())->toBe('uamswp_confirm')
        ->and($trashed)->toBe(0);
});

it('says what a dry-run trash would do and trashes nothing', function (): void {
    $trashed = 0;
    Functions\when('wp_trash_post')->alias(static function () use (&$trashed): bool {
        $trashed++;

        return true;
    });

    $out = Content::definitions()['trash-content']['execute'](['post_id' => '3', 'confirm' => true, 'dry_run' => true]);

    expect($out)->toBe(['dry_run' => true, 'would_trash' => 3])->and($trashed)->toBe(0);
});

it('trashes the post and reports it, or reports that it could not', function (): void {
    $asked = [];
    Functions\when('wp_trash_post')->alias(static function (int $id) use (&$asked): object|false {
        $asked[] = $id;

        return $id === 3 ? (object) ['ID' => 3] : false;
    });
    $execute = Content::definitions()['trash-content']['execute'];

    $done = $execute(['post_id' => '3', 'confirm' => true]);
    $failed = $execute(['post_id' => 4, 'confirm' => true, 'dry_run' => false]);

    expect($done)->toBe(['post_id' => 3, 'status' => 'trash'])
        ->and($failed)->toBeInstanceOf(WP_Error::class)
        ->and($failed->get_error_code())->toBe('uamswp_trash_failed')
        ->and($failed->get_error_message())->toBe('Could not trash the post.')
        ->and($asked)->toBe([3, 4]);
});

/**
 * Runs Content::write() and returns the result with what the stubs recorded.
 *
 * @param  array<mixed>  $in
 * @param  array<mixed>  $extra
 * @param  array<mixed>|WP_Error  $result
 * @return array{result: mixed, args: array<mixed>|null, meta: list<array<mixed>>, formats: list<array<mixed>>}
 */
function content_write(string $type, int $post_id, array $in, array $extra = [], array|WP_Error $result = ['post_id' => 5]): array
{
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => $s === '' ? '' : 'S('.$s.')');
    Functions\when('sanitize_title')->alias(static fn (string $s): string => $s === '' ? '' : 'T('.$s.')');
    Functions\when('sanitize_textarea_field')->alias(static fn (string $s): string => $s === '' ? '' : 'A('.$s.')');
    Functions\when('esc_url_raw')->alias(static fn (string $s): string => 'U('.$s.')');
    $recorded = ['args' => null, 'meta' => [], 'formats' => []];
    Functions\when('update_post_meta')->alias(static function (int $id, string $key, mixed $value) use (&$recorded): bool {
        $recorded['meta'][] = [$id, $key, $value];

        return true;
    });
    Functions\when('set_post_format')->alias(static function (int $id, string $format) use (&$recorded): bool {
        $recorded['formats'][] = [$id, $format];

        return true;
    });
    Patchwork\redefine([Clinical_Types::class, 'rejected_fields'], static fn (string $t): array => ['rejected_'.$t]);
    Patchwork\redefine([Acf_Writer::class, 'write'], function (array $args) use (&$recorded, $result) {
        $recorded['args'] = $args;
        ($args['after_save'])(5);

        return $result;
    });

    $out = Content::write($type, $post_id, $in, $extra);

    return ['result' => $out] + $recorded;
}

it('refuses an update of a post that does not exist or is another type', function (): void {
    Functions\when('get_post')->alias(static fn (int $id): ?object => $id === 9 ? (object) ['post_type' => 'post'] : null);

    $missing = Content::write('page', 8, []);
    $other = Content::write('page', 9, []);

    expect($missing)->toBeInstanceOf(WP_Error::class)
        ->and($missing->get_error_code())->toBe('uamswp_no_post')
        ->and($missing->get_error_message())->toBe('No page with ID 8.')
        ->and($other->get_error_message())->toBe('No page with ID 9.');
});

it('refuses to change a page on the legacy Modules template', function (): void {
    $existing = (object) ['post_type' => 'page', 'post_content' => ''];
    Functions\when('get_post')->justReturn($existing);
    Functions\when('get_page_template_slug')->justReturn('templates/modules.php');

    $out = Content::write('page', 8, []);

    expect($out->get_error_code())->toBe('uamswp_modules_page')
        ->and($out->get_error_message())->toBe('This page uses the legacy Modules template and is read-only through MCP. Rebuild it on the default template first (see list-modules-pages).');
});

it('creates with no existing post and writes the plain fields it was given, sanitized, as a draft', function (): void {
    $r = content_write('page', 0, ['title' => 'T', 'slug' => 'a b', 'excerpt' => 'E', 'menu_order' => '3']);

    expect($r['args']['post'])->toBe([
        'post_title' => 'S(T)',
        'post_name' => 'T(a b)',
        'post_excerpt' => 'A(E)',
        'menu_order' => 3,
        'post_status' => 'draft',
    ])
        ->and($r['args']['post_type'])->toBe('page')
        ->and($r['args']['post_id'])->toBe(0)
        ->and($r['args']['fields'])->toBe([])
        ->and($r['args']['reject'])->toBe(['rejected_page'])
        ->and($r['args']['dry_run'])->toBeFalse()
        ->and($r['result'])->toBe(['post_id' => 5]);
});

it('reads a non-text title and excerpt as empty and a numeric slug as text', function (): void {
    $r = content_write('page', 0, ['title' => ['x'], 'slug' => 12, 'excerpt' => ['y'], 'menu_order' => 0]);

    expect($r['args']['post'])->toBe([
        'post_title' => '',
        'post_name' => 'T(12)',
        'post_excerpt' => '',
        'menu_order' => 0,
        'post_status' => 'draft',
    ]);
});

it('keeps the extra post fields and does not force a draft when a status is already set', function (): void {
    $r = content_write('post', 0, ['title' => 'T'], ['post_status' => 'pending', 'post_author' => 4]);

    expect($r['args']['post'])->toBe(['post_status' => 'pending', 'post_author' => 4, 'post_title' => 'S(T)']);
});

it('does not set a status when updating', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'post', 'post_content' => '']);
    Functions\when('get_page_template_slug')->justReturn('');

    $r = content_write('post', 7, ['title' => 'T']);

    expect($r['args']['post'])->toBe(['post_title' => 'S(T)'])->and($r['args']['post_id'])->toBe(7);
});

it('looks a new post up by its client token and replays the match', function (): void {
    $query = null;
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => 'S('.$s.')');
    Functions\when('get_posts')->alias(static function (array $q) use (&$query): array {
        $query = $q;

        return [41];
    });
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): array => ['post_id' => $id]);

    $out = Content::write('page', 0, ['client_token' => ' tok ']);

    expect($out)->toBe(['post_id' => 41, 'idempotent_replay' => true])
        ->and($query)->toBe([
            'post_type' => 'page',
            'post_status' => 'any',
            'meta_key' => '_uamswp_mcp_client_token',
            'meta_value' => 'S( tok )',
            'fields' => 'ids',
            'posts_per_page' => 1,
        ]);
});

it('writes when the client token matches nothing, and stores the token on the saved post', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = content_write('page', 0, ['client_token' => 'tok']);

    expect($r['args'])->not->toBeNull()
        ->and($r['meta'])->toBe([[5, '_uamswp_mcp_client_token', 'S(tok)']]);
});

it('does not look a token up for an update, or when none was sent, and stores none', function (): void {
    $asked = 0;
    Functions\when('get_posts')->alias(static function () use (&$asked): array {
        $asked++;

        return [41];
    });
    Functions\when('get_post')->justReturn((object) ['post_type' => 'page', 'post_content' => '']);
    Functions\when('get_page_template_slug')->justReturn('');

    $update = content_write('page', 8, ['client_token' => 'tok']);
    $none = content_write('page', 0, ['client_token' => '']);

    expect($asked)->toBe(0)->and($update['args'])->not->toBeNull()
        ->and($none['meta'])->toBe([]);
});

it('reads a non-text client token as empty and stores nothing', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = content_write('page', 0, ['client_token' => ['x']]);

    expect($r['meta'])->toBe([]);
});

it('resolves a parent among the type, and returns the resolver error for one that does not resolve', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (array $types, mixed $ref) use (&$asked): int {
        $asked[] = [$types, $ref];

        return 77;
    });

    $r = content_write('page', 0, ['parent' => 'Home']);

    expect($r['args']['post']['post_parent'])->toBe(77)->and($asked)->toBe([[['page'], 'Home']]);

    $error = new WP_Error('uamswp_no_post', 'No post.');
    Patchwork\redefine([Reference_Resolver::class, 'post'], function () use ($error): WP_Error {
        return $error;
    });

    expect(Content::write('page', 0, ['parent' => 'Gone']))->toBe($error);
});

it('does not resolve an empty parent', function (): void {
    $asked = 0;
    Patchwork\redefine([Reference_Resolver::class, 'post'], function () use (&$asked): int {
        $asked++;

        return 1;
    });

    $r = content_write('page', 0, ['parent' => '']);

    expect($asked)->toBe(0)->and($r['args']['post'])->not->toHaveKey('post_parent');
});

it('resolves a parent given as zero', function (): void {
    Patchwork\redefine([Reference_Resolver::class, 'post'], function (): int {
        return 0;
    });

    $r = content_write('page', 0, ['parent' => 0]);

    expect($r['args']['post']['post_parent'])->toBe(0);
});

/**
 * A theme whose page templates are $templates.
 *
 * @param  array<string, string>  $templates
 */
function content_theme(array $templates): void
{
    $theme = new class($templates)
    {
        /** @param array<string, string> $templates */
        public function __construct(private array $templates) {}

        /** @return array<string, string> */
        public function get_page_templates(mixed $post, string $type): array
        {
            return $type === 'page' && $post === null ? $this->templates : [];
        }
    };
    Functions\when('wp_get_theme')->justReturn($theme);
}

it('refuses the Modules template for new content', function (): void {
    $out = Content::write('page', 0, ['template' => 'templates/modules.php']);

    expect($out->get_error_code())->toBe('uamswp_modules_page')
        ->and($out->get_error_message())->toBe('The Modules template is not supported for new content.');
});

it('refuses a template the theme does not offer, naming those it does', function (): void {
    content_theme(['templates/marketing.php' => 'Marketing', 'templates/wide.php' => 'Wide']);

    $out = Content::write('page', 0, ['template' => 'templates/zzz.php']);

    expect($out->get_error_code())->toBe('uamswp_bad_template')
        ->and($out->get_error_message())->toBe('Unknown template. Available: default, templates/marketing.php, templates/wide.php');
});

it('accepts the default template and any template the theme offers', function (): void {
    content_theme(['templates/marketing.php' => 'Marketing']);

    $default = content_write('page', 0, ['template' => 'default']);
    $marketing = content_write('page', 0, ['template' => 'templates/marketing.php']);

    expect($default['args']['post']['page_template'])->toBe('default')
        ->and($marketing['args']['post']['page_template'])->toBe('templates/marketing.php');
});

it('ignores a template on a post', function (): void {
    $r = content_write('post', 0, ['template' => 'templates/modules.php']);

    expect($r['args']['post'])->not->toHaveKey('page_template');
});

it('sets the featured image from the resolved attachment, keeping any meta input already set', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function (mixed $ref) use (&$asked): int {
        $asked[] = $ref;

        return 31;
    });

    $r = content_write('page', 0, ['featured_image' => 'photo.jpg'], ['meta_input' => ['k' => 'v']]);

    expect($r['args']['post']['meta_input'])->toBe(['k' => 'v', '_thumbnail_id' => 31])
        ->and($asked)->toBe(['photo.jpg']);
});

it('returns the resolver error for a featured image that does not resolve, and skips an empty one', function (): void {
    $error = new WP_Error('uamswp_no_attachment', 'No attachment.');
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function () use ($error): WP_Error {
        return $error;
    });

    expect(Content::write('page', 0, ['featured_image' => 'gone']))->toBe($error);

    $asked = 0;
    Patchwork\redefine([Reference_Resolver::class, 'attachment'], function () use (&$asked): int {
        $asked++;

        return 1;
    });
    $r = content_write('page', 0, ['featured_image' => '']);

    expect($asked)->toBe(0)->and($r['args']['post'])->not->toHaveKey('meta_input');
});

/**
 * Stubs Block_Compiler::compile() and records what it was asked.
 *
 * @param  array<mixed>  $calls
 */
function content_compiler(array &$calls, string|WP_Error $returns = '<!-- blocks -->'): void
{
    Patchwork\redefine([Block_Compiler::class, 'compile'], function (array $sections, ?int $post_id, string $type, ?string $template) use (&$calls, $returns) {
        $calls[] = [$sections, $post_id, $type, $template];

        return $returns;
    });
    Patchwork\redefine([Content_Reader::class, 'content_summary'], static fn (string $content, bool $full): array => ['summary_of' => $content, 'full' => $full]);
}

it('compiles the sections for a new page on the template it was given', function (): void {
    $calls = [];
    content_compiler($calls);
    content_theme(['templates/marketing.php' => 'M']);

    $r = content_write('page', 0, ['template' => 'templates/marketing.php', 'sections' => [['type' => 'prose']]]);

    expect($calls)->toBe([[[['type' => 'prose']], null, 'page', 'templates/marketing.php']])
        ->and($r['args']['post']['post_content'])->toBe('<!-- blocks -->')
        ->and($r['result'])->toBe(['post_id' => 5, 'content' => ['summary_of' => '<!-- blocks -->', 'full' => false]]);
});

it('compiles for a new page on the default template when none was given, and for a post with no template', function (): void {
    $calls = [];
    content_compiler($calls);

    content_write('page', 0, ['sections' => [['type' => 'prose']]]);
    content_write('post', 0, ['sections' => []]);

    expect($calls)->toBe([
        [[['type' => 'prose']], null, 'page', 'default'],
        [[], null, 'post', null],
    ]);
});

it('compiles an update on the existing page template', function (): void {
    $calls = [];
    content_compiler($calls);
    Functions\when('get_post')->justReturn((object) ['post_type' => 'page', 'post_content' => 'old']);
    Functions\when('get_page_template_slug')->justReturn('templates/marketing.php');

    $r = content_write('page', 12, ['sections' => [['type' => 'prose']]]);

    expect($calls)->toBe([[[['type' => 'prose']], 12, 'page', 'templates/marketing.php']])
        ->and($r['args']['post']['post_content'])->toBe('<!-- blocks -->');
});

it('replaces the content by default and appends to the trimmed existing content on request', function (): void {
    $calls = [];
    content_compiler($calls);
    Functions\when('get_post')->justReturn((object) ['post_type' => 'post', 'post_content' => "old content \n"]);
    Functions\when('get_page_template_slug')->justReturn('');

    $replace = content_write('post', 12, ['sections' => []]);
    $explicit = content_write('post', 12, ['sections' => [], 'content_mode' => 'replace']);
    $append = content_write('post', 12, ['sections' => [], 'content_mode' => 'append']);

    expect($replace['args']['post']['post_content'])->toBe('<!-- blocks -->')
        ->and($explicit['args']['post']['post_content'])->toBe('<!-- blocks -->')
        ->and($append['args']['post']['post_content'])->toBe("old content\n\n<!-- blocks -->");
});

it('does not append on a create', function (): void {
    $calls = [];
    content_compiler($calls);

    $r = content_write('post', 0, ['sections' => [], 'content_mode' => 'append']);

    expect($r['args']['post']['post_content'])->toBe('<!-- blocks -->');
});

it('returns a compile error without writing', function (): void {
    $error = new WP_Error('uamswp_block', 'Bad block.');
    $calls = [];
    content_compiler($calls, $error);

    $r = content_write('page', 0, ['sections' => [['type' => 'x']]]);

    expect($r['result'])->toBe($error)->and($r['args'])->toBeNull();
});

it('sends no content when no sections were given', function (): void {
    $r = content_write('page', 0, ['title' => 'T']);

    expect($r['args']['post'])->not->toHaveKey('post_content')->and($r['result'])->toBe(['post_id' => 5]);
});

it('adds the compiled blocks, not a summary, to a dry run', function (): void {
    $calls = [];
    content_compiler($calls);

    $r = content_write('page', 0, ['sections' => [], 'dry_run' => true]);

    expect($r['result'])->toBe(['post_id' => 5, 'compiled_blocks' => '<!-- blocks -->'])
        ->and($r['args']['dry_run'])->toBeTrue();
});

it('adds no content summary to a dry run or a write of no sections', function (): void {
    $calls = [];
    content_compiler($calls);

    $dry = content_write('page', 0, ['dry_run' => true]);
    $plain = content_write('page', 0, []);

    expect($dry['result'])->toBe(['post_id' => 5])->and($plain['result'])->toBe(['post_id' => 5]);
});

it('returns the writer error without adding anything', function (): void {
    $error = new WP_Error('uamswp_invalid', 'Bad.');
    $calls = [];
    content_compiler($calls);

    $r = content_write('page', 0, ['sections' => []], [], $error);

    expect($r['result'])->toBe($error);
});

it('passes the fields, and an empty list when there are none', function (): void {
    $with = content_write('page', 0, ['fields' => ['page_hero' => 'x']]);
    $without = content_write('page', 0, []);

    expect($with['args']['fields'])->toBe(['page_hero' => 'x'])->and($without['args']['fields'])->toBe([]);
});

it('resolves each category among the category terms and sets them on a post', function (): void {
    $asked = [];
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $taxonomy, mixed $ref) use (&$asked): int {
        $asked[] = [$taxonomy, $ref];

        return count($asked) * 10;
    });

    $r = content_write('post', 0, ['categories' => ['News', 4]]);

    expect($r['args']['post']['post_category'])->toBe([10, 20])
        ->and($asked)->toBe([['category', 'News'], ['category', 4]]);
});

it('returns the resolver error for a category that does not resolve', function (): void {
    $error = new WP_Error('uamswp_no_term', 'No term.');
    Patchwork\redefine([Reference_Resolver::class, 'term'], function () use ($error): WP_Error {
        return $error;
    });

    expect(Content::write('post', 0, ['categories' => ['Gone']]))->toBe($error);
});

it('ignores categories, tags and an external link on a page', function (): void {
    $r = content_write('page', 0, ['categories' => ['x'], 'tags' => ['y'], 'external_link' => 'https://x.test']);

    expect($r['args']['post'])->toBe(['post_status' => 'draft'])
        ->and($r['formats'])->toBe([])
        ->and($r['meta'])->toBe([]);
});

it('sanitizes each tag as text', function (): void {
    $r = content_write('post', 0, ['tags' => ['one', 2, ['x']]]);

    expect($r['args']['post']['tags_input'])->toBe(['S(one)', 'S(2)', '']);
});

it('makes a post with an external link a link post after saving', function (): void {
    $r = content_write('post', 0, ['external_link' => 'https://x.test/a']);

    expect($r['formats'])->toBe([[5, 'link']])
        ->and($r['meta'])->toBe([[5, 'post_custom_link', 'U(https://x.test/a)']]);
});

it('sets no link format for an empty external link', function (): void {
    $r = content_write('post', 0, ['external_link' => '']);

    expect($r['formats'])->toBe([])->and($r['meta'])->toBe([]);
});

it('stores the client token before it sets the link format', function (): void {
    Functions\when('get_posts')->justReturn([]);

    $r = content_write('post', 0, ['client_token' => 'tok', 'external_link' => 'https://x.test']);

    expect($r['meta'])->toBe([
        [5, '_uamswp_mcp_client_token', 'S(tok)'],
        [5, 'post_custom_link', 'U(https://x.test)'],
    ])->and($r['formats'])->toBe([[5, 'link']]);
});

/**
 * Runs set_status() on a post with the given status, stubbing the status objects and the update.
 *
 * @param  array<string, mixed>  $in
 * @param  array<string, object>  $statuses  post status objects that exist
 * @return array{result: mixed, updated: list<array<mixed>>}
 */
function content_status(array $in, ?object $type = null, array $statuses = [], bool $can_publish = true, mixed $updated = 8): array
{
    $record = ['updated' => []];
    Functions\when('get_post')->alias(static fn (int $id): ?object => $id === 8 ? (object) ['post_type' => 'page', 'post_status' => 'draft'] : null);
    Functions\when('get_post_type_object')->justReturn($type);
    Functions\when('get_post_status_object')->alias(static fn (string $s): ?object => $statuses[$s] ?? null);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'publish_pages' && $can_publish);
    Functions\when('wp_update_post')->alias(static function (array $args, bool $wp_error) use (&$record, $updated): mixed {
        $record['updated'][] = [$args, $wp_error];

        return $updated;
    });
    Functions\when('get_post_status')->justReturn('publish');
    Functions\when('get_permalink')->alias(static fn (int $id): string => 'https://x.test/?p='.$id);

    return ['result' => Content::set_status($in)] + $record;
}

/** A post type object with the capability and label set_status() reads. */
function content_type(): object
{
    return (object) ['cap' => (object) ['publish_posts' => 'publish_pages'], 'labels' => (object) ['name' => 'Pages']];
}

it('refuses a status change for a post that does not exist', function (): void {
    $r = content_status(['post_id' => 77, 'status' => 'draft']);

    expect($r['result']->get_error_code())->toBe('uamswp_no_post')
        ->and($r['result']->get_error_message())->toBe('No post 77.');
});

it('moves a post to a status that needs no publish right, and reports the result', function (): void {
    $r = content_status(['post_id' => '8', 'status' => 'draft'], content_type());

    expect($r['result'])->toBe(['post_id' => 8, 'status' => 'publish', 'permalink' => 'https://x.test/?p=8'])
        ->and($r['updated'])->toBe([[['ID' => 8, 'post_status' => 'draft'], true]]);
});

it('keeps pending as pending where the status exists, and maps it to pending-review where Edit Flow replaced it', function (): void {
    $core = content_status(['post_id' => 8, 'status' => 'pending'], content_type(), ['pending' => (object) []]);
    $both = content_status(['post_id' => 8, 'status' => 'pending'], content_type(), ['pending' => (object) [], 'pending-review' => (object) []]);
    $flow = content_status(['post_id' => 8, 'status' => 'pending'], content_type(), ['pending-review' => (object) []]);
    $neither = content_status(['post_id' => 8, 'status' => 'pending'], content_type(), []);
    $draft = content_status(['post_id' => 8, 'status' => 'draft'], content_type(), ['pending-review' => (object) []]);

    expect($core['updated'][0][0]['post_status'])->toBe('pending')
        ->and($both['updated'][0][0]['post_status'])->toBe('pending')
        ->and($flow['updated'][0][0]['post_status'])->toBe('pending-review')
        ->and($neither['updated'][0][0]['post_status'])->toBe('pending')
        ->and($draft['updated'][0][0]['post_status'])->toBe('draft');
});

it('refuses to publish or make private a post whose type is not registered', function (): void {
    $r = content_status(['post_id' => 8, 'status' => 'publish', 'confirm' => true], null);
    $private = content_status(['post_id' => 8, 'status' => 'private', 'confirm' => true], null);

    expect($r['result']->get_error_code())->toBe('uamswp_no_type')
        ->and($r['result']->get_error_message())->toBe('Post type page is not registered.')
        ->and($private['result']->get_error_code())->toBe('uamswp_no_type');
});

it('refuses a user without the publish capability, with the type name', function (): void {
    $r = content_status(['post_id' => 8, 'status' => 'publish', 'confirm' => true], content_type(), [], false);

    expect($r['result']->get_error_code())->toBe('uamswp_forbidden')
        ->and($r['result']->get_error_message())->toBe('You cannot publish Pages. Set status to pending for review instead.')
        ->and($r['result']->get_error_data())->toBe(['status' => 403])
        ->and($r['updated'])->toBe([]);
});

it('requires confirm to publish or make private', function (): void {
    $publish = content_status(['post_id' => 8, 'status' => 'publish'], content_type());
    $private = content_status(['post_id' => 8, 'status' => 'private', 'confirm' => false], content_type());

    expect($publish['result']->get_error_code())->toBe('uamswp_confirm')
        ->and($publish['result']->get_error_message())->toBe('Publishing requires confirm: true.')
        ->and($private['result']->get_error_code())->toBe('uamswp_confirm')
        ->and($publish['updated'])->toBe([]);
});

it('publishes and makes private with confirm', function (): void {
    $publish = content_status(['post_id' => 8, 'status' => 'publish', 'confirm' => true], content_type());
    $private = content_status(['post_id' => 8, 'status' => 'private', 'confirm' => true], content_type());

    expect($publish['updated'])->toBe([[['ID' => 8, 'post_status' => 'publish'], true]])
        ->and($private['updated'])->toBe([[['ID' => 8, 'post_status' => 'private'], true]]);
});

it('does not ask for confirm, or a registered type, to move to a status that is not public', function (): void {
    $r = content_status(['post_id' => 8, 'status' => 'pending'], null);

    expect($r['result']['post_id'])->toBe(8)->and($r['updated'])->toHaveCount(1);
});

it('reports a dry-run status change without updating', function (): void {
    $r = content_status(['post_id' => 8, 'status' => 'pending', 'dry_run' => true], content_type());

    expect($r['result'])->toBe(['dry_run' => true, 'post_id' => 8, 'from' => 'draft', 'to' => 'pending'])
        ->and($r['updated'])->toBe([]);
});

it('reports the mapped status in a dry run, and refuses before it', function (): void {
    $mapped = content_status(['post_id' => 8, 'status' => 'pending', 'dry_run' => true], content_type(), ['pending-review' => (object) []]);
    $refused = content_status(['post_id' => 8, 'status' => 'publish', 'dry_run' => true, 'confirm' => true], content_type(), [], false);

    expect($mapped['result']['to'])->toBe('pending-review')
        ->and($refused['result'])->toBeInstanceOf(WP_Error::class);
});

it('returns the error wp_update_post gives', function (): void {
    $error = new WP_Error('db', 'Failed.');

    $r = content_status(['post_id' => 8, 'status' => 'draft'], content_type(), [], true, $error);

    expect($r['result'])->toBe($error);
});

it('replays a match whose stored post cannot be read as the error it is, with the replay flag', function (): void {
    Functions\when('sanitize_text_field')->alias(static fn (string $s): string => 'S('.$s.')');
    Functions\when('get_posts')->justReturn([41]);
    Patchwork\redefine([Content_Reader::class, 'read'], static fn (int $id): WP_Error => new WP_Error('uamswp_no_post', 'Gone.'));

    $out = Content::write('page', 0, ['client_token' => 'tok']);

    expect($out['idempotent_replay'])->toBeTrue();
});

it('takes a single section, category, tag or field as a list of one', function (): void {
    $calls = [];
    content_compiler($calls);
    Patchwork\redefine([Reference_Resolver::class, 'term'], function (string $taxonomy, mixed $ref): int {
        return 10;
    });

    $r = content_write('post', 0, ['sections' => 'prose', 'categories' => 'News', 'tags' => 'one', 'fields' => 'x']);

    expect($calls[0][0])->toBe(['prose'])
        ->and($r['args']['post']['post_category'])->toBe([10])
        ->and($r['args']['post']['tags_input'])->toBe(['S(one)'])
        ->and($r['args']['fields'])->toBe(['x']);
});
