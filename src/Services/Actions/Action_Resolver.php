<?php
/**
 * Effective-actions resolver and the single action sanitize gate.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use Throwable;

/**
 * Resolves a form's effective action list and normalizes raw action arrays.
 *
 * Back-compat (no migration): if `_pwforms_actions` is set + non-empty it wins
 * (structurally normalized on read); otherwise a default single email action is synthesized
 * from the legacy recipient/subject/from/reply-to meta, defaulting the recipient
 * to the site `admin_email`. The seed is recomputed on read, so existing forms
 * keep emailing exactly as before until the editor explicitly saves actions.
 *
 * Persistence sanitization and runtime structural normalization are separate:
 * provider sanitizers run on save and exactly once at action execution, never
 * while effective actions are merely being resolved.
 */
final class Action_Resolver {

	/**
	 * Hard cap on actions per form, to bound abuse.
	 */
	public const MAX_ACTIONS = 20;

	/** Maximum nested array depth below the settings root. */
	public const MAX_SETTING_DEPTH = 5;

	/** Maximum entries retained in each settings object or list. */
	public const MAX_SETTING_ENTRIES = 100;

	/** Maximum characters retained in each settings key or string value. */
	public const MAX_STRING_LENGTH = 20_000;

	/**
	 * Frozen request registry, shared in production and isolated for direct use.
	 */
	private Action_Type_Registry $registry;

	private Action_Planner $planner;

	private Formula_Source_Validator $source_validator;

	/**
	 * Constructor.
	 *
	 * Production passes the request-scoped registry after arranging its `init`
	 * priority-5 freeze. Direct callers may pass the historical handler array (or
	 * omit it for isolated built-ins); that creates and immediately freezes an
	 * isolated registry whose inputs are already final.
	 *
	 * @param Action_Type_Registry|array<int|string, Action_Type>|null $registry_or_types Shared registry or legacy handler list.
	 * @param Formula_Source_Validator|null                            $source_validator Exact-source validator.
	 */
	public function __construct( Action_Type_Registry|array|null $registry_or_types = null, ?Formula_Source_Validator $source_validator = null ) {
		$this->source_validator = $source_validator ?? new Formula_Source_Validator();
		if ( $registry_or_types instanceof Action_Type_Registry ) {
			$this->registry = $registry_or_types;
			$this->planner  = new Action_Planner( $this->registry );

			return;
		}

		if ( null === $registry_or_types ) {
			$this->registry = Action_Type_Registry::default_frozen();
		} else {
			$this->registry = new Action_Type_Registry( $registry_or_types );
			$this->registry->freeze();
		}
		$this->planner = new Action_Planner( $this->registry );
	}

	/** Whether settings can pass structural normalization byte-for-byte. */
	public static function is_exact_settings( mixed $settings ): bool {
		return is_array( $settings ) && self::is_exact_settings_array( $settings, 0 );
	}

