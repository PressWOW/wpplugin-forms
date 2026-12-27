<?php
/**
 * Signed public-render generation authority.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Binds the HTML a visitor saw to initial submission persistence. */
final class Render_Generation_Token {
	private const VERSION = 1;

	/** @param \Closure():string|null $secret_provider Stable signing-secret provider. */
	public function __construct(
		private Response_Schema_Snapshot $snapshots,
		private Embed_Settings_Resolver $embeds,
		private ?\Closure $secret_provider = null,
		private ?\Closure $verified_observer = null
	) {}

	/** Issue an opaque signed token for one exact public placement. */
	public function issue( int $form_id, int $source_id = 0, string $embed_id = '', bool $allow_rendered_host = false ): string {
		$current = $this->capture( $form_id, $source_id, $embed_id, '', $allow_rendered_host );
		if ( is_wp_error( $current ) ) {
			return '';
		}
		return $this->issue_verified( $form_id, $source_id, $embed_id, $current );
	}

	/** Sign an already captured generation without re-reading form or host state. */
	public function issue_verified( int $form_id, int $source_id, string $embed_id, Verified_Render_Generation $current ): string {
		$payload = $this->payload( $form_id, $source_id, $embed_id, $current );
		$json    = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return '';
		}

		$encoded = $this->encode( $json );
		return $encoded . '.' . $this->encode( hash_hmac( 'sha256', $encoded, $this->secret(), true ) );
	}

	/**
	 * Verify the token against the current published generation and placement.
	 *
	 * @return Verified_Render_Generation|\WP_Error
	 */
	public function verify( string $token, int $form_id, int $source_id = 0, string $embed_id = '', string $reported_url = '' ): Verified_Render_Generation|\WP_Error {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return $this->conflict_error();
		}

		$expected = $this->encode( hash_hmac( 'sha256', $parts[0], $this->secret(), true ) );
		if ( ! hash_equals( $expected, $parts[1] ) ) {
			return $this->conflict_error();
		}

		$json = $this->decode( $parts[0] );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || self::VERSION !== (int) ( $data['v'] ?? 0 ) ) {
			return $this->conflict_error();
		}

		$embed_id = strtolower( $embed_id );
		if (
			(int) ( $data['form_id'] ?? 0 ) !== $form_id
			|| (int) ( $data['source_id'] ?? 0 ) !== $source_id
			|| (string) ( $data['embed_id'] ?? '' ) !== $embed_id
		) {
			return $this->conflict_error();
		}

		$allow_rendered_host = false;
		if ( array_key_exists( 'rendered_host', $data ) ) {
			if ( true !== $data['rendered_host'] || '' !== $embed_id || $source_id <= 0 ) {
				return $this->conflict_error();
			}
			$allow_rendered_host = true;
		}

		$token_locale = '';
		if ( array_key_exists( 'locale', $data ) ) {
			if ( ! is_string( $data['locale'] ) ) {
				return $this->conflict_error();
			}
			$token_locale = sanitize_locale_name( $data['locale'] );
			if ( '' === $token_locale || $token_locale !== $data['locale'] ) {
				return $this->conflict_error();
			}
		}

		$current = $this->capture( $form_id, $source_id, $embed_id, $reported_url, $allow_rendered_host, $token_locale );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$expected_payload = $this->payload( $form_id, $source_id, $embed_id, $current );
		if (
			! hash_equals( $expected_payload['schema'], (string) ( $data['schema'] ?? '' ) )
			|| ! hash_equals( $expected_payload['placement'], (string) ( $data['placement'] ?? '' ) )
			|| ( $expected_payload['rendered_host'] ?? false ) !== $allow_rendered_host
		) {
			return $this->conflict_error();
		}
		if ( null !== $this->verified_observer ) {
			( $this->verified_observer )( $current );
		}

		return $current;
	}

	/** @return Verified_Render_Generation|\WP_Error */
	public function capture(
		int $form_id,
		int $source_id = 0,
		string $embed_id = '',
		string $reported_url = '',
		bool $allow_rendered_host = false,
		?string $locale = null
	): Verified_Render_Generation|\WP_Error {
		$form = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || 'pwforms_form' !== $form->post_type || 'publish' !== $form->post_status ) {
			return $this->conflict_error();
		}

		$embed_id  = strtolower( $embed_id );
		$placement = $this->embeds->resolve_placement( $form_id, $source_id, $embed_id, $reported_url, $allow_rendered_host );
		$direct    = 0 === $source_id && '' === $embed_id;
		$exact     = $source_id === $placement->provenance->source_id && $embed_id === $placement->provenance->embed_id;
		if ( ! $direct && ! $exact ) {
			return $this->conflict_error();
		}

		try {
			$snapshot = $this->snapshots->capture( $form_id );
		} catch ( \RuntimeException ) {
			return $this->conflict_error();
		}

		$resolved_locale = sanitize_locale_name( null === $locale ? get_locale() : $locale );

		return new Verified_Render_Generation( $snapshot, $placement, $resolved_locale );
	}

	/**
	 * @return array{
	 *     v: int,
	 *     form_id: int,
	 *     source_id: int,
	 *     embed_id: string,
	 *     schema: string,
	 *     placement: string,
	 *     rendered_host?: true,
	 *     locale?: string,
	 * }
	 */
	private function payload( int $form_id, int $source_id, string $embed_id, Verified_Render_Generation $generation ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Server-normalized settings are hashed, never unserialized.
		$placement_digest = hash( 'sha256', serialize( $generation->placement->effective_settings ) );
		$payload          = array(
			'v'         => self::VERSION,
			'form_id'   => $form_id,
			'source_id' => $source_id,
			'embed_id'  => strtolower( $embed_id ),
			'schema'    => (string) $generation->snapshot['digest'],
			'placement' => $placement_digest,
		);
		if ( $generation->placement->rendered_host ) {
			$payload['rendered_host'] = true;
		}
		if ( '' !== $generation->locale ) {
			$payload['locale'] = $generation->locale;
		}

		return $payload;
	}

	private function secret(): string {
		$secret = null !== $this->secret_provider ? (string) ( $this->secret_provider )() : wp_salt( 'auth' );
		return '' !== $secret ? $secret : wp_salt();
	}

	private function encode( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe transport encoding for a signed JSON envelope, not code obfuscation.
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	private function decode( string $value ): string|false {
		$padding = strlen( $value ) % 4;
		if ( 0 !== $padding ) {
			$value .= str_repeat( '=', 4 - $padding );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the signed transport envelope before strict JSON validation.
		return base64_decode( strtr( $value, '-_', '+/' ), true );
	}

	public function conflict_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_render_generation_conflict',
			__( 'This form changed since this page loaded. Your answers are still here; reload the page and try again.', 'presswow-forms' ),
			array(
				'status'           => 409,
				'restart_required' => true,
			)
		);
	}
}
