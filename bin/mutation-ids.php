<?php

/**
 * Print the ID of every mutant pest-plugin-mutate generates for a source file, one per line, sorted.
 *
 * bin/merge-mutation-runs.php matches the Unit and the Integration runs by mutant ID, and each
 * suite has its own pest-plugin-mutate and nikic/php-parser (#128). The ID hashes the mutated
 * source as that tree's printer prints it, so the two trees agree on IDs only while their
 * printers agree. mutation.yml runs this once with each tree's autoloader and compares the two
 * lists before it trusts a merge.
 *
 * USAGE
 *     php bin/mutation-ids.php <vendor/autoload.php> <source file>
 *
 * The run uses the plugin's default mutator set, as `--mutate` does without `--mutator`, and
 * its internal generator, which is not a public API: a plugin release that changes it makes
 * this script fail, which stops the merge rather than passing it.
 */

declare(strict_types=1);
use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Mutators\Sets\DefaultSet;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Finder\SplFileInfo;

if ($argc !== 3 || ! is_file($argv[1]) || ! is_file($argv[2])) {
    fwrite(STDERR, "usage: php bin/mutation-ids.php <vendor/autoload.php> <source file>\n");
    exit(2);
}

require $argv[1];

Container::getInstance()->add(CacheInterface::class, new NullStore);

$path = (string) realpath($argv[2]);
$file = new SplFileInfo($path, dirname($argv[2]), $argv[2]);
$ids = [];
foreach ((new MutationGenerator)->generate($file, DefaultSet::mutators()) as $mutation) {
    $ids[] = $mutation->id;
}
sort($ids);

if ($ids === []) {
    fwrite(STDERR, "no mutants generated for {$argv[2]}\n");
    exit(2);
}

fwrite(STDOUT, implode("\n", $ids)."\n");
