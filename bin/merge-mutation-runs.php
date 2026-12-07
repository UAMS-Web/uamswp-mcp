<?php

/**
 * Merge a Unit and an Integration mutation run over the same source file into one verdict.
 *
 * The two suites cannot run in one process: the Unit suite runs on Pest 5 with WordPress
 * mocked, the Integration suite on Pest 3 with WordPress booted, each from its own Composer
 * setup (#128). mutation.yml runs each with `--mutate --path=<file>` and hands both logs here.
 * A mutant is killed when either run kills it, so the mutants that survive are those reported
 * as untested or uncovered by BOTH runs.
 *
 * That intersection is matched by mutant ID. Both plugin versions in use (pest-plugin-mutate
 * 5.0.2 and 3.0.5) compute the ID as xxh3(real path . mutator class . mutated source); measured
 * on #128, they generate the same 2658 IDs for the six Integration-heavy classes and
 * class-value.php. The mutated source is printed by each tree's own nikic/php-parser, so the IDs
 * agree only while the two printers do: mutation.yml compares the full ID lists from
 * bin/mutation-ids.php under both trees before it runs this script. The two runs must also come
 * from one checkout, and each run must report the same number of mutants, or this script
 * refuses to merge.
 *
 * Pest prints an ID only for an untested or uncovered mutant. A timed-out or pending mutant
 * carries none, so it cannot be matched against the other run. It cannot matter when the other
 * run killed everything this run did not report; otherwise it is counted as unverified (an upper
 * bound) and fails the merge, as check-mutation-run.php fails a timeout in a single run.
 *
 * USAGE
 *     php bin/merge-mutation-runs.php <unit log> <integration log>
 *
 * EXIT
 *     0  every mutant was killed by at least one run
 *     1  a mutant survives both runs, or a timed-out or pending mutant may not be killed by either
 *     2  a log cannot be read, holds no single mutation run, mutated nothing, or the two runs
 *        report different mutant counts
 */

declare(strict_types=1);

namespace UAMSWP\MCP\Tools;

/**
 * Read one run's log: the run, or a message naming why it cannot be read.
 *
 * @param  string  $log  The log text, ANSI codes included or not.
 * @return array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>}|string
 */
function read_mutation_run(string $log)
{
    $text = preg_replace('/\x1b\[[0-9;]*m/', '', $log) ?? $log;

    $headers = preg_match_all('/^.*?(\d+) Mutations for (\d+) Files created\s*$/m', $text, $h);
    if ($headers !== 1) {
        return sprintf('expected one "N Mutations for M Files created" line, found %d', $headers);
    }
    $mutations = (int) $h[1][0];
    $files = (int) $h[2][0];
    if ($mutations === 0 || $files === 0) {
        return sprintf('the run created %d mutations for %d files', $mutations, $files);
    }

    if (preg_match_all('/^.*?Mutations: (.+?)\s*$/m', $text, $s) !== 1) {
        return 'expected one "Mutations:" summary line';
    }
    $counts = [
        'tested' => 0,
        'untested' => 0,
        'uncovered' => 0,
        'pending' => 0,
        'timeout' => 0,
    ];
    foreach (explode(',', $s[1][0]) as $part) {
        if (preg_match('/^\s*(\d+) (tested|untested|uncovered|pending|timeout)\s*$/', $part, $p) !== 1) {
            return sprintf('cannot read the summary part "%s"', trim($part));
        }
        $counts[$p[2]] = (int) $p[1];
    }
    if (array_sum($counts) !== $mutations) {
        return sprintf('the summary accounts for %d of %d mutations', array_sum($counts), $mutations);
    }

    $survivors = [];
    preg_match_all('/^.*?(UNTESTED|UNCOVERED)\s+(\S+)\s+> (Line \d+: \S+) - ID: (\w+)\s*$/m', $text, $rows, PREG_SET_ORDER);
    foreach ($rows as $row) {
        $survivors[$row[4]] = $row[1].' '.$row[2].' '.$row[3];
    }
    if (count($survivors) !== $counts['untested'] + $counts['uncovered']) {
        return sprintf(
            'the log lists %d untested or uncovered mutants by ID, and its summary counts %d',
            count($survivors),
            $counts['untested'] + $counts['uncovered']
        );
    }

    return compact('mutations', 'files', 'counts', 'survivors');
}

