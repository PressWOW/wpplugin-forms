<?php
/**
 * Plugin boot / service-wiring smoke test (WX-3, mandatory).
 *
 * Guards against the failure mode that shipped a fatal to the live site in a
 * prior WX-3 attempt: a constructor named-argument in Plugin::init_services()
 * that did not match the target constructor's parameter name. That kind of
 * mismatch is a RUNTIME fatal that `php -l` cannot catch — it surfaces only when
 * the container is actually built.
 *
 * `Plugin::instance()->init()` runs at `plugins_loaded` during the test
 * bootstrap, so if any service constructor call were malformed the whole suite
 * would already fatal. This test additionally asserts that every wired service
 * RESOLVES to a non-null object of the expected class and that the public REST
 * routes register — so a regression here fails loudly and specifically.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Plugin;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\REST\Response_Controller;
use PressWOW\Forms\REST\Submission_Controller;

final class PluginBootIntegrationTest extends WP_UnitTestCase {

	/**
	 * Every wired service resolves to a non-null object of the expected class.
	 *
	 * A named-arg / constructor mismatch in Plugin::init_services() would fatal
	 * before this assertion is even reached; the explicit class checks then prove
	 * the WX-3 deps (embed_resolver, action_resolver) are wired into the right
	 * services rather than silently null.
	 */
	public function test_all_services_resolve(): void {
		$plugin = Plugin::instance();

		$expected = array(
			'submission'            => Submission_Service::class,
			'response'              => Response_Service::class,
			'embed_resolver'        => Embed_Settings_Resolver::class,
			'form_block'            => Form_Block::class,
			'form_controller'       => Form_Controller::class,
			'submission_controller' => Submission_Controller::class,
			'response_controller'   => Response_Controller::class,
		);

		foreach ( $expected as $name => $class ) {
			$service = $plugin->get_service( $name );
			$this->assertNotNull( $service, "Service '{$name}' did not resolve." );
			$this->assertInstanceOf( $class, $service, "Service '{$name}' is not a {$class}." );
		}
	}

	/**
	 * The embed resolver is reachable and returns the documented effective-settings
	 * shape for a plain form (no embed context) — proving the WX-3 service is wired
	 * end to end, not merely constructed.
	 */
	public function test_embed_resolver_returns_effective_settings_shape(): void {
		$resolver = Plugin::instance()->get_service( 'embed_resolver' );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $resolver );

		$form_id = self::factory()->post->create(
			array(
				'post_type'   => \PressWOW\Forms\PostTypes\Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Boot Form',
			)
		);

		$effective = $resolver->resolve( $form_id );

		$this->assertIsArray( $effective );
		$this->assertArrayHasKey( 'actions', $effective );
		$this->assertArrayHasKey( 'redirect_url', $effective );
		$this->assertArrayHasKey( 'label_position', $effective );
		$this->assertIsArray( $effective['actions'] );
	}

	/**
	 * Each REST controller resolves and exposes a callable `register_routes`.
	 *
	 * Deliberately does NOT build the REST server or fire `rest_api_init` here:
	 * doing so from this class (which runs immediately before PostTypesTest) leaks a
	 * cached `/wp/v2/pwforms_form` meta schema and breaks PostTypesTest's OPTIONS
	 * assertion. The actual `pwforms/v1` route registration AND behaviour are
	 * exercised end-to-end by SubmissionRestTest, ResponseRestIntegrationTest, and
	 * FormControllerIntegrationTest (each does real `rest_do_request` calls). This
	 * boot smoke test only needs to prove the controllers are wired (a named-arg
	 * fatal in Plugin.php would already have aborted the whole suite at boot).
	 */
	public function test_rest_controllers_are_wired(): void {
		$plugin = Plugin::instance();

		foreach (
			array(
				'submission_controller' => Submission_Controller::class,
				'response_controller'   => Response_Controller::class,
				'form_controller'       => Form_Controller::class,
			) as $name => $class
		) {
			$controller = $plugin->get_service( $name );
			$this->assertInstanceOf( $class, $controller, "Controller '{$name}' did not resolve to {$class}." );
			$this->assertTrue(
				is_callable( array( $controller, 'register_routes' ) ),
				"Controller '{$name}' has no callable register_routes()."
			);
		}
	}

	/**
	 * Boot composition must defer REST, administrator, and Abilities services
	 * until their matching WordPress audience hooks run.
	 */
	public function test_init_defers_rest_admin_and_abilities_until_their_audiences(): void {
		$this->assertFalse( is_admin() );

		$saved_filters = array();
		foreach ( $GLOBALS['wp_filter'] as $tag => $hook ) {
			$saved_filters[ $tag ] = $hook instanceof WP_Hook ? clone $hook : $hook;
		}

		try {
			$fresh = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
			$fresh->init();

			$services_prop = new \ReflectionProperty( Plugin::class, 'services' );
			$boot_services = $services_prop->getValue( $fresh );
			$this->assertIsArray( $boot_services );

			foreach ( array( 'submission', 'response', 'form_controller', 'submission_controller', 'response_controller', 'settings_page', 'editor_assets', 'abilities_registrar' ) as $deferred ) {
				$this->assertArrayNotHasKey( $deferred, $boot_services, "Service '{$deferred}' should not be composed at boot." );
			}

			$this->assertSame( 5, has_action( 'rest_api_init', array( $fresh, 'register_rest_hooks' ) ) );
			$this->assertSame( 10, has_action( 'wp_abilities_api_categories_init', array( $fresh, 'register_ability_categories' ) ) );
			$this->assertSame( 10, has_action( 'wp_abilities_api_init', array( $fresh, 'register_abilities' ) ) );

			$fresh->register_rest_hooks();
			$rest_services = $services_prop->getValue( $fresh );
			$this->assertIsArray( $rest_services );

			foreach ( array( 'submission', 'response', 'form_controller', 'submission_controller', 'response_controller' ) as $composed ) {
				$this->assertArrayHasKey( $composed, $rest_services );
			}
			foreach ( array( 'settings_page', 'editor_assets', 'abilities_registrar' ) as $still_deferred ) {
				$this->assertArrayNotHasKey( $still_deferred, $rest_services );
			}

			$this->assertNotFalse( has_action( 'rest_api_init', array( $rest_services['submission_controller'], 'register_routes' ) ) );
			$this->assertNotFalse( has_action( 'rest_api_init', array( $rest_services['response_controller'], 'register_routes' ) ) );
		} finally {
			$GLOBALS['wp_filter'] = $saved_filters;
		}
	}

	public function test_init_is_idempotent_skips_eager_textdomain_and_get_service_does_not_register_hooks(): void {
		$saved_filters = array();
		foreach ( $GLOBALS['wp_filter'] as $tag => $hook ) {
			$saved_filters[ $tag ] = $hook instanceof WP_Hook ? clone $hook : $hook;
		}

		$textdomain_calls = 0;
		$locale_tracker   = static function ( mixed $locale, string $domain ) use ( &$textdomain_calls ): mixed {
			if ( 'presswow-forms' === $domain ) {
				++$textdomain_calls;
			}
			return $locale;
		};
		add_filter( 'plugin_locale', $locale_tracker, 10, 2 );

		try {
			$fresh = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
			$fresh->init();
			$services_prop = new \ReflectionProperty( Plugin::class, 'services' );
			$first_map     = $services_prop->getValue( $fresh );
			$this->assertIsArray( $first_map );

			// Calling init() a second time is a no-op.
			$fresh->init();
			$second_map = $services_prop->getValue( $fresh );
			$this->assertSame( $first_map, $second_map );
			$this->assertSame( 0, $textdomain_calls, 'init() must not eagerly call load_plugin_textdomain() at plugins_loaded.' );

			// Resolving REST or Admin services via get_service() must not register hooks.
			$form_controller = $fresh->get_service( 'form_controller' );
			$settings_page   = $fresh->get_service( 'settings_page' );
			$this->assertInstanceOf( Form_Controller::class, $form_controller );
			$this->assertNotNull( $settings_page );
			$this->assertFalse( has_action( 'rest_api_init', array( $form_controller, 'register_routes' ) ) );
			$this->assertFalse( has_action( 'admin_menu', array( $settings_page, 'register_options_page' ) ) );

			// Calling register_rest_hooks() twice does not duplicate controller callbacks.
			$fresh->register_rest_hooks();
			$this->assertSame( 10, has_action( 'rest_api_init', array( $form_controller, 'register_routes' ) ) );
			$before_second = $GLOBALS['wp_filter']['rest_api_init'] instanceof WP_Hook ? count( $GLOBALS['wp_filter']['rest_api_init']->callbacks[10] ?? array() ) : 0;
			$fresh->register_rest_hooks();
			$after_second = $GLOBALS['wp_filter']['rest_api_init'] instanceof WP_Hook ? count( $GLOBALS['wp_filter']['rest_api_init']->callbacks[10] ?? array() ) : 0;
			$this->assertSame( $before_second, $after_second );

			// Widened WP-dependent callbacks also reject unexpected inputs safely.
			$form_block = $fresh->get_service( 'form_block' );
			$renderer   = $fresh->get_service( 'form_renderer' );
			$this->assertInstanceOf( Form_Block::class, $form_block );
			$this->assertSame( '', $form_block->render_callback( 'not-an-array', null, 'not-block' ) );
			$this->assertNotNull( $renderer );
			$this->assertSame( '', $renderer->decorate_rendered_block( 123, null ) );
		} finally {
			$GLOBALS['wp_filter'] = $saved_filters;
		}
	}
}
