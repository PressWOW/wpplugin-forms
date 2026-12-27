<?php
/**
 * Request-scoped action type registry.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use LogicException;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\Services\Email_Service;
use Throwable;

/**
 * Freezes action handlers and editor definitions once per request.
 */
final class Action_Type_Registry {

	/**
	 * Original built-in handlers.
	 *
	 * @var array<string, Action_Type>
	 */
	private array $builtins;

	/**
	 * Frozen handlers.
	 *
	 * @var array<string, Action_Type>
	 */
	private array $types = array();

	/**
	 * Frozen editor definitions, built lazily on first access.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $definitions = null;

	/**
	 * Frozen global settings definitions, built lazily on first access.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $settings_definitions = null;

	/**
	 * Handlers owning valid global settings definitions, resolved lazily on first access.
	 *
	 * @var array<string, Action_Type>|null
	 */
	private ?array $settings_handlers = null;

	private bool $freezing = false;
	private bool $frozen   = false;

	/**
	 * Build the default built-in action handler list.
	 *
	 * @param Email_Service|null       $email_service Shared email sender.
	 * @param Settings_Repository|null $settings      Shared settings repository.
	 * @return array<int, Action_Type>
	 */
	public static function default_builtins( ?Email_Service $email_service = null, ?Settings_Repository $settings = null ): array {
		$types = array(
			new Email_Action( $email_service ?? new Email_Service() ),
			new Webhook_Action(),
			new MailerLite_Action( $settings ?? new Settings_Repository() ),
		);
		if ( ! is_multisite() ) {
			$types[] = new Register_User_Action();
		}

		return $types;
	}

	/**
	 * Build and immediately freeze an isolated registry of built-in handlers.
	 */
	public static function default_frozen( ?Email_Service $email_service = null, ?Settings_Repository $settings = null ): self {
		$registry = new self( self::default_builtins( $email_service, $settings ) );
		$registry->freeze();

		return $registry;
	}

	/**
	 * @param array<int|string, Action_Type> $builtins Built-in handlers.
	 */
	public function __construct( array $builtins ) {
		$this->builtins = $this->index_builtins( $builtins );
	}

	/**
	 * Register the request freeze point.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'freeze' ), 5 );
	}

	/**
	 * Apply the public registration filter and freeze the valid final map.
	 */
	public function freeze(): void {
		if ( $this->frozen || $this->freezing ) {
			return;
		}

		$this->freezing = true;

		try {
			$filtered = apply_filters( 'pwforms_action_types', $this->builtins );
		} catch ( Throwable ) {
			$filtered = $this->builtins;
		}

		$this->types    = $this->validate_filtered_map( $filtered );
		$this->frozen   = true;
		$this->freezing = false;
	}

	/**
	 * Get one frozen handler.
	 */
	public function get( string $type ): ?Action_Type {
		$this->assert_frozen();

		return $this->types[ $type ] ?? null;
	}

	/**
	 * Get all frozen handlers in registration order.
	 *
	 * @return array<string, Action_Type>
	 */
	public function all(): array {
		$this->assert_frozen();

		return $this->types;
	}

	/**
	 * Get valid configurable definitions in registration order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function editor_definitions(): array {
		$this->assert_frozen();

		if ( null === $this->definitions ) {
			$this->ensure_settings_definitions();
			$this->definitions = $this->build_definitions( $this->types, $this->settings_handlers ?? array() );
		}

		return $this->definitions;
	}

	/**
	 * Get valid global settings definitions in registry order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_definitions(): array {
		$this->assert_frozen();
		$this->ensure_settings_definitions();

		return $this->settings_definitions ?? array();
	}

	/**
	 * Get handlers owning valid global settings definitions.
	 *
	 * @return array<string, Action_Type>
	 */
	public function settings_handlers(): array {
		$this->assert_frozen();
		$this->ensure_settings_definitions();

		return $this->settings_handlers ?? array();
	}

	private function ensure_settings_definitions(): void {
		if ( null !== $this->settings_definitions && null !== $this->settings_handlers ) {
			return;
		}

		[ $this->settings_definitions, $this->settings_handlers ] = $this->build_settings_definitions( $this->types );
	}

