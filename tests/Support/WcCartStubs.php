<?php
/**
 * Minimal WooCommerce cart / session / notice doubles for the URL-coupon apply tests.
 *
 * $GLOBALS['__wc'] holds: notices, cookie_started (bool), cart_codes (applied codes),
 * valid_codes (codes apply_coupon() accepts).
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

// phpcs:disable -- test doubles for WooCommerce functions and classes.

function wc_stub_reset( array $valid = array() ): void {
	$GLOBALS['__wc'] = array(
		'notices'        => array(),
		'cookie_started' => false,
		'cart_codes'     => array(),
		'valid_codes'    => $valid,
	);
}
wc_stub_reset();

if ( ! class_exists( 'WC_Cart' ) ) {
	class WC_Cart {
		public function has_discount( string $code ): bool {
			return in_array( $code, $GLOBALS['__wc']['cart_codes'], true );
		}
		public function apply_coupon( string $code ): bool {
			if ( in_array( $code, $GLOBALS['__wc']['valid_codes'], true ) ) {
				$GLOBALS['__wc']['cart_codes'][] = $code;
				$GLOBALS['__wc']['notices']['success'][] = array( 'notice' => 'Coupon applied.' );
				return true;
			}
			$GLOBALS['__wc']['notices']['error'][] = array( 'notice' => 'Minimum spend not met.' );
			return false;
		}
	}
}

if ( ! class_exists( 'Moksafocou_Test_WC_Session' ) ) {
	class Moksafocou_Test_WC_Session {
		public function set_customer_session_cookie( bool $set ): void {
			$GLOBALS['__wc']['cookie_started'] = $set;
		}
	}
}

if ( ! function_exists( 'WC' ) ) {
	function WC() {
		static $wc = null;
		if ( null === $wc ) {
			$wc          = new stdClass();
			$wc->session = new Moksafocou_Test_WC_Session();
			$wc->cart    = new WC_Cart();
		}
		return $wc;
	}
}
if ( ! function_exists( 'wc_format_coupon_code' ) ) {
	function wc_format_coupon_code( $code ): string {
		return strtolower( trim( (string) $code ) );
	}
}
if ( ! function_exists( 'wc_get_notices' ) ) {
	function wc_get_notices( string $type = '' ): array {
		return '' === $type ? $GLOBALS['__wc']['notices'] : ( $GLOBALS['__wc']['notices'][ $type ] ?? array() );
	}
}
if ( ! function_exists( 'wc_set_notices' ) ) {
	function wc_set_notices( $notices ): void {
		$GLOBALS['__wc']['notices'] = is_array( $notices ) ? $notices : array();
	}
}
