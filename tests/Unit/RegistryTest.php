<?php

/**
 * Registry: the categories, the active-category rules, the permission wrapper and the execute wrapper
 * every ability is registered with.
 *
 * Every collaborator is stubbed, so each test pins what Registry itself decides: which categories are
 * live, which refusal a user is shown, and what the wrapper does around a tool (rate limit, hold for
 * review, journal, error text). The Integration suite runs the same wrapper against a real site; this
 * file reaches the branches that need a refusal or a failure no real site produces on demand.
 *
 * @see includes/abilities/class-registry.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Clinical;
use UAMSWP\MCP\Abilities\Content;
use UAMSWP\MCP\Abilities\Discovery;
use UAMSWP\MCP\Abilities\Kb;
use UAMSWP\MCP\Abilities\People;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Rate_Limiter;
use UAMSWP\MCP\Services\Review_Queue;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpAbilityStandIn.php';

/**
 * Installs a Plugin whose integration() answers from $integrations and whose settings come from
 * get_option(); the afterEach hook clears the singleton.
 *
 * @param  array<string, bool>  $integrations
 * @param  list<string>  $enabled
 */
function registry_with(array $integrations, array $enabled = []): void
{
    $plugin = new Plugin;
    // Not static: Patchwork binds the closure to the object an instance method was called on.
    Patchwork\redefine([Plugin::class, 'integration'], fn (string $name): bool => $integrations[$name] ?? false);
    $set = Closure::bind(static function (?Plugin $p): void {
        Plugin::$instance = $p;
    }, null, Plugin::class);
    $set($plugin);
    Functions\when('get_option')->justReturn(['enabled_categories' => $enabled]);
}

afterEach(function (): void {
    $unset = Closure::bind(static function (): void {
        Plugin::$instance = null;
    }, null, Plugin::class);
    $unset();
    $clear = Closure::bind(static function (): void {
        Registry::$definitions = [];
    }, null, Registry::class);
    $clear();
});

it('names the five categories with their labels and descriptions', function (): void {
    expect(Registry::categories())->toBe([
        'uamswp-discovery' => [
            'label' => 'UAMS Discovery',
            'description' => 'Read-only tools that describe a UAMS site, its content types, schemas, terms, and existing content.',
        ],
        'uamswp-content' => [
            'label' => 'UAMS Pages and Posts',
            'description' => 'Create and update pages and posts built with the UAMS 2020 theme blocks.',
        ],
        'uamswp-kb' => [
            'label' => 'UAMS Knowledge Base',
            'description' => 'MinervaKB articles, topics, and FAQs.',
        ],
        'uamswp-clinical' => [
            'label' => 'UAMS Health Clinical Content',
            'description' => 'Find-a-Doc providers, locations, areas of expertise, conditions, treatments, and clinical resources on uamshealth.com.',
        ],
        'uamswp-people' => [
            'label' => 'UAMS People',
            'description' => 'People Showcase staff entries.',
        ],
    ]);
});

it('registers each category with its arguments', function (): void {
    $seen = [];
    Functions\when('wp_register_ability_category')->alias(static function (string $slug, array $args) use (&$seen): void {
        $seen[$slug] = $args;
    });

    Registry::register_categories();

    expect($seen)->toBe(Registry::categories());
});

it('always activates discovery and content, and each optional category only with its integration', function (array $integrations, array $expected): void {
    registry_with($integrations);

    expect(Registry::active_categories())->toBe($expected);
})->with([
    'none' => [[], ['uamswp-discovery', 'uamswp-content']],
    'kb only' => [['kb' => true], ['uamswp-discovery', 'uamswp-content', 'uamswp-kb']],
    'clinical only' => [['clinical' => true], ['uamswp-discovery', 'uamswp-content', 'uamswp-clinical']],
    'people only' => [['people' => true], ['uamswp-discovery', 'uamswp-content', 'uamswp-people']],
    'all' => [
        ['kb' => true, 'clinical' => true, 'people' => true],
        ['uamswp-discovery', 'uamswp-content', 'uamswp-kb', 'uamswp-clinical', 'uamswp-people'],
    ],
]);

