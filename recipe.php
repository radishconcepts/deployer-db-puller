<?php
/**
 * `dep pull:db` - pull a remote database into the local environment and strip personal data.
 *
 * Included from deploy.php. The data-cleaning logic lives in the reusable
 * {@see \Radishconcepts\Deployer\Wp\Sanitizer} class; this file only wires it into Deployer.
 */

namespace Deployer;

use Radishconcepts\Deployer\Wp\Sanitizer;
use Radishconcepts\Deployer\Wp\SanitizeMode;
use Symfony\Component\Console\Input\InputOption;

// Deployer runs tasks in worker subprocesses that don't always have the consuming project's
// Composer PSR-4 mapping for this package registered, so load our classes explicitly here.
require_once __DIR__ . '/src/SanitizeMode.php';
require_once __DIR__ . '/src/Sanitizer.php';

// WP-CLI binary on the remote hosts (Hypernode/our servers expose `wp` globally).
set( 'bin/wp', 'wp' );

// WP-CLI binary in the local environment. Use the global `wp`, NOT vendor/bin/wp:
// this project itself requires wp-cli/wp-cli, which makes the vendored binary's fallback
// autoloader collide and fail to register core commands (option/db/search-replace/...).
set( 'local/wp', 'wp' );

// Where the temporary dump is written. Remote: inside the release; local: the gitignored tmp dir.
set( 'db_dump/remote', '{{current_path}}/db-pull-{{hostname}}.sql.gz' );
set( 'db_dump/local', 'tmp/db-pull.sql.gz' );

// Charset forced on both the export (mysqldump) and import (mysql) connections. utf8mb4 prevents
// "Duplicate entry '?'" errors where multibyte values (e.g. SearchWP tokens) get mangled to '?' by
// a latin1 connection and then collide on a unique key. Set '' to skip the flag entirely.
set( 'db/charset', 'utf8mb4' );

// Process timeout (seconds) for the heavy DB steps: export, import, search-replace and sanitize.
// Deployer's default ({{default_timeout}}) is too short for large databases. Set 0 (or null) to
// disable the timeout entirely.
set( 'db/timeout', 1800 );

// Multisite: restrict the pull to a SINGLE subsite's own tables ({{prefix}}{id}_*, e.g. wp_3_*).
// This is the default answer to the interactive prompt shown when the SOURCE is multisite; leave
// empty to pull the full database (all sites + network tables). NOTE: this targets subsites
// (blog ID >= 2). The main site (ID 1) has no numeric table prefix, so use a full pull for it.
set( 'db/site_id', '' );

// Users that must NOT be anonymized (so you can still log in locally). Each entry may be:
// a full e-mail (floris@radishconcepts.com), an @domain (@radishconcepts.com), or a numeric ID (1).
// Their original password hash is kept; use `wp user update` locally if you need to set one.
set( 'sanitize/keep_users', [ '@radishconcepts.com' ] );

// Data categories offered in the interactive checklist (all pre-selected).
set( 'sanitize/categories', [ 'gf', 'users', 'comments', 'woocommerce', 'pronamic' ] );

// Explicit local site URL. Leave empty to auto-detect (DB, then wp-config files). Set this when
// auto-detection can't find it, e.g. `set( 'local/url', 'https://example.test' );`.
set( 'local/url', '' );

// Local wp-config files scanned for the site URL when the local DB is empty (wp option get home
// returns nothing). Constants are read in order: WP_HOME, WP_SITEURL, then DOMAIN_CURRENT_SITE
// (multisite, scheme prepended). wp-cli's `config get` doesn't follow includes, hence we parse.
set( 'local/config_files', [ 'app/www/wp-config-local.php', 'app/www/wp-config.php', 'wp-config-local.php', 'wp-config.php' ] );

option( 'dry-run', null, InputOption::VALUE_NONE, 'Show what pull:db would do, without changing anything' );
option( 'mode', null, InputOption::VALUE_REQUIRED, 'Sanitize mode: delete|anonymize (skips the prompt when set)' );

