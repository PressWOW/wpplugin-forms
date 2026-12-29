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
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\REST\Response_Controller;
use PressWOW\Forms\REST\Submission_Controller;
use PressWOW\Forms\Services\Actions\Action_Planner;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Akismet_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Draft_Retention;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Key_Persistence;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Reference_Canonicalizer;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Privacy;
use PressWOW\Forms\Services\Submission_Rate_Limiter;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;

/** Singleton plugin container with declarative lazy service composition. */
final class Plugin {

	private const SHARED_HOOK_SERVICES = array(
		'settings_repository',
		'multilingual_integration',
		'action_type_registry',
		'validation_rule_registry',
		'form_post_type',
		'field_key_persistence',
		'submission_post_type',
		'meta_registrar',
		'block_registrar',
		'asset_loader',
		'draft_retention',
		'submission_rate_limiter',
		'submission_privacy',
	);

	private const REST_CONTROLLERS = array(
		'form_controller',
		'submission_controller',
		'response_controller',
	);

	/** @var array<string, class-string> Zero-arg services instantiated directly without closures. */
	private const SIMPLE_SERVICES = array(
		'settings_repository'      => Settings_Repository::class,
		'multilingual_integration' => Multilingual_Facade::class,
		'submission_post_type'     => Submission_Post_Type::class,
		'field_key_persistence'    => Field_Key_Persistence::class,
		'validation_rule_registry' => Validation_Rule_Registry::class,
		'formula_engine'           => Formula_Engine::class,
		'email'                    => Email_Service::class,
		'asset_loader'             => Asset_Loader::class,
		'draft_retention'          => Draft_Retention::class,
		'client_ip'                => Client_IP::class,
		'submission_privacy'       => Submission_Privacy::class,
		'field_validation'         => Field_Validation::class,
	);

	private static ?Plugin $instance = null;
	private bool $initialized        = false;

	/** @var array<string, object> */
	private array $services = array();

	/** @var array<string, callable(): object>|null */
	private ?array $factories = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	private function __clone() {}

