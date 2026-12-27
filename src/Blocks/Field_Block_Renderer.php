<?php
/**
 * Field block renderer.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\Services\Choice_Option_Normalizer;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Structured_Text_Value;

/**
 * Renders form field blocks.
 */
final class Field_Block_Renderer {

	public function __construct( private Field_Default_Resolver $default_resolver = new Field_Default_Resolver() ) {}

	public const FIELD_BLOCKS = array(
		'button',
		'buttons',
		'dropdown',
		'radio-buttons',
		'textfield',
		'textarea',
		'single-checkbox',
		'multiple-checkboxes',
		'submit-button',
	);

	/**
	 * Render callback for field blocks.
	 *
	 * Field blocks are rendered by Form_Renderer when nested inside a form. If a
	 * field block is rendered outside that context, provide a non-submitting preview.
	 *
	 * @param mixed $attributes Block attributes.
	 * @param mixed $content    Saved content.
	 * @param mixed $block      Block instance.
	 * @return string
	 */
	public function render_callback( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content );

		$attributes = is_array( $attributes ) ? $attributes : array();
		$block      = $block instanceof \WP_Block ? $block : null;
		$name       = null !== $block ? $block->name : '';

		$field_slugs = array(
			'textfield',
			'textarea',
			'single-checkbox',
			'multiple-checkboxes',
			'radio-buttons',
			'dropdown',
		);

		$slug = str_replace( 'pwforms/', '', $name );

		$wrapper_attributes = '';

		if ( in_array( $slug, $field_slugs, true ) ) {
			$classes = 'wp-block-pwforms-' . $slug . ' pwforms-field pwforms-field--' . $slug;

			$wrapper_attributes = get_block_wrapper_attributes( array( 'class' => $classes ) );
		}