	/**
	 * Validate one settings array at its resolver depth.
	 *
	 * @param array<mixed> $value Settings array.
	 */
	private static function is_exact_settings_array( array $value, int $depth ): bool {
		if ( $depth > self::MAX_SETTING_DEPTH || count( $value ) > self::MAX_SETTING_ENTRIES ) {
			return false;
		}

		$is_list = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			if ( ! $is_list && ! self::is_exact_settings_string( (string) $key ) ) {
				return false;
			}
			if ( ! self::is_exact_settings_value( $item, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/** Validate one JSON-like settings value without rewriting it. */
	private static function is_exact_settings_value( mixed $value, int $depth ): bool {
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}

		if ( is_float( $value ) ) {
			return is_finite( $value );
		}

		if ( is_string( $value ) ) {
			return self::is_exact_settings_string( $value );
		}

		return is_array( $value ) && self::is_exact_settings_array( $value, $depth );
	}

	/** Validate UTF-8 and the resolver's environment-aware string bound. */
	private static function is_exact_settings_string( string $value ): bool {
		if ( 1 !== preg_match( '//u', $value ) ) {
			return false;
		}

		$length = function_exists( 'mb_strlen' )
			? mb_strlen( $value, 'UTF-8' )
			: strlen( $value );

		return $length <= self::MAX_STRING_LENGTH;
	}

	/**
	 * Resolve a form's effective action list.
	 *
	 * @param int $form_id Form post ID.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	public function resolve_form_actions( int $form_id ): array {
		$stored = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );

		if ( is_array( $stored ) && array() !== $stored ) {
			$clean = $this->normalize_structure( $stored );
			if ( array() !== $clean ) {
				return $clean;
			}
		}

		return $this->seed_default_email_action( $form_id );
	}

	/**
	 * Sanitize a raw actions array into stable action envelopes.
	 *
	 * The optional source argument is retained for compatibility with callers that
	 * distinguish form/embed normalization. It deliberately does not affect IDs:
	 * metadata sanitize callbacks do not receive a post ID, so compatibility IDs
	 * depend only on position, type, and canonical settings.
	 *
	 * @param mixed  $value  Raw actions value.
	 * @param string $source Optional caller context; deliberately ignored.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	public function sanitize( mixed $value, string $source = '' ): array {
		return $this->sanitize_for_persistence( $value, $source );
	}

	/**
	 * Sanitize actions before persistence through the active provider contracts.
	 *
	 * @param mixed  $value  Raw actions value.
	 * @param string $source Optional caller context; deliberately ignored.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	public function sanitize_for_persistence( mixed $value, string $source = '' ): array {
		unset( $source );

		return $this->planner->prune_singletons( $this->normalize( $value, true, false ) );
	}

	/**
	 * Authorize sanitized action settings at a trusted persistence boundary.
	 *
	 * Protected settings may remain unchanged only when a previous envelope has
	 * the same stable UUID and immutable type. Unavailable action types remain
	 * structurally preservable because no active provider can authorize them.
	 *
	 * @param mixed  $value    Proposed action list.
	 * @param mixed  $previous Previously persisted action list for this placement.
	 * @param string $source   Persistence source for diagnostics and future contracts.
	 */
	public function is_persistence_authorized( mixed $value, mixed $previous = array(), string $source = '' ): bool {
		unset( $source );

		if ( ! $this->raw_action_ids_are_unique( $value ) ) {
			return false;
		}

		$proposed       = $this->sanitize_for_persistence( $value );
		$previous_clean = $this->normalize_structure( $previous );
		$previous_by_id = array();
		$proposed_ids   = array();
		foreach ( $proposed as $action ) {
			$id = strtolower( $action['id'] );
			if ( isset( $proposed_ids[ $id ] ) ) {
				return false;
			}
			$proposed_ids[ $id ] = true;
		}

		foreach ( $previous_clean as $action ) {
			$previous_by_id[ strtolower( $action['id'] ) . "\n" . $action['type'] ] = $action;
		}

		foreach ( $proposed as $action ) {
			$handler = $this->registry->get( $action['type'] );
			if ( ! $handler instanceof Action_Type ) {
				continue;
			}

			$key            = strtolower( $action['id'] ) . "\n" . $action['type'];
			$prior          = $previous_by_id[ $key ] ?? null;
			$config         = $action['settings'];
			$config['type'] = $action['type'];
			$prior_config   = null;
			if ( is_array( $prior ) ) {
				$prior_config         = $prior['settings'];
				$prior_config['type'] = $prior['type'];
			}

			try {
				if ( ! $handler->authorize_persistence( $config, $prior_config ) ) {
					return false;
				}
			} catch ( Throwable ) {
				return false;
			}
		}

		return true;
	}

	/** Reject repeated canonical UUIDs before persistence normalization can repair them. */
	private function raw_action_ids_are_unique( mixed $value ): bool {
		if ( ! is_array( $value ) ) {
			return true;
		}

		$seen = array();
		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$type = $this->normalize_type( $entry['type'] ?? null );
			$id   = is_string( $entry['id'] ?? null ) ? trim( $entry['id'] ) : '';
			if ( ! $this->is_valid_type( $type ) || ! $this->is_valid_uuid( $id ) ) {
				continue;
			}

			$id = strtolower( $id );
			if ( isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}

		return true;
	}

	/**
	 * Structurally normalize actions for one runtime execution pass.
	 *
	 * Unlike sanitize(), this seam never invokes a provider sanitizer or merges
	 * definition defaults. Resolver-owned compatibility IDs are retained so an
	 * already-resolved action keeps the same audit identity through execution.
	 *
	 * @param mixed $value Raw action list.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	public function normalize_structure( mixed $value ): array {
		return $this->planner->normalize( $this->normalize( $value, false, true ) );
	}

	/**
	 * Normalize and preflight one runtime action list against its real namespace.
	 *
	 * @param array<string, bool>   $invalid_action_ids Actions already diagnosed by definition-driven integrity checks.
	 * @param array<string, string> $sensitive_labels   Present Password keys mapped to safe labels.
	 */
	public function preflight_structure( mixed $value, Action_Context $context, array $invalid_action_ids = array(), array $sensitive_labels = array() ): Action_Plan {
		return $this->planner->preflight(
			$this->normalize( $value, false, true ),
			$context->payload,
			$context->labels,
			$context->details->variables(),
			array(),
			$invalid_action_ids,
			$sensitive_labels
		);
	}

	/**
	 * Normalize action envelopes with optional active-provider sanitization.
	 *
	 * @param mixed $value                      Raw action list.
	 * @param bool  $sanitize_active            Whether active handlers sanitize settings.
	 * @param bool  $preserve_compatibility_ids Whether resolver-owned IDs remain valid.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	private function normalize( mixed $value, bool $sanitize_active, bool $preserve_compatibility_ids ): array {

		if ( ! is_array( $value ) ) {
			return array();
		}

		$definitions = $this->registry->editor_definitions();
		$candidates  = array();
		$position    = 0;

		foreach ( $value as $entry ) {
			$current_position = $position;
			++$position;

			if ( ! is_array( $entry ) ) {
				continue;
			}

			$type = $this->normalize_type( $entry['type'] ?? null );
			if ( ! $this->is_valid_type( $type ) ) {
				continue;
			}
			$candidates[] = array(
				'entry'    => $entry,
				'position' => $current_position,
				'type'     => $type,
			);
		}

		$candidates = array_slice( $this->planner->prune_singletons( $candidates ), 0, self::MAX_ACTIONS );
		$clean      = array();
		$used_ids   = array();
		foreach ( $candidates as $candidate ) {
			$entry            = $candidate['entry'];
			$current_position = $candidate['position'];
			$type             = $candidate['type'];

			$definition  = $definitions[ $type ] ?? null;
			$is_envelope = $this->is_canonical_envelope( $entry );
			$requirement = $is_envelope && array_key_exists( 'requirement', $entry )
				? $this->normalize_requirement( $entry['requirement'] )
				: '';
			$settings    = $this->extract_settings( $entry, is_array( $definition ) ? $definition : null, $is_envelope );
			$handler     = $sanitize_active ? $this->registry->get( $type ) : null;

			if ( $handler instanceof Action_Type ) {
				$settings = $this->sanitize_active_settings(
					$type,
					$settings,
					$handler,
					$definition
				);
			}

			$id            = is_string( $entry['id'] ?? null ) ? trim( $entry['id'] ) : '';
			$normalized_id = strtolower( $id );
			if (
				( ! $this->is_valid_uuid( $id ) && ! ( $preserve_compatibility_ids && $this->is_compatibility_id( $id ) ) ) ||
				isset( $used_ids[ $normalized_id ] )
			) {
				$id = $this->compatibility_id( $current_position, $type, $requirement, $settings );
			}
			$used_ids[ strtolower( $id ) ] = true;

			$clean[] = array(
				'id'          => $id,
				'type'        => $type,
				'requirement' => $requirement,
				'settings'    => $settings,
			);
		}

		return $clean;
	}

	/**
	 * Normalize an envelope settings object or wrap a legacy flat action.
	 *
	 * @param array<mixed>              $entry      Raw action.
	 * @param array<string, mixed>|null $definition Normalized action definition.
	 * @return array<mixed>
	 */
	private function extract_settings( array $entry, ?array $definition, bool $is_envelope ): array {
		if ( $is_envelope ) {
			$raw = $entry['settings'];
		} else {
			$raw = $entry;
			unset( $raw['id'], $raw['type'] );
		}

		$valid    = true;
		$settings = $this->sanitize_settings( $raw, $definition, $valid );

		return $valid ? $settings : array();
	}

	/**
	 * Distinguish the canonical envelope from legacy flat provider config.
	 *
	 * @param array<mixed> $entry Raw action.
	 */
	private function is_canonical_envelope( array $entry ): bool {
		$envelope_keys = array(
			'id'          => true,
			'type'        => true,
			'requirement' => true,
			'settings'    => true,
		);

		return is_array( $entry['settings'] ?? null )
			&& array() === array_diff_key( $entry, $envelope_keys );
	}

	/**
	 * Preserve one safe condition source byte-for-byte.
	 *
	 * Parser errors remain saveable for editor diagnostics. Only source values
	 * that violate the shared type, encoding, control-character, or length
	 * boundary become a safe invalid condition so execution still fails closed.
	 */
	private function normalize_requirement( mixed $source ): string {
		$result = $this->source_validator->validate_expression( $source );

		return $result->success ? (string) $result->value : '=';
	}

	/**
	 * Merge valid configurable defaults and delegate to an active handler.
	 *
	 * A provider throwable never deletes an action. In that case the original,
	 * structurally normalized settings are retained without adding defaults.
	 *
	 * @param string                    $type       Action type.
	 * @param array<mixed>              $settings   Structurally normalized settings.
	 * @param Action_Type               $handler    Active handler.
	 * @param array<string, mixed>|null $definition Valid editor definition, when available.
	 * @return array<mixed>
	 */
	private function sanitize_active_settings( string $type, array $settings, Action_Type $handler, ?array $definition ): array {
		$config_settings = $settings;

		if ( is_array( $definition ) ) {
			$valid    = true;
			$defaults = $this->sanitize_structural_value( $definition['defaults'] ?? array(), 0, $valid );
			if ( $valid && is_array( $defaults ) ) {
				$config_settings = array_replace( $defaults, $settings );
			}
		}

		$config         = $config_settings;
		$config['type'] = $type;

		try {
			$sanitized = $handler->sanitize( $config );
			unset( $sanitized['type'] );

			$valid      = true;
			$normalized = $this->sanitize_settings( $sanitized, $definition, $valid );

			return $valid ? $normalized : $settings;
		} catch ( Throwable ) {
			return $settings;
		}
	}

	/**
	 * Normalize settings while preserving only definition-declared formula values.
	 *
	 * @param array<mixed>              $settings   Raw settings.
	 * @param array<string, mixed>|null $definition Normalized definition.
	 * @param bool                      $valid      Set false for unsupported values.
	 * @return array<mixed>
	 */
	private function sanitize_settings( array $settings, ?array $definition, bool &$valid ): array {
		$controls = array();
		foreach ( is_array( $definition['controls'] ?? null ) ? $definition['controls'] : array() as $control ) {
			if ( is_array( $control ) && is_string( $control['key'] ?? null ) ) {
				$controls[ $control['key'] ] = $control;
			}
		}

		$valid = true;
		$clean = array();
		$count = 0;
		foreach ( $settings as $key => $value ) {
			if ( $count >= self::MAX_SETTING_ENTRIES ) {
				break;
			}
			++$count;
			$clean_key  = $this->bound_setting_string( (string) $key );
			$control    = $controls[ $clean_key ] ?? null;
			$item_valid = true;
			$clean_item = $this->sanitize_control_value( $value, is_array( $control ) ? $control : null, $item_valid );
			if ( $item_valid ) {
				$clean[ $clean_key ] = $clean_item;
			}
		}
		return $clean;
	}

	/**
	 * @param array<string, mixed>|null $control Normalized control.
	 */
	private function sanitize_control_value( mixed $value, ?array $control, bool &$valid ): mixed {
		$formulas = true === ( $control['formulas'] ?? false );
		$type     = (string) ( $control['type'] ?? '' );
		if ( $formulas && in_array( $type, array( 'text', 'textarea' ), true ) && is_string( $value ) && str_contains( $value, '(=' ) ) {
			return $this->exact_formula_source( $value );
		}
		if ( $formulas && 'key_value' === $type && is_array( $value ) && array_is_list( $value ) ) {
			$rows = array();
			foreach ( array_slice( $value, 0, self::MAX_SETTING_ENTRIES ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$row_valid = true;
				$clean_row = $this->sanitize_structural_value( $row, 2, $row_valid );
				if ( $row_valid && is_array( $clean_row ) && is_string( $row['value'] ?? null ) && str_contains( $row['value'], '(=' ) ) {
					$clean_row['value'] = $this->exact_formula_source( $row['value'] );
				}
				if ( $row_valid ) {
					$rows[] = $clean_row;
				}
			}
			$valid = true;
			return $rows;
		}
		return $this->sanitize_structural_value( $value, 1, $valid );
	}

	/** Preserve valid authored formula bytes; otherwise apply the structural bound. */
	private function exact_formula_source( string $value ): string {
		$result = $this->source_validator->validate_template( $value );
		return $result->success ? (string) $result->value : $this->bound_setting_string( $value );
	}

	/**
	 * Recursively normalize JSON-like settings while retaining list/object shape.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $depth Current nested array depth (settings root is zero).
	 * @param bool  $valid Set false for unsupported values.
	 * @return mixed
	 */
	private function sanitize_structural_value( mixed $value, int $depth, bool &$valid ): mixed {
		$valid = true;

		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return $value;
		}

		if ( is_float( $value ) ) {
			if ( is_finite( $value ) ) {
				return $value;
			}

			$valid = false;

			return null;
		}

		if ( is_string( $value ) ) {
			return $this->bound_setting_string( $value );
		}

		if ( ! is_array( $value ) || $depth > self::MAX_SETTING_DEPTH ) {
			$valid = false;

			return null;
		}

		$is_list = array_is_list( $value );
		$clean   = array();
		$count   = 0;

		foreach ( $value as $key => $item ) {
			if ( $count >= self::MAX_SETTING_ENTRIES ) {
				break;
			}
			++$count;

			$item_valid = true;
			$clean_item = $this->sanitize_structural_value( $item, $depth + 1, $item_valid );
			if ( ! $item_valid ) {
				continue;
			}

			if ( $is_list ) {
				$clean[] = $clean_item;
				continue;
			}

			$clean_key = $this->bound_setting_string( (string) $key );

			$clean[ $clean_key ] = $clean_item;
		}

		return $clean;
	}

	/**
	 * Structurally bound one provider-owned string without semantic cleaning.
	 *
	 * The provider sanitizer owns tags, whitespace, controls, placeholders, and
	 * other content semantics. The resolver only establishes valid UTF-8 and the
	 * documented maximum length before persistence or runtime execution.
	 */
	private function bound_setting_string( string $value ): string {
		return $this->limit_string( wp_check_invalid_utf8( $value, true ) );
	}

	/**
	 * Limit a sanitized UTF-8 string without splitting a multibyte character.
	 */
	private function limit_string( string $value ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, self::MAX_STRING_LENGTH, 'UTF-8' );
		}

		return substr( $value, 0, self::MAX_STRING_LENGTH );
	}