desc( 'Pull the database from a remote environment into the local environment' );
task( 'pull:db', function () {
	$source = currentHost()->getAlias();
	$dryRun = (bool) input()->getOption( 'dry-run' );

	// The destination is ALWAYS the local environment (we only ever import via runLocally()),
	// so production can never be overwritten by this task. Guard against selecting nothing useful.
	if ( ! in_array( $source, [ 'prod', 'staging' ], true ) ) {
		throw new \RuntimeException( "Select a source host: `dep pull:db prod` or `dep pull:db staging`." );
	}

	// --- Ask what to clean, up front ---------------------------------------------------------
	$categories = pull_db_ask_categories();
	$mode       = pull_db_ask_mode( $categories );

	// Both sides can run a different WP-CLI major, so each gets its own command prefix.
	$remoteWp = pull_db_remote_wp();
	$localWp  = pull_db_local_wp();

	// Multisite only: offer to pull a single subsite instead of the whole network.
	$remoteIsMultisite = trim( (string) run( "cd {{current_path}} && $remoteWp config get MULTISITE 2>/dev/null || true" ) ) !== '';
	$siteId            = pull_db_ask_site_id( $remoteIsMultisite );

	$keepUsers  = (array) get( 'sanitize/keep_users' );
	$remoteDump = parse( '{{db_dump/remote}}' );
	$localDump  = parse( '{{db_dump/local}}' );

	// Resolve the from/to URLs automatically (wp-config-local.php is gitignored, so never hardcode).
	// The local target is resolved from config too, so it works even when the local DB is still empty.
	$fromUrl = trim( (string) run( "cd {{current_path}} && $remoteWp option get home" ) );
	$toUrl   = pull_db_local_url( $localWp );

	info( "Source ($source): <comment>$fromUrl</comment>" );
	info( "Target (local):   <comment>" . ( $toUrl !== '' ? $toUrl : '(unknown - set local/url)' ) . '</comment>' );

	if ( $toUrl === '' ) {
		throw new \RuntimeException(
			"Could not determine the local site URL (empty DB and no WP_HOME/DOMAIN_CURRENT_SITE in the "
			. "configured wp-config files). Set it explicitly: set( 'local/url', 'https://example.test' );"
		);
	}

	$isMultisite = trim( (string) runLocally( "$localWp config get MULTISITE || true" ) ) !== '';
	$networkFlag = $isMultisite ? ' --network' : '';

	$charset     = trim( (string) get( 'db/charset' ) );
	$charsetFlag = $charset !== '' ? ' --default-character-set=' . escapeshellarg( $charset ) : '';

	// null disables the timeout (Symfony Process), any positive int caps it; 0/empty also means off.
	$dbTimeoutRaw = get( 'db/timeout' );
	$dbTimeout    = ( $dbTimeoutRaw === null || (int) $dbTimeoutRaw <= 0 ) ? null : (int) $dbTimeoutRaw;

	// When a subsite is chosen, resolve its actual tables on the source and restrict the export to
	// them (empty $siteId = full DB, so no --tables flag). Done up front so the dry-run can show it.
	$sitePattern = '';
	$siteTables  = [];
	if ( $siteId !== '' ) {
		[ $sitePattern, $siteTables ] = pull_db_site_tables( $siteId, $remoteWp );
		if ( $siteTables === [] ) {
			throw new \RuntimeException(
				"No tables found for site ID $siteId (pattern '$sitePattern') on '$source'. The main site "
				. "(ID 1) has no numeric table prefix, so use a full pull (blank site ID) for it."
			);
		}
		info( "Pulling only site ID <comment>$siteId</comment> (" . count( $siteTables ) . " tables matching '$sitePattern')" );
	}
	$exportTablesFlag = $siteTables === [] ? '' : ' --tables=' . escapeshellarg( implode( ',', $siteTables ) );

	if ( $dryRun ) {
		writeln( '' );
		writeln( '<info>DRY RUN</info> - no changes will be made. Planned steps:' );
		if ( $siteId !== '' ) {
			writeln( "  1. Export on '$source':  {{bin/wp}} db export (only site $siteId: " . count( $siteTables ) . " tables matching '$sitePattern') | gzip > {{db_dump/remote}}" );
		} else {
			writeln( "  1. Export on '$source':  {{bin/wp}} db export -$charsetFlag | gzip > {{db_dump/remote}}" );
		}
		writeln( "  2. Download dump to:     {{db_dump/local}}" );
		writeln( "  3. Import locally:       {{local/wp}} db import -$charsetFlag" );
		writeln( "  4. Search-replace:       $fromUrl -> $toUrl --all-tables$networkFlag" );
		if ( $isMultisite ) {
			$fromHost = (string) parse_url( $fromUrl, PHP_URL_HOST );
			$toHost   = (string) parse_url( $toUrl, PHP_URL_HOST );
			writeln( "                           + host $fromHost -> $toHost (multisite wp_site/wp_blogs)" );
		}
		writeln( "  5. Sanitize (mode: {$mode->value}): " . ( $categories === [] ? 'nothing' : implode( ', ', array_map( 'Deployer\pull_db_category_label', $categories ) ) ) );
		writeln( '     Keep users matching:  ' . implode( ', ', $keepUsers ) );
		writeln( '' );
		warning( 'Dry run complete. Re-run without --dry-run to execute.' );
		return;
	}

	if ( ! askConfirmation( "This OVERWRITES your local database with the one from '$source'. Continue?", false ) ) {
		warning( 'Aborted.' );
		return;
	}

	try {
		// 1. Export + gzip on the source host. pipefail: otherwise gzip's exit code hides a failed
		// export and we would import an empty dump.
		writeln( ' - Exporting remote database' );
		run( "set -o pipefail; cd {{current_path}} && $remoteWp db export -$exportTablesFlag$charsetFlag | gzip > $remoteDump", [ 'timeout' => $dbTimeout ] );

		// 2. Download the dump to the local tmp dir (rsync won't create the target dir itself).
		writeln( ' - Downloading dump' );
		runLocally( 'mkdir -p ' . escapeshellarg( dirname( $localDump ) ) );
		download( $remoteDump, $localDump );
	} finally {
		// 3. Always clean up the remote dump, even when the export/download failed.
		run( "rm -f $remoteDump" );
	}

	// 4. Import into the local database.
	writeln( ' - Importing into local database' );
	runLocally( "set -o pipefail; gunzip -c $localDump | $localWp db import -$charsetFlag", [ 'timeout' => $dbTimeout ] );
	runLocally( "rm -f $localDump" );

	// 5. Search-replace the URLs (works for single-site and multisite).
	writeln( ' - Replacing URLs' );
	$replace = function ( string $from, string $to ) use ( $localWp, $networkFlag, $dbTimeout ): void {
		if ( $from === '' || $to === '' || $from === $to ) {
			return;
		}
		runLocally( "$localWp search-replace " . escapeshellarg( $from ) . ' ' . escapeshellarg( $to )
			. " --all-tables --skip-columns=guid --report-changed-only$networkFlag", [ 'timeout' => $dbTimeout ] );
	};

	$replace( $fromUrl, $toUrl );

	// On multisite the wp_site/wp_blogs tables store the bare host (no scheme), so the URL replace
	// above doesn't touch them and DOMAIN_CURRENT_SITE no longer matches a site (later wp commands
	// can't bootstrap). Map the bare host too. NOTE: this assumes all blogs share one host
	// (subdirectory multisite). Subdomain networks need a per-blog replace (not handled here).
	if ( $isMultisite ) {
		$replace( (string) parse_url( $fromUrl, PHP_URL_HOST ), (string) parse_url( $toUrl, PHP_URL_HOST ) );
	}

	// 6. Sanitize personal data per chosen category.
	writeln( " - Sanitizing personal data (mode: {$mode->value})" );
	$prefix    = trim( (string) runLocally( "$localWp config get table_prefix" ) );
	$sanitizer = new Sanitizer( $localWp, $prefix, $dbTimeout );
	foreach ( $categories as $category ) {
		$sanitizer->sanitize( $category, $mode, $keepUsers );
	}

	info( 'Database pulled and sanitized successfully.' );
} );
// This task orchestrates the source host and local commands itself; do not run it implicitly on all hosts.
task( 'pull:db' )->limit( 1 );

