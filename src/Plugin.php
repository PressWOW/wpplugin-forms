<?php
/**
 * Main plugin orchestrator.
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

namespace PressWOW\Forms;

use PressWOW\Forms\Abilities\Abilities_Registrar;
use PressWOW\Forms\Admin\Editor_Assets;
use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Blocks\Block_Registrar;
use PressWOW\Forms\Blocks\Field_Block_Renderer;
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\REST\Response_Controller;
use PressWOW\Forms\REST\Submission_Controller;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Akismet_Service;
use PressWOW\Forms\Services\Branching_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Draft_Retention;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Email_Template;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Field_Key_Persistence;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Reference_Canonicalizer;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Privacy;
use PressWOW\Forms\Services\Submission_Rate_Limiter;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;
use PressWOW\Forms\Options\Settings_Repository;

/**
 * Singleton plugin container.
 */
final class Plugin {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether plugin hooks and shared services have already initialized.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Service container.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * Get the plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Initialize plugin services.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		$this->init_shared_services();
		$this->register_shared_hooks();
		$this->register_deferred_audiences();

		if ( is_admin() ) {
			$this->init_admin_services();
			$this->register_admin_hooks();
		}
	}

	/**
	 * Initialize services.
	 *
	 * @return void
	 */
	private function init_shared_services(): void {
		$this->services['multilingual_integration'] = new Multilingual_Facade();
		$this->services['submission_post_type']     = new Submission_Post_Type();
		$this->services['form_query']               = new Form_Query_Service( $this->services['multilingual_integration'] );
		$this->services['field_key_persistence']    = new Field_Key_Persistence();
		$this->services['validation_rule_registry'] = new Validation_Rule_Registry();
		$this->services['validation_rule_schema']   = new Validation_Rule_Schema( $this->services['validation_rule_registry'] );
		$this->services['validation_rule_compiler'] = new Validation_Rule_Compiler(
			$this->services['validation_rule_registry'],
			$this->services['validation_rule_schema'],
		);
		$this->services['schema_parser']            = new Form_Schema_Parser(
			validation_compiler: $this->services['validation_rule_compiler'],
			multilingual: $this->services['multilingual_integration'],
		);
		$this->services['email_template']           = new Email_Template();
		$this->services['email']                    = new Email_Service(
			template: $this->services['email_template'],
		);

		// Keep one set of built-in handler instances. The public registry freezes
		// them once for the resolver and runner, so save/read/runtime use the same
		// validated handlers without reapplying the public filter.
		$this->services['settings_repository']  = new Settings_Repository();
		$this->services['action_type_registry'] = new Action_Type_Registry(
			Action_Type_Registry::default_builtins( $this->services['email'], $this->services['settings_repository'] )
		);
		$this->services['action_resolver']      = new Action_Resolver( $this->services['action_type_registry'] );
		$action_definitions                     = fn(): array => $this->services['action_type_registry']->editor_definitions();
		$validation_definitions                 = fn(): array => $this->services['validation_rule_registry']->editor_definitions();
		$formula_catalog                        = new Formula_Source_Catalog( $validation_definitions, $action_definitions );
		$this->services['form_post_type']       = new Form_Post_Type(
			new Formula_Persistence_Validator(
				catalog: $formula_catalog,
				canonicalizer: new Formula_Reference_Canonicalizer( $formula_catalog, $action_definitions ),
			)
		);

		// Tamper-safe per-embed override resolver (WX-3). Shares the SAME
		// Action_Resolver so override actions re-run through the identical sanitize
		// gate. Reads override values ONLY from trusted host-post content; injected
		// into the completion paths + the embed renderer.
		$this->services['embed_resolver']           = new Embed_Settings_Resolver(
			action_resolver: $this->services['action_resolver'],
			multilingual: $this->services['multilingual_integration'],
		);
		$this->services['response_schema_snapshot'] = new Response_Schema_Snapshot( $this->services['schema_parser'] );
		$this->services['render_generation']        = new Render_Generation_Token(
			$this->services['response_schema_snapshot'],
			$this->services['embed_resolver'],
		);

		$this->services['meta_registrar']          = new Meta_Registrar(
			action_resolver: $this->services['action_resolver'],
			action_registry: $this->services['action_type_registry'],
			schema_parser: $this->services['schema_parser'],
			multilingual: $this->services['multilingual_integration'],
		);
		$this->services['form_renderer']           = new Form_Renderer(
			schema_parser: $this->services['schema_parser'],
			render_generation: $this->services['render_generation'],
		);
		$this->services['field_renderer']          = new Field_Block_Renderer();
		$this->services['form_block']              = new Form_Block(
			renderer: $this->services['form_renderer'],
			embed_resolver: $this->services['embed_resolver'],
			multilingual: $this->services['multilingual_integration'],
		);
		$this->services['block_registrar']         = new Block_Registrar(
			form_block: $this->services['form_block'],
			field_renderer: $this->services['field_renderer'],
		);
		$this->services['asset_loader']            = new Asset_Loader();
		$this->services['draft_retention']         = new Draft_Retention();
		$this->services['submission_rate_limiter'] = new Submission_Rate_Limiter();

		$this->services['submission_privacy'] = new Submission_Privacy();
	}

	/** Compose administrator-only services. */
	private function init_admin_services(): void {
		$this->services['settings_page'] ??= new Settings_Page(
			action_types: $this->services['action_type_registry'],
			settings: $this->services['settings_repository'],
		);
		$this->services['editor_assets'] ??= new Editor_Assets(
			action_types: $this->services['action_type_registry'],
			validation_rules: $this->services['validation_rule_registry'],
		);
	}

	/** Compose submission and response services only when REST is initialized. */
	private function init_rest_services(): void {
		if ( isset( $this->services['response_controller'] ) ) {
			return;
		}

		$this->services['field_validation']      = new Field_Validation();
		$this->services['action_runner']         = new Action_Runner( $this->services['action_type_registry'] );
		$this->services['client_ip']             = new Client_IP();
		$this->services['akismet']               = new Akismet_Service( client_ip: $this->services['client_ip'] );
		$this->services['visibility_evaluator']  = new Visibility_Evaluator( schema_parser: $this->services['schema_parser'] );
		$this->services['submission']            = new Submission_Service(
			schema_parser: $this->services['schema_parser'],
			email_service: $this->services['email'],
			client_ip: $this->services['client_ip'],
			akismet: $this->services['akismet'],
			settings: $this->services['settings_repository'],
			action_runner: $this->services['action_runner'],
			action_resolver: $this->services['action_resolver'],
			embed_resolver: $this->services['embed_resolver'],
			visibility_evaluator: $this->services['visibility_evaluator'],
			field_validation: $this->services['field_validation'],
			rate_limiter: $this->services['submission_rate_limiter'],
		);
		$this->services['field_page_validator']  = new Field_Page_Validator(
			submission: $this->services['submission'],
			field_validation: $this->services['field_validation'],
		);
		$this->services['response']              = new Response_Service(
			email: $this->services['email'],
			submission: $this->services['submission'],
			parser: $this->services['schema_parser'],
			validator: $this->services['field_page_validator'],
			embed_resolver: $this->services['embed_resolver'],
			visibility_evaluator: $this->services['visibility_evaluator'],
			draft_retention: $this->services['draft_retention'],
			schema_snapshot: $this->services['response_schema_snapshot'],
			rate_limiter: $this->services['submission_rate_limiter'],
		);
		$this->services['branching']             = new Branching_Service();
		$this->services['form_controller']       = new Form_Controller(
			form_query: $this->services['form_query'],
			action_resolver: $this->services['action_resolver'],
			schema_parser: $this->services['schema_parser'],
		);
		$this->services['submission_controller'] = new Submission_Controller(
			submission_service: $this->services['submission'],
			render_generation: $this->services['render_generation'],
		);
		$this->services['response_controller']   = new Response_Controller(
			response: $this->services['response'],
			submission: $this->services['submission'],
			parser: $this->services['schema_parser'],
			renderer: $this->services['form_renderer'],
			validator: $this->services['field_page_validator'],
			branching: $this->services['branching'],
			client_ip: $this->services['client_ip'],
			visibility_evaluator: $this->services['visibility_evaluator'],
			render_generation: $this->services['render_generation'],
		);
	}

	/**
	 * Register service hooks.
	 *
	 * @return void
	 */
	private function register_shared_hooks(): void {
		$this->services['settings_repository']->register_hooks();
		$this->services['multilingual_integration']->register_hooks();
		$this->services['action_type_registry']->register_hooks();
		$this->services['validation_rule_registry']->register_hooks();
		$this->services['form_post_type']->register_hooks();
		$this->services['field_key_persistence']->register_hooks();
		$this->services['submission_post_type']->register_hooks();
		$this->services['meta_registrar']->register_hooks();
		$this->services['block_registrar']->register_hooks();
		$this->services['asset_loader']->register_hooks();
		$this->services['draft_retention']->register_hooks();
		$this->services['submission_rate_limiter']->register_hooks();
		$this->services['submission_privacy']->register_hooks();
	}

	/** Register administrator-only hooks. */
	private function register_admin_hooks(): void {
		$this->services['editor_assets']->register_hooks();
		$this->services['settings_page']->register_hooks();
	}

	/** Register lazy REST and Abilities composition before hook registration. */
	private function register_deferred_audiences(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/** Compose Abilities registrar when WordPress initializes Abilities API. */
	private function init_ability_services(): void {
		$this->services['abilities_registrar'] ??= new Abilities_Registrar(
			form_query: $this->services['form_query'],
			schema_parser: $this->services['schema_parser'],
		);
	}

	/** Register Forms Abilities API categories. */
	public function register_ability_categories(): void {
		$this->init_ability_services();
		$this->services['abilities_registrar']->register_category();
	}

	/** Register Forms Abilities API read-only abilities. */
	public function register_abilities(): void {
		$this->init_ability_services();
		$this->services['abilities_registrar']->register_abilities();
	}

	/** Compose REST services before controllers add their priority-10 callbacks. */
	public function register_rest_hooks(): void {
		$this->init_rest_services();

		foreach ( array( 'form_controller', 'submission_controller', 'response_controller' ) as $controller_key ) {
			$controller = $this->services[ $controller_key ];
			if ( false === has_action( 'rest_api_init', array( $controller, 'register_routes' ) ) ) {
				$controller->register_hooks();
			}
		}
	}

	/**
	 * Get a service by name.
	 *
	 * @param string $name Service name.
	 * @return object|null
	 */
	public function get_service( string $name ): ?object {
		$rest_services = array(
			'field_validation',
			'action_runner',
			'client_ip',
			'akismet',
			'visibility_evaluator',
			'submission',
			'field_page_validator',
			'response',
			'branching',
			'form_controller',
			'submission_controller',
			'response_controller',
		);
		if ( ! isset( $this->services[ $name ] ) && in_array( $name, $rest_services, true ) ) {
			$this->init_rest_services();
		}

		if ( ! isset( $this->services[ $name ] ) && in_array( $name, array( 'settings_page', 'editor_assets' ), true ) ) {
			$this->init_admin_services();
		}

		if ( ! isset( $this->services[ $name ] ) && 'abilities_registrar' === $name ) {
			$this->init_ability_services();
		}

		return $this->services[ $name ] ?? null;
	}
}
