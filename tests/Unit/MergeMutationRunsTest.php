<?php

/**
 * bin/merge-mutation-runs.php: one verdict from a Unit and an Integration
 * mutation run over the same source (#128).
 *
 * The logs below are shaped like the ones the Linux mutation workflow keeps:
 * GitHub's timestamp before each line, and Pest's colors.
 *
 * @see bin/merge-mutation-runs.php
 */

declare(strict_types=1);

namespace UamswpMcp\Tests\Unit;

use function UAMSWP\MCP\Tools\main;
use function UAMSWP\MCP\Tools\merge_mutation_runs;
use function UAMSWP\MCP\Tools\read_mutation_run;

/*
 * Guarded so that against a base without the script (the changed-tests job runs this file
 * there) the tests fail on the undefined functions, which that job reads as needing the pull
 * request's source, rather than aborting the file. Where the script exists it always loads.
 */
if (is_file(dirname(__DIR__, 2).'/bin/merge-mutation-runs.php')) {
    require_once dirname(__DIR__, 2).'/bin/merge-mutation-runs.php';
}

/**
 * A mutation log, as the workflow keeps it.
 *
 * @param  array<string, string>  $survivors  ID => "UNTESTED" or "UNCOVERED".
 * @param  array<string, int>  $counts  The "Mutations:" summary, in order.
 */
function mutation_log(int $mutations, array $survivors, array $counts): string
{
    $at = '2026-12-07T04:19:45.1533035Z ';
    $lines = [$at."  \e[1m{$mutations} Mutations for 1 Files created\e[0m"];
    $line = 30;
    foreach ($survivors as $id => $label) {
        $lines[] = $at."  \e[41;1m {$label} \e[0m includes/services/class-value.php  > Line ".$line++.": RemoveArrayItem - ID: {$id}";
    }
    $parts = [];
    foreach ($counts as $kind => $n) {
        $parts[] = "{$n} {$kind}";
    }
    $lines[] = $at.'  Mutations: '.implode(', ', $parts);
    $lines[] = $at.'  Score: 50.00%';

    return implode("\n", $lines)."\n";
}

it('reads a run: its counts and each surviving mutant by ID', function (): void {
    $run = read_mutation_run(mutation_log(5, ['aa11' => 'UNTESTED', 'bb22' => 'UNCOVERED'], ['untested' => 1, 'uncovered' => 1, 'tested' => 3]));

    expect($run)->toBe([
        'mutations' => 5,
        'files' => 1,
        'counts' => ['tested' => 3, 'untested' => 1, 'uncovered' => 1, 'pending' => 0, 'timeout' => 0],
        'survivors' => [
            'aa11' => 'UNTESTED includes/services/class-value.php Line 30: RemoveArrayItem',
            'bb22' => 'UNCOVERED includes/services/class-value.php Line 31: RemoveArrayItem',
        ],
    ]);
});

it('refuses a log it cannot account for', function (string $log, string $message): void {
    expect(read_mutation_run($log))->toBe($message);
})->with([
    'no run' => ['Tests: 3 passed', 'expected one "N Mutations for M Files created" line, found 0'],
    'two runs' => [
        mutation_log(1, [], ['tested' => 1]).mutation_log(1, [], ['tested' => 1]),
        'expected one "N Mutations for M Files created" line, found 2',
    ],
    'nothing mutated' => ["  0 Mutations for 0 Files created\n  Mutations: 0 tested\n", 'the run created 0 mutations for 0 files'],
    'no summary' => ["  3 Mutations for 1 Files created\n", 'expected one "Mutations:" summary line'],
    'an unknown kind' => [mutation_log(3, [], ['tested' => 2, 'escaped' => 1]), 'cannot read the summary part "1 escaped"'],
    'a summary short of the total' => [mutation_log(4, [], ['tested' => 3]), 'the summary accounts for 3 of 4 mutations'],
    'a survivor with no ID line' => [
        mutation_log(3, ['aa11' => 'UNTESTED'], ['untested' => 1, 'uncovered' => 1, 'tested' => 1]),
        'the log lists 1 untested or uncovered mutants by ID, and its summary counts 2',
    ],
]);

it('keeps only the mutants that survive both runs', function (): void {
    $unit = read_mutation_run(mutation_log(6, ['aa11' => 'UNTESTED', 'bb22' => 'UNCOVERED', 'cc33' => 'UNCOVERED'], ['untested' => 1, 'uncovered' => 2, 'tested' => 3]));
    $integration = read_mutation_run(mutation_log(6, ['bb22' => 'UNCOVERED', 'dd44' => 'UNTESTED'], ['untested' => 1, 'uncovered' => 1, 'tested' => 4]));

    expect(merge_mutation_runs($unit, $integration))->toBe([
        'survivors' => ['bb22' => 'UNCOVERED includes/services/class-value.php Line 31: RemoveArrayItem'],
        'unverified' => 0,
        'killed' => 5,
    ]);
});

it('ignores a timed-out mutant when the other run killed every mutant', function (): void {
    $unit = read_mutation_run(mutation_log(4, [], ['tested' => 4]));
    $integration = read_mutation_run(mutation_log(4, ['aa11' => 'UNCOVERED'], ['uncovered' => 1, 'tested' => 2, 'timeout' => 1]));

    expect(merge_mutation_runs($unit, $integration))->toBe(['survivors' => [], 'unverified' => 0, 'killed' => 4]);
});