	/** Return whether a registered handler declares singleton cardinality. */
	public function is_singleton( string $type ): bool {
		$this->assert_frozen();
		if ( ! isset( $this->types[ $type ] ) ) {
			return false;
		}

		try {
			return $this->types[ $type ]->is_singleton();
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Return whether a registered handler blocks visitor confirmation on failure. */
	public function is_blocking( string $type ): bool {
		$this->assert_frozen();
		if ( ! isset( $this->types[ $type ] ) ) {
			return false;
		}

		try {
			return $this->types[ $type ]->is_blocking();
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Return whether a registered handler handles request-scoped sensitive fields. */
	public function is_sensitive( string $type ): bool {
		$this->assert_frozen();

		return isset( $this->types[ $type ] ) && $this->types[ $type ] instanceof Sensitive_Action_Type;
	}

	/**
	 * @param array<int|string, Action_Type> $builtins Built-in handlers.
	 * @return array<string, Action_Type>
	 */
	private function index_builtins( array $builtins ): array {
		$indexed = array();

		foreach ( $builtins as $handler ) {
			try {
				$type = $handler->type();
			} catch ( Throwable ) {
				continue;
			}

			if ( $this->is_valid_slug( $type ) ) {
				$indexed[ $type ] = $handler;
			}
		}

		return $indexed;
	}

	/**
	 * @param mixed $filtered Filter result.
	 * @return array<string, Action_Type>
	 */
	private function validate_filtered_map( mixed $filtered ): array {
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$valid = array();
		foreach ( $filtered as $type => $handler ) {
			if ( ! is_string( $type ) || ! $this->is_valid_slug( $type ) || ! $handler instanceof Action_Type ) {
				continue;
			}

			try {
				$handler_type = $handler->type();
			} catch ( Throwable ) {
				continue;
			}

			if ( $type !== $handler_type ) {
				continue;
			}

			$valid[ $type ] = $handler;
		}

		return $valid;
	}

	/**
	 * @param array<string, Action_Type> $types             Frozen handlers.
	 * @param array<string, Action_Type> $settings_handlers Handlers with valid settings definitions.
	 * @return array<string, array<string, mixed>>
	 */
	private function build_definitions( array $types, array $settings_handlers ): array {
		$definitions = array();

		foreach ( $types as $type => $handler ) {
			try {
				$raw_definition = $handler->definition();
			} catch ( Throwable ) {
				continue;
			}

			if ( ! is_array( $raw_definition ) ) {
				continue;
			}

			try {
				$definition = Action_Definition_Validator::normalize( $raw_definition );
			} catch ( Throwable ) {
				continue;
			}

			if ( null === $definition ) {
				continue;
			}

			try {
				$singleton = $handler->is_singleton();
			} catch ( Throwable ) {
				$singleton = false;
			}

			try {
				$blocking = $handler->is_blocking();
			} catch ( Throwable ) {
				$blocking = false;
			}

			$definition['type']      = $type;
			$definition['singleton'] = $singleton;
			$definition['blocking']  = $blocking;
			$definition['sensitive'] = $handler instanceof Sensitive_Action_Type;
			if ( isset( $settings_handlers[ $type ] ) ) {
				try {
					$configured = $settings_handlers[ $type ]->settings_configured();
				} catch ( Throwable ) {
					$configured = false;
				}

				$definition['globalSettings'] = array(
					'configured' => $configured,
				);
			}
			$definitions[ $type ] = $definition;
		}

		return $definitions;
	}

	/**
	 * Build validated settings definitions and their owning handlers.
	 *
	 * @param array<string, Action_Type> $types Frozen handlers.
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, Action_Type>}
	 */
	private function build_settings_definitions( array $types ): array {
		$definitions = array();
		$handlers    = array();

		foreach ( $types as $type => $handler ) {
			try {
				$raw_definition = $handler->settings_definition();
			} catch ( Throwable ) {
				continue;
			}

			if ( ! is_array( $raw_definition ) ) {
				continue;
			}

			try {
				$definition = Action_Definition_Validator::normalize_settings( $raw_definition );
			} catch ( Throwable ) {
				continue;
			}

			if ( null === $definition ) {
				continue;
			}

			$definitions[ $type ] = $definition;
			$handlers[ $type ]    = $handler;
		}

		return array( $definitions, $handlers );
	}

	private function assert_frozen(): void {
		if ( ! $this->frozen ) {
			throw new LogicException( 'The action type registry has not been frozen.' );
		}
	}

	private function is_valid_slug( string $type ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $type );
	}
}
