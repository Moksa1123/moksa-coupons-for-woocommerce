<?php

declare( strict_types=1 );

namespace Moksafocou\Admin;

use Moksafocou\Coupon\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins screen: before this plugin is deactivated, says how many live coupons depend on it.
 *
 * With the plugin off, WooCommerce ignores the limits kept in this plugin's coupon settings, so a
 * members-only or scheduled coupon would be open to everyone. The coupons are counted only when
 * Deactivate is clicked, and never changed. Updates do not go through that link, so they never ask.
 */
final class DeactivationNotice {

	private const ACTION = 'moksafocou_affected_coupons';
	private const PAGE   = 200;

	/** Seconds spent counting before the answer becomes "at least". */
	private const BUDGET = 8.0;

	/** How many coupon codes the dialog lists. */
	private const LISTED = 8;

	/** Settings that are on when they hold 'yes'. */
	private const FLAGS = array(
		Keys::SCHEDULE_ENABLED,
		Keys::ROLE_ENABLED,
		Keys::CUST_ENABLED,
		Keys::SHIPREGION_ENABLED,
		Keys::PAYMENT_ENABLED,
		Keys::DAYTIME_ENABLED,
		Keys::RULES_ENABLED,
		Keys::TIERS_ENABLED,
		Keys::GIFT_ENABLED,
		Keys::AUTO_APPLY,
		Keys::STACK_EXCLUDE,
		Keys::URL_ENABLED,
	);

	/** Settings that are on when they hold anything but an empty value, 0 or 'none'. */
	private const VALUES = array(
		Keys::MIN_SUBTOTAL,
		Keys::MIN_QTY,
		Keys::REQ_PRODUCTS,
		Keys::REQ_CATEGORIES,
		Keys::EXCL_PRODUCTS,
		Keys::EXCL_CATEGORIES,
		Keys::DISCOUNT_CAP,
		Keys::STACK_ALLOWED,
		Keys::STACK_DISALLOWED,
		Keys::SHIP_MODE,
	);

	/** Hooked by name in Plugin, so this file is read on the Plugins screen only. */
	public static function on_plugins_screen(): void {
		if ( current_user_can( 'deactivate_plugins' ) ) {
			add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		}
	}

	public static function enqueue(): void {
		wp_enqueue_script( 'moksafocou-deactivate', MOKSAFOCOU_PLUGIN_URL . 'src/Admin/assets/js/deactivate.js', array(), MOKSAFOCOU_VERSION, true );
		$data = array(
			'plugin'  => MOKSAFOCOU_PLUGIN_BASENAME,
			'url'     => admin_url( 'admin-ajax.php' ),
			'action'  => self::ACTION,
			'nonce'   => wp_create_nonce( self::ACTION ),
			'coupons' => admin_url( 'edit.php?post_type=shop_coupon' ),
			'text'    => array(
				'title'   => __( 'Before you deactivate Moksa Coupons', 'moksa-coupons-for-woocommerce' ),
				/* translators: %s: number of coupons. */
				'count'   => __( 'Live coupons that depend on this plugin: %s', 'moksa-coupons-for-woocommerce' ),
				/* translators: %s: number of coupons. */
				'atLeast' => __( 'Live coupons that depend on this plugin: at least %s', 'moksa-coupons-for-woocommerce' ),
				'failed'  => __( 'The coupons that depend on this plugin could not be counted. Please check your coupon list first.', 'moksa-coupons-for-woocommerce' ),
				'effect'  => __( 'While the plugin is off, the limits on these coupons (conditions, roles, schedule, discount cap and combining rules) no longer work, so people who should not get the discount may get it. Offers such as Buy X Get Y, tiered discounts, gifts and auto-apply stop.', 'moksa-coupons-for-woocommerce' ),
				'advice'  => __( 'Please set these coupons to draft first. The plugin does not change them for you.', 'moksa-coupons-for-woocommerce' ),
				'remove'  => __( 'If you delete the plugin afterwards, these coupon settings are deleted too and cannot be restored.', 'moksa-coupons-for-woocommerce' ),
				'list'    => __( 'Open the coupon list', 'moksa-coupons-for-woocommerce' ),
				'cancel'  => __( 'Cancel', 'moksa-coupons-for-woocommerce' ),
				'go'      => __( 'Deactivate anyway', 'moksa-coupons-for-woocommerce' ),
			),
		);
		wp_add_inline_script( 'moksafocou-deactivate', 'var moksafocouDeactivate = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/** AJAX: how many live coupons depend on the plugin, and the first few codes. */
	public static function answer(): void {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( 'deactivate_plugins' ) || ! current_user_can( 'edit_others_shop_coupons' ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( self::affected() );
	}

	/**
	 * Counts published and scheduled coupons that have not expired and use a feature of this plugin.
	 *
	 * @return array{count:int,complete:bool,codes:array<int,string>}
	 */
	public static function affected(): array {
		$count = 0;
		$codes = array();
		$until = microtime( true ) + self::BUDGET;
		$page  = 1;
		do {
			$ids = get_posts(
				array(
					'post_type'              => 'shop_coupon',
					'post_status'            => array( 'publish', 'future', 'private' ),
					'posts_per_page'         => self::PAGE,
					'paged'                  => $page++,
					'orderby'                => 'ID',
					'order'                  => 'DESC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				$meta = array();
				foreach ( array_merge( array( 'date_expires', 'discount_type' ), self::FLAGS, self::VALUES ) as $key ) {
					$meta[ $key ] = get_post_meta( $id, $key, true );
				}
				if ( self::depends( $meta, time() ) ) {
					++$count;
					if ( count( $codes ) < self::LISTED ) {
						$codes[] = get_post_field( 'post_title', $id );
					}
				}
			}
			$more = count( $ids ) === self::PAGE;
		} while ( $more && microtime( true ) < $until );

		return array(
			'count'    => $count,
			'complete' => ! $more,
			'codes'    => $codes,
		);
	}

	/**
	 * Whether a coupon behaves differently without this plugin.
	 *
	 * @param array<string,mixed> $meta Meta key => value.
	 * @param int                 $now  Current time.
	 */
	public static function depends( array $meta, int $now ): bool {
		$expires = (int) ( $meta['date_expires'] ?? 0 );
		if ( $expires > 0 && $expires <= $now ) {
			return false;
		}
		if ( 0 === strpos( (string) ( $meta['discount_type'] ?? '' ), 'moksafocou_' ) ) {
			return true;
		}
		foreach ( self::FLAGS as $key ) {
			if ( 'yes' === ( $meta[ $key ] ?? '' ) ) {
				return true;
			}
		}
		foreach ( self::VALUES as $key ) {
			$value = $meta[ $key ] ?? '';
			if ( is_numeric( $value ) ? (float) $value > 0 : ! in_array( $value, array( '', 'none', array(), null, false ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private function __construct() {}
}
