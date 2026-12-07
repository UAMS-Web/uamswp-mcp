<?php

/**
 * Architecture rules for the shipped code under includes/ (#81).
 *
 * Pest's arch() reads only the PSR-4 prefixes in Composer's autoloader, and this plugin registers
 * none (its own autoloader maps UAMSWP\MCP\* to includes/**\/class-*.php, which PSR-4 cannot
 * express). Without the prefix added below every rule here would pass over nothing: probed on
 * pest-plugin-arch v5.0.0, `->not->toBeFinal()` on a namespace passed until the prefix existed.
 *
 * What a rule can and cannot see, probed the same way:
 * - The prefix shows arch() the 23 classes under includes/. The 3 classes in admin/ (namespace
 *   UAMSWP\MCP\Admin) stay invisible whether admin/ is added to the same prefix or registered
 *   as its own: ObjectsRepository::allByNamespace() returned 0 objects for it, and removing
 *   `final` from admin/class-settings.php left the finality rule green. No rule here covers admin/.
 * - A namespace target resolves; a single class named by its full name does not, because the
 *   file name is not the class name. Rules therefore target the namespace.
 * - A function ban sees only functions PHP has defined in the test process, so it covers PHP's
 *   own (`var_dump`) and not `dd` or `dump`, which nothing defines here, and not `die`, `exit` or
 *   `eval`, which are language constructs.
 * - A rule on `WP_Error` or any other WordPress class sees nothing, since none is loaded.
 * - A rule that shipped code does not use the tests namespace sees nothing either: arch() leaves
 *   tests/ out of the namespaces it knows, and a shipped file that imported, called, instantiated
 *   or extended a tests class passed it every time. It is not adopted.
 *
 * Each rule has a control that must fail, so a rule that has stopped seeing the code fails its
 * control instead of passing silently. Each was also run against a real violation in a shipped
 * file (a `var_dump()` call; `final` removed; `declare(strict_types=1)` removed) and failed on it.
 *
 * @see includes/
 */

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;

$loaders = Composer\Autoload\ClassLoader::getRegisteredLoaders();
$loader = reset($loaders);
$loader->addPsr4('UAMSWP\\MCP\\', [dirname(__DIR__, 2).'/includes']);

arch('shipped code calls none of PHP\'s debugging functions')
    ->expect(['var_dump', 'var_export', 'print_r', 'error_log', 'debug_zval_refcount', 'debug_print_backtrace', 'debug_backtrace', 'phpinfo'])
    ->not->toBeUsed();

it('has a function ban that fires on a function the shipped code does call', function (): void {
    expect(fn () => expect(['json_decode'])->not->toBeUsed())
        ->toThrow(AssertionFailedError::class);
});

arch('every shipped class is final')
    ->expect('UAMSWP\\MCP')
    ->classes->toBeFinal();

it('has a finality rule that fires when it is turned around', function (): void {
    expect(fn () => expect('UAMSWP\\MCP')->classes->not->toBeFinal())
        ->toThrow(AssertionFailedError::class);
});

arch('every shipped file declares strict types')
    ->expect('UAMSWP\\MCP')
    ->toUseStrictTypes();

it('has a strict-types rule that fires when it is turned around', function (): void {
    expect(fn () => expect('UAMSWP\\MCP')->not->toUseStrictTypes())
        ->toThrow(AssertionFailedError::class);
});
