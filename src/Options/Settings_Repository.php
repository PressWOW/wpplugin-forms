<?php
/**
 * Forms settings persistence.
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Options;

/**
 * Owns Forms settings and the one-shot activation flag.
 */
final class Settings_Repository {

	public const OPTION              = 'pwforms_settings';
	public const AKISMET_ENABLE_FLAG = 'pwforms_auto_enable_akismet';

	/** @var array<string, mixed> */
	public const DEFAULTS = array(
		'akismet_enabled' => false,
		'actions'         => array(),
	);

	/** @var array<string, mixed>|null */
	private ?array $memo = null;

	public function register_hooks(): void {
		add_action( 'added_option', array( $this, 'handle_change' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'handle_update' ), 10, 3 );
		add_action( 'deleted_option', array( $this, 'handle_delete' ) );
	}

	/** @return array<string, mixed> */
	public function all(): array {
		if ( null === $this->memo ) {
			$stored     = get_option( self::OPTION, array() );
			$this->memo = array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
		}

		return $this->memo;
	}

	public function get( string $key, mixed $default_value = null ): mixed {
		$settings      = $this->all();
		$default_value = $default_value ?? ( self::DEFAULTS[ $key ] ?? null );

		return $settings[ $key ] ?? $default_value;
	}

	public function bool( string $key, bool $default_value = false ): bool {
		$value = $this->get( $key, $default_value );

		return is_bool( $value ) ? $value : ( ( is_int( $value ) || is_string( $value ) ) ? rest_sanitize_boolean( $value ) : $default_value );
	}

	/**
	 * @param array<mixed> $default_value Default value.
	 * @return array<mixed>
	 */
	public function array( string $key, array $default_value = array() ): array {
		$value = $this->get( $key, $default_value );

		return is_array( $value ) ? $value : $default_value;
	}

	/** @return array<string, array<string, mixed>> */
	public function action_settings(): array {
		$actions = $this->array( 'actions' );
		$clean   = array();
		foreach ( $actions as $type => $values ) {
			if ( is_string( $type ) && is_array( $values ) ) {
				$clean[ $type ] = $values;
			}
		}

		return $clean;
	}

	/** @return array<string, mixed> */
	public function action( string $type ): array {
		return $this->action_settings()[ $type ] ?? array();
	}

	public function action_value( string $type, string $key, mixed $fallback = null ): mixed {
		$settings = $this->action( $type );

		return $settings[ $key ] ?? $fallback;
	}

	public function is_akismet_enabled(): bool {
		return $this->bool( 'akismet_enabled' );
	}

	/**
	 * Sanitize repository-owned fixed fields while preserving contributed and future keys.
	 *
	 * @param array<string, array<string, mixed>>|null $actions Sanitized action namespaces.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input, ?array $actions = null ): array {
		$input = is_array( $input ) ? $input : array();
		$raw   = $input['akismet_enabled'] ?? false;
		$known = array(
			'akismet_enabled' => rest_sanitize_boolean( is_scalar( $raw ) ? $raw : false ),
			'actions'         => null === $actions ? $this->action_settings() : $actions,
		);

		return array_merge( $this->stored(), $known );
	}

	public function update( string $key, mixed $value ): bool {
		$settings         = $this->all();
		$settings[ $key ] = $value;

		return update_option( self::OPTION, $settings, false );
	}

	/** @param array<string, mixed> $settings Fully sanitized settings. */
	public function replace( array $settings ): bool {
		return update_option( self::OPTION, $settings, false );
	}

	public function mark_akismet_auto_enable(): bool {
		return update_option( self::AKISMET_ENABLE_FLAG, true, false );
	}

	public function consume_akismet_auto_enable(): bool {
		if ( ! get_option( self::AKISMET_ENABLE_FLAG, false ) ) {
			return false;
		}
		delete_option( self::AKISMET_ENABLE_FLAG );

		return true;
	}

	public function handle_change( mixed $option, mixed $value ): void {
		if ( self::OPTION === $option ) {
			$this->memo = array_merge( self::DEFAULTS, is_array( $value ) ? $value : array() );
		}
	}

	public function handle_update( mixed $option, mixed $old_value, mixed $value ): void {
		unset( $old_value );
		$this->handle_change( $option, $value );
	}

	public function handle_delete( mixed $option ): void {
		if ( self::OPTION === $option ) {
			$this->memo = null;
		}
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}
}
