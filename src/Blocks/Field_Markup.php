<?php
/**
 * Shared canonical field and button markup renderer.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\Domain\Field_Semantic_Purpose;
use PressWOW\Forms\Services\Choice_Option_Normalizer;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Structured_Text_Value;

/**
 * Renders form field and button markup shared by full forms and standalone block previews.
 *
 * @internal
 */
final class Field_Markup {

	/** @var array<int, string> */
	public const FIELD_BLOCKS = array(
		'button',
		'buttons',
		'dropdown',
		'radio-buttons',
		'textfield',
		'textarea',
		'single-checkbox',
		'multiple-checkboxes',
	);

	private const FIELD_BLOCK_SET = array(
		'pwforms/textfield'           => true,
		'pwforms/textarea'            => true,
		'pwforms/single-checkbox'     => true,
		'pwforms/multiple-checkboxes' => true,
		'pwforms/radio-buttons'       => true,
		'pwforms/dropdown'            => true,
	);

	private const SUPPORT_STRING_KEYS = array( 'align', 'anchor', 'className', 'fontSize', 'textColor', 'backgroundColor', 'gradient', 'borderColor' );

	private static ?Field_Default_Resolver $default_resolver = null;
	private static ?\WP_Block_Type $button_style_type        = null;

	/** Whether a full block name is one of the 6 submittable field blocks. */
	public static function is_field_block( string $block_name ): bool {
		return isset( self::FIELD_BLOCK_SET[ $block_name ] );
	}

	/** Normalize the submitted scalar used when a single checkbox is checked. */
	public static function normalize_single_checkbox_value( mixed $value ): string {
		$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		return '' === trim( $value ) ? 'yes' : $value;
	}

	/** Render callback for standalone dynamic field and button blocks. */
	public static function render_block_callback( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content );

		$attributes = is_array( $attributes ) ? $attributes : array();
		$block      = $block instanceof \WP_Block ? $block : null;
		$name       = null !== $block ? $block->name : '';

		if ( 'pwforms/button' === $name ) {
			return self::render_button( $attributes );
		}

		if ( 'pwforms/buttons' === $name ) {
			$buttons = array();
			if ( null !== $block ) {
				foreach ( $block->inner_blocks as $inner_block ) {
					if ( 'pwforms/button' === $inner_block->name ) {
						$buttons[] = $inner_block->attributes;
					}
				}
			}
			return self::render_buttons( $buttons, null, 1, $attributes, true );
		}

		if ( ! isset( self::FIELD_BLOCK_SET[ $name ] ) ) {
			return '';
		}

