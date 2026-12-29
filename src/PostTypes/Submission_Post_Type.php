<?php
/**
 * Submissions post type.
 *
 * @package PressWOW\Forms\PostTypes
 */

declare( strict_types=1 );

namespace PressWOW\Forms\PostTypes;

use PressWOW\Forms\REST\Immutable_Submission_Controller;
use PressWOW\Forms\Services\Submission_Summary;

/** Registers stored form submissions. */
final class Submission_Post_Type {

	public const POST_TYPE = 'pwforms_submission';

	public function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( self::class, 'add_results_column' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( self::class, 'render_results_column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( self::class, 'remove_bulk_edit_action' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_list_table_styles' ) );
	}

	public static function enqueue_list_table_styles( mixed $hook_suffix ): void {
		$screen = 'edit.php' === $hook_suffix ? get_current_screen() : null;
		if ( null === $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style( 'wp-theme' );
		wp_add_inline_style(
			'wp-theme',
			'.pwforms-submission-results{white-space:pre-wrap;word-break:break-word;max-height:8.5em;overflow:auto;padding:8px 10px;border:1px solid var(--wpds-color-stroke-surface-neutral-weak);border-radius:var(--wpds-border-radius-sm);background:var(--wpds-color-background-surface-neutral-weak);font-size:12.5px;line-height:1.45}'
			. '.pwforms-submission-results:focus-visible{outline:2px solid var(--wp-admin-theme-color,#3858e9);outline-offset:2px}'
		);
	}

	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'                => array(
					'name'                     => __( 'Submissions', 'presswow-forms' ),
					'singular_name'            => __( 'Submission', 'presswow-forms' ),
					'add_new_item'             => __( 'Add New Submission', 'presswow-forms' ),
					'edit_item'                => __( 'Edit Submission', 'presswow-forms' ),
					'new_item'                 => __( 'New Submission', 'presswow-forms' ),
					'view_item'                => __( 'View Submission', 'presswow-forms' ),
					'search_items'             => __( 'Search Submissions', 'presswow-forms' ),
					'not_found'                => __( 'No submissions found.', 'presswow-forms' ),
					'not_found_in_trash'       => __( 'No submissions found in Trash.', 'presswow-forms' ),
					'all_items'                => __( 'Submissions', 'presswow-forms' ),
					'menu_name'                => __( 'Submissions', 'presswow-forms' ),
					'name_admin_bar'           => __( 'Submission', 'presswow-forms' ),
					'item_published'           => __( 'Submission stored.', 'presswow-forms' ),
					'item_published_privately' => __( 'Submission stored privately.', 'presswow-forms' ),
					'item_reverted_to_draft'   => __( 'Submission reverted to draft.', 'presswow-forms' ),
					'item_scheduled'           => __( 'Submission scheduled.', 'presswow-forms' ),
					'item_updated'             => __( 'Submission updated.', 'presswow-forms' ),
				),
				'public'                => false,
				'publicly_queryable'    => false,
				'exclude_from_search'   => true,
				'show_ui'               => true,
				'show_in_menu'          => 'edit.php?post_type=' . Form_Post_Type::POST_TYPE,
				'show_in_admin_bar'     => false,
				'show_in_rest'          => true,
				'rest_base'             => self::POST_TYPE,
				'rest_namespace'        => 'wp/v2',
				'rest_controller_class' => Immutable_Submission_Controller::class,
				'has_archive'           => false,
				'rewrite'               => false,
				'query_var'             => false,
				'capability_type'       => array( 'pwforms_submission', 'pwforms_submissions' ),
				'map_meta_cap'          => false,
				'capabilities'          => array(
					'edit_post'          => 'do_not_allow',
					'read_post'          => 'manage_options',
					'delete_post'        => 'manage_options',
					'edit_posts'         => 'manage_options',
					'edit_others_posts'  => 'do_not_allow',
					'delete_posts'       => 'manage_options',
					'publish_posts'      => 'do_not_allow',
					'read_private_posts' => 'manage_options',
					'create_posts'       => 'do_not_allow',
				),
				'supports'              => array( 'title', 'editor', 'custom-fields' ),
			)
		);
	}

	/** @return array<string, mixed> */
	public static function add_results_column( mixed $columns ): array {
		$columns = is_array( $columns ) ? $columns : array();
		$label   = __( 'Results', 'presswow-forms' );
		if ( ! array_key_exists( 'title', $columns ) ) {
			return $columns + array( 'pwforms_results' => $label );
		}

		$out = array();
		foreach ( $columns as $key => $col_label ) {
			$out[ $key ] = $col_label;
			if ( 'title' === $key ) {
				$out['pwforms_results'] = $label;
			}
		}

		return $out;
	}

	/** @return array<string, mixed> */
	public static function remove_bulk_edit_action( mixed $actions ): array {
		$actions = is_array( $actions ) ? $actions : array();
		unset( $actions['edit'] );
		return $actions;
	}

	public static function render_results_column( mixed $column, mixed $post_id ): void {
		if ( 'pwforms_results' !== $column || ! is_numeric( $post_id ) ) {
			return;
		}

		$content = Submission_Summary::plain_text_from_content( (string) get_post_field( 'post_content', (int) $post_id ) );
		if ( '' === $content ) {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No results recorded.', 'presswow-forms' ) . '</span>';
			return;
		}

		if ( mb_strlen( $content ) > 600 ) {
			$content = mb_substr( $content, 0, 600 ) . "\u{2026}";
		}
		echo '<div class="pwforms-submission-results">' . esc_html( $content ) . '</div>';
	}
}
