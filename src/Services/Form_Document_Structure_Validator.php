<?php
/**
 * Authoritative Form document structure validation.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Blocks\Field_Markup;

/** Rejects page trees that cannot be represented by the public route model. */
final class Form_Document_Structure_Validator {
	private const MAX_REFERENCE_DEPTH  = 100;
	private const MAX_REFERENCE_VISITS = 2000;
	private const MAX_RESOLVED_BLOCKS  = 2000;
	private const MAX_RESOLUTION_BYTES = 524288;
	private const PARSE_CACHE_LIMIT    = 64;

	/** @var array<string, array<int, array<string, mixed>>> */
	private static array $parse_cache = array();

	/**
	 * Memoize pure `parse_blocks()` calls per request keyed by exact content hash.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function parse_blocks_cached( string $content ): array {
		if ( '' === $content ) {
			return array();
		}

		$key = strlen( $content ) . ':' . hash( 'xxh128', $content );
		if ( isset( self::$parse_cache[ $key ] ) ) {
			return self::$parse_cache[ $key ];
		}

		if ( count( self::$parse_cache ) >= self::PARSE_CACHE_LIMIT ) {
			array_shift( self::$parse_cache );
		}

		/** @var array<int, array<string, mixed>> $parsed */
		$parsed                    = parse_blocks( $content );
		self::$parse_cache[ $key ] = $parsed;