it('counts a timed-out mutant as unverified when the other run left one it did not report', function (): void {
    // Integration timed out on one mutant; the Unit run left bb22, which Integration did not
    // report, so bb22 may be the one Integration timed out on.
    $unit = read_mutation_run(mutation_log(5, ['bb22' => 'UNTESTED'], ['untested' => 1, 'tested' => 4]));
    $integration = read_mutation_run(mutation_log(5, [], ['tested' => 3, 'timeout' => 2]));

    expect(merge_mutation_runs($unit, $integration))->toBe(['survivors' => [], 'unverified' => 1, 'killed' => 4]);
});

it('bounds unverified mutants when both runs left some', function (): void {
    $unit = read_mutation_run(mutation_log(4, [], ['tested' => 3, 'timeout' => 1]));
    $integration = read_mutation_run(mutation_log(4, [], ['tested' => 3, 'pending' => 1]));

    expect(merge_mutation_runs($unit, $integration))->toBe(['survivors' => [], 'unverified' => 2, 'killed' => 2]);
});

it('refuses to merge runs that mutated different numbers of mutants', function (): void {
    $unit = read_mutation_run(mutation_log(4, [], ['tested' => 4]));
    $integration = read_mutation_run(mutation_log(5, [], ['tested' => 5]));

    expect(merge_mutation_runs($unit, $integration))->toBe('the runs differ: Unit 4 mutations for 1 files, Integration 5 for 1');
});

/**
 * Run the command over two logs written to temporary files.
 *
 * @return array{0: int, 1: string, 2: string} The exit status, the report and the refusal.
 */
function run_merge(?string $unit, ?string $integration): array
{
    $paths = [];
    foreach ([$unit, $integration] as $log) {
        $path = tempnam(sys_get_temp_dir(), 'merge-runs-');
        if ($log === null) {
            unlink($path);
        } else {
            file_put_contents($path, $log);
        }
        $paths[] = $path;
    }
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');

    $status = main(['merge-mutation-runs.php', ...$paths], $out, $err);

    foreach ($paths as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rewind($out);
    rewind($err);

    return [$status, (string) stream_get_contents($out), str_replace($paths, ['UNIT', 'INTEGRATION'], (string) stream_get_contents($err))];
}

it('passes when every mutant is killed by one run or the other', function (): void {
    [$status, $report, $refusal] = run_merge(
        mutation_log(3, ['aa11' => 'UNTESTED'], ['untested' => 1, 'tested' => 2]),
        mutation_log(3, ['bb22' => 'UNCOVERED'], ['uncovered' => 1, 'tested' => 2]),
    );

    expect([$status, $refusal])->toBe([0, ''])
        ->and($report)->toBe(
            "Unit        3 mutations: 2 tested, 1 untested, 0 uncovered, 0 timeout, 0 pending\n"
            ."Integration 3 mutations: 2 tested, 0 untested, 1 uncovered, 0 timeout, 0 pending\n"
            ."Combined    3 mutations: 3 killed by either run, 0 survive both, at most 0 unverified (timeout or pending)\n"
        );
});

it('fails and lists each mutant that survives both runs', function (): void {
    [$status, $report] = run_merge(
        mutation_log(3, ['aa11' => 'UNTESTED'], ['untested' => 1, 'tested' => 2]),
        mutation_log(3, ['aa11' => 'UNCOVERED'], ['uncovered' => 1, 'tested' => 2]),
    );

    expect($status)->toBe(1)
        ->and($report)->toEndWith(
            "Combined    3 mutations: 2 killed by either run, 1 survive both, at most 0 unverified (timeout or pending)\n"
            ."  UNTESTED includes/services/class-value.php Line 30: RemoveArrayItem - ID: aa11\n"
        );
});

it('fails when a timed-out mutant may have escaped both runs', function (): void {
    [$status, $report] = run_merge(
        mutation_log(3, ['aa11' => 'UNTESTED'], ['untested' => 1, 'tested' => 2]),
        mutation_log(3, [], ['tested' => 2, 'timeout' => 1]),
    );

    expect($status)->toBe(1)
        ->and($report)->toEndWith("Combined    3 mutations: 2 killed by either run, 0 survive both, at most 1 unverified (timeout or pending)\n");
});

it('refuses a log it cannot read, after reporting the runs it could', function (?string $unit, ?string $integration, string $report, string $refusal): void {
    expect(run_merge($unit, $integration))->toBe([2, $report, $refusal]);
})->with([
    'a missing log' => [null, mutation_log(1, [], ['tested' => 1]), '', "Unit: cannot read UNIT\n"],
    'an unreadable log' => [
        mutation_log(1, [], ['tested' => 1]),
        'Tests: 3 passed',
        "Unit        1 mutations: 1 tested, 0 untested, 0 uncovered, 0 timeout, 0 pending\n",
        "Integration (INTEGRATION): expected one \"N Mutations for M Files created\" line, found 0\n",
    ],
]);

it('refuses runs with different mutant counts after reporting each', function (): void {
    [$status, $report, $refusal] = run_merge(mutation_log(1, [], ['tested' => 1]), mutation_log(2, [], ['tested' => 2]));

    expect([$status, $refusal])->toBe([2, "the runs differ: Unit 1 mutations for 1 files, Integration 2 for 1\n"])
        ->and(substr_count($report, "\n"))->toBe(2);
});

it('prints its usage when not given two logs', function (): void {
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');

    $status = main(['merge-mutation-runs.php', 'one.log'], $out, $err);

    rewind($out);
    rewind($err);
    expect([$status, stream_get_contents($out), stream_get_contents($err)])
        ->toBe([2, '', "usage: php bin/merge-mutation-runs.php <unit log> <integration log>\n"]);
});
