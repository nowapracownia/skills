<?php
/**
 * Build web links to a line range of a PR (GitHub) or MR (GitLab).
 *
 * PHP port of pr_links.py, with the same options and the same output, for machines
 * without Python. Every WordPress developer has the PHP CLI, so this always runs.
 *
 * Prints up to two lines:
 *   diff: <link into the PR/MR diff, where a review comment can be added>
 *   blob: <link to the file at the head SHA, highlighted lines>
 *
 * GitHub diff anchors: #diff-<sha256(path)>R<line>[-R<line>], which point at the line itself.
 * GitLab diff anchors: #<sha1(path)>, which point at the file in the MR diff. A GitLab
 * line anchor also needs the old-side line number, which this script does not know.
 *
 * Usage:
 *   php pr_links.php --host github|gitlab --web-url <url> --sha <sha> --path <path>
 *                    --start <line> [--end <line>] [--in-diff]
 */

function pr_links_fail( string $message ): void {
	fwrite( STDERR, "error: {$message}\n" );
	exit( 2 );
}

function pr_links_args( array $argv ): array {
	$takes_value = [ 'host', 'web-url', 'sha', 'path', 'start', 'end' ];
	$args        = [ 'in-diff' => false ];

	for ( $i = 1, $n = count( $argv ); $i < $n; $i++ ) {
		$arg = $argv[ $i ];
		if ( strncmp( $arg, '--', 2 ) !== 0 ) {
			pr_links_fail( "unexpected argument: {$arg}" );
		}
		$name  = substr( $arg, 2 );
		$value = null;
		if ( strpos( $name, '=' ) !== false ) {
			[ $name, $value ] = explode( '=', $name, 2 );
		}

		if ( $name === 'in-diff' ) {
			$args['in-diff'] = true;
			continue;
		}
		if ( ! in_array( $name, $takes_value, true ) ) {
			pr_links_fail( "unknown option: --{$name}" );
		}
		if ( $value === null ) {
			if ( ! isset( $argv[ $i + 1 ] ) ) {
				pr_links_fail( "--{$name} needs a value" );
			}
			$value = $argv[ ++$i ];
		}
		$args[ $name ] = $value;
	}

	foreach ( [ 'host', 'web-url', 'sha', 'path', 'start' ] as $required ) {
		if ( ! isset( $args[ $required ] ) ) {
			pr_links_fail( "--{$required} is required" );
		}
	}
	if ( ! in_array( $args['host'], [ 'github', 'gitlab' ], true ) ) {
		pr_links_fail( '--host must be github or gitlab' );
	}
	foreach ( [ 'start', 'end' ] as $int ) {
		if ( isset( $args[ $int ] ) ) {
			if ( ! preg_match( '/^-?\d+$/', trim( $args[ $int ] ) ) ) {
				pr_links_fail( "--{$int} must be an integer" );
			}
			$args[ $int ] = (int) $args[ $int ];
		}
	}

	return $args;
}

$a = pr_links_args( $argv );

$path  = ltrim( str_replace( '\\', '/', $a['path'] ), '/' );
$start = $a['start'];
$end   = ( ! empty( $a['end'] ) && $a['end'] > $start ) ? $a['end'] : null;
$url   = rtrim( $a['web-url'], '/' );
$url   = preg_replace( '#/(files|diffs|commits|changes)$#', '', $url );
// Same as Python's quote(path): percent-encode everything but unreserved chars and "/".
$enc_path = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );

if ( $a['host'] === 'github' ) {
	if ( ! preg_match( '#^(.*)/pull/\d+$#', $url, $m ) ) {
		pr_links_fail( '--web-url does not look like a GitHub PR URL' );
	}
	$repo = $m[1];
	if ( $a['in-diff'] ) {
		$h   = hash( 'sha256', $path );
		$rng = "R{$start}" . ( $end ? "-R{$end}" : '' );
		echo "diff: {$url}/files#diff-{$h}{$rng}\n";
	}
	$rng = "L{$start}" . ( $end ? "-L{$end}" : '' );
	echo "blob: {$repo}/blob/{$a['sha']}/{$enc_path}#{$rng}\n";
} else {
	if ( ! preg_match( '#^(.*)/-/merge_requests/\d+$#', $url, $m ) ) {
		pr_links_fail( '--web-url does not look like a GitLab MR URL' );
	}
	$repo = $m[1];
	if ( $a['in-diff'] ) {
		$h = sha1( $path );
		echo "diff: {$url}/diffs#{$h}  (file in MR diff; go to line {$start})\n";
	}
	$rng = "L{$start}" . ( $end ? "-{$end}" : '' );
	echo "blob: {$repo}/-/blob/{$a['sha']}/{$enc_path}#{$rng}\n";
}

exit( 0 );
