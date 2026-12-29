<?php
/**
 * Generated metadata registry tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads canonical plugin-local metadata fixtures.

use PHPUnit\Framework\TestCase;

final class Generated_Registry_Test extends TestCase {

	public function test_block_registry_matches_all_canonical_manifests(): void {
		$root     = dirname( __DIR__, 3 );
		$registry = require $root . '/generated/block-registry.php';
		$sources  = glob( $root . '/blocks/*/block.json' );
		$sources  = false === $sources ? array() : $sources;
		sort( $sources, SORT_STRING );

		self::assertSame( 1, $registry['version'] ?? null );
		self::assertCount( 1, $registry['collections'] ?? array() );

		$collection = $registry['collections'][0];
		$metadata   = require $root . '/' . $collection['manifest'];
		$described  = array();
		foreach ( $collection['blocks'] as $block ) {
			$source      = $root . '/' . $block['source'];
			$canonical   = json_decode( (string) file_get_contents( $source ), true, 512, JSON_THROW_ON_ERROR );
			$described[] = $source;

			self::assertSame( basename( dirname( $source ) ), $block['directory'] );
			self::assertSame( $canonical['name'], $block['name'] );
			self::assertSame( array( 'shared' ), $block['owners'] );
			self::assertSame( $canonical, $metadata[ $block['directory'] ] ?? null );
		}

		self::assertSame( $sources, $described );
		self::assertCount( 10, $described );
	}
}
