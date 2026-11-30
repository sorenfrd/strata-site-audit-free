<?php
/**
 * Recognizes common snippet purposes.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\PhpFacts;

/**
 * Matches PHP facts against data-driven signatures (data/signatures.json).
 */
class SignatureMatcher {
	/** @var array<int,array{id:string,label:string,any:array<int,array<string,string>>}> */
	private $signatures;

	/**
	 * @param array<int,array{id:string,label:string,any:array<int,array<string,string>>}> $signatures Signatures.
	 */
	public function __construct( array $signatures ) {
		$this->signatures = $signatures;
	}

	/**
	 * Loads signatures from JSON.
	 *
	 * @param string $path Path.
	 */
	public static function from_file( string $path ): self {
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
		return new self( is_array( $data ) ? $data : array() );
	}

	/**
	 * Signature ids the facts match, in file order.
	 *
	 * @param PhpFacts $facts Facts.
	 * @return string[]
	 */
	public function match( PhpFacts $facts ): array {
		$out = array();
		foreach ( $this->signatures as $sig ) {
			foreach ( (array) $sig['any'] as $pattern ) {
				if ( $this->matches( $facts, (array) $pattern ) ) {
					$out[] = (string) $sig['id'];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Human label for a signature id.
	 *
	 * @param string $id Id.
	 */
	public function label( string $id ): string {
		foreach ( $this->signatures as $sig ) {
			if ( $sig['id'] === $id ) {
				return (string) $sig['label'];
			}
		}
		return $id;
	}

	/**
	 * One pattern.
	 *
	 * @param PhpFacts              $f Facts.
	 * @param array<string, string> $p Pattern.
	 */
	private function matches( PhpFacts $f, array $p ): bool {
		if ( isset( $p['hook'] ) ) {
			foreach ( $f->hooks_added as $h ) {
				if ( $h['hook'] !== $p['hook'] ) {
					continue;
				}
				if ( isset( $p['callback'] ) && strtolower( (string) $h['callback'] ) !== strtolower( $p['callback'] ) ) {
					continue;
				}
				if ( isset( $p['returns'] ) && (string) $h['returns'] !== $p['returns'] ) {
					continue;
				}
				return true;
			}
			return false;
		}
		if ( isset( $p['remove'] ) ) {
			foreach ( $f->hooks_removed as $h ) {
				if ( $h['hook'] === $p['remove'] && ( ! isset( $p['callback'] ) || strtolower( (string) $h['callback'] ) === strtolower( $p['callback'] ) ) ) {
					return true;
				}
			}
			return false;
		}
		if ( isset( $p['call'] ) ) {
			foreach ( $f->calls as $c ) {
				if ( strtolower( $c['name'] ) === strtolower( $p['call'] ) ) {
					return true;
				}
			}
			return false;
		}
		if ( isset( $p['define'] ) ) {
			foreach ( $f->constants as $c ) {
				if ( $c['name'] === $p['define'] ) {
					return true;
				}
			}
			return false;
		}
		if ( isset( $p['dequeue'] ) ) {
			foreach ( $f->dequeues as $d ) {
				if ( $d['handle'] === $p['dequeue'] ) {
					return true;
				}
			}
		}
		return false;
	}
}
