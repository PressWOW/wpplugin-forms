<?php
/**
 * Immutable compiled form generation for one response aggregate.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Captures and verifies the schema/page generation used by a response draft.
 */
final class Response_Schema_Snapshot {

	public const VERSION    = 2;
	public const MAX_BYTES  = 524288;
	public const MAX_FIELDS = 500;
	public const MAX_PAGES  = 100;
	public const MAX_BLOCKS = 2000;

	public function __construct( private Form_Schema_Parser $parser ) {}

	/**
	 * Compile one published form generation into inert private metadata.
	 *
	 * @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}
	 */
	public function capture( int $form_id ): array {
		return $this->capture_content( $this->parser->get_form_content( $form_id ) );
	}

	/**
	 * Compile one exact provider-projected content generation.
	 *
	 * @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}
	 */
	public function capture_content( string $content ): array {
		$blocks = $this->parser->parse_content_blocks( $content );
		$schema = $this->scrub_schema( $this->parser->parse_blocks( $blocks ) );
		$pages  = $this->parser->parse_pages_blocks( $blocks );
		$blocks = $this->scrub_blocks( $blocks );
		$body   = array(
			'schema' => $schema,
			'pages'  => $pages,
			'blocks' => $blocks,
		);

		$this->assert_bounds( $body );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inert server-compiled arrays are serialized only for deterministic size and digest input; they are never unserialized here.
		$serialized = serialize( $body );

		return array_merge(
			array(
				'version' => self::VERSION,
				'digest'  => hash( 'sha256', $serialized ),
				'size'    => strlen( $serialized ),
			),
			$body
		);
	}

	/**
	 * Verify an untrusted stored meta value before it becomes mutation authority.
	 *
	 * @return array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>}|\WP_Error
	 */
	public function verify( mixed $snapshot ): array|\WP_Error {
		$version = is_array( $snapshot ) ? (int) ( $snapshot['version'] ?? 0 ) : 0;
		if ( ! is_array( $snapshot ) || ! in_array( $version, array( 1, self::VERSION ), true ) ) {
			return $this->unavailable_error();
		}

		$body = array(
			'schema' => $snapshot['schema'] ?? null,
			'pages'  => $snapshot['pages'] ?? null,
			'blocks' => $snapshot['blocks'] ?? null,
		);
		if ( ! is_array( $body['schema'] ) || ! is_array( $body['pages'] ) || ! is_array( $body['blocks'] ) ) {
			return $this->unavailable_error();
		}
		if ( $this->contains_live_reference( $body['blocks'] ) ) {
			return $this->unavailable_error();
		}

		try {
			$this->assert_bounds( $body );
		} catch ( \RuntimeException ) {
			return $this->unavailable_error();
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inert stored arrays are serialized only for deterministic size and digest verification; they are never unserialized here.
		$serialized = serialize( $body );
		$size       = strlen( $serialized );
		$digest     = hash( 'sha256', $serialized );
		if ( (int) ( $snapshot['size'] ?? -1 ) !== $size || ! hash_equals( $digest, (string) ( $snapshot['digest'] ?? '' ) ) ) {
			return $this->unavailable_error();
		}

		return array(
			'version' => $version,
			'digest'  => $digest,
			'size'    => $size,
			'schema'  => $body['schema'],
			'pages'   => array_values( $body['pages'] ),
			'blocks'  => array_values( $body['blocks'] ),
		);
	}

	/** @param array{schema:array<mixed>,pages:array<mixed>,blocks:array<mixed>} $body */
	private function assert_bounds( array $body ): void {
		if (
			count( $body['schema'] ) > self::MAX_FIELDS
			|| count( $body['pages'] ) < 1
			|| count( $body['pages'] ) > self::MAX_PAGES
			|| $this->count_blocks( $body['blocks'] ) > self::MAX_BLOCKS
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inert server-compiled arrays are measured without any matching unserialize operation.
			|| strlen( serialize( $body ) ) > self::MAX_BYTES
		) {
			throw new \RuntimeException( esc_html__( 'This form is too large to start a saved response.', 'presswow-forms' ) );
		}

		$schema_keys = array_fill_keys( array_keys( $body['schema'] ), true );
		foreach ( $body['pages'] as $page ) {
			if ( ! is_array( $page ) || ! is_array( $page['field_keys'] ?? null ) ) {
				throw new \RuntimeException( esc_html__( 'The form response schema is invalid.', 'presswow-forms' ) );
			}
			foreach ( $page['field_keys'] as $key ) {
				if ( ! is_string( $key ) || ! isset( $schema_keys[ $key ] ) ) {
					throw new \RuntimeException( esc_html__( 'The form response schema is invalid.', 'presswow-forms' ) );
				}
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed form blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function scrub_blocks( array $blocks ): array {
		foreach ( $blocks as &$block ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'pwforms/textfield' === (string) ( $block['blockName'] ?? '' ) && 'password' === (string) ( $attrs['inputType'] ?? '' ) ) {
				$attrs['defaultValue'] = '';
				$block['attrs']        = $attrs;
			}
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$block['innerBlocks'] = $this->scrub_blocks( $inner );
			}
		}
		unset( $block );

		return array_values( $blocks );
	}

	/**
	 * @param array<string, array<string, mixed>> $schema Compiled field schema.
	 * @return array<string, array<string, mixed>>
	 */
	private function scrub_schema( array $schema ): array {
		foreach ( $schema as &$field ) {
			if ( 'password' !== (string) ( $field['inputType'] ?? '' ) ) {
				continue;
			}
			$field['defaultValue']       = '';
			$field['authoredDefault']    = '';
			$field['hasAuthoredDefault'] = false;
		}
		unset( $field );

		return $schema;
	}

	/** @param array<int, array<string, mixed>> $blocks */
	private function count_blocks( array $blocks ): int {
		$count = count( $blocks );
		foreach ( $blocks as $block ) {
			$inner  = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			$count += $this->count_blocks( $inner );
			if ( $count > self::MAX_BLOCKS ) {
				break;
			}
		}

		return $count;
	}

	/** @param array<int, mixed> $blocks */
	private function contains_live_reference( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'core/block' === (string) ( $block['blockName'] ?? '' ) ) {
				return true;
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( $this->contains_live_reference( $inner ) ) {
				return true;
			}
		}

		return false;
	}

	public function unavailable_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_response_schema_unavailable',
			__( 'This saved response uses an unavailable form version. Your answers are preserved; please restart the form.', 'presswow-forms' ),
			array( 'status' => 409 )
		);
	}
}
