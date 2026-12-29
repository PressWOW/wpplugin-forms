<?php
/**
 * Shared base test case for PressWOW Forms WordPress integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Render_Generation_Token;

abstract class Integration_Test_Case extends WP_UnitTestCase {

	/** @var list<array{hook: string, callback: callable, priority: int}> */
	private array $tracked_filters = array();

	/** @var list<array<string, mixed>> */
	private array $captured_mails = array();

	/** @var callable|null */
	private $mail_capture_filter = null;

	/** @var list<callable> */
	private array $http_stub_filters = array();

	public function tear_down(): void {
		if ( null !== $this->mail_capture_filter ) {
			remove_filter( 'pre_wp_mail', $this->mail_capture_filter, 10 );
			$this->mail_capture_filter = null;
		}
		$this->captured_mails = array();

		foreach ( $this->http_stub_filters as $filter ) {
			remove_filter( 'pre_http_request', $filter, 10 );
		}
		$this->http_stub_filters = array();

		foreach ( $this->tracked_filters as $entry ) {
			remove_filter( $entry['hook'], $entry['callback'], $entry['priority'] );
		}
		$this->tracked_filters = array();

		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Issue a production render-generation token for REST integration fixtures.
	 */
	protected function rendered_generation_token( int $form_id, int $source_id, string $embed_id ): string {
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$token = $tokens->issue( $form_id, $source_id, $embed_id );
		$this->assertNotSame( '', $token );

		return $token;
	}

	/**
	 * Create a published pwforms_form post with optional post meta and overrides.
	 *
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $post_overrides
	 */
	protected function create_form( string $content, array $meta = array(), array $post_overrides = array() ): int {
		$args = array_merge(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Test Form',
				'post_content' => $content,
			),
			$post_overrides
		);

		$form_id = (int) self::factory()->post->create( $args );

		foreach ( $meta as $key => $value ) {
			update_post_meta( $form_id, (string) $key, $value );
		}

		return $form_id;
	}

	/**
	 * Create a published page embedding a pwforms/form block.
	 *
	 * @param array<string, mixed> $embed_attrs
	 * @param array<string, mixed> $post_overrides
	 */
	protected function create_landing_page( int $form_id, array $embed_attrs = array(), array $post_overrides = array() ): int {
		$attrs = array_merge( array( 'formId' => $form_id ), $embed_attrs );
		$json  = wp_json_encode( $attrs );
		$args  = array_merge(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Landing Page',
				'post_content' => '<!-- wp:pwforms/form ' . ( is_string( $json ) ? $json : '{}' ) . ' /-->',
			),
			$post_overrides
		);

		return (int) self::factory()->post->create( $args );
	}

	/**
	 * Dispatch a WordPress REST API request through rest_do_request().
	 *
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 * @param array<string, mixed>  $query
	 */
	protected function dispatch_rest(
		string $method,
		string $route,
		array $body = array(),
		array $headers = array(),
		array $query = array()
	): WP_REST_Response {
		$request = new WP_REST_Request( strtoupper( $method ), $route );

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		if ( ! empty( $query ) ) {
			$request->set_query_params( $query );
		}

		if ( ! empty( $body ) ) {
			if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
				$request->set_header( 'Content-Type', 'application/json' );
				$encoded = wp_json_encode( $body );
				$request->set_body( is_string( $encoded ) ? $encoded : '{}' );
			} else {
				$request->set_body_params( $body );
			}
		}

		return rest_do_request( $request );
	}

	/**
	 * Create a user with the specified role.
	 *
	 * @param array<string, mixed> $overrides
	 */
	protected function create_user_with_role( string $role, array $overrides = array() ): int {
		return (int) self::factory()->user->create( array_merge( array( 'role' => $role ), $overrides ) );
	}

	/**
	 * Switch the current WordPress user context.
	 */
	protected function as_user( int $user_id ): void {
		wp_set_current_user( $user_id );
	}

	/**
	 * Capture outgoing wp_mail() calls without sending real mail.
	 */
	protected function capture_wp_mail(): void {
		$this->captured_mails = array();
		if ( null !== $this->mail_capture_filter ) {
			return;
		}

		$this->mail_capture_filter = function ( mixed $pre, array $atts ): bool {
			$this->captured_mails[] = $atts;
			return true;
		};

		add_filter( 'pre_wp_mail', $this->mail_capture_filter, 10, 2 );
	}

	/**
	 * Return all mails captured since capture_wp_mail() was called.
	 *
	 * @return list<array<string, mixed>>
	 */
	protected function captured_mails(): array {
		return $this->captured_mails;
	}

	/**
	 * Intercept outgoing WordPress HTTP requests with automatic tear_down cleanup.
	 */
	protected function stub_http_response( callable $handler ): void {
		$this->http_stub_filters[] = $handler;
		add_filter( 'pre_http_request', $handler, 10, 3 );
	}

	/**
	 * Attach a WordPress filter/action that is automatically removed in tear_down().
	 */
	protected function track_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$this->tracked_filters[] = array(
			'hook'     => $hook,
			'callback' => $callback,
			'priority' => $priority,
		);
		add_filter( $hook, $callback, $priority, $accepted_args );
	}

	/**
	 * Build a frozen Action_Type_Registry for test action handlers.
	 *
	 * @param array<int, Action_Type> $types Action handlers.
	 */
	protected function action_registry( array $types ): Action_Type_Registry {
		$registry = new Action_Type_Registry( $types );
		$registry->freeze();
		return $registry;
	}

	/**
	 * Execute a callback while recording all SQL queries issued via $wpdb.
	 *
	 * @return array{result: mixed, count: int, queries: list<string>}
	 */
	protected function count_db_queries( callable $callback ): array {
		$queries = array();
		$logger  = static function ( string $sql ) use ( &$queries ): string {
			$queries[] = $sql;
			return $sql;
		};

		add_filter( 'query', $logger, PHP_INT_MIN );
		try {
			$result = $callback();
		} finally {
			remove_filter( 'query', $logger, PHP_INT_MIN );
		}

		return array(
			'result'  => $result,
			'count'   => count( $queries ),
			'queries' => $queries,
		);
	}

	/**
	 * Build a canonical Email action envelope for form/embed fixtures.
	 *
	 * @param array<string, mixed> $settings
	 * @return array{id: string, type: string, requirement: string, settings: array<string, mixed>}
	 */
	protected function email_action( array $settings = array(), ?string $id = null, string $requirement = '' ): array {
		return array(
			'id'          => $id ?? wp_generate_uuid4(),
			'type'        => 'email',
			'requirement' => $requirement,
			'settings'    => array_merge(
				array(
					'to'                => 'editor@example.org',
					'subject'           => '',
					'fromName'          => '',
					'replyToField'      => '',
					'additionalContent' => '',
				),
				$settings
			),
		);
	}

	/**
	 * Create a pwforms_submission post with optional meta and overrides.
	 *
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $post_overrides
	 */
	protected function create_submission_post(
		int $form_id,
		string $status = 'publish',
		array $meta = array(),
		array $post_overrides = array()
	): int {
		$args = array_merge(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => $status,
				'post_title'  => 'Submission',
			),
			$post_overrides
		);

		$submission_id = (int) self::factory()->post->create( $args );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );

		foreach ( $meta as $key => $value ) {
			update_post_meta( $submission_id, (string) $key, $value );
		}

		return $submission_id;
	}

	/**
	 * Return the first stored email action result entry for a submission, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	protected function first_email_action_result( int $submission_id ): ?array {
		$results = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		if ( ! is_array( $results ) ) {
			return null;
		}

		foreach ( $results as $entry ) {
			if ( is_array( $entry ) && 'email' === ( $entry['type'] ?? null ) ) {
				return $entry;
			}
		}

		return null;
	}
}