/**
 * PHP passed to WP-CLI 3+ through --exec, so it keeps loading its own classes.
 *
 * A project that loads its Composer autoloader in wp-config.php and has wp-cli/wp-cli 2.x in vendor
 * puts that autoloader in front of WP-CLI's own. WP-CLI 3 then asks for Mustache\Loader, gets the
 * Mustache 2 file and dies with "Cannot redeclare interface Mustache_Loader". This remembers the
 * autoloaders from right before wp-config.php loads (WP-CLI registers its own after --exec runs) and
 * puts them first again for WP-CLI's own namespaces.
 * It travels on the command line because this package is not installed on the source host.
 */
const PULL_DB_WP_AUTOLOAD_GUARD = <<<'PHP'
$own = [];
$guard = static function ( $class ) use ( &$own ) {
	if ( ! preg_match( '/^(Mustache|WP_CLI|cli)\\\\/', $class ) ) {
		return;
	}
	foreach ( $own as $load ) {
		$load( $class );
		if ( class_exists( $class, false ) || interface_exists( $class, false ) || trait_exists( $class, false ) ) {
			return;
		}
	}
};
$first = static function () use ( $guard ) {
	spl_autoload_unregister( $guard );
	spl_autoload_register( $guard, true, true );
};
WP_CLI::add_hook( 'before_wp_config_load', static function () use ( &$own ) {
	$own = spl_autoload_functions();
} );
WP_CLI::add_hook( 'after_wp_config_load', $first );
WP_CLI::add_hook( 'after_wp_load', $first );
PHP;