it('narrows the active categories to the ones the setting lists, in the active order, and ignores unknown names', function (): void {
    registry_with(['kb' => true, 'clinical' => true], ['uamswp-clinical', 'zz-unknown', 'uamswp-discovery']);

    expect(Registry::active_categories())->toBe(['uamswp-discovery', 'uamswp-clinical']);
});

it('does not offer a category the setting lists when its integration is missing', function (): void {
    registry_with([], ['uamswp-kb', 'uamswp-content']);

    expect(Registry::active_categories())->toBe(['uamswp-content']);
});

it('registers the tools of each active category only, continuing past an inactive one', function (): void {
    registry_with(['people' => true], ['uamswp-content', 'uamswp-people']);
    $registered = [];
    Functions\when('wp_register_ability')->alias(static function (string $name, array $args) use (&$registered): null {
        $registered[$name] = $args['category'];

        return null;
    });
    $def = static fn (string $label): array => ['label' => $label, 'description' => $label, 'execute' => static fn (): array => []];
    Patchwork\redefine([Discovery::class, 'definitions'], static fn (): array => ['d' => $def('d')]);
    Patchwork\redefine([Content::class, 'definitions'], static fn (): array => ['c' => $def('c')]);
    Patchwork\redefine([Kb::class, 'definitions'], static fn (): array => ['k' => $def('k')]);
    Patchwork\redefine([Clinical::class, 'definitions'], static fn (): array => ['cl' => $def('cl')]);
    Patchwork\redefine([People::class, 'definitions'], static fn (): array => ['p' => $def('p')]);

    Registry::register_abilities();

    expect($registered)->toBe(['uamswp/c' => 'uamswp-content', 'uamswp/p' => 'uamswp-people']);
});

it('registers the knowledge base and clinical tools when those categories are active', function (): void {
    registry_with(['kb' => true, 'clinical' => true, 'people' => true], ['uamswp-discovery', 'uamswp-content', 'uamswp-kb', 'uamswp-clinical', 'uamswp-people']);
    $registered = [];
    Functions\when('wp_register_ability')->alias(static function (string $name, array $args) use (&$registered): null {
        $registered[$name] = $args['category'];

        return null;
    });
    $def = static fn (string $label): array => ['label' => $label, 'description' => $label, 'execute' => static fn (): array => []];
    Patchwork\redefine([Discovery::class, 'definitions'], static fn (): array => ['d' => $def('d')]);
    Patchwork\redefine([Content::class, 'definitions'], static fn (): array => ['c' => $def('c')]);
    Patchwork\redefine([Kb::class, 'definitions'], static fn (): array => ['k' => $def('k')]);
    Patchwork\redefine([Clinical::class, 'definitions'], static fn (): array => ['cl' => $def('cl')]);
    Patchwork\redefine([People::class, 'definitions'], static fn (): array => ['p' => $def('p')]);

    Registry::register_abilities();

    expect($registered)->toBe(['uamswp/d' => 'uamswp-discovery', 'uamswp/c' => 'uamswp-content', 'uamswp/k' => 'uamswp-kb', 'uamswp/cl' => 'uamswp-clinical', 'uamswp/p' => 'uamswp-people']);
});

/**
 * Registers one ability through Registry and returns what wp_register_ability() was given.
 *
 * @param  array<string, mixed>  $def
 * @return array<string, mixed>
 */
function registry_register(array $def, bool $as_ability = true): array
{
    $given = [];
    Functions\when('wp_register_ability')->alias(static function (string $name, array $args) use (&$given, $as_ability): ?WP_Ability {
        $given = ['name' => $name] + $args;

        return $as_ability ? new WP_Ability : null;
    });
    registry_with([], ['uamswp-content']);
    Patchwork\redefine([Content::class, 'definitions'], static fn (): array => ['tool' => $def]);
    Registry::register_abilities();

    return $given;
}

