<?php
/**
 * Canonical inventory of persisted formula-bearing values.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/**
 * Walks every supported formula consumer without sanitizing authored source.
 */
final class Formula_Source_Catalog {
	/** @var array<string, array<string, mixed>>|callable */
	private mixed $validation_definitions;

	/** @var array<string, array<string, mixed>>|callable */
	private mixed $action_definitions;

	/**
	 * @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $validation_definitions Frozen validation definitions or lazy provider.
	 * @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $action_definitions Frozen action definitions or lazy provider.
	 */
	public function __construct(
		array|callable $validation_definitions = array(),
		array|callable $action_definitions = array()
	) {
		$this->validation_definitions = $validation_definitions;
		$this->action_definitions     = $action_definitions;
	}

	/**
	 * Transform every catalogued source in place.
	 *
	 * @param array<int, mixed> $blocks Parsed form blocks.
	 * @param array<int, mixed> $actions Action envelopes.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 */
	public function transform( array &$blocks, array &$actions, callable $transform ): void {
		$field_index = 0;
		$this->transform_blocks( $blocks, $field_index, $transform, array() );
		$this->transform_actions( $actions, $transform );
	}

	/**
	 * @param array<int, mixed> $blocks Parsed blocks.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 * @param array<int, int> $path Block path.
	 */
	private function transform_blocks( array &$blocks, int &$field_index, callable $transform, array $path ): void {
		foreach ( $blocks as $position => &$block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$block_path = array_merge( $path, array( $position ) );
			$attrs      = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$name       = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$is_field   = $this->is_field( $name );
			$field_key  = $is_field && is_string( $attrs['fieldKey'] ?? null ) ? trim( $attrs['fieldKey'] ) : '';
			$context    = array(
				'before_index' => $field_index,
				'field_key'    => $field_key,
				'path'         => $block_path,
			);

			if ( is_string( $attrs['visibilityCondition'] ?? null ) ) {
				$attrs['visibilityCondition'] = $transform(
					$attrs['visibilityCondition'],
					array_merge(
						$context,
						array(
							'kind'     => 'expression',
							'consumer' => 'visibility',
						)
					)
				);
			}

			if ( $this->has_formula_default( $name, $attrs ) && is_string( $attrs['defaultValue'] ?? null ) ) {
				$attrs['defaultValue'] = $transform(
					$attrs['defaultValue'],
					array_merge(
						$context,
						array(
							'kind'     => 'template',
							'consumer' => 'default',
						)
					)
				);
			}

			if ( $is_field && is_array( $attrs['validationRules'] ?? null ) ) {
				foreach ( $attrs['validationRules'] as $rule_index => &$rule ) {
					if ( ! is_array( $rule ) || ! is_array( $rule['parameters'] ?? null ) ) {
						continue;
					}
					$keys = $this->validation_formula_keys( is_string( $rule['type'] ?? null ) ? $rule['type'] : '' );
					$this->transform_parameter_formulas(
						$rule['parameters'],
						$keys,
						$transform,
						array_merge(
							$context,
							array(
								'kind'       => 'expression',
								'consumer'   => 'validation',
								'rule_index' => $rule_index,
							)
						)
					);
				}
				unset( $rule );
			}

			$block['attrs'] = $attrs;
			if ( $is_field ) {
				++$field_index;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$this->transform_blocks( $block['innerBlocks'], $field_index, $transform, $block_path );
			}
		}
		unset( $block );
	}

	/**
	 * @param array<string, mixed> $parameters Rule parameters.
	 * @param array<string, bool> $keys Declared formula keys.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 * @param array<string, mixed> $context Formula context.
	 */
	private function transform_parameter_formulas( array &$parameters, array $keys, callable $transform, array $context ): void {
		foreach ( $parameters as $key => &$value ) {
			if ( is_string( $value ) && ( 'formula' === $key || isset( $keys[ $key ] ) ) ) {
				$value = $transform( $value, $context );
				continue;
			}
			if ( is_array( $value ) ) {
				$this->transform_parameter_formulas( $value, $keys, $transform, $context );
			}
		}
		unset( $value );
	}

