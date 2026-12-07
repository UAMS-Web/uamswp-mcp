<?php

/**
 * Cli\Command: `wp uamswp-mcp <subcommand>`, including the command-line form
 * of the Phase 0 gate (diff-provider, which runs compare-provider in a fresh
 * process).
 *
 * WP_CLI is a recording stand-in (tests/Support/WpCliStandIn.php); Registry,
 * Provider_Gate and Audit_Log are replaced with Patchwork.
 *
 * Mutation (#116): every mutant of the class is killed by this file or annotated at its line. Run as
 * `pest tests/Unit/CliCommandTest.php --mutate --path=includes/cli/class-command.php --no-cache`
 * (name the test file; see SettingsTest). The (string) casts on wp_json_encode() are pinned by tests
 * where it returns false, and the (array) casts on notes and diffs by a compare process that prints
 * each as a single value. The exit status after an ability error is annotated: it cannot be read
 * from inside the process that exits, and the stand-in's error() throws first even when told not
 * to exit.
 *
 * @see includes/cli/class-command.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Abilities\Registry;
use UAMSWP\MCP\Cli\Command;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Provider_Gate;

require_once dirname(__DIR__).'/Support/WpCliStandIn.php';
require_once dirname(__DIR__).'/Support/WpErrorStandIn.php';
require_once dirname(__DIR__).'/Support/WpAbilityStandIn.php';

beforeEach(function (): void {
    WP_CLI::reset();
    Functions\when('get_current_user_id')->justReturn(0);
    $GLOBALS['cli_test_became'] = [];
    Functions\when('wp_set_current_user')->alias(static function ($id): void {
        $GLOBALS['cli_test_became'][] = $id;
    });
});

/**
 * Run a subcommand; returns [error message or null, the error's exit flag].
 *
 * @return array{0: ?string, 1: ?bool}
 */
function cli_test_run(callable $call): array
{
    try {
        $call();

        return [null, null];
    } catch (WpCliStandInError $e) {
        return [$e->getMessage(), $e->exit];
    }
}

/** @return list<array<int, mixed>> the recorded calls of one kind */
function cli_test_calls(string $kind): array
{
    return array_values(array_filter(WP_CLI::$calls, static fn (array $c): bool => $c[0] === $kind));
}

/** A user lookup that knows user 7, login "ann". */
function cli_test_users(): void
{
    Functions\when('get_userdata')->alias(static fn ($id) => $id === 7 ? (object) ['ID' => 7] : false);
    Functions\when('get_user_by')->alias(static fn ($field, $value) => $field === 'login' && $value === 'ann' ? (object) ['ID' => 7] : false);
}

describe('abilities', function (): void {
    it('lists every registered ability with its category and label', function (): void {
        Patchwork\redefine([Registry::class, 'registered_names'], static fn (): array => ['uamswp/describe-site', 'uamswp/gone']);
        Functions\expect('wp_get_abilities')->once();
        Functions\when('wp_get_ability')->alias(static fn ($name) => $name === 'uamswp/describe-site'
            ? new class extends WP_Ability
            {
                public function get_category(): string
                {
                    return 'uamswp-discovery';
                }

                public function get_label(): string
                {
                    return 'Describe site';
                }
            }
            : null);

        (new Command)->abilities();

        expect(WP_CLI::$calls)->toBe([['format_items', 'table', [
            ['ability' => 'uamswp/describe-site', 'category' => 'uamswp-discovery', 'label' => 'Describe site'],
            ['ability' => 'uamswp/gone', 'category' => '', 'label' => ''],
        ], ['ability', 'category', 'label']]]);
    });
});