it('builds a read-only ability with no dry_run property, required fields and idempotent annotations', function (): void {
    $given = registry_register([
        'label' => 'Look', 'description' => 'Looks.', 'execute' => static fn (): array => [],
        'readonly' => true, 'input' => ['q' => ['type' => 'string']], 'required' => ['q'],
        'output' => ['type' => 'array'],
    ]);

    expect($given['name'])->toBe('uamswp/tool')
        ->and($given['label'])->toBe('Look')
        ->and($given['description'])->toBe('Looks.')
        ->and($given['category'])->toBe('uamswp-content')
        ->and($given['input_schema'])->toBe([
            'type' => 'object',
            'properties' => ['q' => ['type' => 'string']],
            'additionalProperties' => false,
            'required' => ['q'],
        ])
        ->and($given['output_schema'])->toBe(['type' => 'array'])
        ->and($given['meta'])->toBe([
            'public' => true,
            'show_in_rest' => false,
            'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
        ]);
});

it('adds the dry_run property to a write ability and defaults the schemas and annotations', function (): void {
    $given = registry_register(['label' => 'Make', 'description' => 'Makes.', 'execute' => static fn (): array => []]);

    expect($given['input_schema'])->toBe([
        'type' => 'object',
        'properties' => [
            'dry_run' => [
                'type' => 'boolean',
                'description' => 'Validate and resolve references, return what would be written, write nothing.',
                'default' => false,
            ],
        ],
        'additionalProperties' => false,
    ])
        ->and($given['output_schema'])->toBe(['type' => 'object'])
        ->and($given['meta']['annotations'])->toBe(['readonly' => false, 'destructive' => false, 'idempotent' => false]);
});

it('carries the destructive and idempotent flags of a write ability', function (): void {
    $given = registry_register([
        'label' => 'Drop', 'description' => 'Drops.', 'execute' => static fn (): array => [],
        'destructive' => true, 'idempotent' => true,
    ]);

    expect($given['meta']['annotations'])->toBe(['readonly' => false, 'destructive' => true, 'idempotent' => true]);
});

it('remembers a registered ability by name, and forgets one WordPress refused', function (): void {
    registry_register(['label' => 'A', 'description' => 'a', 'execute' => static fn (): array => []]);

    expect(Registry::registered_names())->toBe(['uamswp/tool']);

    $clear = Closure::bind(static function (): void {
        Registry::$definitions = [];
    }, null, Registry::class);
    $clear();
    registry_register(['label' => 'A', 'description' => 'a', 'execute' => static fn (): array => []], false);

    expect(Registry::registered_names())->toBe([]);
});

it('gives the server policy refusal first', function (): void {
    Patchwork\redefine([Server::class, 'refusal'], static fn (): string => 'Log in first.');

    expect(Registry::refusal('uamswp/x', []))->toBe('Log in first.');
});

it('lets a user through when the ability has no check of its own and they can edit content', function (): void {
    Patchwork\redefine([Server::class, 'refusal'], static fn (): ?string => null);
    Patchwork\redefine([Plugin::class, 'can_edit_any_content'], static fn (): bool => true);

    expect(Registry::refusal('uamswp/unknown', []))->toBeNull();

    Patchwork\redefine([Plugin::class, 'can_edit_any_content'], static fn (): bool => false);
    Functions\when('get_post')->justReturn(null);

    expect(Registry::refusal('uamswp/unknown', []))->toBe('Your account does not have the permission this tool needs for this request.');
});

/**
 * Registers an ability whose own permission check is $permission, then asks Registry for its refusal.
 *
 * @param  array<mixed>  $input
 */
