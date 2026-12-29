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
use PressWOW\Forms\Services\Schema_Value_Guard;
use Throwable;

/**
 * Resolves a form's persisted action list and normalizes action envelopes.
 */
final class Action_Resolver {

	/** Hard cap on actions per form, to bound abuse. */
	public const MAX_ACTIONS = 20;

	/** Maximum nested array depth below the settings root. */
	public const MAX_SETTING_DEPTH = 5;

	/** Maximum entries retained in each settings object or list. */
	public const MAX_SETTING_ENTRIES = 100;

	/** Maximum characters retained in each settings key or string value. */
	public const MAX_STRING_LENGTH = 20_000;

	private Action_Type_Registry $registry;
	private Action_Planner $planner;
	private Formula_Source_Validator $source_validator;

	/** @var array<string, array{controls: array<string, array<string, mixed>>, defaults: array<mixed>}> */
	private array $type_schemas = array();

	public function __construct(
		?Action_Type_Registry $registry = null,
		?Formula_Source_Validator $source_validator = null,
		?Action_Planner $planner = null
	) {
		$this->registry         = $registry ?? Action_Type_Registry::default_frozen();
		$this->source_validator = $source_validator ?? new Formula_Source_Validator();
		$this->planner          = $planner ?? new Action_Planner( $this->registry );
	}

	/** Whether settings can pass structural normalization byte-for-byte. */
	public static function is_exact_settings( mixed $settings ): bool {
		return is_array( $settings ) && self::is_exact_settings_node( $settings, 0 );
	}

