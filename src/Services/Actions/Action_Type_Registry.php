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

	/** @var array<string, Action_Type> */
	private array $builtins;

	/** @var array<string, Action_Type> */
	private array $types = array();

	/** @var array<string, array<string, mixed>>|null */
	private ?array $definitions = null;

	/** @var array<string, array<string, mixed>>|null */
	private ?array $settings_definitions = null;

	/** @var array<string, Action_Type>|null */
	private ?array $settings_handlers = null;

	/** @var array<string, bool> */
	private array $singleton_cache = array();

	/** @var array<string, bool> */
	private array $blocking_cache = array();

	private bool $freezing = false;
	private bool $frozen   = false;

	/**
	 * Build the default built-in action handler list.
	 *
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

	/** Build and immediately freeze an isolated registry of built-in handlers. */
	public static function default_frozen( ?Email_Service $email_service = null, ?Settings_Repository $settings = null ): self {
		$registry = new self( self::default_builtins( $email_service, $settings ) );
		$registry->freeze();
		return $registry;
	}

	/** Whether a string is a valid canonical action type slug. */
	public static function is_valid_slug( string $type ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $type );
	}

	/** @param array<int|string, Action_Type> $builtins Built-in handlers. */
	public function __construct( array $builtins ) {
		$indexed = array();
		foreach ( $builtins as $handler ) {
			$type = $this->call_safely( static fn(): string => $handler->type(), '' );
			if ( self::is_valid_slug( $type ) ) {
				$indexed[ $type ] = $handler;
			}
		}
		$this->builtins = $indexed;
	}

	/** Register the request freeze point. */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'freeze' ), 5 );
	}

	/** Apply the public registration filter and freeze the valid final map. */
	public function freeze(): void {
		if ( $this->frozen || $this->freezing ) {
			return;
		}
		$this->freezing = true;
		$filtered       = $this->call_safely(
			fn(): mixed => apply_filters( 'pwforms_action_types', $this->builtins ),
			$this->builtins
		);

		$valid = array();
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $type => $handler ) {
				if ( is_string( $type ) && self::is_valid_slug( $type ) && $handler instanceof Action_Type && $type === $this->call_safely( static fn(): string => $handler->type(), '' ) ) {
					$valid[ $type ] = $handler;
				}
			}
		}

		$this->types    = $valid;
		$this->frozen   = true;
		$this->freezing = false;
	}

	/** Get one frozen handler. */
	public function get( string $type ): ?Action_Type {
		$this->assert_frozen();
		return $this->types[ $type ] ?? null;
	}

	/** @return array<string, Action_Type> */
	public function all(): array {
		$this->assert_frozen();
		return $this->types;
	}

	/** @return array<string, array<string, mixed>> */
	public function editor_definitions(): array {
		$this->assert_frozen();
		if ( null === $this->definitions ) {
			$this->ensure_settings_definitions();
			$definitions = $this->load_definitions(
				static fn( Action_Type $handler ): ?array => $handler->definition(),
				array( Action_Definition_Validator::class, 'normalize' )
			);
			foreach ( $definitions as $type => &$definition ) {
				$handler                 = $this->types[ $type ];
				$definition['type']      = $type;
				$definition['singleton'] = $this->is_singleton( $type );
				$definition['blocking']  = $this->is_blocking( $type );
				$definition['sensitive'] = $handler instanceof Sensitive_Action_Type;
				if ( isset( $this->settings_handlers[ $type ] ) ) {
					$definition['globalSettings'] = array(
						'configured' => $this->call_safely( static fn(): bool => $handler->settings_configured(), false ),
					);
				}
			}
			unset( $definition );
			$this->definitions = $definitions;
		}
		return $this->definitions;
	}

	/** @return array<string, array<string, mixed>> */
	public function settings_definitions(): array {
		$this->assert_frozen();
		$this->ensure_settings_definitions();
		return $this->settings_definitions ?? array();
	}

	/** @return array<string, Action_Type> */
	public function settings_handlers(): array {
		$this->assert_frozen();
		$this->ensure_settings_definitions();
		return $this->settings_handlers ?? array();
	}

	/** Return whether a registered handler declares singleton cardinality. */
	public function is_singleton( string $type ): bool {
		$this->assert_frozen();
		return $this->singleton_cache[ $type ] ??= isset( $this->types[ $type ] )
			&& $this->call_safely( fn(): bool => $this->types[ $type ]->is_singleton(), false );
	}

	/** Return whether a registered handler blocks visitor confirmation on failure. */
	public function is_blocking( string $type ): bool {
		$this->assert_frozen();
		return $this->blocking_cache[ $type ] ??= isset( $this->types[ $type ] )
			&& $this->call_safely( fn(): bool => $this->types[ $type ]->is_blocking(), false );
	}

	/** Return whether a registered handler handles request-scoped sensitive fields. */
	public function is_sensitive( string $type ): bool {
		$this->assert_frozen();
		return isset( $this->types[ $type ] ) && $this->types[ $type ] instanceof Sensitive_Action_Type;
	}

	private function ensure_settings_definitions(): void {
		if ( null !== $this->settings_definitions && null !== $this->settings_handlers ) {
			return;
		}
		$this->settings_definitions = $this->load_definitions(
			static fn( Action_Type $handler ): ?array => $handler->settings_definition(),
			array( Action_Definition_Validator::class, 'normalize_settings' )
		);
		$this->settings_handlers    = array_intersect_key( $this->types, $this->settings_definitions );
	}

	/**
	 * @param callable(Action_Type): ?array<string, mixed>         $getter    Raw definition callback.
	 * @param callable(array<string, mixed>): ?array<string, mixed> $validator Definition normalizer.
	 * @return array<string, array<string, mixed>>
	 */
	private function load_definitions( callable $getter, callable $validator ): array {
		$definitions = array();
		foreach ( $this->types as $type => $handler ) {
			$raw = $this->call_safely( static fn(): ?array => $getter( $handler ), null );
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$clean = $this->call_safely( static fn(): ?array => $validator( $raw ), null );
			if ( null !== $clean ) {
				$definitions[ $type ] = $clean;
			}
		}
		return $definitions;
	}

	/**
	 * @template T
	 * @param callable(): T $callback Fault-isolated handler call.
	 * @param T             $fallback Fallback value when the handler throws.
	 * @return T
	 */
	private function call_safely( callable $callback, mixed $fallback ): mixed {
		try {
			return $callback();
		} catch ( Throwable ) {
			return $fallback;
		}
	}

	private function assert_frozen(): void {
		if ( ! $this->frozen ) {
			throw new LogicException( 'The action type registry has not been frozen.' );
		}
	}
}