/**
 * Merge two runs over the same source: the merged result, or a message naming why the runs
 * cannot be merged.
 *
 * @param  array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>}  $unit  The Unit run.
 * @param  array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>}  $integration  The Integration run.
 * @return array{survivors: array<string, string>, unverified: int, killed: int}|string
 */
function merge_mutation_runs(array $unit, array $integration)
{
    if ($unit['mutations'] !== $integration['mutations'] || $unit['files'] !== $integration['files']) {
        return sprintf(
            'the runs differ: Unit %d mutations for %d files, Integration %d for %d',
            $unit['mutations'],
            $unit['files'],
            $integration['mutations'],
            $integration['files']
        );
    }

    $survivors = array_intersect_key($unit['survivors'], $integration['survivors']);

    /*
     * A mutant one run timed out on (or left pending) is unverified only when the other run
     * did not kill it either. The other run did not kill exactly its own survivors and its
     * own unverified mutants; of its survivors, those this run also reported are survivors
     * of this run, not its timeouts. So this run's unverified mutants that matter number at
     * most the other run's survivors this run did not report, plus the other run's
     * unverified count. The sum over both runs is an upper bound, not a count.
     */
    $unit_unverified = $unit['counts']['timeout'] + $unit['counts']['pending'];
    $integration_unverified = $integration['counts']['timeout'] + $integration['counts']['pending'];
    $unverified = min($unit_unverified, count(array_diff_key($integration['survivors'], $unit['survivors'])) + $integration_unverified)
        + min($integration_unverified, count(array_diff_key($unit['survivors'], $integration['survivors'])) + $unit_unverified);
    $killed = $unit['mutations'] - count($survivors) - $unverified;

    return [
        'survivors' => $survivors,
        'unverified' => $unverified,
        'killed' => max(0, $killed),
    ];
}

/**
 * The command: read both logs, print each run and the merged verdict, return the exit status.
 *
 * @param  list<string>  $argv  The script name and the two log paths.
 * @param  resource  $out  Where the report goes.
 * @param  resource  $err  Where a refusal goes.
 */
function main(array $argv, $out, $err): int
{
    if (count($argv) !== 3) {
        fwrite($err, "usage: php bin/merge-mutation-runs.php <unit log> <integration log>\n");

        return 2;
    }

    $runs = [];
    foreach (['Unit' => $argv[1], 'Integration' => $argv[2]] as $name => $path) {
        $log = is_file($path) ? file_get_contents($path) : false;
        if ($log === false) {
            fwrite($err, "$name: cannot read $path\n");

            return 2;
        }
        $run = read_mutation_run($log);
        if (is_string($run)) {
            fwrite($err, "$name ($path): $run\n");

            return 2;
        }
        $runs[$name] = $run;
        fwrite($out, sprintf(
            "%-11s %d mutations: %d tested, %d untested, %d uncovered, %d timeout, %d pending\n",
            $name,
            $run['mutations'],
            $run['counts']['tested'],
            $run['counts']['untested'],
            $run['counts']['uncovered'],
            $run['counts']['timeout'],
            $run['counts']['pending']
        ));
    }

    $merged = merge_mutation_runs($runs['Unit'], $runs['Integration']);
    if (is_string($merged)) {
        fwrite($err, $merged."\n");

        return 2;
    }

    fwrite($out, sprintf(
        "Combined    %d mutations: %d killed by either run, %d survive both, at most %d unverified (timeout or pending)\n",
        $runs['Unit']['mutations'],
        $merged['killed'],
        count($merged['survivors']),
        $merged['unverified']
    ));
    foreach ($merged['survivors'] as $id => $where) {
        fwrite($out, "  $where - ID: $id\n");
    }

    return $merged['survivors'] === [] && $merged['unverified'] === 0 ? 0 : 1;
}

// Run only when invoked as a script; the Unit tests load this file for its functions.
// Runs as the file loads, before any test starts, so no test covers it.
// The WordPress security sniffs read exit() as output and the script path as request input; this
// is a CLI exit status, and the path is only compared, never printed.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
// @pest-mutate-ignore: IdenticalToNotIdentical, BooleanAndToBooleanOr, CoalesceRemoveLeft, EmptyStringToNotEmpty
PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && exit(main($argv, STDOUT, STDERR));
// phpcs:enable
