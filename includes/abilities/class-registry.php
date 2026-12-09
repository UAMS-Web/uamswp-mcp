<?php

declare(strict_types=1);
/**
 * Ability registry: categories, common wrapper, and per-integration registration.
 */

namespace UAMSWP\MCP\Abilities;

use UAMSWP\MCP\Mcp\Server;
use UAMSWP\MCP\Plugin;
use UAMSWP\MCP\Services\Audit_Log;
use UAMSWP\MCP\Services\Change_Journal;
use UAMSWP\MCP\Services\Rate_Limiter;
use UAMSWP\MCP\Services\Review_Queue;
use UAMSWP\MCP\Services\Value;
use WP_Error;

defined('ABSPATH') || exit;

/**
 * One ability as a category class defines it.
 *
 * @phpstan-type AbilityDefinition array{label: string, description: string, execute: callable, permission?: callable, input?: array<string, mixed>, required?: list<string>, output?: array<string, mixed>, readonly?: bool, destructive?: bool, idempotent?: bool}
 */
final class Registry
{
    const NS = 'uamswp';

    /**
     * @var array<string,AbilityDefinition> name => definition, filled during register_abilities().
     */
    private static array $definitions = [];

    /**
     * @return array<string, array{label: string, description: string}>
     */
    public static function categories(): array
    {
        return [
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
        ];
    }

    public static function register_categories(): void
    {
        foreach (self::categories() as $slug => $args) {
            wp_register_ability_category($slug, $args);
        }
    }

    /**
     * Which categories are live on this install: the integration must be active and
     * the category must not be disabled in settings.
     *
     * @return array<mixed>
     */
    public static function active_categories(): array
    {
        $plugin = Plugin::instance();
        $settings = Plugin::settings();
        $enabled = $settings['enabled_categories'];
        $active = ['uamswp-discovery', 'uamswp-content'];
        if ($plugin->integration('kb')) {
            $active[] = 'uamswp-kb';
        }

        if ($plugin->integration('clinical')) {
            $active[] = 'uamswp-clinical';
        }

        if ($plugin->integration('people')) {
            $active[] = 'uamswp-people';
        }

        if (! empty($enabled)) {
            return array_values(array_intersect($active, Value::strings(Value::expect_array($enabled))));
        }

        return $active;
    }

    public static function register_abilities(): void
    {
        $active = self::active_categories();
        $sets = [
            'uamswp-discovery' => Discovery::class,
            'uamswp-content' => Content::class,
            'uamswp-kb' => Kb::class,
            'uamswp-clinical' => Clinical::class,
            'uamswp-people' => People::class,
        ];
        foreach ($sets as $category => $class) {
            if (! in_array($category, $active, true)) {
                continue;
            }

            foreach ($class::definitions() as $short_name => $def) {
                self::register($short_name, $category, $def);
            }
        }
    }

    /**
     * Why the current user may not run ability $name with $input, in words for them, or null when
     * they may (#71). The plugin's user policy (allowlist, else administrators) applies on every
     * path that runs an ability, not only the MCP transport; then the ability's own check.
     *
     * @param  array<mixed>  $input
     */
    public static function refusal(string $name, array $input): ?string
    {
        $policy = Server::refusal();
        if ($policy !== null) {
            return $policy;
        }

        $cb = self::$definitions[$name]['permission'] ?? null;
        $ok = $cb ? call_user_func($cb, $input) : Plugin::can_edit_any_content();

        return $ok ? null : self::record_refusal($input);
    }

    /**
     * The reason an ability's own check refused: about the record named by post_id when the user
     * may read it, and nothing about a record they may not (it might not even exist for them).
     *
     * @param  array<mixed>  $input
     */
    private static function record_refusal(array $input): string
    {
        // Any default at or below zero reads as no record, so replacing 0 with -1 changes nothing.
        // @pest-mutate-ignore: DecrementInteger
        $id = Value::int($input['post_id'] ?? 0);
        $post = $id > 0 ? get_post($id) : null;
        if (! $post || ! current_user_can('read_post', $id)) {
            return 'Your account does not have the permission this tool needs for this request.';
        }

        $type = get_post_type_object($post->post_type);
        $one = $type ? strtolower(Value::str($type->labels->singular_name)) : $post->post_type;
        $reason = 'Your account may not change this '.$one.' (#'.$id.').';
        // An editor limited to their own records (Find-a-Doc's doc_editor) is told what they may change.
        if ($type && current_user_can(Value::str($type->cap->edit_posts)) && ! current_user_can(Value::str($type->cap->edit_others_posts))) {
            $many = strtolower(Value::str($type->labels->name));
            $groups = function_exists('uamswp_fad_editor_group_post_types') && isset(Value::lookup(uamswp_fad_editor_group_post_types())[$post->post_type]);
            $reason .= ' It can change only '.$many.' it is the author of'.($groups ? ', or that are in one of its editor groups.' : '.');
        }

        return $reason;
    }

    /**
     * Full ability names registered on this request, for the MCP server tool list.
     *
     * @return list<string>
     */
    public static function registered_names(): array
    {
        return array_keys(self::$definitions);
    }