function registry_refusal_with(callable $permission, array $input): ?string
{
    registry_register(['label' => 'A', 'description' => 'a', 'execute' => static fn (): array => [], 'permission' => $permission]);
    Patchwork\redefine([Server::class, 'refusal'], static fn (): ?string => null);

    return Registry::refusal('uamswp/tool', $input);
}

it('runs the ability own check with the input, and passes when it says yes', function (): void {
    $seen = null;
    $out = registry_refusal_with(static function (array $input) use (&$seen): bool {
        $seen = $input;

        return true;
    }, ['post_id' => 9]);

    expect($out)->toBeNull()->and($seen)->toBe(['post_id' => 9]);
});

it('says nothing about a record the user may not read', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'page']);
    Functions\when('current_user_can')->justReturn(false);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 9]);

    expect($out)->toBe('Your account does not have the permission this tool needs for this request.');
});

it('says nothing about a record that does not exist, or when no record was named', function (): void {
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('get_post')->justReturn(null);

    expect(registry_refusal_with(static fn (): bool => false, ['post_id' => 9]))
        ->toBe('Your account does not have the permission this tool needs for this request.');

    $asked = [];
    Functions\when('get_post')->alias(static function (int $id) use (&$asked) {
        $asked[] = $id;

        return (object) ['post_type' => 'page'];
    });

    expect(registry_refusal_with(static fn (): bool => false, ['post_id' => 0]))
        ->toBe('Your account does not have the permission this tool needs for this request.')
        ->and(registry_refusal_with(static fn (): bool => false, ['post_id' => -3]))
        ->toBe('Your account does not have the permission this tool needs for this request.')
        ->and($asked)->toBe([]);
});

it('looks up the record when the id is 1, and not when no id was sent', function (): void {
    $asked = [];
    Functions\when('get_post')->alias(static function (int $id) use (&$asked) {
        $asked[] = $id;

        return (object) ['post_type' => 'page'];
    });
    Functions\when('current_user_can')->justReturn(false);

    registry_refusal_with(static fn (): bool => false, ['post_id' => 1]);
    registry_refusal_with(static fn (): bool => false, []);

    expect($asked)->toBe([1]);
});

it('treats any truthy answer from the ability own check as a yes', function (): void {
    expect(registry_refusal_with(static fn (): int => 1, []))->toBeNull()
        ->and(registry_refusal_with(static fn (): string => 'yes', []))->toBeNull();
});

it('reads a numeric string post id as the integer it is', function (): void {
    $asked = [];
    Functions\when('get_post')->alias(static function (int $id) use (&$asked) {
        $asked[] = $id;

        return (object) ['post_type' => 'page'];
    });
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('get_post_type_object')->justReturn(null);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => '12']);

    expect($asked)->toBe([12])->and($out)->toBe('Your account may not change this page (#12).');
});

it('names the record type and number when the user may read it but not change it', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'provider']);
    Functions\when('current_user_can')->alias(static fn (string $cap, int $id = 0): bool => $cap === 'read_post' && $id === 12);
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Provider', 'name' => 'Providers'],
        'cap' => (object) ['edit_posts' => 'edit_providers', 'edit_others_posts' => 'edit_others_providers'],
    ]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this provider (#12).');
});

it('tells an editor limited to their own records what they may change', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'provider']);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => in_array($cap, ['read_post', 'edit_providers'], true));
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Provider', 'name' => 'Providers'],
        'cap' => (object) ['edit_posts' => 'edit_providers', 'edit_others_posts' => 'edit_others_providers'],
    ]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this provider (#12). It can change only providers it is the author of.');
});

it('adds the editor groups clause when the post type is in one of the editor groups', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'provider']);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => in_array($cap, ['read_post', 'edit_providers'], true));
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Provider', 'name' => 'Providers'],
        'cap' => (object) ['edit_posts' => 'edit_providers', 'edit_others_posts' => 'edit_others_providers'],
    ]);
    Functions\when('uamswp_fad_editor_group_post_types')->justReturn(['provider' => true]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this provider (#12). It can change only providers it is the author of, or that are in one of its editor groups.');
});