	/**
	 * Create the source-independent ID for an action that has no valid UUID.
	 *
	 * @param int          $position Zero-based source position.
	 * @param string       $type     Sanitized type.
	 * @param string       $requirement Exact normalized requirement source.
	 * @param array<mixed> $settings    Final normalized settings.
	 */
	private function compatibility_id( int $position, string $type, string $requirement, array $settings ): string {
		$canonical = '' === $requirement
			? $this->canonicalize( $settings )
			: $this->canonicalize(
				array(
					'requirement' => $requirement,
					'settings'    => $settings,
				)
			);
		$json      = wp_json_encode(
			$canonical,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
		);
		$source    = $position . "\n" . $type . "\n" . ( is_string( $json ) ? $json : '{}' );

		return 'legacy-' . substr( hash( 'sha256', $source ), 0, 32 );
	}

	/**
	 * Sort object keys recursively while retaining list order.
	 *
	 * @param mixed $value Structurally normalized value.
	 * @return mixed
	 */
	private function canonicalize( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array_is_list( $value ) ) {
			return array_map( array( $this, 'canonicalize' ), $value );
		}

		$canonical = array();
		foreach ( $value as $key => $item ) {
			$canonical[ $key ] = $this->canonicalize( $item );
		}
		ksort( $canonical, SORT_STRING );