		return match ( $name ) {
			'pwforms/button'              => $this->render_button( $attributes ),
			'pwforms/buttons'             => $this->render_buttons( $block ),
			'pwforms/dropdown'            => $this->render_dropdown( $attributes, $wrapper_attributes ),
			'pwforms/radio-buttons'       => $this->render_radio_buttons( $attributes, $wrapper_attributes ),
			'pwforms/textfield'           => $this->render_textfield( $attributes, $wrapper_attributes ),
			'pwforms/textarea'            => $this->render_textarea( $attributes, $wrapper_attributes ),
			'pwforms/single-checkbox'     => $this->render_single_checkbox( $attributes, $wrapper_attributes ),
			'pwforms/multiple-checkboxes' => $this->render_multiple_checkboxes( $attributes, $wrapper_attributes ),
			'pwforms/submit-button'       => $this->render_submit_button( $attributes ),
			default                       => '',
		};
	}

	/**
	 * Resolve the field key for a standalone preview from attributes.
	 *
	 * Honours a stored non-empty `fieldKey` (back-compat) and otherwise derives
	 * a stable key from the label, identically to the form-context renderer.
	 * Standalone previews are not submitted, so per-form uniqueness does not
	 * apply here — only the base derivation.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Non-empty field key.
	 */
	private function field_key( array $attributes ): string {
		$stored = sanitize_key( (string) ( $attributes['fieldKey'] ?? '' ) );
		if ( '' !== $stored ) {
			return $stored;
		}

		return Field_Key::base_from_label( (string) ( $attributes['label'] ?? '' ) );
	}

	/**
	 * Render a textfield.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_textfield( array $attributes, string $wrapper_attributes ): string {
		$key        = $this->field_key( $attributes );
		$accessible = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );

		$raw_type     = (string) ( $attributes['inputType'] ?? 'text' );
		$input_type   = Field_Markup::html_input_type( $raw_type );
		$input_mode   = Field_Markup::input_mode_attr( $raw_type, $attributes );
		$autocomplete = Field_Markup::autocomplete_attr( $raw_type, $attributes );
		$constraints  = $this->constraint_attrs( $attributes );
		$structured   = Structured_Text_Value::supports_display( $raw_type );
		$help_id      = 'pwforms-help-' . sanitize_html_class( $key );
		$data_attrs   = Field_Markup::structured_data_attrs( $attributes );
		$value        = 'password' === $raw_type
			? ''
			: ( $structured
			? Structured_Text_Value::format_for_display( (string) ( $attributes['defaultValue'] ?? '' ), $attributes )
			: (string) ( $attributes['defaultValue'] ?? '' ) );
		$currency     = 'currency' === $raw_type;
		$symbol       = (string) ( $attributes['currencySymbol'] ?? '' );
		$symbol_left  = $currency && 'right' !== ( $attributes['currencyPosition'] ?? 'left' );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?>>
			<span class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'Text', 'presswow-forms' ) ) ); ?></span>
			<?php if ( $currency ) : ?>
			<span class="pwforms-field__currency-control">
				<?php
				if ( $symbol_left ) :
					?>
					<span class="pwforms-field__currency-symbol" aria-hidden="true"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
			<?php endif; ?>
			<input
				class="pwforms-field__control"
				type="<?php echo esc_attr( $input_type ); ?>"
				<?php echo $input_mode; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static literal attribute. ?>
				<?php echo $autocomplete; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static literal attribute. ?>
				name="<?php echo esc_attr( $key ); ?>"
				placeholder="<?php echo esc_attr( (string) ( $attributes['placeholder'] ?? '' ) ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				<?php echo $structured ? 'aria-describedby="' . esc_attr( $help_id ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ID is escaped. ?>
				<?php echo $data_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Values are escaped in builder. ?>
				<?php echo $constraints; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			/>
			<?php if ( $currency ) : ?>
				<?php
				if ( ! $symbol_left ) :
					?>
					<span class="pwforms-field__currency-symbol" aria-hidden="true"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
			</span>
			<?php endif; ?>
			<?php if ( $structured ) : ?>
				<span class="screen-reader-text" id="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_html( Structured_Text_Value::accessible_description( $attributes ) ); ?></span>
			<?php endif; ?>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Build semantic accessibility attributes for a preview control.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	private function constraint_attrs( array $attributes ): string {
		unset( $attributes );
		return '';
	}

	/**
	 * Render a textarea.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_textarea( array $attributes, string $wrapper_attributes ): string {
		$key                = $this->field_key( $attributes );
		$accessible         = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );
		$attributes['type'] = 'textarea';
		$autocomplete       = Field_Markup::autocomplete_attr( 'textarea', $attributes );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?>>
			<span class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'Message', 'presswow-forms' ) ) ); ?></span>
			<textarea
				class="pwforms-field__control"
				name="<?php echo esc_attr( $key ); ?>"
				placeholder="<?php echo esc_attr( (string) ( $attributes['placeholder'] ?? '' ) ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				<?php echo $autocomplete; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Allow-listed semantic token. ?>
				<?php echo $this->constraint_attrs( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			><?php echo esc_textarea( (string) ( $attributes['defaultValue'] ?? '' ) ); ?></textarea>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a single checkbox.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_single_checkbox( array $attributes, string $wrapper_attributes ): string {
		$key        = $this->field_key( $attributes );
		$accessible = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );
		$value      = $this->normalize_single_checkbox_value( $attributes['value'] ?? 'yes' );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?>>
			<input
				type="checkbox"
				name="<?php echo esc_attr( $key ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				<?php checked( true, (bool) ( $attributes['defaultChecked'] ?? false ) ); ?>
			/>
			<span class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'I agree', 'presswow-forms' ) ) ); ?></span>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/** Normalize the submitted scalar used when a single checkbox is checked. */
	private function normalize_single_checkbox_value( mixed $value ): string {
		$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		return '' === trim( $value ) ? 'yes' : $value;
	}

	/**
	 * Render multiple checkboxes.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_multiple_checkboxes( array $attributes, string $wrapper_attributes ): string {
		$key        = $this->field_key( $attributes );
		$accessible = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );

		$options = Choice_Option_Normalizer::normalize( $attributes['options'] ?? array(), true );
		ob_start();
		?>
		<fieldset <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?> <?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>>
			<legend class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'Options', 'presswow-forms' ) ) ); ?></legend>
			<?php foreach ( $options as $option ) : ?>
				<label class="pwforms-field__choice">
					<input
						type="checkbox"
						name="<?php echo esc_attr( $key ); ?>[]"
						value="<?php echo esc_attr( (string) ( $option['value'] ?? '' ) ); ?>"
						<?php checked( true, (bool) ( $option['defaultChecked'] ?? false ) ); ?>
					/>
					<span><?php echo esc_html( (string) ( $option['label'] ?? '' ) ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render radio buttons.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_radio_buttons( array $attributes, string $wrapper_attributes ): string {
		$key        = $this->field_key( $attributes );
		$accessible = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );

		$choice_context = $this->choice_options( $attributes );
		$options        = $choice_context['options'];
		$resolved       = $this->resolved_choice_default( 'radio-buttons', $key, $attributes, $choice_context );
		$default_value  = $resolved['value'];

		ob_start();
		?>
		<fieldset <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?> <?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>>
			<legend class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'Choose one', 'presswow-forms' ) ) ); ?></legend>
			<?php foreach ( $options as $option ) : ?>
				<?php $value = $option['value']; ?>
				<label class="pwforms-field__choice">
					<input
						type="radio"
						name="<?php echo esc_attr( $key ); ?>"
						value="<?php echo esc_attr( $value ); ?>"
						<?php checked( $default_value, $value ); ?>
					/>
					<span><?php echo esc_html( $option['label'] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a dropdown.
	 *
	 * @param array<string, mixed> $attributes         Attributes.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_dropdown( array $attributes, string $wrapper_attributes ): string {
		$key        = $this->field_key( $attributes );
		$accessible = Field_Markup::accessible_label_attr( (string) ( $attributes['label'] ?? '' ), $key );

		$choice_context    = $this->choice_options( $attributes );
		$options           = $choice_context['options'];
		$resolved          = $this->resolved_choice_default( 'dropdown', $key, $attributes, $choice_context );
		$default_value     = $resolved['value'];
		$show_placeholder  = ! isset( $attributes['showPlaceholder'] ) || (bool) $attributes['showPlaceholder'];
		$unmatched_default = ! $show_placeholder && $resolved['unmatched'];
		$placeholder       = sanitize_text_field( (string) ( $attributes['placeholder'] ?? '' ) );
		if ( '' === $placeholder ) {
			$placeholder = __( 'Choose an option', 'presswow-forms' );
		}

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from Core wrapper attributes or escaped structural classes. ?>>
			<span class="pwforms-field__label"><?php echo esc_html( (string) ( $attributes['label'] ?? __( 'Choose one', 'presswow-forms' ) ) ); ?></span>
			<select
				class="pwforms-field__control"
				name="<?php echo esc_attr( $key ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
			>
				<?php if ( $unmatched_default ) : ?>
					<option value="" hidden disabled selected data-pwforms-empty-selection></option>
				<?php endif; ?>
				<?php if ( $show_placeholder ) : ?>
					<option value=""><?php echo esc_html( $placeholder ); ?></option>
				<?php endif; ?>
				<?php foreach ( $options as $option ) : ?>
					<?php $value = $option['value']; ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $default_value, $value ); ?>>
						<?php echo esc_html( $option['label'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Normalize preview choice options to the exact values rendered in markup.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return array{options: array<int, array{value: string, label: string}>, omitted_values: array<int, string>}
	 */
	private function choice_options( array $attributes ): array {
		return Choice_Option_Normalizer::normalize_with_context( $attributes['options'] ?? array() );
	}

	/**
	 * Resolve a standalone choice default through the same closed runtime path.
	 *
	 * @param string                                         $type       Schema type.
	 * @param string                                         $key        Field key.
	 * @param array<string, mixed>                           $attributes Block attributes.
	 * @param array{options: array<int, array{value: string, label: string}>, omitted_values: array<int, string>} $choice_context Normalized choice context.
	 * @return array{value: string, unmatched: bool}
	 */
	private function resolved_choice_default( string $type, string $key, array $attributes, array $choice_context ): array {
		if ( isset( $attributes['pwformsDefaultUnmatched'] ) ) {
			return array(
				'value'     => (string) ( $attributes['defaultValue'] ?? '' ),
				'unmatched' => (bool) $attributes['pwformsDefaultUnmatched'],
			);
		}
		$authored = (string) ( $attributes['defaultValue'] ?? '' );
		$schema   = $this->default_resolver->resolve(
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

	/**
	 * Render a submit button.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 * @return string
	 */
	private function render_submit_button( array $attributes ): string {
		$label = sanitize_text_field( (string) ( $attributes['label'] ?? __( 'Submit', 'presswow-forms' ) ) );
		$name  = '' === $label ? Button_Accessibility::fallback_name( 'submit' ) : '';

		return Field_Markup::button( $label, 'submit', '', '', $name );
	}

	/**
	 * Render a form button group preview.
	 *
	 * @param \WP_Block|null $block Block instance.
	 * @return string
	 */
	private function render_buttons( ?\WP_Block $block ): string {
		$content    = '';
		$attributes = array();

		if ( $block instanceof \WP_Block ) {
			foreach ( $block->inner_blocks as $inner_block ) {
				if ( 'pwforms/button' === $inner_block->name ) {
					$attributes[] = $inner_block->attributes;
				}
			}
		}

		$names = Button_Accessibility::group_fallback_names( $attributes );
		foreach ( $attributes as $index => $button_attributes ) {
			$content .= $this->render_button( $button_attributes, $names[ $index ] );
		}

		return '<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>'
			. '<div class="wp-block-buttons">' . $content . '</div>';
	}

	/**
	 * Render a form action button.
	 *
	 * @param array<string, mixed> $attributes      Attributes.
	 * @param string|null          $accessible_name Group-assigned accessible name.
	 * @return string
	 */
	private function render_button( array $attributes, ?string $accessible_name = null ): string {
		$text   = sanitize_text_field( (string) ( $attributes['text'] ?? __( 'Submit', 'presswow-forms' ) ) );
		$action = (string) ( $attributes['action'] ?? 'submit' );
		$name   = null !== $accessible_name
			? $accessible_name
			: ( '' === $text ? Button_Accessibility::fallback_name( $action ) : '' );

		return Field_Markup::button( $text, $action, (string) ( $attributes['className'] ?? '' ), '', $name );
	}
}
