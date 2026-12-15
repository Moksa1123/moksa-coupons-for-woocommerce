<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\CouponConditions;

use Moksafocou\Modules\AbstractModule;
use Moksafocou\Admin\CouponSections;

defined( 'ABSPATH' ) || exit;

/**
 * Coupon conditions module: schedule window, role restrictions and cart minimums.
 * Lazy-loaded — only boots when moksafocou_conditions_enabled is 'yes', so an
 * unchecked feature registers no hooks. Enforcement (Validator) and the admin UI
 * (Fields) are gated together, so a merchant can never set a condition that is
 * then silently ignored.
 */
final class Module extends AbstractModule {

	public function slug(): string {
		return 'conditions';
	}

	public function label(): string {
		return __( 'Coupon conditions (schedule / role / cart)', 'moksa-coupons-for-woocommerce' );
	}

	public function category(): string {
		return 'coupon';
	}

	public function tagline(): string {
		return __( 'Schedule start and end, role restrictions, minimum subtotal / quantity, customer history, products / categories, days / time slots', 'moksa-coupons-for-woocommerce' );
	}

	public function boot(): void {
		// Enforcement runs on the front-end / checkout for both classic and Block.
		add_filter( 'woocommerce_coupon_is_valid', array( Validator::class, 'validate' ), 10, 2 );
		add_filter( 'woocommerce_coupon_error', array( Validator::class, 'block_error' ), 10, 3 );
		// Payment-method condition can only be checked at checkout (the gateway is unknown at
		// cart-apply time): classic posts $data['payment_method']; the Block/Store API builds
		// the order then runs this before payment is processed.
		add_action( 'woocommerce_after_checkout_validation', array( Validator::class, 'validate_payment_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( Validator::class, 'validate_payment_store' ), 10, 2 );

		// Coupon edit screen only (view and save): other admin pages never read the field classes.
		self::on_coupon_edit(
			static function (): void {
				$fields = new Fields();
				CouponSections::register( 20, array( $fields, 'render_nonce' ), array( $fields, 'sections' ) );
				add_action( 'woocommerce_coupon_options_save', array( $fields, 'save' ), 10, 2 );
			}
		);
	}
}
