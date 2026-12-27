<?php
/**
 * Production render-generation tokens for REST integration fixtures.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Plugin;
use PressWOW\Forms\Services\Render_Generation_Token;

trait Rendered_Generation {
	protected function rendered_generation_token( int $form_id, int $source_id, string $embed_id ): string {
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );

		$token = $tokens->issue( $form_id, $source_id, $embed_id );
		$this->assertNotSame( '', $token );

		return $token;
	}
}
