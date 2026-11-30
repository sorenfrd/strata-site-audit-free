<?php
/**
 * WP-CLI commands.
 *
 * @package Strata
 */

namespace Strata\Cli;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Container;

/**
 * Audit your site from the command line.
 */
class Command {
	/** @var Container */
	protected $c;

	/** @var callable */
	protected $out;

	/**
	 * @param Container|null $c   Container.
	 * @param callable|null  $out fn( string $type, mixed $message ); types: line, success, warning, error, data, table.
	 */
	public function __construct( ?Container $c = null, ?callable $out = null ) {
		$this->c   = $c ?? \Strata\Core\Plugin::container();
		$this->out = $out ?? array( $this, 'wp_cli_out' );
	}

	/**
	 * Starts a scan.
	 *
	 * ## OPTIONS
	 *
	 * [--modules=<modules>]
	 * : Comma-separated module ids. Defaults to all.
	 *
	 * [--wait]
	 * : Run the whole scan now instead of in the background.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function scan( $args, $assoc_args ): void {
		unset( $args );
		$modules = isset( $assoc_args['modules'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['modules'] ) ) ) : array();
		$runner  = $this->c->get( 'runner' );
		try {
			$id = $runner->start( array_values( $modules ), '', 'cli' );
		} catch ( \RuntimeException $e ) {
			$this->say( 'error', $e->getMessage() . '. Run "wp strata resume" to finish it here, or "wp strata cancel".' );
			return;
		} catch ( \Throwable $e ) {
			$this->say( 'error', $e->getMessage() );
			return;
		}
		if ( empty( $assoc_args['wait'] ) ) {
			$this->say( 'success', sprintf( 'Scan %d queued. It runs in the background.', $id ) );
			return;
		}
		$runner->run_to_completion( $id );
		$scan   = $runner->status( $id );
		$counts = $this->c->get( 'findings' )->counts( $id );
		$total  = 0;
		foreach ( $counts as $by_sev ) {
			$total += array_sum( $by_sev );
		}
		$this->say(
			'success',
			sprintf(
				/* translators: 1: scan id, 2: scan status such as done, 3: number of open findings */
				__( 'Scan %1$d %2$s. This scan found %3$d open findings.', 'strata-site-audit' ),
				$id,
				$scan ? $scan['status'] : 'finished',
				$total
			)
		);
	}

	/**
	 * Shows the current or latest scan.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$scan = $this->c->get( 'scans' )->current() ?? $this->c->get( 'scans' )->latest();
		if ( ! $scan ) {
			$this->say( 'line', 'No scans yet. Run: wp strata scan --wait' );
			return;
		}
		$status = $this->c->get( 'runner' )->status( (int) $scan['id'] );
		$this->say(
			'line',
			sprintf(
				'Scan %d: %s%s. Current module: %s. Items queued: %d.',
				$status['id'],
				$status['status'],
				$status['stalled'] ? ' (stalled, run wp strata resume)' : '',
				$status['progress']['current'] ?? 'none',
				$status['queued']
			)
		);
	}

	/**
	 * Continues the open scan in this process (useful when WP-Cron is disabled or stuck).
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function resume( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$scan = $this->c->get( 'scans' )->current();
		if ( ! $scan ) {
			$this->say( 'error', 'No open scan to resume.' );
			return;
		}
		$runner = $this->c->get( 'runner' );
		if ( ! $runner->resume( (int) $scan['id'] ) ) {
			$this->say( 'error', sprintf( 'Scan %d has already finished.', (int) $scan['id'] ) );
			return;
		}
		$runner->run_to_completion( (int) $scan['id'] );
		$this->say( 'success', sprintf( 'Scan %d %s.', (int) $scan['id'], $runner->status( (int) $scan['id'] )['status'] ) );
	}

	/**
	 * Cancels the open scan.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function cancel( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		$scan = $this->c->get( 'scans' )->current();
		if ( ! $scan ) {
			$this->say( 'error', 'No open scan to cancel.' );
			return;
		}
		if ( ! $this->c->get( 'runner' )->cancel( (int) $scan['id'] ) ) {
			$this->say( 'error', sprintf( 'Scan %d has already finished.', (int) $scan['id'] ) );
			return;
		}
		$this->say( 'success', sprintf( 'Scan %d canceled.', (int) $scan['id'] ) );
	}

	/**
	 * Lists findings from the latest completed scan.
	 *
	 * ## OPTIONS
	 *
	 * [--severity=<severity>]
	 * : critical, warning, notice or info.
	 *
	 * [--scanner=<scanner>]
	 * : Module id.
	 *
	 * [--status=<status>]
	 * : open, fixed or ignored. Default open.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--limit=<n>]
	 * : Most rows to list. Default 1000; a warning says when more exist.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function findings( $args, $assoc_args ): void {
		unset( $args );
		$view = $this->current_view();
		if ( null === $view ) {
			$this->say( 'error', 'No completed scan yet.' );
			return;
		}
		$filters = array( 'view' => $view );
		$status  = (string) ( $assoc_args['status'] ?? 'open' );
		if ( 'all' !== $status ) {
			$filters['status'] = $status;
		}
		foreach ( array( 'severity', 'scanner' ) as $key ) {
			if ( ! empty( $assoc_args[ $key ] ) ) {
				$filters[ $key ] = (string) $assoc_args[ $key ];
			}
		}
		$rows  = array();
		$limit = max( 1, (int) ( $assoc_args['limit'] ?? 1000 ) );
		$page  = $this->c->get( 'findings' )->query( $filters, 1, $limit );
		foreach ( $page['items'] as $f ) {
			$rows[] = array(
				'id'       => $f->id,
				'rule'     => $f->rule,
				'severity' => $f->severity,
				'title'    => $f->title,
				'reach'    => $f->reach,
				'status'   => $f->status,
				'scanner'  => $f->scanner,
			);
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'json' === $format ) {
			$this->say( 'data', (string) wp_json_encode( $rows ) );
		} else {
			$this->say(
				'table',
				array(
					'format' => $format,
					'rows'   => $rows,
					'fields' => array( 'id', 'severity', 'rule', 'title', 'reach', 'status' ),
				)
			);
		}
		$total = (int) ( $page['total'] ?? count( $rows ) );
		if ( $total > count( $rows ) ) {
			$this->say( 'warning', sprintf( 'Showing %d of %d findings. Raise --limit or narrow the filters to see the rest.', count( $rows ), $total ) );
		}
	}

	/**
	 * Applies a fix to a finding.
	 *
	 * ## OPTIONS
	 *
	 * <finding-id>
	 * : Finding id.
	 *
	 * [--type=<type>]
	 * : Fix type. Defaults to the finding's suggested fix.
	 *
	 * [--target=<url>]
	 * : Target for add-redirect or new link for replace-link.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function fix( $args, $assoc_args ): void {
		$id      = (int) ( $args[0] ?? 0 );
		$finding = $this->c->get( 'findings' )->get( $id );
		if ( null === $finding ) {
			$this->say( 'error', 'Finding not found.' );
			return;
		}
		$type = (string) ( $assoc_args['type'] ?? $finding->fix_type );
		if ( '' === $type ) {
			$this->say( 'error', 'This finding has no automatic fix. Use --type=ignore to hide it.' );
			return;
		}
		$target = (string) ( $assoc_args['target'] ?? '' );
		$result = $this->c->get( 'fixes' )->apply(
			$id,
			$type,
			array(
				'target'  => $target,
				'new_url' => $target,
			)
		);
		if ( ! $result->ok ) {
			$this->say( 'error', $result->message );
			return;
		}
		$this->say( 'success', sprintf( '%s Undo with: wp strata undo %d', $result->message, $result->action_id ) );
	}

	/**
	 * Undoes a fix.
	 *
	 * ## OPTIONS
	 *
	 * <action-id>
	 * : Action id from the fix output or the Activity screen.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function undo( $args, $assoc_args ): void {
		unset( $assoc_args );
		// A long record (a queue of images) is undone a part at a time: carry on while each call leaves less.
		$left = PHP_INT_MAX;
		do {
			$before = $left;
			$result = $this->c->get( 'fixes' )->undo( (int) ( $args[0] ?? 0 ) );
			$left   = (int) ( $result->details['remaining'] ?? 0 );
		} while ( $result->ok && $left > 0 && $left < $before );
		$this->say( $result->ok ? 'success' : 'error', $result->message );
	}

	/**
	 * Where a CLI export may be written: inside the uploads folder only, the one place a plugin may write files
	 * (WordPress.org rule). A bare name goes to uploads/strata-site-audit/, which is created; a path is taken as
	 * given when it resolves inside uploads. Null for anything else, including a path that climbs out with "..".
	 *
	 * @param string $file File name or path as typed.
	 * @return string|null Absolute path, or null when it is not allowed.
	 */
	public static function output_path( string $file ): ?string {
		$file = trim( $file );
		if ( '' === $file ) {
			return null;
		}
		$uploads = rtrim( wp_normalize_path( (string) wp_get_upload_dir()['basedir'] ), '/' );
		if ( '' === $uploads ) {
			return null;
		}
		$file = wp_normalize_path( $file );
		if ( false === strpos( $file, '/' ) ) {
			$dir = $uploads . '/strata-site-audit';
			if ( ! wp_mkdir_p( $dir ) ) {
				return null;
			}
			return $dir . '/' . $file;
		}
		if ( '/' !== $file[0] && ! preg_match( '#^[A-Za-z]:/#', $file ) ) {
			$file = $uploads . '/' . $file;
		}
		// Collapse "." and ".." without touching the disk, so a path that climbs out of uploads is seen as such.
		$parts = array();
		foreach ( explode( '/', $file ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $part;
		}
		$path = ( preg_match( '#^[A-Za-z]:/#', $file ) ? '' : '/' ) . implode( '/', $parts );
		if ( 0 !== strpos( $path . '/', $uploads . '/' ) || $path === $uploads ) {
			return null;
		}
		return $path;
	}

	/**
	 * The sentence a refused --output gets.
	 */
	public static function output_rule(): string {
		/* translators: %s: the uploads folder path. */
		return sprintf( __( 'The output file must be inside the uploads folder (%s). A bare name is written to its strata-site-audit folder.', 'strata-site-audit' ), (string) wp_get_upload_dir()['basedir'] );
	}

	/**
	 * Reports the latest scan: CSV to the terminal, or another format a plan adds.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : csv, or pdf with Strata Pro.
	 * ---
	 * default: csv
	 * ---
	 *
	 * [--output=<file>]
	 * : File to write instead of printing. Needed for pdf. A bare name goes to wp-content/uploads/strata-site-audit/;
	 * a path must be inside the uploads folder.
	 *
	 * @param string[]             $args       Positional.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function report( $args, $assoc_args ): void {
		unset( $args );
		$view   = $this->current_view();
		$format = (string) ( $assoc_args['format'] ?? 'csv' );
		// The handover report is written from what the site holds, so it runs before the first scan too.
		if ( null === $view && 'handover' !== $format ) {
			$this->say( 'error', 'No completed scan yet.' );
			return;
		}
		$scan = null === $view ? 0 : $view->newest();
		if ( 'csv' === $format ) {
			$csv  = \Strata\Rest\ExportController::csv( $view );
			$file = trim( (string) ( $assoc_args['output'] ?? '' ) );
			if ( '' !== $file ) {
				$path = self::output_path( $file );
				if ( null === $path ) {
					$this->say( 'error', self::output_rule() );
					return;
				}
				$file = $path;
				// A file is for a spreadsheet: it starts with the byte order mark, as the download does.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a CLI export, inside the uploads folder (output_path()).
				if ( false === file_put_contents( $file, \Strata\Rest\BaseController::CSV_BOM . $csv ) ) {
					$this->say( 'error', sprintf( 'Could not write %s.', $file ) );
					return;
				}
				$this->say( 'success', sprintf( 'Wrote %s.', $file ) );
				return;
			}
			$this->say( 'data', rtrim( $csv, "\n" ) );
			return;
		}
		/**
		 * Handles a report format other than csv.
		 *
		 * @param array{type:string, message:string}|null $result     Null when no handler took the format.
		 * @param string                                  $format     Requested format.
		 * @param int                                     $scan_id    Scan.
		 * @param array<string, mixed>                    $assoc_args CLI flags.
		 */
		$result = apply_filters( 'strata_cli_report', null, $format, $scan, (array) $assoc_args );
		if ( is_array( $result ) && isset( $result['type'], $result['message'] ) ) {
			$this->say( (string) $result['type'], (string) $result['message'] );
			return;
		}
		$this->say( 'error', sprintf( 'Unknown format "%s". Use csv.', $format ) );
	}

	/**
	 * The current view with areas that are no longer registered left out, or null before the first finished scan.
	 */
	private function current_view(): ?\Strata\Domain\ScanView {
		$view = $this->c->get( 'scans' )->view();
		return null === $view ? null : $view->only( $this->c->get( 'modules' )->ids() );
	}

	/**
	 * Output helper.
	 *
	 * @param string $type    Type.
	 * @param mixed  $message Message.
	 */
	protected function say( string $type, $message ): void {
		( $this->out )( $type, $message );
	}

	/**
	 * Default output through WP-CLI.
	 *
	 * @param string $type    Type.
	 * @param mixed  $message Message.
	 */
	public function wp_cli_out( string $type, $message ): void {
		switch ( $type ) {
			case 'success':
				\WP_CLI::success( (string) $message );
				break;
			case 'warning':
				\WP_CLI::warning( (string) $message );
				break;
			case 'error':
				\WP_CLI::error( (string) $message );
				break;
			case 'table':
				\WP_CLI\Utils\format_items( $message['format'], $message['rows'], $message['fields'] );
				break;
			default:
				\WP_CLI::line( (string) $message );
		}
	}
}
