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

/** Registers read-only WordPress abilities for querying forms, schemas, and submissions. */
final class Abilities_Registrar {

	public const CATEGORY_SLUG = 'presswow-forms';

	private const READONLY_META = array(
		'annotations'  => array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		),
		'public'       => true,
		'show_in_rest' => true,
	);

	public function __construct(
		private Form_Query_Service $form_query,
		private Form_Schema_Parser $schema_parser
	) {}

	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY_SLUG,
			array(
				'label'       => __( 'PressWOW Forms', 'presswow-forms' ),
				'description' => __( 'Read-only abilities for querying forms, field schemas, and submission summaries.', 'presswow-forms' ),
			)
		);
	}

	public function register_abilities(): void {
		$this->register_readonly_ability(
			'presswow-forms/list-forms',
			__( 'List forms', 'presswow-forms' ),
			__( 'Return published forms available for the current context.', 'presswow-forms' ),
			array( 'edit_posts' ),
			array( $this, 'execute_list_forms' ),
			self::object_schema(
				array(
					'context_post_id'  => self::int_prop( 0, 0, __( 'Optional readable context post ID for language-aware form filtering.', 'presswow-forms' ) ),
					'selected_form_id' => self::int_prop( 0, 0, __( 'Optional selected form post ID to retain as a fallback entry.', 'presswow-forms' ) ),
				),
				array(),
				array()
			),
			self::list_output_schema(
				'forms',
				self::typed_props( array( 'id:integer', 'title:string', 'translation_ids:int[]', 'is_fallback:boolean' ) ),
				array( 'id', 'title', 'translation_ids', 'is_fallback' )
			),
			array( $this, 'can_list_forms' )
		);

		$this->register_readonly_ability(
			'presswow-forms/get-form-schema',
			__( 'Get form schema', 'presswow-forms' ),
			__( 'Return normalized field descriptors and required metadata for a form.', 'presswow-forms' ),
			array( 'edit_posts' ),
			array( $this, 'execute_get_form_schema' ),
			self::object_schema( array( 'form_id' => self::int_prop( 1, null, __( 'Form post ID.', 'presswow-forms' ) ) ), array( 'form_id' ) ),
			self::object_schema(
				self::typed_props( array( 'form_id:integer', 'title:string', 'status:string' ) ) + array(
					'fields' => array(
						'type'  => 'array',
						'items' => self::object_schema(
							self::typed_props( array( 'key:string', 'block_name:string', 'label:string', 'input_type:string', 'required:boolean' ) ),
							array( 'key', 'block_name', 'label', 'input_type', 'required' )
						),
					),
				),
				array( 'form_id', 'title', 'status', 'fields' )
			),
			array( $this, 'can_read_form_schema' )
		);

		$this->register_readonly_ability(
			'presswow-forms/list-submissions',
			__( 'List form submissions', 'presswow-forms' ),
			__( 'Return form submission summaries without tokens, IP hashes, or raw payloads.', 'presswow-forms' ),
			array( 'manage_options' ),
			array( $this, 'execute_list_submissions' ),
			self::object_schema(
				array(
					'form_id' => self::int_prop( 0, 0, __( 'Optional form post ID filter.', 'presswow-forms' ) ),
					'status'  => array(
						'type'        => 'string',
						'enum'        => array( 'any', 'publish', 'draft' ),
						'default'     => 'publish',
						'description' => __( 'Optional submission post status filter.', 'presswow-forms' ),
					),
					'limit'   => self::int_prop( 1, 20, __( 'Maximum number of submissions to return.', 'presswow-forms' ), 100 ),
				),
				array(),
				array()
			),
			self::list_output_schema(
				'submissions',
				self::typed_props( array( 'id:integer', 'form_id:integer', 'status:string', 'title:string', 'submitted_at:string', 'page_title:string', 'page_url:string', 'email_sent:boolean' ) ),
				array( 'id', 'form_id', 'status', 'title', 'submitted_at', 'page_title', 'page_url', 'email_sent' )
			)
		);
	}

	public function can_list_forms( mixed $input ): bool {
		$context_post_id = is_array( $input ) ? (int) ( $input['context_post_id'] ?? 0 ) : 0;
		return $context_post_id <= 0 || ! get_post( $context_post_id ) instanceof WP_Post || current_user_can( 'read_post', $context_post_id );
	}

	/** @return array<string, mixed>|WP_Error */
	public function execute_list_forms( mixed $input ): array|WP_Error {
		$args             = is_array( $input ) ? $input : array();
		$context_post_id  = max( 0, (int) ( $args['context_post_id'] ?? 0 ) );
		$selected_form_id = max( 0, (int) ( $args['selected_form_id'] ?? 0 ) );

		if ( $context_post_id > 0 && ! get_post( $context_post_id ) instanceof WP_Post ) {
			return new WP_Error( 'presswow_forms_context_not_found', __( 'Context post was not found.', 'presswow-forms' ), array( 'status' => 404 ) );
		}

		return array(
			'forms' => array_map(
				static fn( array $item ): array => array(
					'id'              => (int) $item['id'],
					'title'           => (string) $item['title'],
					'translation_ids' => array_map( 'intval', $item['translationIds'] ),
					'is_fallback'     => (bool) $item['isFallback'],
				),
				$this->form_query->get_published_forms( $context_post_id, $selected_form_id )
			),
		);
	}

	public function can_read_form_schema( mixed $input ): bool {
		$form_id = is_array( $input ) ? (int) ( $input['form_id'] ?? 0 ) : 0;
		if ( $form_id <= 0 ) {
			return false;
		}

		$post = get_post( $form_id );
		return ! $post instanceof WP_Post || Form_Post_Type::POST_TYPE !== $post->post_type || current_user_can( 'edit_post', $form_id );
	}

	/** @return array<string, mixed>|WP_Error */
	public function execute_get_form_schema( mixed $input ): array|WP_Error {
		$form_id = is_array( $input ) ? (int) ( $input['form_id'] ?? 0 ) : 0;
		$post    = get_post( $form_id );
		if ( ! $post instanceof WP_Post || Form_Post_Type::POST_TYPE !== $post->post_type ) {
			return $this->form_not_found_error();
		}

		try {
			$blocks      = $this->schema_parser->parse_form_blocks( $form_id );
			$descriptors = $this->schema_parser->describe_blocks( $blocks );
			$parsed      = $this->schema_parser->parse_blocks( $blocks );
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'presswow_forms_invalid_structure', $exception->getMessage(), array( 'status' => 422 ) );
		}

		$fields = array();
		foreach ( $descriptors as $descriptor ) {
			$key      = (string) $descriptor['key'];
			$rules    = is_array( $parsed[ $key ]['validationRules'] ?? null ) ? $parsed[ $key ]['validationRules'] : array();
			$fields[] = array(
				'key'        => $key,
				'block_name' => (string) $descriptor['name'],
				'label'      => (string) $descriptor['label'],
				'input_type' => (string) $descriptor['inputType'],
				'required'   => array_any( $rules, static fn( mixed $rule ): bool => is_array( $rule ) && 'required' === ( $rule['type'] ?? '' ) ),
			);
		}

		return array(
			'form_id' => $form_id,
			'title'   => '' !== $post->post_title ? (string) $post->post_title : __( '(no title)', 'presswow-forms' ),
			'status'  => (string) $post->post_status,
			'fields'  => $fields,
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public function execute_list_submissions( mixed $input ): array|WP_Error {
		$args    = is_array( $input ) ? $input : array();
		$form_id = max( 0, (int) ( $args['form_id'] ?? 0 ) );
		$status  = (string) ( $args['status'] ?? 'publish' );
		$limit   = max( 1, min( 100, (int) ( $args['limit'] ?? 20 ) ) );

		if ( $form_id > 0 ) {
			$form = get_post( $form_id );
			if ( ! $form instanceof WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type ) {
				return $this->form_not_found_error();
			}
		}

		$query = array(
			'post_type'      => Submission_Post_Type::POST_TYPE,
			'post_status'    => 'any' === $status ? array( 'publish', 'draft' ) : array( $status ),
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

		$submissions = array();
		foreach ( get_posts( $query ) as $post ) {
			$results       = get_post_meta( $post->ID, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
			$submissions[] = array(
				'id'           => (int) $post->ID,
				'form_id'      => (int) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_FORM_ID, true ),
				'status'       => (string) $post->post_status,
				'title'        => (string) $post->post_title,
				'submitted_at' => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ),
				'page_title'   => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_PAGE_TITLE, true ),
				'page_url'     => (string) get_post_meta( $post->ID, Meta_Keys::SUBMISSION_PAGE_URL, true ),
				'email_sent'   => is_array( $results ) && array_any(
					$results,
					static fn( mixed $entry ): bool => is_array( $entry ) && 'email' === ( $entry['type'] ?? '' ) && true === ( $entry['success'] ?? false )
				),
			);
		}

		return array( 'submissions' => $submissions );
	}

	/**
	 * @param array<int, string>    $capabilities   Required capabilities.
	 * @param array<string, mixed>  $input_schema   Input JSON schema.
	 * @param array<string, mixed>  $output_schema  Output JSON schema.
	 */
	private function register_readonly_ability(
		string $name,
		string $label,
		string $description,
		array $capabilities,
		callable $execute_callback,
		array $input_schema,
		array $output_schema,
		?callable $permission_callback = null
	): void {
		$args = array(
			'label'                 => $label,
			'description'           => $description,
			'category'              => self::CATEGORY_SLUG,
			'required_capabilities' => $capabilities,
			'execute_callback'      => $execute_callback,
			'input_schema'          => $input_schema,
			'output_schema'         => $output_schema,
			'meta'                  => self::READONLY_META,
		);
		if ( null !== $permission_callback ) {
			$args['permission_callback'] = $permission_callback;
		}
		wp_register_ability( $name, $args );
	}

	private function form_not_found_error(): WP_Error {
		return new WP_Error( 'presswow_forms_form_not_found', __( 'Form was not found.', 'presswow-forms' ), array( 'status' => 404 ) );
	}

	/**
	 * @param array<int, string> $specs Compact `name:type` specs (`int[]` denotes integer array).
	 * @return array<string, array<string, mixed>>
	 */
	private static function typed_props( array $specs ): array {
		$props = array();
		foreach ( $specs as $spec ) {
			[ $name, $type ] = explode( ':', $spec, 2 );
			$props[ $name ]  = 'int[]' === $type
				? array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				)
				: array( 'type' => $type );
		}

		return $props;
	}

	/** @return array<string, mixed> */
	private static function int_prop( int $minimum, ?int $default_value, string $description, ?int $maximum = null ): array {
		$prop = array(
			'type'        => 'integer',
			'minimum'     => $minimum,
			'description' => $description,
		);
		if ( null !== $maximum ) {
			$prop['maximum'] = $maximum;
		}
		if ( null !== $default_value ) {
			$prop['default'] = $default_value;
		}

		return $prop;
	}

	/**
	 * @param array<string, mixed> $item_props Item properties.
	 * @param array<int, string>   $required   Required item keys.
	 * @return array<string, mixed>
	 */
	private static function list_output_schema( string $key, array $item_props, array $required ): array {
		return self::object_schema(
			array(
				$key => array(
					'type'  => 'array',
					'items' => self::object_schema( $item_props, $required ),
				),
			),
			array( $key )
		);
	}

	/**
	 * @param array<string, mixed>      $properties    Object properties.
	 * @param array<int, string>        $required      Required property names.
	 * @param array<string, mixed>|null $default_value Optional default object value.
	 * @return array<string, mixed>
	 */
	private static function object_schema( array $properties, array $required = array(), ?array $default_value = null ): array {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
		);
		if ( null !== $default_value ) {
			$schema['default'] = $default_value;
		}
		if ( array() !== $required ) {
			$schema['required'] = $required;
		}

		return $schema;
	}
}
