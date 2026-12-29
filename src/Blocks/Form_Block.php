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

/** Renders embedded forms. */
final class Form_Block {

	private Embed_Settings_Resolver $embed_resolver;
	private Multilingual_Provider $multilingual;

	public function __construct(
		private Form_Renderer $renderer,
		?Embed_Settings_Resolver $embed_resolver = null,
		?Multilingual_Provider $multilingual = null
	) {
		$this->multilingual   = $multilingual ?? new Multilingual_Facade();
		$this->embed_resolver = $embed_resolver ?? new Embed_Settings_Resolver( null, $this->multilingual );
	}

	/** Render callback for the Form embed block. */
	public function render_callback( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content, $block );

		$attributes    = is_array( $attributes ) ? $attributes : array();
		$saved_form_id = absint( $attributes['formId'] ?? 0 );
		$is_preview    = is_admin() || wp_is_json_request();

		if ( $is_preview ) {
			$form_id = $this->multilingual->resolve_form_id( $saved_form_id, absint( $attributes['contextPostId'] ?? 0 ) );
			return $this->renderer->render( $form_id, true, ! empty( $attributes['previewFirstPageOnly'] ), 0, '', $attributes );
		}

		$loop_id             = (int) get_the_ID();
		$context_id          = $loop_id > 0 ? $loop_id : ( is_singular() || ( is_home() && ! is_front_page() ) ? max( 0, (int) get_queried_object_id() ) : 0 );
		$form_id             = $this->multilingual->resolve_form_id( $saved_form_id, $context_id );
		$source_id           = 0;
		$allow_rendered_host = false;
		$has_overrides       = ! empty( $attributes['overrideActions'] ) || ! empty( $attributes['overrideRedirect'] ) || ! empty( $attributes['overrideLabelPosition'] );
		$embed_id            = strtolower( sanitize_text_field( (string) ( $attributes['embedId'] ?? '' ) ) );
		if ( ! wp_is_uuid( $embed_id, 4 ) ) {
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
}