/** MySQL client binaries WP-CLI looks up in PATH. */
const PULL_DB_MYSQL_BINARIES = [ 'mysql', 'mysqldump', 'mariadb', 'mariadb-dump' ];

/** WP-CLI command prefix for the source host. */
function pull_db_remote_wp(): string
{
	$version = (string) run( 'cd {{current_path}} && {{bin/wp}} --version' );

	return parse( '{{bin/wp}}' ) . pull_db_wp_flags( $version );
}

/** WP-CLI command prefix for the local environment. */
function pull_db_local_wp(): string
{
	$wp    = parse( '{{local/wp}}' );
	$flags = pull_db_wp_flags( (string) runLocally( "$wp --version" ) );

	return $flags === '' ? $wp : pull_db_mysql_path_prefix() . $wp . $flags;
}

/** Extra flags for this WP-CLI version: the autoload guard from 3.0 on, nothing for 2.x. */
function pull_db_wp_flags( string $versionOutput ): string
{
	$isV3 = preg_match( '/WP-CLI (\d+)\./', $versionOutput, $m ) && (int) $m[1] >= 3;

	return $isV3 ? ' --exec=' . escapeshellarg( PULL_DB_WP_AUTOLOAD_GUARD ) : '';
}

/**
 * WP-CLI 3 puts the full path of the MySQL client in its shell commands without quoting it, which
 * breaks on a path with a space (Laravel Herd: "~/Library/Application Support/Herd/bin"). Link those
 * binaries from a temporary directory and return a `PATH=... ` prefix, or '' when not needed.
 */