	/** Initialize plugin services and hooks idempotently. */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		foreach ( self::SHARED_HOOK_SERVICES as $name ) {
			$service = $this->service( $name );
			if ( method_exists( $service, 'register_hooks' ) ) {
				$service->register_hooks();
			}
		}

		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );

		if ( is_admin() ) {
			$this->typed( 'editor_assets', Editor_Assets::class )->register_hooks();
			$this->typed( 'settings_page', Settings_Page::class )->register_hooks();
			add_action( 'admin_init', array( $this, 'maybe_enable_akismet' ), 25 );
		}
	}

	/** Auto-enable Akismet integration once when Akismet was active at activation time. */
	public function maybe_enable_akismet(): void {
		$settings = $this->typed( 'settings_repository', Settings_Repository::class );
		if ( $settings->consume_akismet_auto_enable() ) {
			$settings->update( 'akismet_enabled', true );
		}
	}

	public function register_ability_categories(): void {
		$this->typed( 'abilities_registrar', Abilities_Registrar::class )->register_category();
	}

	public function register_abilities(): void {
		$this->typed( 'abilities_registrar', Abilities_Registrar::class )->register_abilities();
	}

	/** Compose REST controllers before they add their priority-10 route callbacks. */
	public function register_rest_hooks(): void {
		foreach ( self::REST_CONTROLLERS as $key ) {
			$controller = $this->service( $key );
			if ( method_exists( $controller, 'register_hooks' ) && false === has_action( 'rest_api_init', array( $controller, 'register_routes' ) ) ) {
				$controller->register_hooks();
			}
		}
	}

	public function get_service( string $name ): ?object {
		if ( ! isset( $this->services[ $name ] ) && ! isset( self::SIMPLE_SERVICES[ $name ] ) && ! isset( $this->factories()[ $name ] ) ) {
			return null;
		}

		return $this->service( $name );
	}

	private function service( string $name ): object {
		if ( isset( $this->services[ $name ] ) ) {
			return $this->services[ $name ];
		}
		if ( isset( self::SIMPLE_SERVICES[ $name ] ) ) {
			$class                   = self::SIMPLE_SERVICES[ $name ];
			$this->services[ $name ] = new $class();
			return $this->services[ $name ];
		}

		$this->services[ $name ] = ( $this->factories()[ $name ] )();
		return $this->services[ $name ];
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class_name Expected class name.
	 * @return T
	 */
	private function typed( string $name, string $class_name ): object {
		$service = $this->service( $name );
		if ( ! $service instanceof $class_name ) {
			throw new \RuntimeException( sprintf( 'Service %s is not an instance of %s.', esc_html( $name ), esc_html( $class_name ) ) );
		}

		return $service;
	}

	/** @return array<string, callable(): object> */
	private function factories(): array {
		return $this->factories ??= array(
			'validation_rule_schema'   => fn(): Validation_Rule_Schema => new Validation_Rule_Schema( $this->typed( 'validation_rule_registry', Validation_Rule_Registry::class ) ),
			'validation_rule_compiler' => fn(): Validation_Rule_Compiler => new Validation_Rule_Compiler(
				$this->typed( 'validation_rule_registry', Validation_Rule_Registry::class ),
				$this->typed( 'validation_rule_schema', Validation_Rule_Schema::class ),
				$this->typed( 'formula_engine', Formula_Engine::class )
			),
			'schema_parser'            => fn(): Form_Schema_Parser => new Form_Schema_Parser(
				validation_compiler: $this->typed( 'validation_rule_compiler', Validation_Rule_Compiler::class ),
				multilingual: $this->typed( 'multilingual_integration', Multilingual_Facade::class )
			),
			'form_query'               => fn(): Form_Query_Service => new Form_Query_Service( $this->typed( 'multilingual_integration', Multilingual_Facade::class ) ),
			'action_type_registry'     => fn(): Action_Type_Registry => new Action_Type_Registry(
				Action_Type_Registry::default_builtins( $this->typed( 'email', Email_Service::class ), $this->typed( 'settings_repository', Settings_Repository::class ) )
			),
			'action_planner'           => fn(): Action_Planner => new Action_Planner(
				$this->typed( 'action_type_registry', Action_Type_Registry::class ),
				$this->typed( 'formula_engine', Formula_Engine::class )
			),
			'action_resolver'          => fn(): Action_Resolver => new Action_Resolver(
				$this->typed( 'action_type_registry', Action_Type_Registry::class ),
				planner: $this->typed( 'action_planner', Action_Planner::class )
			),
			'form_post_type'           => function (): Form_Post_Type {
				$action_defs     = fn(): array => $this->typed( 'action_type_registry', Action_Type_Registry::class )->editor_definitions();
				$validation_defs = fn(): array => $this->typed( 'validation_rule_registry', Validation_Rule_Registry::class )->editor_definitions();
				$catalog         = new Formula_Source_Catalog( $validation_defs, $action_defs );
				return new Form_Post_Type( new Formula_Persistence_Validator( catalog: $catalog, canonicalizer: new Formula_Reference_Canonicalizer( $catalog, $action_defs ) ) );
			},
			'embed_resolver'           => fn(): Embed_Settings_Resolver => new Embed_Settings_Resolver(
				action_resolver: $this->typed( 'action_resolver', Action_Resolver::class ),
				multilingual: $this->typed( 'multilingual_integration', Multilingual_Facade::class )
			),
			'response_schema_snapshot' => fn(): Response_Schema_Snapshot => new Response_Schema_Snapshot( $this->typed( 'schema_parser', Form_Schema_Parser::class ) ),
			'render_generation'        => fn(): Render_Generation_Token => new Render_Generation_Token(
				$this->typed( 'response_schema_snapshot', Response_Schema_Snapshot::class ),
				$this->typed( 'embed_resolver', Embed_Settings_Resolver::class )
			),
			'meta_registrar'           => fn(): Meta_Registrar => new Meta_Registrar(
				action_resolver: $this->typed( 'action_resolver', Action_Resolver::class ),
				action_registry: $this->typed( 'action_type_registry', Action_Type_Registry::class ),
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class ),
				multilingual: $this->typed( 'multilingual_integration', Multilingual_Facade::class ),
				action_planner: $this->typed( 'action_planner', Action_Planner::class )
			),
			'form_renderer'            => fn(): Form_Renderer => new Form_Renderer(
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class ),
				render_generation: $this->typed( 'render_generation', Render_Generation_Token::class )
			),
			'form_block'               => fn(): Form_Block => new Form_Block(
				renderer: $this->typed( 'form_renderer', Form_Renderer::class ),
				embed_resolver: $this->typed( 'embed_resolver', Embed_Settings_Resolver::class ),
				multilingual: $this->typed( 'multilingual_integration', Multilingual_Facade::class )
			),
			'block_registrar'          => fn(): Block_Registrar => new Block_Registrar( form_block: $this->typed( 'form_block', Form_Block::class ) ),
			'submission_rate_limiter'  => fn(): Submission_Rate_Limiter => new Submission_Rate_Limiter( $this->typed( 'client_ip', Client_IP::class ) ),
			'settings_page'            => fn(): Settings_Page => new Settings_Page(
				action_types: $this->typed( 'action_type_registry', Action_Type_Registry::class ),
				settings: $this->typed( 'settings_repository', Settings_Repository::class )
			),
			'editor_assets'            => fn(): Editor_Assets => new Editor_Assets(
				action_types: $this->typed( 'action_type_registry', Action_Type_Registry::class ),
				validation_rules: $this->typed( 'validation_rule_registry', Validation_Rule_Registry::class )
			),
			'action_runner'            => fn(): Action_Runner => new Action_Runner(
				$this->typed( 'action_type_registry', Action_Type_Registry::class ),
				$this->typed( 'action_planner', Action_Planner::class ),
				formula_engine: $this->typed( 'formula_engine', Formula_Engine::class )
			),
			'akismet'                  => fn(): Akismet_Service => new Akismet_Service( client_ip: $this->typed( 'client_ip', Client_IP::class ) ),
			'visibility_evaluator'     => fn(): Visibility_Evaluator => new Visibility_Evaluator(
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class ),
				engine: $this->typed( 'formula_engine', Formula_Engine::class )
			),
			'submission'               => fn(): Submission_Service => new Submission_Service(
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class ),
				client_ip: $this->typed( 'client_ip', Client_IP::class ),
				akismet: $this->typed( 'akismet', Akismet_Service::class ),
				settings: $this->typed( 'settings_repository', Settings_Repository::class ),
				action_runner: $this->typed( 'action_runner', Action_Runner::class ),
				action_resolver: $this->typed( 'action_resolver', Action_Resolver::class ),
				embed_resolver: $this->typed( 'embed_resolver', Embed_Settings_Resolver::class ),
				visibility_evaluator: $this->typed( 'visibility_evaluator', Visibility_Evaluator::class ),
				field_validation: $this->typed( 'field_validation', Field_Validation::class ),
				rate_limiter: $this->typed( 'submission_rate_limiter', Submission_Rate_Limiter::class ),
				draft_retention: $this->typed( 'draft_retention', Draft_Retention::class ),
				schema_snapshot: $this->typed( 'response_schema_snapshot', Response_Schema_Snapshot::class )
			),
			'form_controller'          => fn(): Form_Controller => new Form_Controller(
				form_query: $this->typed( 'form_query', Form_Query_Service::class ),
				action_resolver: $this->typed( 'action_resolver', Action_Resolver::class ),
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class )
			),
			'submission_controller'    => fn(): Submission_Controller => new Submission_Controller(
				submission_service: $this->typed( 'submission', Submission_Service::class ),
				render_generation: $this->typed( 'render_generation', Render_Generation_Token::class ),
				client_ip: $this->typed( 'client_ip', Client_IP::class )
			),
			'response_controller'      => fn(): Response_Controller => new Response_Controller(
				submission: $this->typed( 'submission', Submission_Service::class ),
				renderer: $this->typed( 'form_renderer', Form_Renderer::class ),
				client_ip: $this->typed( 'client_ip', Client_IP::class ),
				render_generation: $this->typed( 'render_generation', Render_Generation_Token::class )
			),
			'abilities_registrar'      => fn(): Abilities_Registrar => new Abilities_Registrar(
				form_query: $this->typed( 'form_query', Form_Query_Service::class ),
				schema_parser: $this->typed( 'schema_parser', Form_Schema_Parser::class )
			),
		);
	}
}
