<?php
/**
 * Capability-subset authorization for Register User role choices.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Compares role capabilities with the current editor's effective capabilities.
 */
final class Role_Authorization {

	/**
	 * Return every current single-site role with its editor disabled state.
	 *
	 * @return array<int, array{value: string, label: string, disabled: bool}>
	 */
	public function choices(): array {
		if ( is_multisite() ) {
			return array();
		}

		$wp_roles = wp_roles();
		$choices  = array();
		foreach ( $wp_roles->roles as $slug => $role ) {
			$choices[] = array(
				'value'    => (string) $slug,
				'label'    => translate_user_role( (string) ( $role['name'] ?? $slug ) ),
				'disabled' => ! $this->is_authorized( (string) $slug ),
			);
		}

		return $choices;
	}

	/**
	 * Whether every true capability granted by a role belongs to the editor.
	 */
	public function is_authorized( string $role_slug ): bool {
		if ( is_multisite() ) {
			return false;
		}

		$role = get_role( $role_slug );
		if ( null === $role ) {
			return false;
		}

		$user_caps = wp_get_current_user()->allcaps;
		foreach ( $role->capabilities as $capability => $granted ) {
			if ( $granted && empty( $user_caps[ $capability ] ) ) {
				return false;
			}
		}

		return true;
	}
}