function pull_db_mysql_path_prefix(): string
{
	$links = [];
	foreach ( PULL_DB_MYSQL_BINARIES as $name ) {
		$binary = trim( (string) runLocally( "command -v $name || true" ) );
		if ( preg_match( '/\s/', $binary ) ) {
			$links[ $name ] = $binary;
		}
	}
	if ( $links === [] ) {
		return '';
	}

	$dir = trim( (string) runLocally( 'mktemp -d' ) );
	register_shutdown_function( static function () use ( $dir, $links ): void {
		foreach ( array_keys( $links ) as $name ) {
			@unlink( "$dir/$name" );
		}
		@rmdir( $dir );
	} );
	foreach ( $links as $name => $binary ) {
		runLocally( 'ln -s ' . escapeshellarg( $binary ) . ' ' . escapeshellarg( "$dir/$name" ) );
	}

	return 'PATH=' . escapeshellarg( $dir ) . ':"$PATH" ';
}

/** Display labels for the category slugs; unknown slugs fall back to ucfirst(). Slugs stay lowercase. */
const PULL_DB_CATEGORY_LABELS = [
	'gf'          => 'Gravity Forms',
	'users'       => 'Users',
	'comments'    => 'Comments',
	'woocommerce' => 'WooCommerce',
	'pronamic'    => 'Pronamic',
];

/** Human-readable label for a category slug. */
function pull_db_category_label( string $slug ): string
{
	return PULL_DB_CATEGORY_LABELS[ $slug ] ?? ucfirst( $slug );
}

/**
 * Ask which data categories to sanitize. All are pre-selected; type comma-separated numbers to
 * deselect (keep) those, blank keeps everything selected.
 *
 * Built on Deployer's free-text ask(), NOT a raw QuestionHelper->ask(): in a Deployer worker, ask()
 * proxies the prompt to the master's TTY and blocks (see the isWorker() branch in functions.php),
 * whereas a raw ask() returns its default immediately. askChoice()'s default must be a single key,
 * so it can't pre-select everything; building the list ourselves keeps the "blank = all" default.
 *
 * @return list<string>
 */
function pull_db_ask_categories(): array
{
	$choices = array_values( (array) get( 'sanitize/categories' ) );
	if ( $choices === [] ) {
		return [];
	}

	// Print the list with plain writeln(); only the short ask() line gets Deployer's <question>
	// styling (cyan background), so the whole list isn't highlighted.
	writeln( 'Which data should be sanitized? (all selected by default)' );
	foreach ( $choices as $i => $slug ) {
		writeln( sprintf( '  [%d] %s', $i, pull_db_category_label( $slug ) ) );
	}

	$answer = ask( 'Comma-separated numbers to deselect, blank = all', null );
	if ( $answer === null || trim( $answer ) === '' ) {
		return $choices;
	}

	// Collect the indexes to deselect (digits only; ignore stray tokens).
	$deselect = [];
	foreach ( explode( ',', $answer ) as $token ) {
		$token = trim( $token );
		if ( $token !== '' && ctype_digit( $token ) ) {
			$deselect[] = (int) $token;
		}
	}

	$kept = [];
	foreach ( $choices as $i => $slug ) {
		if ( ! in_array( $i, $deselect, true ) ) {
			$kept[] = $slug;
		}
	}

	return $kept;
}

/** Resolve the sanitize mode: honor --mode, otherwise ask (only when a mode-sensitive category is chosen). */
function pull_db_ask_mode( array $categories ): SanitizeMode
{
	$override = (string) input()->getOption( 'mode' );
	if ( $override !== '' ) {
		return SanitizeMode::tryFrom( $override )
			?? throw new \RuntimeException( "Invalid --mode '$override'. Use 'delete' or 'anonymize'." );
	}

	// gf is always truncated and users are always anonymized; only these categories care about mode.
	if ( array_intersect( $categories, Sanitizer::MODE_SENSITIVE ) === [] ) {
		return SanitizeMode::Delete;
	}

	// Numbered choices ([0] delete, [1] anonymize) with 0 (delete) as the default.
	$choice = askChoice( 'How should personal data be sanitized?', [ 'delete', 'anonymize' ], 0 );

	return SanitizeMode::from( (string) $choice );
}

/**
 * Multisite only: ask which single subsite to pull. Blank pulls the full database (all sites +
 * network tables). The `db/site_id` config value is offered as the default. Returns '' for a full
 * pull; otherwise the numeric blog ID as a string. Single-site installs never prompt.
 */
