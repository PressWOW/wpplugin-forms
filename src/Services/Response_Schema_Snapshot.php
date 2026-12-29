<?php
/**
 * Immutable compiled form generation for one response aggregate.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Captures and verifies the schema/page generation used by a response draft. */
final class Response_Schema_Snapshot {

	public const VERSION    = 2;
	public const MAX_BYTES  = 524288;
	public const MAX_FIELDS = 500;
	public const MAX_PAGES  = 100;
	public const MAX_BLOCKS = 2000;

	public function __construct( private Form_Schema_Parser $parser ) {}

	/** @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>} */
	public function capture( int $form_id ): array {
		return $this->capture_content( $this->parser->get_form_content( $form_id ) );
	}

	/** @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>} */
	public function capture_content( string $content ): array {
		$blocks = $this->parser->parse_content_blocks( $content );
		$schema = $this->parser->parse_blocks( $blocks );
		foreach ( $schema as &$field ) {
			if ( 'password' === (string) ( $field['inputType'] ?? '' ) ) {
				$field['defaultValue']       = '';
				$field['authoredDefault']    = '';
				$field['hasAuthoredDefault'] = false;
			}
		}
		unset( $field );

		$pages      = $this->parser->parse_pages_blocks( $blocks );
		$blocks     = $this->scrub_blocks( $blocks );
		$serialized = $this->validate_and_serialize_body(
			array(
				'schema' => $schema,
				'pages'  => $pages,
				'blocks' => $blocks,
			)
		);

		return array(
			'version' => self::VERSION,
			'digest'  => hash( 'sha256', $serialized ),
			'size'    => strlen( $serialized ),
			'schema'  => $schema,
			'pages'   => $pages,
			'blocks'  => $blocks,
		);
	}

	/** @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}|\WP_Error */
	public function verify( mixed $snapshot ): array|\WP_Error {
		if ( ! is_array( $snapshot ) || self::VERSION !== (int) ( $snapshot['version'] ?? 0 ) ) {
			return $this->unavailable_error();
		}

		$schema = $snapshot['schema'] ?? null;
		$pages  = $snapshot['pages'] ?? null;
		$blocks = $snapshot['blocks'] ?? null;
		if ( ! is_array( $schema ) || ! is_array( $pages ) || ! is_array( $blocks ) ) {
			return $this->unavailable_error();
		}

		try {
			$serialized = $this->validate_and_serialize_body(
				array(
					'schema' => $schema,
					'pages'  => $pages,
					'blocks' => $blocks,
				),
				true
			);
		} catch ( \RuntimeException ) {
			return $this->unavailable_error();
		}

		$size   = strlen( $serialized );
		$digest = hash( 'sha256', $serialized );
		if ( (int) ( $snapshot['size'] ?? -1 ) !== $size || ! hash_equals( $digest, (string) ( $snapshot['digest'] ?? '' ) ) ) {
			return $this->unavailable_error();
		}

		return array(
			'version' => self::VERSION,
			'digest'  => $digest,
			'size'    => $size,
			'schema'  => $schema,
			'pages'   => array_values( $pages ),
			'blocks'  => array_values( $blocks ),
		);
	}

	public function unavailable_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_response_schema_unavailable',
			__( 'This saved response uses an unavailable form version. Your answers are preserved; please restart the form.', 'presswow-forms' ),
			array( 'status' => 409 )
		);
	}

	/** @param array{schema:array<mixed>,pages:array<mixed>,blocks:array<mixed>} $body */
	private function validate_and_serialize_body( array $body, bool $reject_live_refs = false ): string {
		$count = 0;
		if (
			count( $body['schema'] ) > self::MAX_FIELDS
			|| count( $body['pages'] ) < 1
			|| count( $body['pages'] ) > self::MAX_PAGES
			|| ! $this->inspect_blocks( $body['blocks'], $reject_live_refs, $count )
		) {
			throw new \RuntimeException( esc_html__( 'This form is too large to start a saved response.', 'presswow-forms' ) );
		}

		foreach ( $body['pages'] as $page ) {
			if ( ! is_array( $page ) || ! is_array( $page['field_keys'] ?? null ) ) {
				throw new \RuntimeException( esc_html__( 'The form response schema is invalid.', 'presswow-forms' ) );
			}
			foreach ( $page['field_keys'] as $key ) {
				if ( ! is_string( $key ) || ! array_key_exists( $key, $body['schema'] ) ) {
					throw new \RuntimeException( esc_html__( 'The form response schema is invalid.', 'presswow-forms' ) );
				}
			}
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inert server-compiled arrays are serialized once for size and digest checks, never unserialized.
		$serialized = serialize( $body );
		if ( strlen( $serialized ) > self::MAX_BYTES ) {
			throw new \RuntimeException( esc_html__( 'This form is too large to start a saved response.', 'presswow-forms' ) );
		}
		return $serialized;
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks
	 * @return array<int, array<string, mixed>>
	 */
	private function scrub_blocks( array $blocks ): array {
		foreach ( $blocks as &$block ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'pwforms/textfield' === (string) ( $block['blockName'] ?? '' ) && 'password' === (string) ( $attrs['inputType'] ?? '' ) ) {
				$attrs['defaultValue'] = '';
				$block['attrs']        = $attrs;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$block['innerBlocks'] = $this->scrub_blocks( $block['innerBlocks'] );
			}
		}
		unset( $block );
		return array_values( $blocks );
	}

	/** @param array<int, mixed> $blocks */
	private function inspect_blocks( array $blocks, bool $reject_live_refs, int &$count ): bool {
		$count += count( $blocks );
		if ( $count > self::MAX_BLOCKS ) {
			return false;
		}
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( $reject_live_refs && 'core/block' === (string) ( $block['blockName'] ?? '' ) ) {
				return false;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] && ! $this->inspect_blocks( $block['innerBlocks'], $reject_live_refs, $count ) ) {
				return false;
			}
		}
		return true;
	}
}
