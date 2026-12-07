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
 *   UAMSWP\MCP\Admin) need a prefix of their own, because a namespace resolves to a directory
 *   under its prefix (UAMSWP\MCP\Admin would look in includes/Admin), and they must be loaded
 *   first: arch() builds each object with `new ReflectionClass($name)`, which fails for a class
 *   that is not loaded, and nothing loads the admin classes on demand (the plugin's autoloader
 *   reads includes/ only; Plugin::boot() and the tests require them). Before the require below,
 *   allByNamespace() returned 0 objects for UAMSWP\MCP\Admin and removing `final` from
 *   admin/class-settings.php left the finality rule green (#103).
 * - The sub-namespaces Services and Abilities need prefixes of their own for the same reason as Admin
 *   (#109): arch() does not change case, so UAMSWP\MCP\Services looks in includes/Services and finds
 *   nothing where the directory is includes/services (Linux). Both spellings resolve on Windows,
 *   which hid it; the control for the layering rule failed on Linux CI and exposed it.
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

// Every admin file, so a file added later is covered without editing a list.
$adminFiles = glob(dirname(__DIR__, 2).'/admin/class-*.php');
foreach ($adminFiles as $adminFile) {
    require_once $adminFile;
}

$loaders = Composer\Autoload\ClassLoader::getRegisteredLoaders();
$loader = reset($loaders);
$loader->addPsr4('UAMSWP\\MCP\\', [dirname(__DIR__, 2).'/includes']);
$loader->addPsr4('UAMSWP\\MCP\\Admin\\', [dirname(__DIR__, 2).'/admin']);
// Lowercase directories: arch() resolves the namespace UAMSWP\MCP\Services to includes/Services, which
// exists only on a case-insensitive file system, so the layering rule below saw nothing on Linux.
$loader->addPsr4('UAMSWP\\MCP\\Services\\', [dirname(__DIR__, 2).'/includes/services']);
$loader->addPsr4('UAMSWP\\MCP\\Abilities\\', [dirname(__DIR__, 2).'/includes/abilities']);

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

arch('every admin class is final')
    ->expect('UAMSWP\\MCP\\Admin')
    ->classes->toBeFinal();

it('has a finality rule that fires when it is turned around', function (string $namespace): void {
    expect(fn () => expect($namespace)->classes->not->toBeFinal())
        ->toThrow(AssertionFailedError::class);
})->with(['includes/' => 'UAMSWP\\MCP', 'admin/' => 'UAMSWP\\MCP\\Admin']);

arch('every shipped file declares strict types')
    ->expect('UAMSWP\\MCP')
    ->toUseStrictTypes();

arch('every admin file declares strict types')
    ->expect('UAMSWP\\MCP\\Admin')
    ->toUseStrictTypes();

it('has a strict-types rule that fires when it is turned around', function (string $namespace): void {
    expect(fn () => expect($namespace)->not->toUseStrictTypes())
        ->toThrow(AssertionFailedError::class);
})->with(['includes/' => 'UAMSWP\\MCP', 'admin/' => 'UAMSWP\\MCP\\Admin']);

arch('no service depends on an ability')
    ->expect('UAMSWP\MCP\Services')
    ->not->toUse('UAMSWP\MCP\Abilities');

it('has a layering rule that fires when the dependency runs the other way', function (): void {
    // The abilities do use the services, so the same rule turned onto them must fail.
    expect(fn () => expect('UAMSWP\MCP\Abilities')->not->toUse('UAMSWP\MCP\Services'))
        ->toThrow(AssertionFailedError::class);
});
