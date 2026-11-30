<?php
/**
 * Strata's own redirects.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CountableRedirectSource;
use Strata\Contracts\RedirectSourceAdapter;
use Strata\Domain\Redirect;
use Strata\Repository\StrataRedirectRepository;

/**
 * Redirects Strata creates when no redirect plugin is installed.
 */
class StrataRedirectsAdapter implements RedirectSourceAdapter, CountableRedirectSource {
	/** @var StrataRedirectRepository */
	private $repo;

	/**
	 * @param StrataRedirectRepository $repo Repository.
	 */
	public function __construct( StrataRedirectRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'strata';
	}

	/**
	 * Always available.
	 */
	public function is_active(): bool {
		return true;
	}

	/**
	 * Redirects.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array {
		$out = array();
		foreach ( $this->repo->all() as $row ) {
			$out[] = new Redirect( (string) $row['source_path'], (string) $row['target'], (int) $row['code'], false, 'strata', (string) $row['id'], true, admin_url( 'admin.php?page=strata#links?tab=redirects' ) );
		}
		return $out;
	}

	/**
	 * Rule count, made in the table. Every rule of Strata is on and none is a regular expression.
	 *
	 * @param bool $enabled_only Count only the rules that are on.
	 * @param bool $regex_only   Count only the rules whose source is a regular expression.
	 */
	public function count( bool $enabled_only = false, bool $regex_only = false ): int {
		return $regex_only ? 0 : $this->repo->count();
	}

	/**
	 * Writable.
	 */
	public function writable(): bool {
		return true;
	}

	/**
	 * Creates a redirect.
	 *
	 * @param string $from Path.
	 * @param string $to   Target.
	 * @param int    $code Code.
	 */
	public function create( string $from, string $to, int $code ): string {
		return (string) $this->repo->add( $from, $to, $code );
	}

	/**
	 * Changes the target.
	 *
	 * @param string $native_id Id.
	 * @param string $to        Target.
	 */
	public function update_target( string $native_id, string $to ): bool {
		$this->repo->update_target( (int) $native_id, $to );
		return true;
	}

	/**
	 * Deletes a redirect.
	 *
	 * @param string $native_id Id.
	 */
	public function delete( string $native_id ): bool {
		$this->repo->delete( (int) $native_id );
		return true;
	}
}
