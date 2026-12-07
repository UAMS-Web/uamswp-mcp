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
 * class-value.php. The two runs must therefore come from one checkout, and each run must report
 * the same number of mutants, or this script refuses to merge.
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
 *
 * @package UAMSWP\MCP
 */

declare(strict_types=1);

namespace UAMSWP\MCP\Tools;

/**
 * Read one run's log.
 *
 * @param string $log The log text, ANSI codes included or not.
 * @return array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>}|string
 *         The run, or a message naming why it cannot be read.
 */
function read_mutation_run( string $log ) {
	$text = preg_replace( '/\x1b\[[0-9;]*m/', '', $log ) ?? $log;

	$headers = preg_match_all( '/^.*?(\d+) Mutations for (\d+) Files created\s*$/m', $text, $h );
	if ( 1 !== $headers ) {
		return sprintf( 'expected one "N Mutations for M Files created" line, found %d', $headers );
	}
	$mutations = (int) $h[1][0];
	$files     = (int) $h[2][0];
	if ( 0 === $mutations || 0 === $files ) {
		return sprintf( 'the run created %d mutations for %d files', $mutations, $files );
	}

	if ( 1 !== preg_match_all( '/^.*?Mutations: (.+?)\s*$/m', $text, $s ) ) {
		return 'expected one "Mutations:" summary line';
	}
	$counts = array(
		'tested'    => 0,
		'untested'  => 0,
		'uncovered' => 0,
		'pending'   => 0,
		'timeout'   => 0,
	);
	foreach ( explode( ',', $s[1][0] ) as $part ) {
		if ( 1 !== preg_match( '/^\s*(\d+) (tested|untested|uncovered|pending|timeout)\s*$/', $part, $p ) ) {
			return sprintf( 'cannot read the summary part "%s"', trim( $part ) );
		}
		$counts[ $p[2] ] = (int) $p[1];
	}
	if ( array_sum( $counts ) !== $mutations ) {
		return sprintf( 'the summary accounts for %d of %d mutations', array_sum( $counts ), $mutations );
	}

	$survivors = array();
	preg_match_all( '/^.*?(UNTESTED|UNCOVERED)\s+(\S+)\s+> (Line \d+: \S+) - ID: (\w+)\s*$/m', $text, $rows, PREG_SET_ORDER );
	foreach ( $rows as $row ) {
		$survivors[ $row[4] ] = $row[1] . ' ' . $row[2] . ' ' . $row[3];
	}
	if ( count( $survivors ) !== $counts['untested'] + $counts['uncovered'] ) {
		return sprintf(
			'the log lists %d untested or uncovered mutants by ID, and its summary counts %d',
			count( $survivors ),
			$counts['untested'] + $counts['uncovered']
		);
	}

	return compact( 'mutations', 'files', 'counts', 'survivors' );
}

/**
 * Merge two runs over the same source.
 *
 * @param array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>} $unit        The Unit run.
 * @param array{mutations: int, files: int, counts: array<string, int>, survivors: array<string, string>} $integration The Integration run.
 * @return array{survivors: array<string, string>, unverified: int, killed: int}|string
 *         The merged result, or a message naming why the runs cannot be merged.
 */
function merge_mutation_runs( array $unit, array $integration ) {
	if ( $unit['mutations'] !== $integration['mutations'] || $unit['files'] !== $integration['files'] ) {
		return sprintf(
			'the runs differ: Unit %d mutations for %d files, Integration %d for %d',
			$unit['mutations'],
			$unit['files'],
			$integration['mutations'],
			$integration['files']
		);
	}

	$survivors = array_intersect_key( $unit['survivors'], $integration['survivors'] );

	/*
	 * A mutant one run timed out on (or left pending) is unverified only when the other run
	 * did not kill it either. The other run did not kill exactly its own survivors and its
	 * own unverified mutants; of its survivors, those this run also reported are survivors
	 * of this run, not its timeouts. So this run's unverified mutants that matter number at
	 * most the other run's survivors this run did not report, plus the other run's
	 * unverified count. The sum over both runs is an upper bound, not a count.
	 */
	$unit_unverified        = $unit['counts']['timeout'] + $unit['counts']['pending'];
	$integration_unverified = $integration['counts']['timeout'] + $integration['counts']['pending'];
	$unverified             = min( $unit_unverified, count( array_diff_key( $integration['survivors'], $unit['survivors'] ) ) + $integration_unverified )
		+ min( $integration_unverified, count( array_diff_key( $unit['survivors'], $integration['survivors'] ) ) + $unit_unverified );
	$killed                 = $unit['mutations'] - count( $survivors ) - $unverified;

	return array(
		'survivors'  => $survivors,
		'unverified' => $unverified,
		'killed'     => max( 0, $killed ),
	);
}

if ( PHP_SAPI !== 'cli' || realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) !== __FILE__ ) {
	return;
}

if ( 3 !== $argc ) {
	fwrite( STDERR, "usage: php bin/merge-mutation-runs.php <unit log> <integration log>\n" );
	exit( 2 );
}

$runs = array();
foreach ( array( 'Unit' => $argv[1], 'Integration' => $argv[2] ) as $name => $path ) {
	$log = is_file( $path ) ? file_get_contents( $path ) : false;
	if ( false === $log ) {
		fwrite( STDERR, "$name: cannot read $path\n" );
		exit( 2 );
	}
	$run = read_mutation_run( $log );
	if ( is_string( $run ) ) {
		fwrite( STDERR, "$name ($path): $run\n" );
		exit( 2 );
	}
	$runs[ $name ] = $run;
	printf(
		"%-11s %d mutations: %d tested, %d untested, %d uncovered, %d timeout, %d pending\n",
		$name,
		$run['mutations'],
		$run['counts']['tested'],
		$run['counts']['untested'],
		$run['counts']['uncovered'],
		$run['counts']['timeout'],
		$run['counts']['pending']
	);
}

$merged = merge_mutation_runs( $runs['Unit'], $runs['Integration'] );
if ( is_string( $merged ) ) {
	fwrite( STDERR, $merged . "\n" );
	exit( 2 );
}

printf(
	"Combined    %d mutations: %d killed by either run, %d survive both, at most %d unverified (timeout or pending)\n",
	$runs['Unit']['mutations'],
	$merged['killed'],
	count( $merged['survivors'] ),
	$merged['unverified']
);
foreach ( $merged['survivors'] as $id => $where ) {
	echo "  $where - ID: $id\n";
}

exit( array() === $merged['survivors'] && 0 === $merged['unverified'] ? 0 : 1 );