function pull_db_ask_site_id( bool $remoteIsMultisite ): string
{
	if ( ! $remoteIsMultisite ) {
		return '';
	}

	$default = trim( (string) get( 'db/site_id' ) );
	$answer  = trim( (string) ask( 'Pull a single site by blog ID? (blank = full database / all sites)', $default !== '' ? $default : null ) );

	if ( $answer === '' ) {
		return '';
	}

	if ( ! ctype_digit( $answer ) ) {
		throw new \RuntimeException( "Invalid site ID '$answer'. Use a numeric blog ID (e.g. 3), or leave blank for a full pull." );
	}

	return $answer;
}

/**
 * Resolve, on the source host, the actual table names belonging to a subsite: everything matching
 * {prefix}{id}_* (e.g. wp_3_posts, wp_3_options and any plugin tables). Returns [ pattern, tables ].
 * The list is empty for the main site (ID 1, no numeric prefix) or a non-existent ID.
 *
 * @return array{0: string, 1: list<string>}
 */
function pull_db_site_tables( string $siteId, string $remoteWp ): array
{
	$prefix  = trim( (string) run( "cd {{current_path}} && $remoteWp config get table_prefix" ) );
	$pattern = $prefix . $siteId . '_*';

	// `wp db tables <glob>` needs --all-tables to match beyond the base prefix scope; default (list)
	// output is one table per line. --scope defaults are irrelevant once an explicit glob is given.
	$out    = (string) run( "cd {{current_path}} && $remoteWp db tables " . escapeshellarg( $pattern ) . ' --all-tables' );
	$tables = array_values( array_filter( array_map( 'trim', preg_split( '/\s+/', $out ) ?: [] ) ) );

	return [ $pattern, $tables ];
}

/**
 * Resolve the local site URL (the search-replace target). Tries, in order: the `local/url` override,
 * `wp option get home` (authoritative once the DB is populated), then the configured wp-config files.
 * Returns '' when nothing matches, so the caller can fail with a clear message.
 */
function pull_db_local_url( string $localWp ): string
{
	$override = trim( (string) get( 'local/url' ) );
	if ( $override !== '' ) {
		return rtrim( $override, '/' );
	}

	// Authoritative once the local DB has been imported/populated; empty on a fresh, empty DB.
	$url = trim( (string) runLocally( "$localWp option get home 2>/dev/null || true" ) );
	if ( $url !== '' ) {
		return rtrim( $url, '/' );
	}

	// Empty local DB: derive the URL from wp-config, which describes the environment regardless of DB.
	foreach ( (array) get( 'local/config_files' ) as $file ) {
		$url = pull_db_url_from_config( (string) $file );
		if ( $url !== '' ) {
			return $url;
		}
	}

	return '';
}

/**
 * Read a site URL from a single wp-config file by scanning its define()s. Looks for WP_HOME, then
 * WP_SITEURL, then DOMAIN_CURRENT_SITE (multisite, https prepended). Returns '' if the file is
 * absent or none are defined. wp-cli's `config get` doesn't follow includes, so we parse the text.
 */
function pull_db_url_from_config( string $file ): string
{
	$path = parse( $file );
	if ( trim( (string) runLocally( 'test -f ' . escapeshellarg( $path ) . ' && echo 1 || true' ) ) !== '1' ) {
		return '';
	}

	$contents = (string) runLocally( 'cat ' . escapeshellarg( $path ) );

	foreach ( [ 'WP_HOME', 'WP_SITEURL' ] as $const ) {
		if ( preg_match( '/define\s*\(\s*[\'"]' . $const . '[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $contents, $m ) ) {
			return rtrim( $m[1], '/' );
		}
	}

	if ( preg_match( '/define\s*\(\s*[\'"]DOMAIN_CURRENT_SITE[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $contents, $m ) ) {
		return 'https://' . rtrim( $m[1], '/' );
	}

	return '';
}