it('does not add the editor groups clause for another post type', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'location']);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => in_array($cap, ['read_post', 'edit_locations'], true));
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Location', 'name' => 'Locations'],
        'cap' => (object) ['edit_posts' => 'edit_locations', 'edit_others_posts' => 'edit_others_locations'],
    ]);
    Functions\when('uamswp_fad_editor_group_post_types')->justReturn(['provider' => true]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this location (#12). It can change only locations it is the author of.');
});

it('falls back to the post type slug when the type is not registered', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'zz_gone']);
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('get_post_type_object')->justReturn(null);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this zz_gone (#12).');
});

it('does not limit an editor who may edit other people records', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'page']);
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Page', 'name' => 'Pages'],
        'cap' => (object) ['edit_posts' => 'edit_pages', 'edit_others_posts' => 'edit_others_pages'],
    ]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this page (#12).');
});

it('does not limit a user who cannot edit the type at all', function (): void {
    Functions\when('get_post')->justReturn((object) ['post_type' => 'page']);
    Functions\when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'read_post');
    Functions\when('get_post_type_object')->justReturn((object) [
        'labels' => (object) ['singular_name' => 'Page', 'name' => 'Pages'],
        'cap' => (object) ['edit_posts' => 'edit_pages', 'edit_others_posts' => 'edit_others_pages'],
    ]);

    $out = registry_refusal_with(static fn (): bool => false, ['post_id' => 12]);

    expect($out)->toBe('Your account may not change this page (#12).');
});

/**
 * The permission callback registered for the ability, with Registry::refusal() reduced to $reason.
 *
 * @param  array<string, mixed>  $def
 */
function registry_permission(?string $reason, bool $serving, array $def = []): Closure
{
    $given = registry_register($def + ['label' => 'A', 'description' => 'a', 'execute' => static fn (): array => []]);
    Patchwork\redefine([Registry::class, 'refusal'], static fn (): ?string => $reason);
    Patchwork\redefine([Server::class, 'serving'], static fn (): bool => $serving);

    return $given['permission_callback'];
}

it('refuses a logged-out caller without asking anything else', function (): void {
    Functions\when('is_user_logged_in')->justReturn(false);
    $asked = false;
    Patchwork\redefine([Audit_Log::class, 'refused'], static function () use (&$asked): void {
        $asked = true;
    });

    $permission = registry_permission(null, true);

    expect($permission(['x' => 1]))->toBeFalse()->and($asked)->toBeFalse();
});

it('allows a logged-in caller the registry does not refuse', function (): void {
    Functions\when('is_user_logged_in')->justReturn(true);

    expect(registry_permission(null, true)([]))->toBeTrue();
});

it('hands the reason to a transport that serves it, and records the refusal', function (): void {
    Functions\when('is_user_logged_in')->justReturn(true);
    $logged = [];
    Patchwork\redefine([Audit_Log::class, 'refused'], static function (string $name, array $input, WP_Error $why) use (&$logged): void {
        $logged[] = [$name, $input, $why->get_error_code(), $why->get_error_message(), $why->get_error_data()];
    });

    $out = registry_permission('Not for you.', true)(['post_id' => 4]);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($out->get_error_code())->toBe('uamswp_denied')
        ->and($out->get_error_message())->toBe('Not for you.')
        ->and($out->get_error_data())->toBe(['status' => 403])
        ->and($logged)->toBe([['uamswp/tool', ['post_id' => 4], 'uamswp_denied', 'Not for you.', ['status' => 403]]]);
});

it('gives a plain false to a caller that is not the transport, and still records the refusal', function (): void {
    Functions\when('is_user_logged_in')->justReturn(true);
    $logged = 0;
    Patchwork\redefine([Audit_Log::class, 'refused'], static function () use (&$logged): void {
        $logged++;
    });

    expect(registry_permission('Not for you.', false)([]))->toBeFalse()->and($logged)->toBe(1);
});