	/**
	 * @param array<int, mixed> $actions Action envelopes.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 */
	private function transform_actions( array &$actions, callable $transform ): void {
		foreach ( $actions as $position => &$action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$type    = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$context = array(
				'kind'            => 'expression',
				'consumer'        => 'action_requirement',
				'action_position' => $position,
				'action_type'     => $type,
			);
			if ( is_string( $action['requirement'] ?? null ) ) {
				$action['requirement'] = $transform( $action['requirement'], $context );
			}

			$settings    = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$definitions = $this->definitions( $this->action_definitions );
			$definition  = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				$this->transform_explicit_formula_templates( $settings, $transform, $position, $type );
			} else {
				foreach ( is_array( $definition['controls'] ?? null ) ? $definition['controls'] : array() as $control ) {
					if ( ! is_array( $control ) || true !== ( $control['formulas'] ?? false ) || ! is_string( $control['key'] ?? null ) ) {
						continue;
					}
					$key            = $control['key'];
					$source_context = array(
						'kind'            => 'template',
						'consumer'        => 'action_setting',
						'action_position' => $position,
						'action_type'     => $type,
						'setting_key'     => $key,
					);
					$control_type   = is_string( $control['type'] ?? null ) ? $control['type'] : '';
					if ( in_array( $control_type, array( 'text', 'textarea' ), true ) && is_string( $settings[ $key ] ?? null ) ) {
						$settings[ $key ] = $transform( $settings[ $key ], $source_context );
					} elseif ( 'key_value' === $control_type && is_array( $settings[ $key ] ?? null ) ) {
						foreach ( $settings[ $key ] as &$row ) {
							if ( is_array( $row ) && is_string( $row['value'] ?? null ) ) {
								$row['value'] = $transform( $row['value'], $source_context );
							}
						}
						unset( $row );
					}
				}
			}
			$action['settings'] = $settings;
		}
		unset( $action );
	}

	/**
	 * Preserve the pre-catalog fallback for directly constructed validators.
	 *
	 * @param array<int|string, mixed> $value Nested settings.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 */
	private function transform_explicit_formula_templates( array &$value, callable $transform, int $position, string $type ): void {
		foreach ( $value as &$nested ) {
			if ( is_string( $nested ) && str_contains( $nested, '(=' ) ) {
				$nested = $transform(
					$nested,
					array(
						'kind'            => 'template',
						'consumer'        => 'action_setting',
						'action_position' => $position,
						'action_type'     => $type,
					)
				);
			} elseif ( is_array( $nested ) ) {
				$this->transform_explicit_formula_templates( $nested, $transform, $position, $type );
			}
		}
		unset( $nested );
	}

	/** @return array<string, bool> */
	private function validation_formula_keys( string $type ): array {
		$definitions = $this->definitions( $this->validation_definitions );
		$definition  = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : array();
		$editor      = is_array( $definition['editor'] ?? null ) ? $definition['editor'] : array();
		$keys        = array();
		foreach ( is_array( $editor['parameters'] ?? null ) ? $editor['parameters'] : array() as $parameter ) {
			if ( is_array( $parameter ) && 'formula' === ( $parameter['type'] ?? null ) && is_string( $parameter['key'] ?? null ) ) {
				$keys[ $parameter['key'] ] = true;
			}
		}
		return $keys;
	}

	/** @return array<string, array<string, mixed>> */
	private function definitions( mixed $source ): array {
		if ( is_callable( $source ) ) {
			$source = $source();
		}
		return is_array( $source ) ? $source : array();
	}

	/** @param array<string, mixed> $attrs Block attributes. */
	private function has_formula_default( string $name, array $attrs ): bool {
		if ( in_array( $name, array( 'pwforms/textfield', 'pwforms/textarea' ), true ) ) {
			return 'password' !== (string) ( $attrs['inputType'] ?? '' );
		}
		return in_array( $name, array( 'pwforms/radio-buttons', 'pwforms/dropdown' ), true )
			&& ( ! isset( $attrs['defaultMode'] ) || 'custom' === $attrs['defaultMode'] );
	}

	private function is_field( string $name ): bool {
		return in_array(
			$name,
			array( 'pwforms/textfield', 'pwforms/textarea', 'pwforms/single-checkbox', 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons', 'pwforms/dropdown' ),
			true
		);
	}
}
