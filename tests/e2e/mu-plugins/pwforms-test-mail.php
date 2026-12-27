<?php
/**
 * Test-only mail shim for PressWOW Forms E2E tests.
 *
 * @package PressWOW\Forms\Tests
 */

add_filter( 'pre_wp_mail', '__return_true' );
