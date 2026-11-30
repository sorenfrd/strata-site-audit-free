<?php
/**
 * Serves Strata's own redirects.
 *
 * @package Strata
 */

namespace Strata\Frontend;

defined( 'ABSPATH' ) || exit;

use Strata\Repository\StrataRedirectRepository;

/**
 * The only front-end code Strata loads, and only when Strata redirects exist.
 */
final class RedirectHandler {
	/**
	 * Hooks the handler when the redirect table has rows.
	 */
	public static function register(): void {
		if ( get_option( StrataRedirectRepository::FLAG ) ) {
			add_action( 'template_redirect', array( self::class, 'maybe_redirect' ), 1 );
		}
	}

	/**
	 * Redirects the current request when it matches.
	 */
	public static function maybe_redirect(): void {
		$target = self::resolve( self::request_uri() );
		if ( null === $target ) {
			return;
		}
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = (string) wp_parse_url( $target['url'], PHP_URL_HOST );
		if ( '' === $host || $host === $home ) {
			wp_safe_redirect( $target['url'], $target['code'], 'Strata' );
		} else {
			wp_redirect( $target['url'], $target['code'], 'Strata' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admins deliberately created an external redirect.
		}
		exit;
	}

	/**
	 * The request URI as the browser sent it, escapes intact (sanitize_text_field() would strip %C3%A9 and look
	 * up /caf for /café). It is only compared with stored paths through a prepared query, never printed.
	 */
	public static function request_uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; control characters are dropped next.
		return (string) preg_replace( '/[\x00-\x1f\x7f]/', '', $uri );
	}

	/**
	 * Looks up the redirect for a request and counts the hit. Null when there is none.
	 *
	 * @param string $request_uri Request URI.
	 * @return array{id:int,url:string,code:int}|null
	 */
	public static function resolve( string $request_uri ): ?array {
		$target = self::target_for( $request_uri );
		if ( null !== $target ) {
			( new StrataRedirectRepository() )->hit( $target['id'] );
		}
		return $target;
	}

	/**
	 * Absolute target and status for a request URI, or null.
	 *
	 * @param string $request_uri Request URI.
	 * @return array{id:int,url:string,code:int}|null
	 */
	public static function target_for( string $request_uri ): ?array {
		// match() normalizes: query string and the home sub-path are dropped.
		$row = ( new StrataRedirectRepository() )->match( $request_uri );
		if ( ! $row ) {
			return null;
		}
		$target = (string) $row['target'];
		if ( ! preg_match( '#^https?://#i', $target ) ) {
			$target = home_url( '/' . ltrim( $target, '/' ) );
		}
		return array(
			'id'   => (int) $row['id'],
			'url'  => $target,
			'code' => (int) $row['code'],
		);
	}
}