it('treats a non-array permission input as no input', function (): void {
    Functions\when('is_user_logged_in')->justReturn(true);
    $given = registry_register(['label' => 'A', 'description' => 'a', 'execute' => static fn (): array => []]);
    $seen = 'unset';
    Patchwork\redefine([Registry::class, 'refusal'], static function (string $name, array $input) use (&$seen): ?string {
        $seen = $input;

        return null;
    });

    $given['permission_callback']('text');

    expect($seen)->toBe([]);
});

/**
 * The execute callback registered for the ability.
 *
 * @param  array<string, mixed>  $def
 */
function registry_execute(array $def): Closure
{
    return registry_register($def + ['label' => 'A', 'description' => 'a'])['execute_callback'];
}

/** Audit_Log::record() calls, appended to $log. */
function registry_audit(array &$log): void
{
    Patchwork\redefine([Audit_Log::class, 'record'], static function (string $name, array $input, mixed $result, float $seconds) use (&$log): void {
        $log[] = [$name, $input, $result, $seconds];
    });
}

it('returns the rate limit error and records it with no time spent, without running the tool', function (): void {
    $limit = new WP_Error('uamswp_rate_limited', 'Slow down.');
    $limited = [];
    Patchwork\redefine([Rate_Limiter::class, 'check'], static function (string $name, bool $write) use ($limit, &$limited) {
        $limited[] = [$name, $write];

        return $limit;
    });
    $log = [];
    registry_audit($log);
    $ran = false;

    $out = registry_execute(['execute' => static function () use (&$ran): array {
        $ran = true;

        return [];
    }])(['a' => 1]);

    expect($out)->toBe($limit)
        ->and($ran)->toBeFalse()
        ->and($limited)->toBe([['uamswp/tool', true]])
        ->and($log)->toBe([['uamswp/tool', ['a' => 1], $limit, 0.0]]);
});

it('tells the limiter a read-only tool is not a write', function (): void {
    $limited = [];
    Patchwork\redefine([Rate_Limiter::class, 'check'], static function (string $name, bool $write) use (&$limited): true {
        $limited[] = $write;

        return true;
    });
    $log = [];
    registry_audit($log);

    registry_execute(['readonly' => true, 'execute' => static fn (): array => ['ok' => true]])([]);

    expect($limited)->toBe([false]);
});

it('runs a read-only tool as asked, records the call with its elapsed time, and returns its result', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    $log = [];
    registry_audit($log);
    $inputs = [];

    $out = registry_execute(['readonly' => true, 'execute' => static function (array $input) use (&$inputs): array {
        $inputs[] = $input;

        return ['ok' => true];
    }])(['q' => 'x']);

    expect($out)->toBe(['ok' => true])
        ->and($inputs)->toBe([['q' => 'x']])
        ->and($log)->toHaveCount(1)
        ->and($log[0][0])->toBe('uamswp/tool')
        ->and($log[0][1])->toBe(['q' => 'x'])
        ->and($log[0][2])->toBe(['ok' => true])
        ->and($log[0][3])->toBeGreaterThan(0.0)
        ->and($log[0][3])->toBeLessThan(5.0);
});

it('treats a non-array execute input as no input', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    $log = [];
    registry_audit($log);
    $inputs = [];

    registry_execute(['readonly' => true, 'execute' => static function (array $input) use (&$inputs): array {
        $inputs[] = $input;

        return [];
    }])('text');

    expect($inputs)->toBe([[]])->and($log[0][1])->toBe([]);
});