		$slug    = substr( $name, 8 );
		$wrapper = get_block_wrapper_attributes( array( 'class' => 'pwforms-field pwforms-field--' . $slug ) );
		return self::render_field( self::preview_field( $slug, $attributes ), $wrapper );
	}

	/**
	 * Render one normalized field descriptor with canonical HTML markup.
	 *
	 * @param array<string, mixed> $field Normalized field descriptor.
	 */
	public static function render_field( array $field, string $wrapper_attributes, string $label_position = 'left', ?string $id_prefix = null ): string {
		return match ( (string) ( $field['type'] ?? '' ) ) {
			'textfield'           => self::render_textfield( $field, $wrapper_attributes, $label_position, $id_prefix ),
			'textarea'            => self::render_textarea( $field, $wrapper_attributes, $label_position, $id_prefix ),
			'single-checkbox'     => self::render_single_checkbox( $field, $wrapper_attributes, $id_prefix ),
			'multiple-checkboxes' => self::render_choice_group( $field, $wrapper_attributes, $id_prefix, true ),
			'radio-buttons'       => self::render_choice_group( $field, $wrapper_attributes, $id_prefix, false ),
			'dropdown'            => self::render_dropdown( $field, $wrapper_attributes, $id_prefix ),
			default               => '',
		};
	}

	/**
	 * Resolve WordPress block-support wrapper attributes (class, style, id) for one parsed block.
	 *
	 * @param array<string, mixed>  $attributes       Parsed block attributes.
	 * @param array<string, string> $extra_attributes Extra wrapper attributes to merge.
	 */
	public static function block_wrapper_attributes( string $block_name, array $attributes, array $extra_attributes = array() ): string {
		if ( ! class_exists( \WP_Block_Supports::class ) || ! function_exists( 'get_block_wrapper_attributes' ) ) {
			$class = trim( (string) ( $extra_attributes['class'] ?? '' ) );
			return '' !== $class ? 'class="' . esc_attr( $class ) . '"' : '';
		}

		$previous                            = \WP_Block_Supports::$block_to_render;
		\WP_Block_Supports::$block_to_render = array(
			'blockName' => $block_name,
			'attrs'     => self::strip_empty_support_attrs( $attributes ),
		);
		try {
			return get_block_wrapper_attributes( $extra_attributes );
		} finally {
			\WP_Block_Supports::$block_to_render = $previous;
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $buttons     Ordered child button attributes.
	 * @param array<string, mixed>             $block_attrs Container block attributes.
	 * @param bool                             $standalone  True when WordPress renders the block directly (skips duplicate layout flag and validation summary).
	 */
	public static function render_buttons(
		array $buttons,
		?int $page_position = null,
		int $page_count = 1,
		array $block_attrs = array(),
		bool $standalone = false
	): string {
		$html  = '';
		$names = Button_Accessibility::group_fallback_names( $buttons );
		foreach ( $buttons as $index => $attr ) {
			$html .= self::render_button( $attr, $names[ $index ], $page_position, $page_count );
		}

		$wrapper      = self::block_wrapper_attributes( 'pwforms/buttons', $block_attrs, array( 'class' => 'wp-block-buttons' ) );
		$buttons_html = '<div' . ( '' !== $wrapper ? ' ' . $wrapper : '' ) . '>' . $html . '</div>';
		if ( $standalone ) {
			return $buttons_html;
		}

		if ( function_exists( 'wp_render_layout_support_flag' ) ) {
			$buttons_html = wp_render_layout_support_flag(
				$buttons_html,
				array(
					'blockName' => 'pwforms/buttons',
					'attrs'     => $block_attrs,
				)
			);
		}

		return '<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>' . $buttons_html;
	}

	/** @param array<string, mixed> $attr Button block attributes. */
	public static function render_button( array $attr, ?string $accessible_name = null, ?int $page_position = null, int $page_count = 1 ): string {
		$text   = sanitize_text_field( (string) ( $attr['text'] ?? __( 'Submit', 'presswow-forms' ) ) );
		$action = Button_Accessibility::normalize_action( (string) ( $attr['action'] ?? 'submit' ) );
		$reason = '';
		if ( null !== $page_position ) {
			if ( 'previous' === $action && 0 === $page_position ) {
				$reason = 'no-previous-page';
			} elseif ( 'next' === $action && $page_position >= $page_count - 1 ) {
				$reason = 'no-next-page';
			}
		}

		$name         = $accessible_name ?? ( '' === $text ? Button_Accessibility::fallback_name( $action ) : '' );
		$styles       = self::button_style_attributes( $attr );
		$extra_class  = (string) ( $attr['className'] ?? '' );
		$classes      = 'wp-block-button' . ( '' !== $extra_class ? ' ' . self::sanitize_class_list( $extra_class ) : '' );
		$link_classes = 'wp-block-button__link wp-element-button pwforms-submit__button'
			. ( '' !== $styles['class'] ? ' ' . self::sanitize_class_list( $styles['class'] ) : '' );

		return sprintf(
			'<div class="%1$s"><button class="%2$s" type="%3$s" data-pwforms-action="%4$s"%5$s%6$s%7$s>%8$s</button></div>',
			esc_attr( $classes ),
			esc_attr( $link_classes ),
			'submit' === $action ? 'submit' : 'button',
			esc_attr( $action ),
			'' !== $styles['style'] ? ' style="' . esc_attr( $styles['style'] ) . '"' : '',
			'' !== $reason ? ' disabled aria-disabled="true" data-pwforms-action-unavailable="' . esc_attr( $reason ) . '"' : '',
			'' !== $name ? ' aria-label="' . esc_attr( $name ) . '"' : '',
			esc_html( $text )
		);
	}

	/** Build a fallback accessible name when an authored field label is blank. */
	public static function accessible_label_attr( string $label, string $key ): string {
		if ( '' !== trim( wp_strip_all_tags( $label ) ) ) {
			return '';
		}

		$name = preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[-_]+/u', ' ', $key ) );
		$name = is_string( $name ) ? trim( $name ) : '';
		return 'aria-label="' . esc_attr( '' !== $name ? $name : __( 'Field', 'presswow-forms' ) ) . '"';
	}

	/** Normalize a textfield input type to a rendered HTML input type. */
	public static function html_input_type( string $input_type ): string {
		return 'tel' === $input_type || 'password' === $input_type ? $input_type : 'text';
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function input_mode_attr( string $input_type, array $field = array() ): string {
		if ( 'time' === $input_type ) {
			return 'HH:MM AM/PM' !== ( $field['formatPattern'] ?? '' ) ? 'inputmode="numeric"' : '';
		}

		return match ( $input_type ) {
			'email'               => 'inputmode="email"',
			'url'                 => 'inputmode="url"',
			'number', 'date'      => 'inputmode="numeric"',
			'decimal', 'currency' => 'inputmode="decimal"',
			default               => '',
		};
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function autocomplete_attr( string $input_type, array $field = array() ): string {
		if ( 'password' === $input_type ) {
			$value = (string) ( $field['autocomplete'] ?? 'off' );
			return 'autocomplete="' . esc_attr( in_array( $value, array( 'current-password', 'new-password', 'off' ), true ) ? $value : 'off' ) . '"';
		}

		$purpose = Field_Semantic_Purpose::effective( (string) ( $field['semanticPurpose'] ?? '' ), 'textarea' === ( $field['type'] ?? '' ) ? 'textarea' : 'textfield', $input_type );
		$token   = Field_Semantic_Purpose::autocomplete( $purpose );
		return '' === $token ? '' : 'autocomplete="' . esc_attr( $token ) . '"';
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function structured_data_attrs( array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		if ( 'number' === $input_type ) {
			return 'data-pwforms-type="number"';
		}
		if ( ! Structured_Text_Value::supports_display( $input_type ) ) {
			return '';
		}

		$values = array(
			'type'               => $input_type,
			'format-pattern'     => (string) ( $field['formatPattern'] ?? '' ),
			'mask'               => Structured_Text_Value::mask( $field ),
			'decimal-places'     => (string) ( $field['decimalPlaces'] ?? 2 ),
			'decimal-separator'  => (string) ( $field['decimalSeparator'] ?? '.' ),
			'grouping-separator' => (string) ( $field['groupingSeparator'] ?? '' ),
			'currency-symbol'    => (string) ( $field['currencySymbol'] ?? '' ),
			'currency-position'  => (string) ( $field['currencyPosition'] ?? 'left' ),
		);

		$attrs = array();
		foreach ( $values as $name => $value ) {
			$attrs[] = 'data-pwforms-' . $name . '="' . esc_attr( $value ) . '"';
		}

		return implode( ' ', $attrs );
	}

	/**
	 * Remove blank string support keys and malformed `style` objects before applying WordPress block supports.
	 *
	 * @param array<string, mixed> $attributes Raw block attributes.
	 * @return array<string, mixed>
	 */
	private static function strip_empty_support_attrs( array $attributes ): array {
		if ( array() === $attributes ) {
			return array();
		}
		if ( array_key_exists( 'style', $attributes ) && ! is_array( $attributes['style'] ) ) {
			unset( $attributes['style'] );
		}
		foreach ( self::SUPPORT_STRING_KEYS as $key ) {
			if ( array_key_exists( $key, $attributes ) && ( ! is_string( $attributes[ $key ] ) || '' === trim( $attributes[ $key ] ) ) ) {
				unset( $attributes[ $key ] );
			}
		}
		return $attributes;
	}

	/**
	 * Resolve skipped color, padding, and border block-support classes and inline styles for `<button>`.
	 *
	 * @param array<string, mixed> $attr Button block attributes.
	 * @return array{class: string, style: string}
	 */
	private static function button_style_attributes( array $attr ): array {
		if (
			( empty( $attr['style'] ) && empty( $attr['textColor'] ) && empty( $attr['backgroundColor'] ) && empty( $attr['gradient'] ) && empty( $attr['borderColor'] ) )
			|| ! class_exists( \WP_Block_Type::class )
			|| ! function_exists( 'wp_apply_colors_support' )
		) {
			return array(
				'class' => '',
				'style' => '',
			);
		}

		self::$button_style_type ??= new \WP_Block_Type(
			'pwforms/button',
			array(
				'supports' => array(
					'color'                => array( 'gradients' => true ),
					'spacing'              => array( 'padding' => true ),
					'__experimentalBorder' => true,
				),
			)
		);

		$sanitized = self::strip_empty_support_attrs( $attr );
		$classes   = array();
		$styles    = array();
		foreach (
			array(
				wp_apply_colors_support( self::$button_style_type, $sanitized ),
				wp_apply_border_support( self::$button_style_type, $sanitized ),
				wp_apply_spacing_support( self::$button_style_type, $sanitized ),
			) as $applied
		) {
			if ( ! empty( $applied['class'] ) ) {
				$classes[] = (string) $applied['class'];
			}
			if ( ! empty( $applied['style'] ) ) {
				$styles[] = rtrim( trim( (string) $applied['style'] ), ';' );
			}
		}
		if ( in_array( $sanitized['style']['border']['radius'] ?? null, array( 0, '0', '0px' ), true ) ) {
			$classes[] = 'no-border-radius';
		}

		return array(
			'class' => implode( ' ', $classes ),
			'style' => implode( ';', $styles ),
		);
	}

	/** Sanitize a space-separated class list. */
	public static function sanitize_class_list( string $classes ): string {
		$parts = preg_split( '/\s+/', $classes );
		return is_array( $parts ) ? implode( ' ', array_filter( array_map( 'sanitize_html_class', $parts ) ) ) : '';
	}

	/**
	 * @param array<string, mixed> $attributes Raw block attributes.
	 * @return array<string, mixed>
	 */
	private static function preview_field( string $slug, array $attributes ): array {
		$stored        = Field_Key::sanitize_reference( (string) ( $attributes['fieldKey'] ?? '' ) );
		$key           = '' !== $stored ? $stored : Field_Key::base_from_label( (string) ( $attributes['label'] ?? '' ) );
		$default_label = match ( $slug ) {
			'textfield'           => __( 'Text', 'presswow-forms' ),
			'textarea'            => __( 'Message', 'presswow-forms' ),
			'single-checkbox'     => __( 'I agree', 'presswow-forms' ),
			'multiple-checkboxes' => __( 'Options', 'presswow-forms' ),
			default               => __( 'Choose one', 'presswow-forms' ),
		};

		$field = array_merge(
			$attributes,
			array(
				'type'  => $slug,
				'key'   => $key,
				'label' => (string) ( $attributes['label'] ?? $default_label ),
			)
		);

		if ( 'single-checkbox' === $slug ) {
			$field['value']          = self::normalize_single_checkbox_value( $attributes['value'] ?? 'yes' );
			$field['defaultChecked'] = (bool) ( $attributes['defaultChecked'] ?? false );
		} elseif ( 'multiple-checkboxes' === $slug ) {
			$field['options'] = Choice_Option_Normalizer::normalize( $attributes['options'] ?? array(), true );
		} elseif ( 'radio-buttons' === $slug || 'dropdown' === $slug ) {
			$choice_context            = Choice_Option_Normalizer::normalize_with_context( $attributes['options'] ?? array() );
			$resolved                  = self::resolved_choice_default( $slug, $key, $attributes, $choice_context );
			$field['options']          = $choice_context['options'];
			$field['defaultValue']     = $resolved['value'];
			$field['defaultUnmatched'] = $resolved['unmatched'];
			if ( 'dropdown' === $slug ) {
				$field['showPlaceholder'] = ! isset( $attributes['showPlaceholder'] ) || (bool) $attributes['showPlaceholder'];
				$field['placeholder']     = sanitize_text_field( (string) ( $attributes['placeholder'] ?? '' ) );
			}
		}

		return $field;
	}

	/**
	 * @param array<string, mixed>                                                                 $attributes     Block attributes.
	 * @param array{options: array<int, array<string, mixed>>, omitted_values: array<int, string>} $choice_context Normalized choice context.
	 * @return array{value: string, unmatched: bool}
	 */
	private static function resolved_choice_default( string $type, string $key, array $attributes, array $choice_context ): array {
		if ( isset( $attributes['pwformsDefaultUnmatched'] ) ) {
			return array(
				'value'     => (string) ( $attributes['defaultValue'] ?? '' ),
				'unmatched' => (bool) $attributes['pwformsDefaultUnmatched'],
			);
		}

		$authored                 = (string) ( $attributes['defaultValue'] ?? '' );
		self::$default_resolver ??= new Field_Default_Resolver();
		$schema                   = self::$default_resolver->resolve(
			array(
				$key => array(
					'type'                => $type,
					'key'                 => $key,
					'label'               => sanitize_text_field( (string) ( $attributes['label'] ?? '' ) ),
					'options'             => $choice_context['options'],
					'omittedOptionValues' => $choice_context['omitted_values'],
					'defaultValue'        => $authored,
					'authoredDefault'     => $authored,
					'position'            => 0,
				),
			)
		);

		return array(
			'value'     => (string) ( $schema[ $key ]['defaultValue'] ?? '' ),
			'unmatched' => (bool) ( $schema[ $key ]['defaultUnmatched'] ?? false ),
		);
	}

	/** @param array<string, mixed> $field Field descriptor. */
	private static function render_textfield( array $field, string $wrapper_attributes, string $label_position, ?string $id_prefix ): string {
		$label      = (string) ( $field['label'] ?? '' );
		$key        = (string) ( $field['key'] ?? '' );
		$inside     = null !== $id_prefix && 'inside' === $label_position;
		$raw_type   = (string) ( $field['inputType'] ?? 'text' );
		$structured = Structured_Text_Value::supports_display( $raw_type );
		$help_id    = ( $id_prefix ?? 'pwforms' ) . '-help-' . sanitize_html_class( $key );
		$a11y       = self::a11y_state( $field, $key, $label, $id_prefix, $structured ? $help_id : '' );
		$value      = 'password' === $raw_type
			? ''
			: ( $structured
				? Structured_Text_Value::format_for_display( (string) ( $field['defaultValue'] ?? '' ), $field )
				: (string) ( $field['defaultValue'] ?? '' ) );

		$control = '<input' . self::join_attrs(
			array(
				'class="pwforms-field__control"',
				'type="' . esc_attr( self::html_input_type( $raw_type ) ) . '"',
				self::input_mode_attr( $raw_type, $field ),
				self::autocomplete_attr( $raw_type, $field ),
				'name="' . esc_attr( $key ) . '"',
				'placeholder="' . esc_attr( $inside ? $label : (string) ( $field['placeholder'] ?? '' ) ) . '"',
				'value="' . esc_attr( $value ) . '"',
				$a11y['label_attr'],
				$a11y['invalid_attr'],
				$a11y['describedby_attr'],
				self::structured_data_attrs( $field ),
				$a11y['required_attr'],
			)
		) . ' />';

		if ( 'currency' === $raw_type ) {
			$symbol  = '<span class="pwforms-field__currency-symbol" aria-hidden="true">' . esc_html( (string) ( $field['currencySymbol'] ?? '' ) ) . '</span>';
			$control = '<span class="pwforms-field__currency-control">' . ( 'right' !== ( $field['currencyPosition'] ?? 'left' ) ? $symbol . $control : $control . $symbol ) . '</span>';
		}

		$help = $structured
			? sprintf( '<span class="screen-reader-text" id="%1$s">%2$s</span>', esc_attr( $help_id ), esc_html( Structured_Text_Value::accessible_description( $field ) ) )
			: '';

		return self::wrap_labelled_field( $wrapper_attributes, $inside, $label, $a11y, $control . $help );
	}

	/** @param array<string, mixed> $field Field descriptor. */
	private static function render_textarea( array $field, string $wrapper_attributes, string $label_position, ?string $id_prefix ): string {
		$label  = (string) ( $field['label'] ?? '' );
		$key    = (string) ( $field['key'] ?? '' );
		$inside = null !== $id_prefix && 'inside' === $label_position;
		$a11y   = self::a11y_state( $field, $key, $label, $id_prefix );

		$control = sprintf(
			'<textarea%1$s>%2$s</textarea>',
			self::join_attrs(
				array(
					'class="pwforms-field__control"',
					'name="' . esc_attr( $key ) . '"',
					'placeholder="' . esc_attr( $inside ? $label : (string) ( $field['placeholder'] ?? '' ) ) . '"',
					$a11y['label_attr'],
					$a11y['invalid_attr'],
					$a11y['describedby_attr'],
					self::autocomplete_attr( 'textarea', $field ),
					$a11y['required_attr'],
				)
			),
			esc_textarea( (string) ( $field['defaultValue'] ?? '' ) )
		);

		return self::wrap_labelled_field( $wrapper_attributes, $inside, $label, $a11y, $control );
	}

	/** @param array<string, mixed> $field Field descriptor. */
	private static function render_single_checkbox( array $field, string $wrapper_attributes, ?string $id_prefix ): string {
		$label = (string) ( $field['label'] ?? '' );
		$key   = (string) ( $field['key'] ?? '' );
		$a11y  = self::a11y_state( $field, $key, $label, $id_prefix );
		$attrs = self::join_attrs(
			array(
				'type="checkbox"',
				'name="' . esc_attr( $key ) . '"',
				'value="' . esc_attr( (string) ( $field['value'] ?? 'yes' ) ) . '"',
				$a11y['invalid_attr'],
				$a11y['describedby_attr'],
				$a11y['label_attr'],
				trim( checked( true, (bool) ( $field['defaultChecked'] ?? false ), false ) ),
				$a11y['required_attr'],
			)
		);

		return sprintf(
			'<label %1$s><input%2$s /><span class="pwforms-field__label">%3$s%4$s</span>%5$s</label>',
			$wrapper_attributes,
			$attrs,
			esc_html( $label ),
			$a11y['required_mark'],
			$a11y['error_node']
		);
	}

	/** @param array<string, mixed> $field Field descriptor. */
	private static function render_choice_group( array $field, string $wrapper_attributes, ?string $id_prefix, bool $multiple ): string {
		$label         = (string) ( $field['label'] ?? '' );
		$key           = (string) ( $field['key'] ?? '' );
		$default_value = (string) ( $field['defaultValue'] ?? '' );
		$a11y          = self::a11y_state( $field, $key, $label, $id_prefix );
		$input_type    = $multiple ? 'checkbox' : 'radio';
		$input_name    = esc_attr( $multiple ? $key . '[]' : $key );
		$choices       = '';

		foreach ( is_array( $field['options'] ?? null ) ? $field['options'] : array() as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$value    = (string) ( $option['value'] ?? '' );
			$state    = $multiple ? checked( true, (bool) ( $option['defaultChecked'] ?? false ), false ) : checked( $default_value, $value, false );
			$choices .= sprintf(
				'<label class="pwforms-field__choice"><input type="%1$s" name="%2$s" value="%3$s"%4$s /><span>%5$s</span></label>',
				$input_type,
				$input_name,
				esc_attr( $value ),
				$state,
				esc_html( (string) ( $option['label'] ?? '' ) )
			);
		}

		$fieldset_attrs = self::join_attrs( array( $wrapper_attributes, $a11y['invalid_attr'], $a11y['describedby_attr'], $a11y['label_attr'], $a11y['required_attr'] ) );
		return sprintf(
			'<fieldset%1$s><legend class="pwforms-field__label">%2$s%3$s</legend><div class="pwforms-field__choices">%4$s</div>%5$s</fieldset>',
			$fieldset_attrs,
			esc_html( $label ),
			$a11y['required_mark'],
			$choices,
			$a11y['error_node']
		);
	}

	/** @param array<string, mixed> $field Field descriptor. */
	private static function render_dropdown( array $field, string $wrapper_attributes, ?string $id_prefix ): string {
		$label            = (string) ( $field['label'] ?? '' );
		$key              = (string) ( $field['key'] ?? '' );
		$default_value    = (string) ( $field['defaultValue'] ?? '' );
		$a11y             = self::a11y_state( $field, $key, $label, $id_prefix );
		$show_placeholder = ! isset( $field['showPlaceholder'] ) || (bool) $field['showPlaceholder'];
		$placeholder      = (string) ( $field['placeholder'] ?? '' );
		$option_html      = ! $show_placeholder && (bool) ( $field['defaultUnmatched'] ?? false )
			? '<option value="" hidden disabled selected data-pwforms-empty-selection></option>'
			: '';

		if ( $show_placeholder ) {
			$option_html .= '<option value="">' . esc_html( '' !== $placeholder ? $placeholder : __( 'Choose an option', 'presswow-forms' ) ) . '</option>';
		}
		foreach ( is_array( $field['options'] ?? null ) ? $field['options'] : array() as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$value        = (string) ( $option['value'] ?? '' );
			$option_html .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $default_value, $value, false ), esc_html( (string) ( $option['label'] ?? '' ) ) );
		}

		$control = sprintf(
			'<select%1$s>%2$s</select>',
			self::join_attrs( array( 'class="pwforms-field__control"', 'name="' . esc_attr( $key ) . '"', $a11y['label_attr'], $a11y['invalid_attr'], $a11y['describedby_attr'], $a11y['required_attr'] ) ),
			$option_html
		);

		return self::wrap_labelled_field( $wrapper_attributes, false, $label, $a11y, $control );
	}

	/**
	 * Compute accessibility attributes and nodes once per rendered field.
	 *
	 * @param array<string, mixed> $field Field descriptor.
	 * @return array{label_attr: string, invalid_attr: string, describedby_attr: string, required_attr: string, required_mark: string, error_node: string}
	 */
	private static function a11y_state( array $field, string $key, string $label, ?string $id_prefix, string $extra_desc_id = '' ): array {
		$interactive = null !== $id_prefix;
		$error_id    = $interactive ? $id_prefix . '-error-' . sanitize_html_class( $key ) : '';
		$desc_ids    = array_filter( array( $extra_desc_id, $error_id ) );
		$required    = $interactive && array_any(
			(array) ( $field['validationRules'] ?? array() ),
			static fn( mixed $rule ): bool => is_array( $rule ) && 'required' === ( $rule['type'] ?? null )
		);

		return array(
			'label_attr'       => self::accessible_label_attr( $label, $key ),
			'invalid_attr'     => $interactive ? 'aria-invalid="false"' : '',
			'describedby_attr' => array() !== $desc_ids ? 'aria-describedby="' . esc_attr( implode( ' ', $desc_ids ) ) . '"' : '',
			'required_attr'    => $required ? 'aria-required="true"' : '',
			'required_mark'    => $required ? ' <span class="pwforms-field__required" aria-hidden="true">' . esc_html__( '*', 'presswow-forms' ) . '</span>' : '',
			'error_node'       => $interactive ? sprintf( '<div class="pwforms-field__error" id="%1$s" data-pwforms-error-for="%2$s" hidden></div>', esc_attr( $error_id ), esc_attr( $key ) ) : '',
		);
	}

	/** @param array{required_mark: string, error_node: string} $a11y Computed accessibility state. */
	private static function wrap_labelled_field( string $wrapper_attributes, bool $inside, string $label, array $a11y, string $body_html ): string {
		return sprintf(
			'<label %1$s><span class="%2$s">%3$s%4$s</span>%5$s%6$s</label>',
			$wrapper_attributes,
			$inside ? 'pwforms-field__label pwforms-field__label--screen-reader' : 'pwforms-field__label',
			esc_html( $label ),
			$a11y['required_mark'],
			$body_html,
			$a11y['error_node']
		);
	}

	/** @param array<int, string> $attrs Pre-escaped attribute fragments. */
	private static function join_attrs( array $attrs ): string {
		$filtered = array_filter( $attrs, static fn( string $attr ): bool => '' !== $attr );
		return array() === $filtered ? '' : ' ' . implode( ' ', $filtered );
	}
}
