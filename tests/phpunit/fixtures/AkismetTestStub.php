<?php
/** Isolated Akismet test double shared by focused lifecycle suites. */

declare( strict_types=1 );

if ( ! class_exists( 'Akismet' ) ) {
	/** Minimal controllable surface used by Akismet_Service. */
	final class Akismet {
		public static string $api_key = '';

		/** @var array<int, string> */
		public static array $response = array( '', 'false' );

		public static function get_api_key(): string {
			return self::$api_key;
		}

		/** @return array<int, string> */
		public static function http_post( string $request, string $path ): array {
			unset( $request, $path );
			return self::$response;
		}
	}
}