it('runs a dry-run write as asked, with no journal and no hold', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static fn (): array => []);
    $started = 0;
    Patchwork\redefine([Change_Journal::class, 'start'], static function () use (&$started): void {
        $started++;
    });
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static fn (array $input): array => ['saw' => $input]])(['dry_run' => true, 'a' => 1]);

    expect($out)->toBe(['saw' => ['dry_run' => true, 'a' => 1]])->and($started)->toBe(0);
});

it('holds a write to live content for review, running the tool only as a dry run', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    $asked = [];
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static function (string $name, array $input) use (&$asked): array {
        $asked[] = [$name, $input];

        return [7, 8];
    });
    $held = [];
    Patchwork\redefine([Review_Queue::class, 'hold'], static function (string $name, array $input, array $targets, mixed $preview) use (&$held): array {
        $held[] = [$name, $input, $targets, $preview];

        return ['held' => true];
    });
    $log = [];
    registry_audit($log);
    $ran = [];

    $out = registry_execute(['execute' => static function (array $input) use (&$ran): array {
        $ran[] = $input;

        return ['preview' => true];
    }])(['post_id' => 7]);

    expect($out)->toBe(['held' => true])
        ->and($asked)->toBe([['uamswp/tool', ['post_id' => 7]]])
        ->and($ran)->toBe([['post_id' => 7, 'dry_run' => true]])
        ->and($held)->toBe([['uamswp/tool', ['post_id' => 7], [7, 8], ['preview' => true]]])
        ->and($log[0][2])->toBe(['held' => true]);
});

it('does not hold a write when the dry run fails, and returns the failure', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static fn (): array => [7]);
    $held = 0;
    Patchwork\redefine([Review_Queue::class, 'hold'], static function () use (&$held): array {
        $held++;

        return [];
    });
    $log = [];
    registry_audit($log);
    $error = new WP_Error('uamswp_bad', 'No.');

    $out = registry_execute(['execute' => static fn (): WP_Error => $error])([]);

    expect($out)->toBe($error)->and($held)->toBe(0);
});

it('never asks the review queue about a read-only tool', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    $asked = 0;
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static function () use (&$asked): array {
        $asked++;

        return [7];
    });
    $log = [];
    registry_audit($log);

    $out = registry_execute(['readonly' => true, 'execute' => static fn (): array => ['read' => true]])([]);

    expect($out)->toBe(['read' => true])->and($asked)->toBe(0);
});

/**
 * Stubs the write path: no live targets, a journal finishing as $journal, and a recorded change id.
 *
 * @param  array<string, mixed>  $journal
 * @return array<int, array<mixed>> the record_applied() calls, by reference
 */
function registry_write_path(array $journal, int $change_id, array &$recorded, array &$order): void
{
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static fn (): array => []);
    Patchwork\redefine([Change_Journal::class, 'start'], static function () use (&$order): void {
        $order[] = 'start';
    });
    Patchwork\redefine([Change_Journal::class, 'finish'], static function () use ($journal, &$order): array {
        $order[] = 'finish';

        return $journal;
    });
    Patchwork\redefine([Review_Queue::class, 'record_applied'], static function (string $name, array $input, array $j) use ($change_id, &$recorded, &$order): int {
        $order[] = 'record';
        $recorded[] = [$name, $input, $j];

        return $change_id;
    });
}

it('journals an applied write and puts the change id on an array result', function (): void {
    $recorded = [];
    $order = [];
    $journal = ['before' => [3 => ['title' => 'x']], 'created' => []];
    registry_write_path($journal, 41, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static function () use (&$order): array {
        $order[] = 'run';

        return ['post_id' => 3];
    }])(['post_id' => 3]);

    expect($out)->toBe(['post_id' => 3, 'change_id' => 41])
        ->and($order)->toBe(['start', 'run', 'finish', 'record'])
        ->and($recorded)->toBe([['uamswp/tool', ['post_id' => 3], $journal]])
        ->and($log[0][2])->toBe(['post_id' => 3, 'change_id' => 41]);
});

