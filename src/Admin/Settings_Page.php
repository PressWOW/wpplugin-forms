<?php
/**
 * Plugin settings page.
 *
 * @package PressWOW\Forms\Admin
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Admin;

use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use Throwable;

/** Plugin-level settings page using the WordPress Settings API. */
final class Settings_Page {

	public const OPTION_NAME  = Settings_Repository::OPTION;
	public const OPTION_GROUP = 'pwforms_settings';
	public const MENU_SLUG    = 'pwforms-settings';

	private readonly Settings_Repository $settings;
	private ?string $page_hook = null;

	public function __construct(
		private ?Action_Type_Registry $action_types = null,
		?Settings_Repository $settings = null
	) {
		$this->settings = $settings ?? new Settings_Repository();
	}

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_options_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	public function register_options_page(): void {
		$hook            = add_submenu_page(
			'edit.php?post_type=pwforms_form',
			__( 'Forms Settings', 'presswow-forms' ),
			__( 'Settings', 'presswow-forms' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
		$this->page_hook = is_string( $hook ) ? $hook : null;
	}

	public function enqueue_styles( mixed $hook_suffix ): void {
		$default_hook  = 'pwforms_form_page_' . self::MENU_SLUG;
		$expected_hook = $this->page_hook ?? $default_hook;
		if ( ! is_string( $hook_suffix ) || ( $expected_hook !== $hook_suffix && $default_hook !== $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style( 'wp-theme' );
		wp_add_inline_style(
			'wp-theme',
			'.pwforms-settings-wrap .pwforms-action-settings-repeater{width:100%;max-width:780px;table-layout:fixed;border-collapse:separate;border-spacing:0;border-color:var(--wpds-color-stroke-surface-neutral-weak);border-radius:var(--wpds-border-radius-md);overflow:hidden}'
			. '.pwforms-settings-wrap .pwforms-action-settings-repeater th,.pwforms-settings-wrap .pwforms-action-settings-repeater td{vertical-align:middle}'
			. '.pwforms-settings-wrap .pwforms-action-settings-repeater th:last-child,.pwforms-settings-wrap .pwforms-action-settings-repeater td:last-child{width:88px;text-align:end;white-space:nowrap}'
			. '.pwforms-settings-wrap .pwforms-action-settings-repeater input[type="text"].regular-text{width:100%;max-width:100%;box-sizing:border-box}'
			. '.pwforms-settings-wrap .pwforms-action-settings-repeater button.button-link-delete{min-height:30px;padding:0 8px;border-radius:var(--wpds-border-radius-xs);text-decoration:none}'
			. '.pwforms-settings-wrap .pwforms-action-settings-repeater button.button-link-delete:focus-visible{outline:2px solid var(--wp-admin-theme-color,#3858e9);outline-offset:2px}'
			. '@media (max-width:782px){.pwforms-settings-wrap .pwforms-action-settings-repeater{table-layout:auto}}'
		);

		wp_register_script( 'pwforms-settings-repeater', false, array(), defined( 'PWFORMS_VERSION' ) ? PWFORMS_VERSION : false, array( 'in_footer' => true ) );
		wp_enqueue_script( 'pwforms-settings-repeater' );
		wp_add_inline_script( 'pwforms-settings-repeater', self::repeater_script() );
	}

	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Settings_Repository::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'presswow-forms' ) );
		}

		$settings = $this->settings->all();
		?>
		<div class="wrap pwforms-settings-wrap">
			<h1><?php esc_html_e( 'Forms Settings', 'presswow-forms' ); ?></h1>
			<hr class="wp-header-end" />
			<?php settings_errors( self::OPTION_NAME ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<h2><?php esc_html_e( 'Spam Protection', 'presswow-forms' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Akismet', 'presswow-forms' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[akismet_enabled]" value="1" <?php checked( (bool) $settings['akismet_enabled'] ); ?> />
								<?php esc_html_e( 'Enable Akismet spam protection', 'presswow-forms' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Requires the Akismet plugin to be active and configured with an API key.', 'presswow-forms' ); ?></p>
						</td>
					</tr>
				</table>
				<?php $this->render_action_settings( $settings['actions'] ); ?>
				<?php submit_button( __( 'Save Settings', 'presswow-forms' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function is_akismet_enabled(): bool {
		return $this->settings->is_akismet_enabled();
	}

	/** @return array<string, mixed> */
	public function sanitize( mixed $input ): array {
		$input         = is_array( $input ) ? $input : array();
		$saved_actions = $this->settings->action_settings();
		$submitted     = is_array( $input['actions'] ?? null ) ? $input['actions'] : array();
		$handlers      = array();

		if ( null !== $this->action_types ) {
			try {
				$handlers = $this->action_types->settings_handlers();
			} catch ( Throwable ) {
				$handlers = array();
			}
		}

		foreach ( $handlers as $type => $handler ) {
			$section = $submitted[ $type ] ?? null;
			if ( ! is_array( $section ) || empty( $section['_present'] ) ) {
				continue;
			}
			unset( $section['_present'] );
			try {
				$saved_actions[ $type ] = $handler->sanitize_settings( $section, $saved_actions[ $type ] ?? array() );
			} catch ( Throwable ) {
				continue;
			}
		}

		return $this->settings->sanitize( $input, $saved_actions );
	}

	private function render_action_settings( mixed $saved ): void {
		if ( null === $this->action_types ) {
			return;
		}
		try {
			$definitions = $this->action_types->settings_definitions();
		} catch ( Throwable ) {
			return;
		}

		$saved = is_array( $saved ) ? $saved : array();
		foreach ( $definitions as $type => $definition ) {
			$values = is_array( $saved[ $type ] ?? null ) ? $saved[ $type ] : array();
			?>
			<h2 id="pwforms-action-settings-<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $definition['label'] ); ?></h2>
			<?php if ( '' !== $definition['description'] ) : ?>
				<p><?php echo esc_html( $definition['description'] ); ?></p>
			<?php endif; ?>
			<input type="hidden" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[actions][<?php echo esc_attr( $type ); ?>][_present]" value="1" />
			<table class="form-table" role="presentation">
				<?php foreach ( $definition['controls'] as $control ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $control['label'] ); ?></th>
						<td><?php $this->render_action_control( $type, $control, $values[ $control['key'] ] ?? null ); ?></td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php
		}
	}

	/** @param array<string, mixed> $control Validated control. */
	private function render_action_control( string $type, array $control, mixed $value ): void {
		$base = self::OPTION_NAME . '[actions][' . $type . '][' . $control['key'] . ']';

		if ( 'secret' === $control['type'] ) {
			?>
			<input type="password" class="regular-text" autocomplete="new-password" name="<?php echo esc_attr( $base ); ?>" value="" />
			<?php if ( is_string( $value ) && '' !== $value ) : ?>
				<p class="description"><?php esc_html_e( 'A value is configured. Leave blank to keep it.', 'presswow-forms' ); ?></p>
				<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[actions][<?php echo esc_attr( $type ); ?>][clear_<?php echo esc_attr( $control['key'] ); ?>]" value="1" /> <?php esc_html_e( 'Remove the configured value', 'presswow-forms' ); ?></label>
			<?php endif; ?>
			<?php
		} else {
			$rows = is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
			if ( array() === $rows ) {
				$rows[] = array();
			}
			?>
			<table class="widefat striped pwforms-action-settings-repeater" data-pwforms-repeater data-name="<?php echo esc_attr( $base ); ?>">
				<thead><tr>
					<?php foreach ( $control['columns'] as $column ) : ?>
						<th><?php echo esc_html( $column['label'] ); ?></th>
					<?php endforeach; ?>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'presswow-forms' ); ?></span></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $rows as $index => $row ) : ?>
						<tr>
							<?php foreach ( $control['columns'] as $column ) : ?>
								<td><input type="text" class="regular-text" data-column="<?php echo esc_attr( $column['key'] ); ?>" name="<?php echo esc_attr( $base . '[' . $index . '][' . $column['key'] . ']' ); ?>" value="<?php echo esc_attr( (string) ( $row[ $column['key'] ] ?? '' ) ); ?>" /></td>
							<?php endforeach; ?>
							<td><button type="button" class="button-link-delete" data-pwforms-remove-row><?php esc_html_e( 'Remove', 'presswow-forms' ); ?></button></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p><button type="button" class="button" data-pwforms-add-row><?php echo esc_html( sprintf( /* translators: %s: item label. */ __( 'Add %s', 'presswow-forms' ), $control['label'] ) ); ?></button></p>
			<?php
		}

		if ( isset( $control['help'] ) ) {
			echo '<p class="description">' . esc_html( (string) $control['help'] ) . '</p>';
		}
	}

	private static function repeater_script(): string {
		return <<<'JS'
document.addEventListener('click',function(event){
	var add=event.target.closest('[data-pwforms-add-row]');
	if(add){
		var table=add.parentElement.previousElementSibling;
		if(!table||!table.matches('[data-pwforms-repeater]'))return;
		var body=table.tBodies[0],source=body.rows[0];if(!source)return;var row=source.cloneNode(true),index=body.rows.length;
		row.querySelectorAll('input[data-column]').forEach(function(input){input.value='';input.name=table.dataset.name+'['+index+']['+input.dataset.column+']';});
		body.appendChild(row);row.querySelector('input')?.focus();return;
	}
	var remove=event.target.closest('[data-pwforms-remove-row]');
	if(remove){
		var row=remove.closest('tr'),body=row.parentElement,table=row.closest('[data-pwforms-repeater]');if(body.rows.length===1){row.querySelectorAll('input').forEach(function(input){input.value='';});return;}row.remove();
		Array.from(body.rows).forEach(function(current,index){current.querySelectorAll('input[data-column]').forEach(function(input){input.name=table.dataset.name+'['+index+']['+input.dataset.column+']';});});
	}
});
JS;
	}
}