	/** @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}> */
	public function resolve_form_actions( int $form_id ): array {
		$stored = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );
		return is_array( $stored ) && array() !== $stored ? $this->normalize( $stored, false ) : array();
	}

	/** @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}> */
	public function sanitize( mixed $value, string $source = '' ): array {
		return $this->sanitize_for_persistence( $value, $source );
	}

	/** @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}> */
	public function sanitize_for_persistence( mixed $value, string $source = '' ): array {
		unset( $source );
		return $this->normalize( $value, true );
	}

	/** Authorize sanitized action settings at a trusted persistence boundary. */
	public function is_persistence_authorized( mixed $value, mixed $previous = array(), string $source = '' ): bool {
		unset( $source );

		if ( is_array( $value ) ) {
			$seen = array();
			foreach ( $value as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$type  = self::normalize_type( $entry['type'] ?? null );
				$id    = is_string( $entry['id'] ?? null ) ? trim( $entry['id'] ) : '';
				$lower = strtolower( $id );
				if ( ! Action_Type_Registry::is_valid_slug( $type ) || ! wp_is_uuid( $lower ) ) {
					continue;
				}
				if ( isset( $seen[ $lower ] ) ) {
					return false;
				}
				$seen[ $lower ] = true;
			}
		}

		$proposed       = $this->normalize( $value, true );
		$previous_by_id = array();
		foreach ( $this->normalize( $previous, false ) as $action ) {
			$key                    = strtolower( $action['id'] ) . "\n" . $action['type'];
			$prior                  = $action['settings'];
			$prior['type']          = $action['type'];
			$previous_by_id[ $key ] = $prior;
		}

		foreach ( $proposed as $action ) {
			$handler = $this->registry->get( $action['type'] );
			if ( ! $handler instanceof Action_Type ) {
				continue;
			}
			$config         = $action['settings'];
			$config['type'] = $action['type'];
			$prior_config   = $previous_by_id[ strtolower( $action['id'] ) . "\n" . $action['type'] ] ?? null;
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

	/** @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}> */
	public function normalize_structure( mixed $value ): array {
		return $this->normalize( $value, false );
	}

	/**
	 * Normalize and preflight one runtime action list against its real namespace.
	 *
	 * @param array<string, bool>   $invalid_action_ids Actions diagnosed by integrity checks.
	 * @param array<string, string> $sensitive_labels   Present Password keys mapped to safe labels.
	 */
	public function preflight_structure( mixed $value, Action_Context $context, array $invalid_action_ids = array(), array $sensitive_labels = array() ): Action_Plan {
		return $this->planner->preflight(
			$this->normalize( $value, false ),
			$context->payload,
			$context->labels,
			$context->details->variables(),
			array(),
			$invalid_action_ids,
			$sensitive_labels
		);
	}

	/** @return array<int, array{id: string, type: string, requirement: string, settings: array<mixed>}> */
	private function normalize( mixed $value, bool $sanitize_active ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$definitions     = $this->registry->editor_definitions();
		$seen_singletons = array();
		$used_ids        = array();
		$clean           = array();
		$position        = 0;

		foreach ( $value as $entry ) {
			$current_position = $position;
			++$position;

			if ( ! is_array( $entry ) ) {
				continue;
			}
			$type = self::normalize_type( $entry['type'] ?? null );
			if ( ! Action_Type_Registry::is_valid_slug( $type ) ) {
				continue;
			}
			if ( $this->registry->is_singleton( $type ) ) {
				if ( isset( $seen_singletons[ $type ] ) ) {
					continue;
				}
				$seen_singletons[ $type ] = true;
			}
			if ( count( $clean ) >= self::MAX_ACTIONS ) {
				break;
			}

			$definition  = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			$requirement = '';
			if ( array_key_exists( 'requirement', $entry ) ) {
				$req_result  = $this->source_validator->validate_expression( $entry['requirement'] );
				$requirement = $req_result->success ? (string) $req_result->value : '=';
			}

			$schema   = null !== $definition ? $this->type_schema( $type, $definition ) : null;
			$controls = $schema['controls'] ?? array();
			$settings = $this->sanitize_settings( is_array( $entry['settings'] ?? null ) ? $entry['settings'] : array(), $controls );

			$handler = $sanitize_active ? $this->registry->get( $type ) : null;
			if ( $handler instanceof Action_Type ) {
				$config         = null !== $schema ? array_replace( $schema['defaults'], $settings ) : $settings;
				$config['type'] = $type;
				try {
					$sanitized = $handler->sanitize( $config );
					unset( $sanitized['type'] );
					$settings = $this->sanitize_settings( $sanitized, $controls );
				} catch ( Throwable $ignored ) {
					unset( $ignored );
				}
			}

			$id       = is_string( $entry['id'] ?? null ) ? trim( $entry['id'] ) : '';
			$lower_id = strtolower( $id );
			if ( ! wp_is_uuid( $lower_id ) || isset( $used_ids[ $lower_id ] ) ) {
				$canonical = Schema_Value_Guard::canonicalize(
					'' === $requirement ? $settings : array(
						'requirement' => $requirement,
						'settings'    => $settings,
					)
				);
				$json      = wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
				$id        = Action_Planner::uuid_from_seed( $current_position . "\n" . $type . "\n" . ( is_string( $json ) ? $json : '{}' ) );
				while ( isset( $used_ids[ strtolower( $id ) ] ) ) {
					$id = Action_Planner::uuid_from_seed( $id );
				}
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
	 * @param array<string, mixed> $definition Normalized definition.
	 * @return array{controls: array<string, array<string, mixed>>, defaults: array<mixed>}
	 */
	private function type_schema( string $type, array $definition ): array {
		if ( ! isset( $this->type_schemas[ $type ] ) ) {
			$controls = array();
			foreach ( is_array( $definition['controls'] ?? null ) ? $definition['controls'] : array() as $control ) {
				if ( is_array( $control ) && is_string( $control['key'] ?? null ) ) {
					$controls[ $control['key'] ] = $control;
				}
			}
			$valid                       = true;
			$defaults                    = $this->sanitize_structural_value( $definition['defaults'] ?? array(), 0, $valid );
			$this->type_schemas[ $type ] = array(
				'controls' => $controls,
				'defaults' => $valid && is_array( $defaults ) ? $defaults : array(),
			);
		}
		return $this->type_schemas[ $type ];
	}

	/**
	 * @param array<mixed>                        $settings Raw settings.
	 * @param array<string, array<string, mixed>> $controls Indexed controls.
	 * @return array<mixed>
	 */
	private function sanitize_settings( array $settings, array $controls ): array {
		$clean = array();
		$count = 0;
		foreach ( $settings as $key => $value ) {
			if ( $count >= self::MAX_SETTING_ENTRIES ) {
				break;
			}
			++$count;
			$clean_key  = self::bound_setting_string( (string) $key );
			$control    = $controls[ $clean_key ] ?? null;
			$formulas   = true === ( $control['formulas'] ?? false );
			$ctrl_type  = (string) ( $control['type'] ?? '' );
			$item_valid = true;

			if ( $formulas && in_array( $ctrl_type, array( 'text', 'textarea' ), true ) && is_string( $value ) && str_contains( $value, '(=' ) ) {
				$clean_item = $this->exact_formula_source( $value );
			} elseif ( $formulas && 'key_value' === $ctrl_type && is_array( $value ) && array_is_list( $value ) ) {
				$rows = array();
				foreach ( array_slice( $value, 0, self::MAX_SETTING_ENTRIES ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$row_valid = true;
					$clean_row = $this->sanitize_structural_value( $row, 2, $row_valid );
					if ( $row_valid && is_array( $clean_row ) ) {
						if ( is_string( $row['value'] ?? null ) && str_contains( $row['value'], '(=' ) ) {
							$clean_row['value'] = $this->exact_formula_source( $row['value'] );
						}
						$rows[] = $clean_row;
					}
				}
				$clean_item = $rows;
			} else {
				$clean_item = $this->sanitize_structural_value( $value, 1, $item_valid );
			}

			if ( $item_valid ) {
				$clean[ $clean_key ] = $clean_item;
			}
		}
		return $clean;
	}

	private function exact_formula_source( string $value ): string {
		$result = $this->source_validator->validate_template( $value );
		return $result->success ? (string) $result->value : self::bound_setting_string( $value );
	}

	/**
	 * Recursively normalize JSON-like settings while retaining list/object shape.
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
			return self::bound_setting_string( $value );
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
			} else {
				$clean[ self::bound_setting_string( (string) $key ) ] = $clean_item;
			}
		}
		return $clean;
	}

	private static function bound_setting_string( string $value ): string {
		if ( strlen( $value ) <= self::MAX_STRING_LENGTH && mb_check_encoding( $value, 'UTF-8' ) ) {
			return $value;
		}
		return mb_substr( wp_check_invalid_utf8( $value, true ), 0, self::MAX_STRING_LENGTH, 'UTF-8' );
	}

	private static function is_exact_settings_node( mixed $value, int $depth ): bool {
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( is_string( $value ) ) {
			return mb_check_encoding( $value, 'UTF-8' )
				&& ( strlen( $value ) <= self::MAX_STRING_LENGTH || mb_strlen( $value, 'UTF-8' ) <= self::MAX_STRING_LENGTH );
		}
		if ( ! is_array( $value ) || $depth > self::MAX_SETTING_DEPTH || count( $value ) > self::MAX_SETTING_ENTRIES ) {
			return false;
		}
		$is_list = array_is_list( $value );
		foreach ( $value as $key => $item ) {
			if ( ( ! $is_list && ! self::is_exact_settings_node( (string) $key, $depth + 1 ) ) || ! self::is_exact_settings_node( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function normalize_type( mixed $type ): string {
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
}
