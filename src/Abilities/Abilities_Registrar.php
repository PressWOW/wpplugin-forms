<?php
/**
 * WordPress Abilities API registrar for PressWOW Forms.
 *
 * @package PressWOW\Forms\Abilities
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Abilities;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use RuntimeException;
use WP_Error;
use WP_Post;

/**
 * Registers read-only WordPress abilities for querying forms, schemas, and submissions.
 */
final class Abilities_Registrar {

	public const CATEGORY_SLUG = 'presswow-forms';

	/**
	 * Constructor.
	 *
	 * @param Form_Query_Service $form_query    Form lookup service.
	 * @param Form_Schema_Parser $schema_parser Form schema parser.
	 */
	public function __construct(
		private Form_Query_Service $form_query,
		private Form_Schema_Parser $schema_parser
	) {}

	/**
	 * Register the Forms ability category.
	 *
	 * @return void
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY_SLUG,
			array(
				'label'       => __( 'PressWOW Forms', 'presswow-forms' ),
				'description' => __( 'Read-only abilities for querying forms, field schemas, and submission summaries.', 'presswow-forms' ),
			)
		);
	}

	/**
	 * Register Forms read-only abilities.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		wp_register_ability(
			'presswow-forms/list-forms',
			array(
				'label'                 => __( 'List forms', 'presswow-forms' ),
				'description'           => __( 'Return published forms available for the current context.', 'presswow-forms' ),
				'category'              => self::CATEGORY_SLUG,
				'required_capabilities' => array( 'edit_posts' ),
				'permission_callback'   => array( $this, 'can_list_forms' ),
				'execute_callback'      => array( $this, 'execute_list_forms' ),
				'input_schema'          => array(
					'type'                 => 'object',
					'default'              => array(),
					'additionalProperties' => false,
					'properties'           => array(
						'context_post_id'  => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => __( 'Optional readable context post ID for language-aware form filtering.', 'presswow-forms' ),
						),
						'selected_form_id' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => __( 'Optional selected form post ID to retain as a fallback entry.', 'presswow-forms' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'forms' ),
					'properties'           => array(
						'forms' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'required'             => array( 'id', 'title', 'translation_ids', 'is_fallback' ),
								'properties'           => array(
									'id'              => array( 'type' => 'integer' ),
									'title'           => array( 'type' => 'string' ),
									'translation_ids' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'integer' ),
									),
									'is_fallback'     => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'presswow-forms/get-form-schema',
			array(
				'label'                 => __( 'Get form schema', 'presswow-forms' ),
				'description'           => __( 'Return normalized field descriptors and required metadata for a form.', 'presswow-forms' ),
				'category'              => self::CATEGORY_SLUG,
				'required_capabilities' => array( 'edit_posts' ),
				'permission_callback'   => array( $this, 'can_read_form_schema' ),
				'execute_callback'      => array( $this, 'execute_get_form_schema' ),
				'input_schema'          => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'form_id' ),
					'properties'           => array(
						'form_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Form post ID.', 'presswow-forms' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'form_id', 'title', 'status', 'fields' ),
					'properties'           => array(
						'form_id' => array( 'type' => 'integer' ),
						'title'   => array( 'type' => 'string' ),
						'status'  => array( 'type' => 'string' ),
						'fields'  => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'required'             => array( 'key', 'block_name', 'label', 'input_type', 'required' ),
								'properties'           => array(
									'key'        => array( 'type' => 'string' ),
									'block_name' => array( 'type' => 'string' ),
									'label'      => array( 'type' => 'string' ),
									'input_type' => array( 'type' => 'string' ),
									'required'   => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'presswow-forms/list-submissions',
			array(
				'label'                 => __( 'List form submissions', 'presswow-forms' ),
				'description'           => __( 'Return form submission summaries without tokens, IP hashes, or raw payloads.', 'presswow-forms' ),
				'category'              => self::CATEGORY_SLUG,
				'required_capabilities' => array( 'manage_options' ),
				'execute_callback'      => array( $this, 'execute_list_submissions' ),
				'input_schema'          => array(
					'type'                 => 'object',
					'default'              => array(),
					'additionalProperties' => false,
					'properties'           => array(
						'form_id' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => __( 'Optional form post ID filter.', 'presswow-forms' ),
						),
						'status'  => array(
							'type'        => 'string',
							'enum'        => array( 'any', 'publish', 'draft', 'pending' ),
							'default'     => 'publish',
							'description' => __( 'Optional submission post status filter.', 'presswow-forms' ),
						),
						'limit'   => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 20,
							'description' => __( 'Maximum number of submissions to return.', 'presswow-forms' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'submissions' ),
					'properties'           => array(
						'submissions' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'required'             => array( 'id', 'form_id', 'status', 'title', 'submitted_at', 'page_title', 'page_url', 'email_sent' ),
								'properties'           => array(
									'id'           => array( 'type' => 'integer' ),
									'form_id'      => array( 'type' => 'integer' ),
									'status'       => array( 'type' => 'string' ),
									'title'        => array( 'type' => 'string' ),
									'submitted_at' => array( 'type' => 'string' ),
									'page_title'   => array( 'type' => 'string' ),
									'page_url'     => array( 'type' => 'string' ),
									'email_sent'   => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Verify context post readability when context_post_id is supplied.
	 *
	 * @param mixed $input Validated ability input.
	 * @return bool
	 */
	public function can_list_forms( mixed $input ): bool {
		$context_post_id = is_array( $input ) ? (int) ( $input['context_post_id'] ?? 0 ) : 0;
		if ( $context_post_id <= 0 ) {
			return true;
		}

		if ( ! get_post( $context_post_id ) instanceof WP_Post ) {
			return true;
		}

		return current_user_can( 'read_post', $context_post_id );
	}

