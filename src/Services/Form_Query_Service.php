<?php
/**
 * Form query service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\PostTypes\Form_Post_Type;

/** Provides form lookup helpers. */
final class Form_Query_Service {

	private Multilingual_Provider $multilingual;

	public function __construct( ?Multilingual_Provider $multilingual = null ) {
		$this->multilingual = $multilingual ?? new Multilingual_Facade();
	}

	/**
	 * Get published forms for editor selectors.
	 *
	 * @return list<array{id: int, title: string, translationIds: list<int>, isFallback: bool}>
	 */
	public function get_published_forms( int $context_post_id = 0, int $selected_form_id = 0 ): array {
		$posts = get_posts(
			$this->multilingual->add_language_query_arg(
				array(
					'post_type'        => Form_Post_Type::POST_TYPE,
					'post_status'      => 'publish',
					'posts_per_page'   => 100,
					'orderby'          => 'title',
					'order'            => 'ASC',
					'no_found_rows'    => true,
					'suppress_filters' => false,
				),
				$context_post_id
			)
		);

		$forms    = array();
		$seen_ids = array();
		foreach ( $posts as $post ) {
			$post_id         = (int) $post->ID;
			$translation_ids = $this->multilingual->get_form_translation_ids( $post_id );
			if ( isset( $seen_ids[ $post_id ] ) || array_any( $translation_ids, static fn( int $id ): bool => isset( $seen_ids[ $id ] ) ) ) {
				continue;
			}

			$seen_ids[ $post_id ] = true;
			foreach ( $translation_ids as $tid ) {
				$seen_ids[ $tid ] = true;
			}

			$title   = get_the_title( $post );
			$forms[] = array(
				'id'             => $post_id,
				'title'          => '' !== $title ? $title : __( '(no title)', 'presswow-forms' ),
				'translationIds' => $translation_ids,
				'isFallback'     => false,
			);
		}

		if ( $selected_form_id > 0 && ! isset( $seen_ids[ $selected_form_id ] ) ) {
			$selected = get_post( $selected_form_id );
			if ( $selected instanceof \WP_Post && Form_Post_Type::POST_TYPE === $selected->post_type && 'publish' === $selected->post_status ) {
				$title   = get_the_title( $selected );
				$forms[] = array(
					'id'             => $selected_form_id,
					'title'          => '' !== $title ? $title : __( '(no title)', 'presswow-forms' ),
					'translationIds' => $this->multilingual->get_form_translation_ids( $selected_form_id ),
					'isFallback'     => true,
				);
			}
		}

		/**
		 * Filter forms available to the Form embed block picker.
		 *
		 * @param list<array{id: int, title: string, translationIds: list<int>, isFallback: bool}> $forms Published forms.
		 */
		return apply_filters( 'pwforms_form_picker_forms', $forms );
	}
}
