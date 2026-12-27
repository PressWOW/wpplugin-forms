<?php
/**
 * Forms post type.
 *
 * @package PressWOW\Forms\PostTypes
 */

declare( strict_types=1 );

namespace PressWOW\Forms\PostTypes;

use PressWOW\Forms\Services\Choice_Option_Persistence_Validator;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;

/**
 * Registers reusable form templates.
 */
final class Form_Post_Type {

	public const POST_TYPE = 'pwforms_form';

	public function __construct(
		private Formula_Persistence_Validator $formula_validator = new Formula_Persistence_Validator(),
		private Choice_Option_Persistence_Validator $choice_option_validator = new Choice_Option_Persistence_Validator(),
		private Form_Document_Structure_Validator $structure_validator = new Form_Document_Structure_Validator(),
		private Form_Revision_Restore_Guard $revision_restore_guard = new Form_Revision_Restore_Guard()
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
		add_action( 'load-revision.php', array( $this->revision_restore_guard, 'guard_admin_restore' ) );
		add_filter( 'wp_insert_post_empty_content', array( $this->revision_restore_guard, 'prevent_invalid_restore' ), 10, 2 );
		add_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this->structure_validator, 'validate_request' ), 9, 2 );
		add_filter( 'rest_dispatch_request', array( $this->structure_validator, 'validate_autosave_dispatch' ), 9, 2 );
		add_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this->formula_validator, 'validate_request' ), 10, 2 );
		add_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this->choice_option_validator, 'validate_request' ), 11, 2 );
		add_filter( 'rest_dispatch_request', array( $this->choice_option_validator, 'validate_autosave_dispatch' ), 11, 2 );
	}

	/**
	 * Register the post type.
	 *
	 * @return void
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'                     => __( 'Forms', 'presswow-forms' ),
					'singular_name'            => __( 'Form', 'presswow-forms' ),
					'add_new_item'             => __( 'Add New Form', 'presswow-forms' ),
					'edit_item'                => __( 'Edit Form', 'presswow-forms' ),
					'new_item'                 => __( 'New Form', 'presswow-forms' ),
					'view_item'                => __( 'View Form', 'presswow-forms' ),
					'search_items'             => __( 'Search Forms', 'presswow-forms' ),
					'not_found'                => __( 'No forms found.', 'presswow-forms' ),
					'not_found_in_trash'       => __( 'No forms found in Trash.', 'presswow-forms' ),
					'all_items'                => __( 'Forms', 'presswow-forms' ),
					'menu_name'                => __( 'Forms', 'presswow-forms' ),
					'name_admin_bar'           => __( 'Form', 'presswow-forms' ),
					'item_published'           => __( 'Form published.', 'presswow-forms' ),
					'item_published_privately' => __( 'Form published privately.', 'presswow-forms' ),
					'item_reverted_to_draft'   => __( 'Form reverted to draft.', 'presswow-forms' ),
					'item_scheduled'           => __( 'Form scheduled.', 'presswow-forms' ),
					'item_updated'             => __( 'Form updated.', 'presswow-forms' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_admin_bar'   => true,
				'show_in_rest'        => true,
				'rest_base'           => self::POST_TYPE,
				'rest_namespace'      => 'wp/v2',
				'menu_icon'           => 'core-admin/envelope',
				'menu_position'       => 27,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'supports'            => array( 'title', 'editor', 'revisions', 'custom-fields' ),
				'template'            => self::get_default_template(),
				'template_lock'       => false,
			)
		);
	}

	/**
	 * Get the default block template for new forms.
	 *
	 * @return array<int, array{0: string, 1?: array<string, mixed>, 2?: array<int, mixed>}>
	 */
	public static function get_default_template(): array {
		// New forms are a single-page form out of the box, wrapped in one
		// `pwforms/page` (pageIndex 0). Inside the page, in order: an H2 heading
		// (the visible page title), the starter fields, an empty paragraph (an
		// obvious "add a control here" insertion point), then the `pwforms/buttons`
		// block with a Submit button. This mirrors PAGE_DEFAULT_TEMPLATE in the
		// editor. Adding a step is inserting another `pwforms/page`. Existing forms
		// are not migrated; the parser treats an un-paged form as one implicit page.
		return array(
			array(
				'pwforms/page',
				array( 'pageIndex' => 0 ),
				array(
					array(
						'core/heading',
						array(
							'level'       => 2,
							'placeholder' => __( 'Form Page Title', 'presswow-forms' ),
						),
					),
					array(
						'pwforms/textfield',
						array(
							'label'           => __( 'Name', 'presswow-forms' ),
							'semanticPurpose' => 'name',
						),
					),
					array(
						'pwforms/textfield',
						array(
							'label'           => __( 'Company', 'presswow-forms' ),
							'semanticPurpose' => 'organization',
						),
					),
					array(
						'pwforms/textfield',
						array(
							'label'           => __( 'Email', 'presswow-forms' ),
							'inputType'       => 'email',
							'semanticPurpose' => 'email',
						),
					),
					array(
						'pwforms/textfield',
						array(
							'label'           => __( 'Phone', 'presswow-forms' ),
							'inputType'       => 'tel',
							'semanticPurpose' => 'tel',
						),
					),
					array(
						'pwforms/textarea',
						array(
							'label'           => __( 'Message', 'presswow-forms' ),
							'semanticPurpose' => 'message',
						),
					),
					array(
						'core/paragraph',
						array(
							'placeholder' => __( 'Add fields above. Buttons go below.', 'presswow-forms' ),
						),
					),
					array(
						'pwforms/buttons',
						array(),
						array(
							array(
								'pwforms/button',
								array(
									'text'   => __( 'Submit', 'presswow-forms' ),
									'action' => 'submit',
								),
							),
						),
					),
				),
			),
		);
	}
}
