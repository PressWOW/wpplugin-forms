<?php
/**
 * Authoritative Form document structure validation.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Rejects page trees that cannot be represented by the public route model. */
final class Form_Document_Structure_Validator {
	private const MAX_REFERENCE_DEPTH  = 100;
	private const MAX_REFERENCE_VISITS = 2000;
	private const MAX_RESOLVED_BLOCKS  = 2000;
	private const MAX_RESOLUTION_BYTES = 524288;

	/** @var array<int, string> */
	private const FORM_CONTROLS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
		'pwforms/buttons',
		'pwforms/button',
		'pwforms/submit-button',
	);

	/**
	 * Validate one Forms REST create/update request.
	 *
	 * @param mixed $prepared_post Prepared post or prior WP_Error.
	 * @param mixed $request       REST request.
	 * @return mixed
	 */
	public function validate_request( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$content = $request->get_param( 'content' );
		if ( is_array( $content ) ) {
			$content = $content['raw'] ?? '';
		}
		if ( ! is_string( $content ) || '' === $content ) {
			return $prepared_post;
		}

		return $this->validate_content( $content ) ?? $prepared_post;
	}

	/** Validate one serialized Form document. */
	public function validate_content( string $content ): ?\WP_Error {
		$blocks = $this->resolve_and_validate_content( $content );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		return null;
	}

	/**
	 * Resolve and validate the effective forest through one canonical parse.
	 *
	 * Runtime consumers must use this boundary because a referenced pattern can
	 * change independently after the Form document itself was validated.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function resolve_and_validate_content( string $content ): array|\WP_Error {
		$blocks = $this->resolve_content( $content );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		$error = $this->validate_blocks( $blocks );

		return null === $error ? $blocks : $error;
	}

	/**
	 * Resolve the effective parsed forest used by validation and compilation.
	 *
	 * A synced pattern is spliced into the exact position occupied by its
	 * `core/block` reference. Rebuilding parent `innerContent` placeholders keeps
	 * static Core container rendering aligned when one reference expands to more
	 * than one block.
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

		return $this->resolve_blocks( parse_blocks( $content ), array(), $budget );
	}

	/**
	 * Reject invalid autosaves before the core autosave controller mutates the
	 * draft parent or an autosave revision.
	 *
	 * The core controller calls its parent post controller's preparation method,
	 * but does not propagate a WP_Error returned there. This dispatch seam runs
	 * after route permissions and before WP_REST_Autosaves_Controller::create_item().
	 *
	 * @param mixed $dispatch_result Existing dispatch override.
	 * @param mixed $request         Matched request.
	 * @return mixed
	 */
	public function validate_autosave_dispatch( mixed $dispatch_result, mixed $request ): mixed {
		if ( null !== $dispatch_result || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $dispatch_result;
		}

		if ( 1 !== preg_match( '#^/wp/v2/pwforms_form/\d+/autosaves/?$#', $request->get_route() ) ) {
			return $dispatch_result;
		}

		$result = $this->validate_request( (object) array(), $request );
		return is_wp_error( $result ) ? $result : $dispatch_result;
	}

	/** @param array<int, mixed> $blocks Parsed root block forest. */
	private function validate_blocks( array $blocks ): ?\WP_Error {
		$has_root_pages = false;
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) && 'pwforms/page' === ( $block['blockName'] ?? '' ) ) {
				$has_root_pages = true;
				break;
			}
		}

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
	 * Resolve a parsed forest, retaining only the active reference path so the
	 * same pattern may be used independently more than once.
	 *
	 * @param array<int, mixed> $blocks      Parsed block forest.
	 * @param array<int, true>                    $active_refs Reference IDs active on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget Cumulative resolution work budget.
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
	 * Resolve one parsed block to one or more effective blocks.
	 *
	 * @param array<string, mixed> $block       Parsed block.
	 * @param array<int, true>                         $active_refs Reference IDs active on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget Cumulative resolution work budget.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function resolve_block( array $block, array $active_refs, array &$budget ): array|\WP_Error {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( 'core/block' === $name ) {
			return $this->resolve_reference( $block, $active_refs, $budget );
		}

		++$budget['blocks'];
		if ( $budget['blocks'] > self::MAX_RESOLVED_BLOCKS ) {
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
	 * Resolve one supported synced-pattern reference.
	 *
	 * Pattern content overrides need Core's binding machinery and therefore
	 * cannot be represented by this compiler's inert block forest. Rejecting
	 * them is safer than compiling the base pattern but rendering an override.
	 *
	 * @param array<string, mixed> $block       Parsed `core/block` reference.
	 * @param array<int, true>                         $active_refs Reference IDs active on this branch.
	 * @param array{references:int,blocks:int,bytes:int} $budget Cumulative resolution work budget.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private function resolve_reference( array $block, array $active_refs, array &$budget ): array|\WP_Error {
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( array_key_exists( 'content', $attrs ) || array_key_exists( 'overrides', $attrs ) ) {
			return $this->reference_error(
				__( 'Synced pattern content overrides are not supported in forms. Detach the pattern or remove its overrides before saving.', 'presswow-forms' )
			);
		}

		$ref = is_int( $attrs['ref'] ?? null ) || ( is_string( $attrs['ref'] ?? null ) && ctype_digit( $attrs['ref'] ) )
			? (int) $attrs['ref']
			: 0;
		if ( $ref < 1 ) {
			return $this->reference_error(
				__( 'This form contains an invalid synced pattern reference. Replace or remove it before saving.', 'presswow-forms' )
			);
		}

		if ( isset( $active_refs[ $ref ] ) ) {
			return $this->reference_error(
				__( 'This form contains a circular synced pattern reference. Break the reference cycle before saving.', 'presswow-forms' )
			);
		}

		if ( count( $active_refs ) >= self::MAX_REFERENCE_DEPTH ) {
			return $this->reference_error(
				__( 'This form contains synced patterns nested too deeply to validate safely. Detach part of the pattern chain before saving.', 'presswow-forms' )
			);
		}

		$pattern = get_post( $ref );
		if (
			! $pattern instanceof \WP_Post
			|| 'wp_block' !== $pattern->post_type
			|| 'publish' !== $pattern->post_status
			|| '' !== (string) $pattern->post_password
		) {
			return $this->reference_error(
				__( 'Forms can use only published, unprotected synced patterns. Publish or detach this pattern before saving.', 'presswow-forms' )
			);
		}

		++$budget['references'];
		$pattern_content = (string) $pattern->post_content;
		$content_bytes   = strlen( $pattern_content );
		if (
			$budget['references'] > self::MAX_REFERENCE_VISITS
			|| $content_bytes > self::MAX_RESOLUTION_BYTES - $budget['bytes']
		) {
			return $this->resolution_limit_error();
		}
		$budget['bytes'] += $content_bytes;

		$active_refs[ $ref ] = true;

		return $this->resolve_blocks( parse_blocks( $pattern_content ), $active_refs, $budget );
	}

	/**
	 * Expand each direct-child placeholder to the number of resolved children
	 * which replaced that authored child.
	 *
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

			$count = $expansion_counts[ $child_index ] ?? 0;
			for ( $index = 0; $index < $count; ++$index ) {
				$expanded[] = null;
			}
			++$child_index;
		}

		return $expanded;
	}

	private function reference_error( string $message ): \WP_Error {
		return new \WP_Error(
			'pwforms_invalid_form_structure',
			$message,
			array( 'status' => 400 )
		);
	}

	private function resolution_limit_error(): \WP_Error {
		return $this->reference_error(
			__( 'This form expands synced patterns into too large a document to validate safely. Detach or simplify some patterns before saving.', 'presswow-forms' )
		);
	}

	/**
	 * Validate one parsed branch.
	 *
	 * @param array<string, mixed> $block          Parsed block.
	 * @param bool                 $inside_page    Whether this block belongs to a root Form Page.
	 * @param bool                 $has_root_pages Whether the document uses explicit paging.
	 * @param bool                 $is_root        Whether this is a document-root block.
	 */
	private function validate_branch( array $block, bool $inside_page, bool $has_root_pages, bool $is_root ): ?\WP_Error {
		$name = (string) ( $block['blockName'] ?? '' );
		if ( 'pwforms/page' === $name && ! $is_root ) {
			return new \WP_Error(
				'pwforms_invalid_form_structure',
				__( 'Form Pages must be top-level blocks. Move the nested Form Page out of its parent before saving.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}

		if ( $has_root_pages && ! $inside_page && in_array( $name, self::FORM_CONTROLS, true ) ) {
			return new \WP_Error(
				'pwforms_invalid_form_structure',
				__( 'Every form control must be inside a top-level Form Page when the form uses pages.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}

		$children = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$error = $this->validate_branch( $child, $inside_page, $has_root_pages, false );
			if ( null !== $error ) {
				return $error;
			}
		}

		return null;
	}
}
