<?php
/**
 * WordPress doubles the moksa-kit settings screen tests need on top of McpStubs.php.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

// phpcs:disable -- test doubles for WordPress core functions.

require_once __DIR__ . '/McpStubs.php';

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( string $email ): string {
		return (string) preg_replace( '/[^a-z0-9@._+\-]/i', '', $email );
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( string $email ) {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url, ?array $protocols = null ): string {
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( null !== $protocols && ! in_array( $scheme, $protocols, true ) ) {
			return '';
		}
		return false !== filter_var( $url, FILTER_VALIDATE_URL ) ? $url : '';
	}
}
if ( ! function_exists( 'sanitize_hex_color' ) ) {
	function sanitize_hex_color( string $color ) {
		return 1 === preg_match( '/^#([a-f0-9]{3}){1,2}$/i', $color ) ? $color : null;
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( string $html ): string {
		return strip_tags( $html, '<a><strong><em><br><p>' );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

$kit = dirname( __DIR__, 2 ) . '/lib/moksa-kit/src/';
foreach ( array( 'SettingsUi', 'Tokens', 'Admin/Field', 'Admin/Validator', 'Admin/Store', 'Admin/Screen', 'Admin/Rest', 'Admin/Assets' ) as $file ) {
	require_once $kit . $file . '.php';
}