	/**
	 * Execute the list-forms ability.
	 *
	 * @param mixed $input Validated ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_list_forms( mixed $input ): array|WP_Error {
		$args             = is_array( $input ) ? $input : array();
		$context_post_id  = max( 0, (int) ( $args['context_post_id'] ?? 0 ) );
		$selected_form_id = max( 0, (int) ( $args['selected_form_id'] ?? 0 ) );

		if ( $context_post_id > 0 && ! get_post( $context_post_id ) instanceof WP_Post ) {
			return new WP_Error(
				'presswow_forms_context_not_found',
				__( 'Context post was not found.', 'presswow-forms' ),
				array( 'status' => 404 )
			);
		}

		$forms = array_map(
			static fn( array $item ): array => array(
				'id'              => (int) $item['id'],
				'title'           => (string) $item['title'],
				'translation_ids' => array_map( 'intval', $item['translationIds'] ),
				'is_fallback'     => (bool) $item['isFallback'],
			),
			$this->form_query->get_published_forms( $context_post_id, $selected_form_id )
		);

		return array(
			'forms' => $forms,
		);
	}

	/**
	 * Check edit_post permission for the target form post when it exists.
	 *
	 * @param mixed $input Validated ability input.
	 * @return bool
	 */
	public function can_read_form_schema( mixed $input ): bool {
		$form_id = is_array( $input ) ? (int) ( $input['form_id'] ?? 0 ) : 0;
		if ( $form_id <= 0 ) {
			return false;
		}

		$post = get_post( $form_id );
		if ( ! $post instanceof WP_Post || Form_Post_Type::POST_TYPE !== $post->post_type ) {
			return true;
		}

		return current_user_can( 'edit_post', $form_id );
	}

	/**
	 * Execute the get-form-schema ability.
	 *
	 * @param mixed $input Validated ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_get_form_schema( mixed $input ): array|WP_Error {
		$args    = is_array( $input ) ? $input : array();
		$form_id = (int) ( $args['form_id'] ?? 0 );
		$post    = get_post( $form_id );

		if ( ! $post instanceof WP_Post || Form_Post_Type::POST_TYPE !== $post->post_type ) {
			return new WP_Error(
				'presswow_forms_form_not_found',
				__( 'Form was not found.', 'presswow-forms' ),
				array( 'status' => 404 )
			);
		}

		try {
			$descriptors = $this->schema_parser->describe_form( $form_id );
			$parsed      = $this->schema_parser->parse_form( $form_id );
		} catch ( RuntimeException $exception ) {
			return new WP_Error(
				'presswow_forms_invalid_structure',
				$exception->getMessage(),
				array( 'status' => 422 )
			);
		}

		$fields = array_map(
			function ( array $descriptor ) use ( $parsed ): array {
				$key    = (string) $descriptor['key'];
				$schema = $parsed[ $key ] ?? array();
				$rules  = is_array( $schema['validationRules'] ?? null ) ? $schema['validationRules'] : array();

				return array(
					'key'        => $key,
					'block_name' => (string) $descriptor['name'],
					'label'      => (string) $descriptor['label'],
					'input_type' => (string) $descriptor['inputType'],
					'required'   => $this->has_required_rule( $rules ),
				);
			},
			$descriptors
		);

		return array(
			'form_id' => $form_id,
			'title'   => '' !== $post->post_title ? (string) $post->post_title : __( '(no title)', 'presswow-forms' ),
			'status'  => (string) $post->post_status,
			'fields'  => array_values( $fields ),
		);
	}

	/**
	 * Execute the list-submissions ability.
	 *
	 * @param mixed $input Validated ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_list_submissions( mixed $input ): array|WP_Error {
		$args    = is_array( $input ) ? $input : array();
		$form_id = max( 0, (int) ( $args['form_id'] ?? 0 ) );
		$status  = (string) ( $args['status'] ?? 'publish' );
		$limit   = max( 1, min( 100, (int) ( $args['limit'] ?? 20 ) ) );

		if ( $form_id > 0 ) {
			$form = get_post( $form_id );
			if ( ! $form instanceof WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type ) {
				return new WP_Error(
					'presswow_forms_form_not_found',
					__( 'Form was not found.', 'presswow-forms' ),
					array( 'status' => 404 )
				);
			}
		}

		$statuses = 'any' === $status ? array( 'publish', 'draft', 'pending' ) : array( $status );
		$query    = array(
			'post_type'      => Submission_Post_Type::POST_TYPE,
			'post_status'    => $statuses,
			'posts_per_page' => $limit,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		);

		if ( $form_id > 0 ) {
			$query['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Optional admin ability filter bounded by posts_per_page.
				array(
					'key'   => Meta_Keys::SUBMISSION_FORM_ID,
					'value' => $form_id,
				),
			);
		}

		$posts       = get_posts( $query );
		$submissions = array();

		foreach ( $posts as $post ) {
			$submissions[] = array(
				'id'           => (int) $post->ID,
				'form_id'      => (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_FORM_ID, true ),
				'status'       => (string) $post->post_status,
				'title'        => (string) $post->post_title,
				'submitted_at' => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ),
				'page_title'   => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
				'page_url'     => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_PAGE_URL, true ),
				'email_sent'   => (bool) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_EMAIL_SENT, true ),
			);
		}

		return array(
			'submissions' => $submissions,
		);
	}

	/**
	 * Determine whether normalized validation rules include a required rule.
	 *
	 * @param array<int|string, mixed> $rules Normalized validation rules.
	 * @return bool
	 */
	private function has_required_rule( array $rules ): bool {
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && 'required' === ( $rule['type'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}
}