		return $canonical;
	}

	/**
	 * Synthesize the back-compat default single email action.
	 *
	 * @param int $form_id Form post ID.
	 * @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}>
	 */
	private function seed_default_email_action( int $form_id ): array {
		$recipient = trim( (string) get_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, true ) );
		if ( '' === $recipient ) {
			$recipient = sanitize_email( (string) get_option( 'admin_email' ) );
		}

		$actions = $this->normalize_structure(
			array(
				array(
					'type'     => 'email',
					'settings' => array(
						'to'           => $recipient,
						'subject'      => (string) get_post_meta( $form_id, Meta_Keys::EMAIL_SUBJECT, true ),
						'fromName'     => (string) get_post_meta( $form_id, Meta_Keys::FROM_NAME, true ),
						'replyToField' => (string) get_post_meta( $form_id, Meta_Keys::REPLY_TO_FIELD, true ),
					),
				),
			)
		);

		if ( array() === $actions ) {
			return array();
		}

		$actions[0]['id'] = 'default-email:' . $form_id;

		return $actions;
	}

	private function is_valid_type( string $type ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $type );
	}

	private function normalize_type( mixed $type ): string {
		if ( is_string( $type ) ) {
			return sanitize_key( $type );
		}

		if ( is_scalar( $type ) ) {
			return sanitize_key( (string) $type );
		}

		if ( $type instanceof \Stringable ) {
			try {
				return sanitize_key( (string) $type );
			} catch ( Throwable ) {
				return '';
			}
		}

		return '';
	}

	private function is_valid_uuid( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id );
	}

	private function is_compatibility_id( string $id ): bool {
		return 1 === preg_match( '/^(?:legacy-[0-9a-f]{32}|default-email:[0-9]+)$/', $id );
	}
}
