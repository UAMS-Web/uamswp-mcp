<?php

/**
 * WP_CLI for the Unit suite, which has no WP-CLI.
 *
 * Records every call the plugin's command makes. error() throws, as the real
 * one ends the command; with $exit false the real one prints and returns, and
 * the stand-in still throws, carrying the flag, so a test stops before the
 * command's own exit(1). get_runner() and runcommand() return what a test set.
 */

declare(strict_types=1);

namespace WP_CLI\Utils {
    if (! function_exists('WP_CLI\\Utils\\format_items')) {
        /**
         * @param  list<array<string, mixed>>  $items
         * @param  list<string>  $fields
         */
        function format_items(string $format, array $items, array $fields): void
        {
            \WP_CLI::$calls[] = ['format_items', $format, $items, $fields];
        }
    }
}

namespace {
    if (! class_exists('WP_CLI')) {
        final class WpCliStandInError extends RuntimeException
        {
            public function __construct(string $message, public readonly bool $exit)
            {
                parent::__construct($message);
            }
        }

        final class WP_CLI
        {
            /** @var list<array<int, mixed>> */
            public static array $calls = [];

            public static ?object $runner = null;

            public static ?object $run = null;

            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public static array $commands = [];

            public static function reset(): void
            {
                self::$calls = [];
                self::$runner = (object) ['config' => []];
                self::$run = null;
                self::$commands = [];
            }

            public static function error(string $message, bool $exit = true): void
            {
                self::$calls[] = ['error', $message, $exit];

                throw new WpCliStandInError($message, $exit);
            }

            public static function log(string $message): void
            {
                self::$calls[] = ['log', $message];
            }

            public static function line(string $message = ''): void
            {
                self::$calls[] = ['line', $message];
            }

            public static function success(string $message): void
            {
                self::$calls[] = ['success', $message];
            }

            public static function get_runner(): object
            {
                return self::$runner ?? (object) ['config' => []];
            }

            /** @param array<string, mixed> $options */
            public static function runcommand(string $command, array $options = []): ?object
            {
                self::$commands[] = [$command, $options];

                return self::$run;
            }

            /** Records a registered command in $calls as ['add_command', name, callable]. */
            public static function add_command(string $name, mixed $callable): bool
            {
                self::$calls[] = ['add_command', $name, $callable];

                return true;
            }
        }
    }
}