describe('run', function (): void {
    beforeEach(function (): void {
        cli_test_users();
        // wp_get_ability() finds nothing until wp_get_abilities() has loaded the registry.
        $GLOBALS['cli_test_loaded'] = false;
        Functions\when('wp_get_abilities')->alias(static function (): array {
            $GLOBALS['cli_test_loaded'] = true;

            return [];
        });
    });

    /** An ability that records its input and returns $result. */
    function cli_test_ability(mixed $result): object
    {
        return new class($result) extends WP_Ability
        {
            /** @var list<mixed> */
            public array $inputs = [];

            public function __construct(private mixed $result) {}

            public function execute(mixed $input): mixed
            {
                $this->inputs[] = $input;

                return $this->result;
            }
        };
    }

    it('runs the ability as the user and prints the result as JSON', function (string $user): void {
        $ability = cli_test_ability(['post_id' => 5, 'url' => 'https://example.test/a/b']);
        Functions\when('wp_get_ability')->alias(static fn ($name) => $GLOBALS['cli_test_loaded'] && $name === 'uamswp/create-page' ? $ability : null);

        [$error] = cli_test_run(fn () => (new Command)->run(['create-page'], ['user' => $user, 'input' => '{"title":"T","dry_run":true}']));

        expect($error)->toBeNull()
            ->and($GLOBALS['cli_test_became'])->toBe([7])
            ->and($ability->inputs)->toBe([['title' => 'T', 'dry_run' => true]])
            ->and(WP_CLI::$calls)->toBe([['line', "{\n    \"post_id\": 5,\n    \"url\": \"https://example.test/a/b\"\n}"]]);
    })->with(['by ID' => '7', 'by login' => 'ann']);

    it('runs with no input as an empty object', function (): void {
        $ability = cli_test_ability([]);
        Functions\when('wp_get_ability')->justReturn($ability);

        cli_test_run(fn () => (new Command)->run(['describe-site'], ['user' => '7']));

        expect($ability->inputs)->toBe([[]]);
    });

    it('refuses an unknown ability or user, or input that is not a JSON object', function (array $args, array $assoc, string $message): void {
        Functions\when('wp_get_ability')->alias(static fn ($name) => $name === 'uamswp/describe-site' ? cli_test_ability([]) : null);

        [$error, $exit] = cli_test_run(fn () => (new Command)->run($args, $assoc));

        expect($error)->toBe($message)->and($exit)->toBeTrue();
    })->with([
        'unknown ability' => [['nope'], ['user' => '7'], 'Unknown ability uamswp/nope'],
        'unknown user ID' => [['describe-site'], ['user' => '8'], 'Unknown user 8'],
        'unknown login' => [['describe-site'], ['user' => 'bob'], 'Unknown user bob'],
        'not JSON' => [['describe-site'], ['user' => '7', 'input' => 'title=T'], 'Input must be a JSON object.'],
        'a JSON string' => [['describe-site'], ['user' => '7', 'input' => '"T"'], 'Input must be a JSON object.'],
        'no user' => [['describe-site'], [], '--user is required.'],
    ]);

    it('uses the user WP-CLI already set from its global --user flag', function (): void {
        Functions\when('get_current_user_id')->justReturn(7);
        $ability = cli_test_ability(['ok' => true]);
        Functions\when('wp_get_ability')->justReturn($ability);

        [$error] = cli_test_run(fn () => (new Command)->run(['describe-site'], []));

        expect($error)->toBeNull()
            ->and($ability->inputs)->toBe([[]])
            ->and($GLOBALS['cli_test_became'])->toBe([]);
    });

    it('prints an ability error as JSON without stopping WP-CLI itself', function (): void {
        Functions\when('wp_get_ability')->justReturn(cli_test_ability(new WP_Error('uamswp_bad', 'Bad input.', ['field' => 'title'])));

        [$error, $exit] = cli_test_run(fn () => (new Command)->run(['create-page'], ['user' => '7']));

        expect($error)->toBe("{\n    \"code\": \"uamswp_bad\",\n    \"message\": \"Bad input.\",\n    \"data\": {\n        \"field\": \"title\"\n    }\n}")
            ->and($exit)->toBeFalse();
    });
    it('prints an empty line when the result cannot be encoded as JSON', function (): void {
        Functions\when('wp_get_ability')->justReturn(cli_test_ability(['ok' => true]));
        Functions\when('wp_json_encode')->justReturn(false);

        (new Command)->run(['create-page'], ['user' => '7']);

        expect(cli_test_calls('line'))->toBe([['line', '']]);
    });

    it('reports an empty error when an ability error cannot be encoded as JSON', function (): void {
        Functions\when('wp_get_ability')->justReturn(cli_test_ability(new WP_Error('uamswp_bad', 'Bad input.')));
        Functions\when('wp_json_encode')->justReturn(false);

        [$error, $exit] = cli_test_run(fn () => (new Command)->run(['create-page'], ['user' => '7']));

        expect($error)->toBe('')
            ->and($exit)->toBeFalse();
    });

    it('adds the reason to a refusal, which WordPress replaces with its own message on this path', function (): void {
        Functions\when('wp_get_ability')->justReturn(cli_test_ability(new WP_Error('ability_invalid_permissions', 'Ability "uamswp/update-page" does not have necessary permission.')));
        $asked = [];
        Patchwork\redefine([Registry::class, 'refusal'], static function (string $name, array $input) use (&$asked): ?string {
            $asked[] = [$name, $input];

            return 'Your account may not change this page (#5).';
        });

        [$error] = cli_test_run(fn () => (new Command)->run(['update-page'], ['user' => '7', 'input' => '{"post_id":5}']));

        expect(json_decode((string) $error, true))->toBe([
            'code' => 'ability_invalid_permissions',
            'message' => 'Ability "uamswp/update-page" does not have necessary permission.',
            'data' => '', // The WP_Error stand-in's empty data.
            'reason' => 'Your account may not change this page (#5).',
        ])->and($asked)->toBe([['uamswp/update-page', ['post_id' => 5]]]);
    });

    it('asks for a reason with no input as an empty object', function (): void {
        Functions\when('wp_get_ability')->justReturn(cli_test_ability(new WP_Error('ability_invalid_permissions', 'No.')));
        $asked = [];
        Patchwork\redefine([Registry::class, 'refusal'], static function (string $name, array $input) use (&$asked): ?string {
            $asked[] = $input;

            return 'Not on the list.';
        });

        cli_test_run(fn () => (new Command)->run(['describe-site'], ['user' => '7']));

        expect($asked)->toBe([[]]);
    });
});

