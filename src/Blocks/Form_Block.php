<?php
/**
 * Form block.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Renderer;

/**
 * Renders embedded forms.
 */
final class Form_Block {

	/**
	 * Constructor.
	 *
	 * @param Form_Renderer                $renderer       Form renderer.
	 * @param Embed_Settings_Resolver|null $embed_resolver Tamper-safe per-embed override
	 *                                                     resolver (WX-3). Used here only to
	 *                                                     compute the non-secret embed key for
	 *                                                     the rendered placement. Lazily built
	 *                                                     when omitted.
	 */
	public function __construct(
		private Form_Renderer $renderer,
		private ?Embed_Settings_Resolver $embed_resolver = null,
		private ?Multilingual_Provider $multilingual = null
	) {
		$this->multilingual   = $this->multilingual ?? new Multilingual_Facade();
		$this->embed_resolver = $this->embed_resolver ?? new Embed_Settings_Resolver( null, $this->multilingual );
	}

	/**
	 * Render callback for the Form embed block.
	 *
	 * @param mixed $attributes Block attributes.
	 * @param mixed $content    Saved content.
	 * @param mixed $block      Block instance.
	 * @return string
	 */
	public function render_callback( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content, $block );

		$attributes    = is_array( $attributes ) ? $attributes : array();
		$saved_form_id = absint( $attributes['formId'] ?? 0 );

		// is_admin()/wp_is_json_request() flags the editor/SSR preview path; the
		// public frontend never matches, so it always renders the full form.
		$is_preview = is_admin() || wp_is_json_request();

		// Point 5: the embed editor passes `previewFirstPageOnly` only on its
		// ServerSideRender preview, so the preview shows just the first page. The
		// flag is a transient editor-only attribute (not declared on block.json's
		// save attributes), and it is honoured only when already in preview, so
		// no public request can shrink a real embed to one page.
		$first_page_only = $is_preview && ! empty( $attributes['previewFirstPageOnly'] );

		if ( $is_preview ) {
			$context_id = absint( $attributes['contextPostId'] ?? 0 );
			$form_id    = $this->multilingual->resolve_form_id( $saved_form_id, $context_id );
			return $this->renderer->render( $form_id, true, $first_page_only, 0, '', $attributes );
		}

		// Trusted-context identifiers (NON-secret, WX-3). source_id names the public
		// host post; embed_id is the immutable UUID persisted on this exact block.
		// Saved embeds with a unique UUID retain per-embed override authority, while
		// un-UUID'd legacy embeds and template-part/injected placements still resolve
		// server-owned host provenance at form defaults.
		$loop_id             = (int) get_the_ID();
		$context_id          = $loop_id > 0 ? $loop_id : $this->queried_host_id();
		$form_id             = $this->multilingual->resolve_form_id( $saved_form_id, $context_id );
		$source_id           = 0;
		$allow_rendered_host = false;
		$has_overrides       = $this->has_embed_overrides( $attributes );
		$embed_id            = strtolower( sanitize_text_field( (string) ( $attributes['embedId'] ?? '' ) ) );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $embed_id ) ) {
			$embed_id = '';
		}

		if ( '' !== $embed_id ) {
			if ( $context_id > 0 ) {
				if ( ! $has_overrides && 0 === $this->embed_resolver->embed_id_count( $context_id, $embed_id ) ) {
					$candidate_id = $this->resolve_rendered_host_id( $loop_id );
					if ( $candidate_id > 0 && $this->embed_resolver->is_public_rendered_host( $candidate_id ) ) {
						$embed_id            = '';
						$source_id           = $candidate_id;
						$allow_rendered_host = true;
					} else {
						$source_id = $context_id;
					}
				} else {
					$source_id = $context_id;
				}
			} elseif ( ! $has_overrides ) {
				$embed_id = '';
			}
		} elseif ( $loop_id > 0 && $this->embed_resolver->has_saved_host_embed( $form_id, $loop_id ) ) {
			$source_id = $loop_id;
		} else {
			$candidate_id = $this->resolve_rendered_host_id( $loop_id );
			if ( $candidate_id > 0 && $this->embed_resolver->has_saved_host_embed( $form_id, $candidate_id ) ) {
				$source_id = $candidate_id;
			} elseif ( $candidate_id > 0 && $this->embed_resolver->is_public_rendered_host( $candidate_id ) ) {
				$source_id           = $candidate_id;
				$allow_rendered_host = true;
			}
		}

		return $this->renderer->render( $form_id, false, false, $source_id, $embed_id, $attributes, $allow_rendered_host );
	}

	private function queried_host_id(): int {
		if ( is_singular() || ( is_home() && ! is_front_page() ) ) {
			return max( 0, (int) get_queried_object_id() );
		}

		return 0;
	}

	private function resolve_rendered_host_id( int $loop_id ): int {
		if ( is_archive() || is_search() || is_404() ) {
			return 0;
		}
		if ( is_home() && ! is_front_page() ) {
			return max( 0, (int) get_queried_object_id() );
		}
		if ( is_singular() ) {
			$queried = (int) get_queried_object_id();
			return $queried > 0 ? $queried : $loop_id;
		}

		return max( 0, $loop_id );
	}

	/** @param array<string, mixed> $attributes Block attributes. */
	private function has_embed_overrides( array $attributes ): bool {
		return ! empty( $attributes['overrideActions'] )
			|| ! empty( $attributes['overrideRedirect'] )
			|| ! empty( $attributes['overrideLabelPosition'] );
	}
}
