<?php
/**
 * Minimal service container.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Lazily builds and shares services by id.
 */
final class Container {
	/** @var array<string, callable> */
	private $factories = array();

	/** @var array<string, mixed> */
	private $instances = array();

	/**
	 * Registers a factory. The factory receives the container.
	 *
	 * @param string   $id      Service id.
	 * @param callable $factory Factory.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Drops a built instance so the next get() runs its factory again.
	 *
	 * @param string $id Service id.
	 */
	public function forget( string $id ): void {
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether a service is registered.
	 *
	 * @param string $id Service id.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Returns the shared service instance.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 * @throws \InvalidArgumentException When the id is unknown.
	 */
	public function get( string $id ) {
		if ( ! array_key_exists( $id, $this->instances ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Unknown service "%s".', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		}
		return $this->instances[ $id ];
	}
}
