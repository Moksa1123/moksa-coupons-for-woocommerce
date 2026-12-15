<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\Frontend;

use Moksafocou\Modules\AbstractModule;
use Moksafocou\Admin\CouponSections;

defined( 'ABSPATH' ) || exit;

/**
 * Frontend-display module — lazy-loaded, boots only when moksafocou_frontend_enabled
 * is 'yes'. Provides the [moksafocou_coupons] card-list shortcode plus a per-coupon
 * 'Front-end display' opt-in tab.
 */
final class Module extends AbstractModule {

	public function slug(): string {
		return 'frontend';
	}

	public function label(): string {
		return __( 'Front-end coupon display', 'moksa-coupons-for-woocommerce' );
	}

	public function category(): string {
		return 'coupon';
	}

	public function tagline(): string {
		return __( 'Use the [moksafocou_coupons] shortcode to display available coupon cards on the front end', 'moksa-coupons-for-woocommerce' );
	}

	public function boot(): void {
		add_shortcode( 'moksafocou_coupons', array( Shortcode::class, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( Shortcode::class, 'register_assets' ) );
		add_action( 'init', array( Block::class, 'register' ) );

		// Cached cards go stale when a coupon or its meta changes, or when an option that shapes the
		// apply link baked into every card changes (URL-coupon toggle, endpoint slug, query fallback).
		$flush = array( CardsCache::class, 'flush' );
		add_action( 'save_post_shop_coupon', $flush );
		foreach ( array( 'trashed_post', 'untrashed_post', 'deleted_post' ) as $hook ) {
			add_action( $hook, array( CardsCache::class, 'flush_for_post' ) );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( CardsCache::class, 'on_meta_change' ), 10, 3 );
		}
		foreach ( array( 'moksafocou_url_enabled', 'moksafocou_url_endpoint', 'moksafocou_url_query_enabled' ) as $option ) {
			add_action( 'add_option_' . $option, $flush );
			add_action( 'update_option_' . $option, $flush );
		}

		// Coupon edit screen only (view and save): other admin pages never read the field classes.
		self::on_coupon_edit(
			static function (): void {
				$fields = new Fields();
				CouponSections::register( 26, array( $fields, 'render_nonce' ), array( $fields, 'sections' ) );
				add_action( 'woocommerce_coupon_options_save', array( $fields, 'save' ), 10, 2 );
			}
		);
	}
}
