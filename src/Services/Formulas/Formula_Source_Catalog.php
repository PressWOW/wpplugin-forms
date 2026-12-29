<?php
/**
 * Canonical inventory of persisted formula-bearing values.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/** Walks every supported formula consumer without sanitizing authored source. */
final class Formula_Source_Catalog {

	public const FIELD_BLOCKS = array( 'pwforms/textfield', 'pwforms/textarea', 'pwforms/single-checkbox', 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons', 'pwforms/dropdown' );

	/** @var array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> */
	private mixed $validation_definitions;

	/** @var array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> */
	private mixed $action_definitions;

	/** @var array<string, array<string, bool>> */
	private array $formula_key_cache = array();

	/**
	 * @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $validation_definitions Frozen validation definitions or lazy provider.
	 * @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $action_definitions     Frozen action definitions or lazy provider.
	 */
	public function __construct(
		array|callable $validation_definitions = array(),
		array|callable $action_definitions = array()
	) {
		$this->validation_definitions = $validation_definitions;
		$this->action_definitions     = $action_definitions;
	}

	/** Check whether a block name is a form field block. */
	public static function is_field_block( string $name ): bool {
		return in_array( $name, self::FIELD_BLOCKS, true );
	}

	/**
	 * Transform every catalogued source in place.
	 *
	 * @param array<int, mixed>                              $blocks    Parsed form blocks.
	 * @param array<int, mixed>                              $actions   Action envelopes.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 */
	public function transform( array &$blocks, array &$actions, callable $transform ): void {
		$field_index = 0;
		$this->transform_blocks( $blocks, $field_index, $transform, array() );
		$this->transform_actions( $actions, $transform );
	}

	/**
	 * @param array<int, mixed>                              $blocks    Parsed blocks.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 * @param array<int, int>                                $path      Block path.
	 */
	private function transform_blocks( array &$blocks, int &$field_index, callable $transform, array $path ): void {
		foreach ( $blocks as $position => &$block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$block_path = array_merge( $path, array( $position ) );
			$attrs      = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$name       = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : '';
			$is_field   = self::is_field_block( $name );
			$context    = array(
				'before_index' => $field_index,
				'field_key'    => $is_field && is_string( $attrs['fieldKey'] ?? null ) ? trim( $attrs['fieldKey'] ) : '',
				'path'         => $block_path,
			);

			if ( is_string( $attrs['visibilityCondition'] ?? null ) ) {
				$attrs['visibilityCondition'] = $transform( $attrs['visibilityCondition'], $this->ctx( 'expression', 'visibility', $context ) );
			}
			$has_default = ( ( 'pwforms/textfield' === $name || 'pwforms/textarea' === $name ) && 'password' !== (string) ( $attrs['inputType'] ?? '' ) )
				|| ( ( 'pwforms/radio-buttons' === $name || 'pwforms/dropdown' === $name ) && ( ! isset( $attrs['defaultMode'] ) || 'custom' === $attrs['defaultMode'] ) );
			if ( $has_default && is_string( $attrs['defaultValue'] ?? null ) ) {
				$attrs['defaultValue'] = $transform( $attrs['defaultValue'], $this->ctx( 'template', 'default', $context ) );
			}
			if ( $is_field && is_array( $attrs['validationRules'] ?? null ) ) {
				foreach ( $attrs['validationRules'] as $rule_index => &$rule ) {
					if ( ! is_array( $rule ) || ! is_array( $rule['parameters'] ?? null ) ) {
						continue;
					}
					$rctx               = $this->ctx( 'expression', 'validation', $context );
					$rctx['rule_index'] = $rule_index;
					$this->transform_parameter_formulas( $rule['parameters'], $this->validation_formula_keys( is_string( $rule['type'] ?? null ) ? $rule['type'] : '' ), $transform, $rctx );
				}
				unset( $rule );
			}

			$block['attrs'] = $attrs;
			if ( $is_field ) {
				++$field_index;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$this->transform_blocks( $block['innerBlocks'], $field_index, $transform, $block_path );
			}
		}
		unset( $block );
	}

	/**
	 * @param array<string, mixed>                           $parameters Rule parameters.
	 * @param array<string, bool>                            $keys       Declared formula keys.
	 * @param callable(string, array<string, mixed>): string $transform  Source transform.
	 * @param array<string, mixed>                           $context    Formula context.
	 */
	private function transform_parameter_formulas( array &$parameters, array $keys, callable $transform, array $context ): void {
		foreach ( $parameters as $key => &$value ) {
			if ( is_string( $value ) && ( 'formula' === $key || isset( $keys[ $key ] ) ) ) {
				$value = $transform( $value, $context );
			} elseif ( is_array( $value ) ) {
				$this->transform_parameter_formulas( $value, $keys, $transform, $context );
			}
		}
		unset( $value );
	}

	/**
	 * @param array<int, mixed>                              $actions   Action envelopes.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 */
	private function transform_actions( array &$actions, callable $transform ): void {
		if ( array() === $actions ) {
			return;
		}
		$definitions = $this->resolve_definitions( $this->action_definitions );
		foreach ( $actions as $position => &$action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$type = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$base = array(
				'action_position' => $position,
				'action_type'     => $type,
			);
			if ( is_string( $action['requirement'] ?? null ) ) {
				$action['requirement'] = $transform( $action['requirement'], $this->ctx( 'expression', 'action_requirement', $base ) );
			}

			$settings   = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				$this->transform_explicit_templates( $settings, $transform, $this->ctx( 'template', 'action_setting', $base ) );
			} else {
				foreach ( is_array( $definition['controls'] ?? null ) ? $definition['controls'] : array() as $control ) {
					if ( ! is_array( $control ) || true !== ( $control['formulas'] ?? false ) || ! is_string( $control['key'] ?? null ) ) {
						continue;
					}
					$key                = $control['key'];
					$ctx                = $this->ctx( 'template', 'action_setting', $base );
					$ctx['setting_key'] = $key;
					$ctype              = is_string( $control['type'] ?? null ) ? $control['type'] : '';
					if ( ( 'text' === $ctype || 'textarea' === $ctype ) && is_string( $settings[ $key ] ?? null ) ) {
						$settings[ $key ] = $transform( $settings[ $key ], $ctx );
					} elseif ( 'key_value' === $ctype && is_array( $settings[ $key ] ?? null ) ) {
						foreach ( $settings[ $key ] as &$row ) {
							if ( is_array( $row ) && is_string( $row['value'] ?? null ) ) {
								$row['value'] = $transform( $row['value'], $ctx );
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
	 * @param array<int|string, mixed>                       $value     Nested settings.
	 * @param callable(string, array<string, mixed>): string $transform Source transform.
	 * @param array<string, mixed>                           $ctx       Action setting context.
	 */
	private function transform_explicit_templates( array &$value, callable $transform, array $ctx ): void {
		foreach ( $value as &$nested ) {
			if ( is_string( $nested ) && str_contains( $nested, '(=' ) ) {
				$nested = $transform( $nested, $ctx );
			} elseif ( is_array( $nested ) ) {
				$this->transform_explicit_templates( $nested, $transform, $ctx );
			}
		}
		unset( $nested );
	}

	/**
	 * @param array<string, mixed> $base Base context.
	 * @return array<string, mixed>
	 */
	private function ctx( string $kind, string $consumer, array $base ): array {
		return $base + array(
			'kind'     => $kind,
			'consumer' => $consumer,
		);
	}

	/** @return array<string, bool> */
	private function validation_formula_keys( string $type ): array {
		if ( isset( $this->formula_key_cache[ $type ] ) ) {
			return $this->formula_key_cache[ $type ];
		}
		$defs = $this->resolve_definitions( $this->validation_definitions );
		$keys = array();
		foreach ( is_array( $defs[ $type ]['editor']['parameters'] ?? null ) ? $defs[ $type ]['editor']['parameters'] : array() as $p ) {
			if ( is_array( $p ) && 'formula' === ( $p['type'] ?? null ) && is_string( $p['key'] ?? null ) ) {
				$keys[ $p['key'] ] = true;
			}
		}
		$this->formula_key_cache[ $type ] = $keys;
		return $keys;
	}

	/**
	 * @param array<string, array<string, mixed>>|callable(): array<string, array<string, mixed>> $source Definitions or lazy provider.
	 * @param-out array<string, array<string, mixed>>                                             $source
	 * @return array<string, array<string, mixed>>
	 */
	private function resolve_definitions( mixed &$source ): array {
		if ( is_callable( $source ) ) {
			$source = $source();
		}
		return $source;
	}
}