		return $parsed;
	}

	/** Extract raw block content from a REST request when present. */
	public static function extract_rest_content( \WP_REST_Request $request ): ?string {
		if ( ! $request->has_param( 'content' ) ) {
			return null;
		}

		$content = $request->get_param( 'content' );
		if ( is_string( $content ) ) {
			return $content;
		}

		return is_array( $content ) && is_string( $content['raw'] ?? null ) ? $content['raw'] : null;
	}

	/**
	 * Run a Form validator on `POST /wp/v2/pwforms_form/{id}/autosaves` before mutation.
	 *
	 * @param mixed                           $dispatch_result Existing dispatch override.
	 * @param mixed                           $request         Matched request.
	 * @param callable(mixed, mixed): mixed   $validator       Request validator callback.
	 */
	public static function autosave_dispatch_preflight( mixed $dispatch_result, mixed $request, callable $validator ): mixed {
		if (
			null !== $dispatch_result
			|| ! $request instanceof \WP_REST_Request
			|| 'POST' !== $request->get_method()
			|| 1 !== preg_match( '#^/wp/v2/pwforms_form/\d+/autosaves/?$#', $request->get_route() )
		) {
			return $dispatch_result;
		}

		$result = $validator( (object) array(), $request );
		return is_wp_error( $result ) ? $result : $dispatch_result;
	}

	/** Validate one Forms REST create/update request. */
	public function validate_request( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$content = self::extract_rest_content( $request );
		if ( null === $content || '' === $content ) {
			return $prepared_post;
		}

		return $this->validate_content( $content ) ?? $prepared_post;
	}

	/** Validate one serialized Form document. */
	public function validate_content( string $content ): ?\WP_Error {
		$blocks = $this->resolve_and_validate_content( $content );
		return is_wp_error( $blocks ) ? $blocks : null;
	}

	/**
	 * Resolve and validate the effective forest through one canonical parse.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function resolve_and_validate_content( string $content ): array|\WP_Error {
		$blocks = $this->resolve_content( $content );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		return $this->validate_blocks( $blocks ) ?? $blocks;
	}

	/**
	 * Resolve the effective parsed forest used by validation and compilation.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function resolve_content( string $content ): array|\WP_Error {
		$budget = array(
			'references' => 0,
			'blocks'     => 0,
			'bytes'      => strlen( $content ),
		);
		if ( $budget['bytes'] > self::MAX_RESOLUTION_BYTES ) {
			return $this->resolution_limit_error();
		}

		return $this->resolve_blocks( self::parse_blocks_cached( $content ), array(), $budget );
	}

	/** Reject invalid autosaves before the core autosave controller mutates a revision. */
	public function validate_autosave_dispatch( mixed $dispatch_result, mixed $request ): mixed {
		return self::autosave_dispatch_preflight( $dispatch_result, $request, array( $this, 'validate_request' ) );
	}

	/** @param array<int, mixed> $blocks Parsed root block forest. */
	private function validate_blocks( array $blocks ): ?\WP_Error {
		$has_root_pages = array_any(
			$blocks,
			static fn( mixed $block ): bool => is_array( $block ) && 'pwforms/page' === ( $block['blockName'] ?? '' )
		);

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$is_root_page = 'pwforms/page' === ( $block['blockName'] ?? '' );
			$error        = $this->validate_branch( $block, $is_root_page, $has_root_pages, true );
			if ( null !== $error ) {
				return $error;
			}
		}

		return null;
	}

	/**
	 * @param array<int, mixed>                         $blocks      Parsed block forest.
	 * @param array<int, true>                          $active_refs Active reference IDs on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget     Cumulative work budget.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function resolve_blocks( array $blocks, array $active_refs, array &$budget ): array|\WP_Error {
		$resolved = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$branch = $this->resolve_block( $block, $active_refs, $budget );
			if ( is_wp_error( $branch ) ) {
				return $branch;
			}
			array_push( $resolved, ...$branch );
		}

		return $resolved;
	}

	/**
	 * @param array<string, mixed>                      $block       Parsed block.
	 * @param array<int, true>                          $active_refs Active reference IDs on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget     Cumulative work budget.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function resolve_block( array $block, array $active_refs, array &$budget ): array|\WP_Error {
		if ( 'core/block' === (string) ( $block['blockName'] ?? '' ) ) {
			return $this->resolve_reference( $block, $active_refs, $budget );
		}

		if ( ++$budget['blocks'] > self::MAX_RESOLVED_BLOCKS ) {
			return $this->resolution_limit_error();
		}

		$children = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		if ( array() === $children ) {
			return array( $block );
		}

		$resolved_children = array();
		$expansion_counts  = array();
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) ) {
				$expansion_counts[] = 0;
				continue;
			}
			$resolved_child = $this->resolve_block( $child, $active_refs, $budget );
			if ( is_wp_error( $resolved_child ) ) {
				return $resolved_child;
			}
			$expansion_counts[] = count( $resolved_child );
			array_push( $resolved_children, ...$resolved_child );
		}

		$block['innerBlocks'] = $resolved_children;
		if ( is_array( $block['innerContent'] ?? null ) ) {
			$block['innerContent'] = $this->expand_inner_content( $block['innerContent'], $expansion_counts );
		}

		return array( $block );
	}

	/**
	 * @param array<string, mixed>                      $block       Parsed `core/block` reference.
	 * @param array<int, true>                          $active_refs Active reference IDs on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget     Cumulative work budget.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function resolve_reference( array $block, array $active_refs, array &$budget ): array|\WP_Error {
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( array_key_exists( 'content', $attrs ) || array_key_exists( 'overrides', $attrs ) ) {
			return $this->structure_error( __( 'Synced pattern content overrides are not supported in forms. Detach the pattern or remove its overrides before saving.', 'presswow-forms' ) );
		}

		$raw_ref = $attrs['ref'] ?? null;
		$ref     = is_int( $raw_ref ) || ( is_string( $raw_ref ) && ctype_digit( $raw_ref ) ) ? (int) $raw_ref : 0;
		if ( $ref < 1 ) {
			return $this->structure_error( __( 'This form contains an invalid synced pattern reference. Replace or remove it before saving.', 'presswow-forms' ) );
		}
		if ( isset( $active_refs[ $ref ] ) ) {
			return $this->structure_error( __( 'This form contains a circular synced pattern reference. Break the reference cycle before saving.', 'presswow-forms' ) );
		}
		if ( count( $active_refs ) >= self::MAX_REFERENCE_DEPTH ) {
			return $this->structure_error( __( 'This form contains synced patterns nested too deeply to validate safely. Detach part of the pattern chain before saving.', 'presswow-forms' ) );
		}

		$pattern = get_post( $ref );
		if ( ! $pattern instanceof \WP_Post || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== (string) $pattern->post_password ) {
			return $this->structure_error( __( 'Forms can use only published, unprotected synced patterns. Publish or detach this pattern before saving.', 'presswow-forms' ) );
		}

		$pattern_content = (string) $pattern->post_content;
		$content_bytes   = strlen( $pattern_content );
		if ( ++$budget['references'] > self::MAX_REFERENCE_VISITS || $content_bytes > self::MAX_RESOLUTION_BYTES - $budget['bytes'] ) {
			return $this->resolution_limit_error();
		}
		$budget['bytes']    += $content_bytes;
		$active_refs[ $ref ] = true;

		return $this->resolve_blocks( self::parse_blocks_cached( $pattern_content ), $active_refs, $budget );
	}

	/**
	 * @param array<int, string|null> $inner_content    Parsed static markup and child placeholders.
	 * @param array<int, int>         $expansion_counts Replacement counts in authored-child order.
	 * @return array<int, string|null>
	 */
	private function expand_inner_content( array $inner_content, array $expansion_counts ): array {
		$expanded    = array();
		$child_index = 0;
		foreach ( $inner_content as $piece ) {
			if ( null !== $piece ) {
				$expanded[] = (string) $piece;
				continue;
			}
			for ( $i = 0, $count = $expansion_counts[ $child_index++ ] ?? 0; $i < $count; ++$i ) {
				$expanded[] = null;
			}
		}

		return $expanded;
	}

	private function structure_error( string $message ): \WP_Error {
		return new \WP_Error( 'pwforms_invalid_form_structure', $message, array( 'status' => 400 ) );
	}

	private function resolution_limit_error(): \WP_Error {
		return $this->structure_error( __( 'This form expands synced patterns into too large a document to validate safely. Detach or simplify some patterns before saving.', 'presswow-forms' ) );
	}

	/** @param array<string, mixed> $block Parsed block. */
	private function validate_branch( array $block, bool $inside_page, bool $has_root_pages, bool $is_root ): ?\WP_Error {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( 'pwforms/page' === $name && ! $is_root ) {
			return $this->structure_error( __( 'Form Pages must be top-level blocks. Move the nested Form Page out of its parent before saving.', 'presswow-forms' ) );
		}

		if (
			$has_root_pages
			&& ! $inside_page
			&& ( Field_Markup::is_field_block( $name ) || 'pwforms/buttons' === $name || 'pwforms/button' === $name )
		) {
			return $this->structure_error( __( 'Every form control must be inside a top-level Form Page when the form uses pages.', 'presswow-forms' ) );
		}

		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $child ) {
			if ( is_array( $child ) ) {
				$error = $this->validate_branch( $child, $inside_page, $has_root_pages, false );
				if ( null !== $error ) {
					return $error;
				}
			}
		}

		return null;
	}
}