describe('diff-provider', function (): void {
    beforeEach(function (): void {
        cli_test_users();
        Functions\when('get_post_type')->alias(static fn ($id) => in_array($id, [41, 90], true) ? 'provider' : 'page');
        Functions\when('get_post')->alias(static fn ($id) => (object) ['post_title' => 'Smith, Ann']);
        $this->removed = [];
        Patchwork\redefine([Provider_Gate::class, 'build_input'], fn (int $ref): array => ['input' => ['a' => 1, 'b' => 2], 'skipped' => ['field x (deprecated)']]);
        Patchwork\redefine([Provider_Gate::class, 'write_twin'], fn (int $ref, array $input) => 90);
        $removed = &$this->removed;
        Patchwork\redefine([Provider_Gate::class, 'remove_twin'], static function (int $twin) use (&$removed): array {
            $removed[] = $twin;

            return ['lists' => 2, 'rows' => 1];
        });
    });

    function cli_test_compare(int $code, mixed $stdout, string $stderr = ''): void
    {
        WP_CLI::$run = (object) ['return_code' => $code, 'stdout' => is_string($stdout) ? $stdout : json_encode($stdout), 'stderr' => $stderr];
    }

    it('logs a note that is an integer as a string', function (): void {
        cli_test_compare(0, ['diffs' => [], 'notes' => [5]]);
        WP_CLI::$runner = (object) ['config' => ['url' => 'https://example.test/sub/', 'path' => '/srv/wp']];

        cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect(array_column(cli_test_calls('log'), 1))->toContain('5')
            ->and(array_column(cli_test_calls('log'), 1))->not->toContain(5);
    });

    it('fails with three user-level warnings and an exit of 0 when the compare process returns no object', function (): void {
        WP_CLI::$run = null;

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });

        try {
            [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));
        } finally {
            restore_error_handler();
        }

        expect($error)->toBe('compare-provider failed (exit 0): ')
            ->and(array_column($warnings, 0))->toBe([E_USER_WARNING, E_USER_WARNING, E_USER_WARNING])
            ->and(array_column($warnings, 1)[0])->toBe('Attempt to read property "stdout" on null');
    });

    it('refuses a runner config that is an ArrayAccess object, which it once read as an array', function (): void {
        cli_test_compare(0, ['diffs' => []]);
        WP_CLI::$runner = (object) ['config' => new ArrayObject(['url' => 'https://example.test/sub/'])];

        expect(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']))
            ->toThrow(Error::class, 'Cannot use object of type ArrayObject as array');
    });

    it('writes a twin, compares it in a fresh process, deletes it, and passes', function (): void {
        cli_test_compare(0, ['diffs' => [], 'notes' => ['Compared 2 fields.']]);
        WP_CLI::$runner = (object) ['config' => ['url' => 'https://example.test/sub/', 'path' => '/srv/wp']];

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBeNull()
            ->and($GLOBALS['cli_test_became'])->toBe([7])
            ->and(WP_CLI::$commands)->toBe([['uamswp-mcp compare-provider --reference=41 --twin=90 --url=https://example.test/sub/ --path=/srv/wp', ['launch' => true, 'return' => 'all', 'exit_error' => false]]])
            ->and($this->removed)->toBe([90])
            ->and(WP_CLI::$calls)->toBe([
                ['log', 'Skipped field x (deprecated).'],
                ['log', 'Writing twin of #41 (Smith, Ann) with 2 fields …'],
                ['log', 'Twin is #90'],
                ['log', 'Compared 2 fields.'],
                ['log', 'Twin deleted, and taken out of 2 list(s) and 1 table row(s) (use --keep to retain it).'],
                ['success', 'No differences. Phase 0 gate PASSED.'],
            ]);
    });

    it('passes no --url or --path the runner does not have', function (): void {
        cli_test_compare(0, ['diffs' => []]);

        cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect(WP_CLI::$commands[0][0])->toBe('uamswp-mcp compare-provider --reference=41 --twin=90');
    });

    it('lists differences and fails', function (): void {
        $diffs = [['what' => 'physician_npi', 'reference' => '123', 'twin' => '']];
        cli_test_compare(0, ['diffs' => $diffs]);

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBe('1 difference(s). Phase 0 gate FAILED.')
            ->and(cli_test_calls('format_items'))->toBe([['format_items', 'table', $diffs, ['what', 'reference', 'twin']]])
            ->and($this->removed)->toBe([90]);
    });

    it('keeps the twin when asked', function (): void {
        cli_test_compare(0, ['diffs' => []]);

        cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41', 'keep' => true]));

        expect($this->removed)->toBe([])
            ->and(array_column(cli_test_calls('log'), 1))->not->toContain('Twin deleted, and taken out of 2 list(s) and 1 table row(s) (use --keep to retain it).');
    });

    it('reports a twin that could not be removed', function (): void {
        cli_test_compare(0, ['diffs' => []]);
        Patchwork\redefine([Provider_Gate::class, 'remove_twin'], static fn (int $twin) => new WP_Error('x', 'The twin could not be deleted.'));

        cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect(array_column(cli_test_calls('log'), 1))->toContain('The twin could not be deleted.');
    });

    it('cleans up and fails when the compare process fails', function (int $code, mixed $stdout, bool $keep, array $removed): void {
        cli_test_compare($code, $stdout, "  Error: boom\n");

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41', 'keep' => $keep]));

        expect($error)->toBe('compare-provider failed (exit '.$code.'): Error: boom')
            ->and($this->removed)->toBe($removed);
    })->with([
        'non-zero exit' => [1, ['diffs' => []], false, [90]],
        'not JSON' => [0, 'Warning: something', false, [90]],
        'kept' => [255, '', true, []],
    ]);

    it('needs a user', function (): void {
        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['reference' => '41']));

        expect($error)->toBe('--user is required.');
    });

    /*
     * Every post but 0 is a provider here, so a missing --reference can only
     * be refused by reading as 0, never by landing on some other post.
     */
    it('refuses a missing reference rather than reading it as some post', function (): void {
        Functions\when('get_post_type')->alias(static fn ($id) => $id === 0 ? false : 'provider');

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7']));

        expect($error)->toBe('--reference must be a provider ID.');
    });

    it('refuses a reference that is not a provider, before writing anything', function (array $assoc): void {
        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], $assoc + ['user' => '7']));

        expect($error)->toBe('--reference must be a provider ID.')
            ->and(cli_test_calls('log'))->toBe([]);
    })->with(['missing' => [[]], 'a page' => [['reference' => '60']]]);

    it('stops when the writer cannot save the twin', function (): void {
        Patchwork\redefine([Provider_Gate::class, 'write_twin'], fn (int $ref, array $input) => new WP_Error('uamswp_invalid', 'Invalid.', ['errors' => [['field' => 'x']]]));

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBe("{\n    \"errors\": [\n        {\n            \"field\": \"x\"\n        }\n    ]\n}")
            ->and(WP_CLI::$commands)->toBe([]);
    });

    it('reports an empty error when the writer error data cannot be encoded as JSON', function (): void {
        Patchwork\redefine([Provider_Gate::class, 'write_twin'], fn (int $ref, array $input) => new WP_Error('uamswp_invalid', 'Invalid.', ['errors' => [['field' => 'x']]]));
        Functions\when('wp_json_encode')->justReturn(false);

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBe('');
    });

    it('names no title when the reference has gone since the check', function (): void {
        Functions\when('get_post')->justReturn(null);
        cli_test_compare(0, ['diffs' => [], 'notes' => []]);
        WP_CLI::$runner = (object) ['config' => []];

        cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect(array_column(cli_test_calls('log'), 1))->toContain('Writing twin of #41 () with 2 fields …');
    });

    it('reads notes and differences printed as single values as one entry each', function (): void {
        cli_test_compare(0, ['diffs' => 'physician_npi', 'notes' => 'Compared 2 fields.']);
        WP_CLI::$runner = (object) ['config' => []];

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBe('1 difference(s). Phase 0 gate FAILED.')
            ->and(array_column(cli_test_calls('log'), 1))->toContain('Compared 2 fields.')
            ->and(cli_test_calls('format_items'))->toBe([['format_items', 'table', ['physician_npi'], ['what', 'reference', 'twin']]]);
    });

    it('says why when the writer error carries no data', function (): void {
        Patchwork\redefine([Provider_Gate::class, 'write_twin'], fn (int $ref, array $input) => new WP_Error('uamswp_no_post', 'No provider 41.'));

        [$error] = cli_test_run(fn () => (new Command)->diff_provider([], ['user' => '7', 'reference' => '41']));

        expect($error)->toBe('No provider 41.');
    });
});