it('counts a created post as written too', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [], 'created' => [9]], 5, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static fn (): array => ['post_id' => 9]])([]);

    expect($out)->toBe(['post_id' => 9, 'change_id' => 5]);
});

it('records nothing when the write touched nothing', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [], 'created' => []], 99, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static fn (): array => ['post_id' => 9]])([]);

    expect($out)->toBe(['post_id' => 9])->and($recorded)->toBe([])->and($order)->toBe(['start', 'finish']);
});

it('leaves the change id off a result that is neither an array nor an error', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [1 => []], 'created' => []], 5, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static fn (): string => 'text'])([]);

    expect($out)->toBe('text');
});

it('appends the change id to an error a write returned after saving part of the change', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [1 => []], 'created' => []], 12, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static fn (): WP_Error => new WP_Error('uamswp_bad', 'Step two failed.', ['field' => 'x'])])([]);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($out->get_error_code())->toBe('uamswp_bad')
        ->and($out->get_error_message())->toBe('Step two failed. The part already saved is change #12 in Tools > AI Changes, where it can be undone; check the post before trying again.')
        ->and($out->get_error_data())->toBe(['field' => 'x']);
});

it('returns a write error unchanged when nothing was saved', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [], 'created' => []], 0, $recorded, $order);
    $log = [];
    registry_audit($log);
    $error = new WP_Error('uamswp_bad', 'Nothing saved.');

    $out = registry_execute(['execute' => static fn (): WP_Error => $error])([]);

    expect($out)->toBe($error);
});

it('says part was saved when a write throws after saving, and records what was saved', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [1 => []], 'created' => []], 12, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static function (): never {
        throw new RuntimeException('zz boom');
    }])([]);

    expect($out)->toBeInstanceOf(WP_Error::class)
        ->and($out->get_error_code())->toBe('uamswp_exception')
        ->and($out->get_error_message())->toMatch('/^Saved, but a later step failed: zz boom \(RegistryTest\.php:\d+\)\. The part already saved is change #12 in Tools > AI Changes, where it can be undone; check the post before trying again\.$/')
        ->and($recorded)->toHaveCount(1)
        ->and($order)->toBe(['start', 'finish', 'record']);
});

it('reports a write that throws before saving as an unexpected error and records nothing', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [], 'created' => []], 12, $recorded, $order);
    $log = [];
    registry_audit($log);

    $out = registry_execute(['execute' => static function (): never {
        throw new RuntimeException('zz early');
    }])([]);

    expect($out->get_error_code())->toBe('uamswp_exception')
        ->and($out->get_error_message())->toMatch('/^Unexpected error: zz early \(RegistryTest\.php:\d+\)\.$/')
        ->and($recorded)->toBe([]);
});

it('catches a throw from a read-only tool and a dry run', function (): void {
    Patchwork\redefine([Rate_Limiter::class, 'check'], static fn (): true => true);
    Patchwork\redefine([Review_Queue::class, 'live_targets'], static fn (): array => []);
    $log = [];
    registry_audit($log);
    $boom = static function (): never {
        throw new LogicException('zz read');
    };

    $read = registry_execute(['readonly' => true, 'execute' => $boom])([]);
    $dry = registry_execute(['execute' => $boom])(['dry_run' => true]);

    expect($read->get_error_message())->toMatch('/^Unexpected error: zz read \(RegistryTest\.php:\d+\)\.$/')
        ->and($dry->get_error_message())->toMatch('/^Unexpected error: zz read \(RegistryTest\.php:\d+\)\.$/')
        ->and($log)->toHaveCount(2);
});

it('treats a falsy dry_run as a real write', function (): void {
    $recorded = [];
    $order = [];
    registry_write_path(['before' => [], 'created' => []], 0, $recorded, $order);
    $log = [];
    registry_audit($log);

    registry_execute(['execute' => static fn (): array => []])(['dry_run' => false]);

    expect($order)->toBe(['start', 'finish']);
});