    /**
     * Register one ability with the shared wrapper.
     *
     * $def keys: label, description, input (JSON schema object properties), required (array),
     * output (JSON schema), permission (callable), execute (callable), readonly (bool),
     * destructive (bool), idempotent (bool), write (bool, counts against the write limit).
     *
     * @param  AbilityDefinition  $def
     */
    private static function register(string $short_name, string $category, array $def): void
    {
        $name = self::NS.'/'.$short_name;
        $readonly = ! empty($def['readonly']);
        $is_write = ! $readonly;

        $input_schema = [
            'type' => 'object',
            'properties' => $def['input'] ?? [],
            'additionalProperties' => false,
        ];
        if (! empty($def['required'])) {
            $input_schema['required'] = $def['required'];
        }

        if ($is_write) {
            $input_schema['properties']['dry_run'] = [
                'type' => 'boolean',
                'description' => 'Validate and resolve references, return what would be written, write nothing.',
                'default' => false,
            ];
        }

        $execute = $def['execute'];

        $args = [
            'label' => $def['label'],
            'description' => $def['description'],
            'category' => $category,
            'input_schema' => $input_schema,
            'output_schema' => $def['output'] ?? ['type' => 'object'],
            'permission_callback' => static function ($input = []) use ($name): bool|WP_Error {
                $input = is_array($input) ? $input : [];
                if (! is_user_logged_in()) {
                    return false;
                }

                $reason = self::refusal($name, $input);
                if ($reason === null) {
                    return true;
                }

                $error = new WP_Error('uamswp_denied', $reason, ['status' => 403]);
                Audit_Log::refused($name, $input, $error);

                // The MCP Adapter passes the reason to the client. WordPress' own execute() path
                // (WP-CLI, an approval) replaces any reason with its own message and flags it with
                // _doing_it_wrong, so it gets a plain false there; the audit row has the reason.
                return Server::serving() ? $error : false;
            },
            'execute_callback' => static function ($input = []) use ($name, $execute, $is_write) {
                $input = is_array($input) ? $input : [];
                $limit = Rate_Limiter::check($name, $is_write);
                if (is_wp_error($limit)) {
                    Audit_Log::record($name, $input, $limit, 0.0); // Refused calls belong in the log too.

                    return $limit;
                }

                $started = microtime(true);
                $live = $is_write ? Review_Queue::live_targets($name, $input) : [];
                try {
                    if ($live !== []) {
                        // Changes to live content wait for an administrator (Tools > AI Changes).
                        $preview = call_user_func($execute, array_merge($input, ['dry_run' => true]));
                        $result = is_wp_error($preview) ? $preview : Review_Queue::hold($name, $input, $live, $preview);
                    } elseif ($is_write && empty($input['dry_run'])) {
                        // Applied now: journal every post it touches, for one-click undo.
                        Change_Journal::start();
                        $thrown = null;
                        try {
                            $result = call_user_func($execute, $input);
                        } catch (\Throwable $e) {
                            $thrown = $e;
                        } finally {
                            $journal = Change_Journal::finish();
                        }

                        $written = ! empty($journal['before']) || ! empty($journal['created']);
                        if ($thrown instanceof \Throwable) {
                            $result = self::exception_error($thrown, $written);
                        }

                        // Record whatever was written, even when a later step failed, so an
                        // administrator can see it and undo it in Tools > AI Changes.
                        $change_id = $written ? Review_Queue::record_applied($name, $input, $journal) : 0;
                        if ($change_id && is_array($result)) {
                            $result['change_id'] = $change_id;
                        } elseif ($change_id && is_wp_error($result)) {
                            $result = new WP_Error(
                                $result->get_error_code(),
                                $result->get_error_message()." The part already saved is change #{$change_id} in Tools > AI Changes, where it can be undone; check the post before trying again.",
                                $result->get_error_data()
                            );
                        }
                    } else {
                        $result = call_user_func($execute, $input);
                    }
                } catch (\Throwable $throwable) {
                    $result = self::exception_error($throwable, false);
                }

                Audit_Log::record($name, $input, $result, microtime(true) - $started);

                return $result;
            },
            'meta' => [
                'public' => true,
                // Not exposed on WordPress's own REST API (/wp-abilities/v1): the MCP transport is the
                // one way in. The MCP Adapter reads 'public', not 'show_in_rest'.
                'show_in_rest' => false,
                // Core annotation names; the MCP Adapter maps them to readOnlyHint etc.
                'annotations' => [
                    'readonly' => $readonly,
                    'destructive' => ! empty($def['destructive']),
                    'idempotent' => ! empty($def['idempotent']) || $readonly,
                ],
            ],
        ];

        $ability = wp_register_ability($name, $args);
        if ($ability instanceof \WP_Ability) {
            self::$definitions[$name] = $def;
        }
    }

    /**
     * An unexpected PHP error as a tool error. Keeps the file and line (the audit log stores the
     * message), and says so when part of the change was already saved, so a caller does not
     * treat a half-done write as nothing done and repeat it.
     */
    private static function exception_error(\Throwable $e, bool $written): WP_Error
    {
        $where = basename($e->getFile()).':'.$e->getLine();
        $text = $written
            ? "Saved, but a later step failed: {$e->getMessage()} ({$where})."
            : "Unexpected error: {$e->getMessage()} ({$where}).";

        return new WP_Error('uamswp_exception', $text);
    }
}