describe('compare-provider, audit and install', function (): void {
    it('prints the comparison as JSON', function (): void {
        Functions\when('get_post_type')->alias(static fn ($id) => in_array($id, [41, 90], true) ? 'provider' : 'page');
        Patchwork\redefine([Provider_Gate::class, 'compare'], fn (int $ref, int $twin): array => ['diffs' => [], 'notes' => ["{$ref}/{$twin}"]]);

        (new Command)->compare_provider([], ['reference' => '41', 'twin' => '90']);

        expect(WP_CLI::$calls)->toBe([['line', '{"diffs":[],"notes":["41\/90"]}']]);
    });

    it('prints an empty line when the comparison cannot be encoded as JSON', function (): void {
        Functions\when('get_post_type')->alias(static fn ($id) => in_array($id, [41, 90], true) ? 'provider' : 'page');
        Patchwork\redefine([Provider_Gate::class, 'compare'], fn (int $ref, int $twin): array => ['diffs' => [], 'notes' => []]);
        Functions\when('wp_json_encode')->justReturn(false);

        (new Command)->compare_provider([], ['reference' => '41', 'twin' => '90']);

        expect(WP_CLI::$calls)->toBe([['line', '']]);
    });

    it('refuses a missing ID rather than reading it as some post', function (array $assoc): void {
        Functions\when('get_post_type')->alias(static fn ($id) => $id === 0 ? false : 'provider');

        [$error] = cli_test_run(fn () => (new Command)->compare_provider([], $assoc));

        expect($error)->toBe('--reference and --twin must be provider IDs.');
    })->with(['no twin' => [['reference' => '41']], 'no reference' => [['twin' => '90']]]);

    it('refuses IDs that are not providers', function (array $assoc): void {
        Functions\when('get_post_type')->alias(static fn ($id) => $id === 41 ? 'provider' : 'page');

        [$error] = cli_test_run(fn () => (new Command)->compare_provider([], $assoc));

        expect($error)->toBe('--reference and --twin must be provider IDs.');
    })->with([
        'bad twin' => [['reference' => '41', 'twin' => '60']],
        'bad reference' => [['reference' => '60', 'twin' => '41']],
        'missing' => [[]],
    ]);

    it('shows recent audit rows', function (array $assoc, int $limit): void {
        $asked = null;
        Patchwork\redefine([Audit_Log::class, 'recent'], static function (int $n = 100, int $user = 0) use (&$asked): array {
            $asked = $n;

            return [['id' => '1']];
        });

        (new Command)->audit([], $assoc);

        expect($asked)->toBe($limit)
            ->and(WP_CLI::$calls)->toBe([['format_items', 'table', [['id' => '1']], ['id', 'created_at', 'user_id', 'ability', 'post_id', 'outcome', 'duration_ms', 'message']]]);
    })->with(['default' => [[], 50], 'limit' => [['limit' => '5'], 5]]);

    it('installs the audit table', function (): void {
        $installed = false;
        Patchwork\redefine([Audit_Log::class, 'install'], static function () use (&$installed): void {
            $installed = true;
        });

        (new Command)->install();

        expect($installed)->toBeTrue()
            ->and(WP_CLI::$calls)->toBe([['success', 'Audit table ready.']]);
    });
});
