<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\FreeGift;

use Moksafocou\Coupon\CartNotes;
use Moksafocou\Modules\AutoApply\Frontend as AutoApply;
use Moksafocou\Support\CartStock;

defined( 'ABSPATH' ) || exit;

/**
 * Auto-adds a coupon's free-gift product to the cart when the coupon is applied
 * (classic AND Block/Store-API, both via woocommerce_applied_coupon), prices it via
 * set_price from a base captured at add time (idempotent), removes it when the coupon
 * is removed or orphaned, and locks the gift line so the shopper cannot change its
 * quantity or remove it. The gift line is identified by the ITEM_FLAG cart-item meta.
 *
 * A coupon whose gift cannot be supplied cannot be used at all, whatever else it gives. One that is
 * already in the cart leaves with its gift; the shopper is told, and sees the new total before an
 * order is placed.
 */
final class GiftHandler {

	/** @var bool Whether sync() is at work: what it adds and removes must not start it again. */
	private static bool $syncing = false;

	/** WC session key: coupons that left the cart with their gift => whether no answer has told the shopper yet. */
	private const WITHDRAWN = 'moksafocou_gift_withdrawn';

	/** WC session key: coupons whose gift the cart refused => what the cart held at the time. */
	private const REFUSED = 'moksafocou_gift_refused';

	/** WC session key: coupons that left the cart with their gift => classic checkout pages stopped with that message. */
	private const STOPPED = 'moksafocou_gift_stopped';

	/** What a checkout page sends along: which withdrawn coupons it tells the shopper about. */
	private const SHOWN_FIELD = 'moksafocou_gift_shown';

	/** What a classic checkout page sends along: a name of its own, the same until it is loaded again. */
	private const PAGE_FIELD = 'moksafocou_gift_page';

	/** How many stopped pages are kept for a coupon. */
	private const PAGES_KEPT = 10;

	/** @var bool Whether the block checkout is placing an order, not only looking at or changing the cart. */
	private static bool $ordering = false;

	/** @var string|null What the block checkout page tells about, or null when it did not say. */
	private static ?string $page = null;

	/** @var array<string,bool> Automatic coupons left out because their gift cannot be supplied. */
	private static array $not_applied = array();

	public static function boot(): void {
		add_action( 'woocommerce_applied_coupon', array( self::class, 'on_applied' ), 10, 1 );
		add_action( 'woocommerce_removed_coupon', array( self::class, 'on_removed' ), 10, 1 );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'forget_automatic' ), 0 );
		// Ahead of the offers and tiers, so nothing is priced for a coupon that is about to leave.
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'sync' ), 1, 1 );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'price_gifts' ), 20, 1 );

		add_action( 'woocommerce_cart_emptied', array( self::class, 'on_emptied' ) );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'before_check' ), 0 );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_order' ), 10, 2 );
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'shown_field' ) );
		add_action( 'woocommerce_checkout_after_customer_details', array( self::class, 'page_field' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'on_rest_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'on_rest_answer' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'mark_order_line' ), 10, 3 );
		// After every other condition, so a coupon that could not be used anyway keeps its own reason.
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'is_valid' ), 95, 3 );
		CartNotes::add( array( self::class, 'notes' ), true );
		CartNotes::lock( array( self::class, 'gift_keys' ) );
		CartNotes::shown( array( self::class, 'shown' ) );

		add_filter( 'woocommerce_cart_item_quantity', array( self::class, 'lock_qty' ), 10, 3 );
		add_filter( 'woocommerce_update_cart_validation', array( self::class, 'prevent_qty_change' ), 10, 4 );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', array( self::class, 'lock_store_qty' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( self::class, 'lock_store_qty' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_remove_link', array( self::class, 'hide_remove' ), 10, 2 );
	}

	/* ---------------- add / remove ---------------- */

	/** @param mixed $code Coupon code. */
	public static function on_applied( $code ): void {
		if ( self::cart() ) {
			self::remember( self::WITHDRAWN, (string) $code, null );
			self::remember( self::STOPPED, (string) $code, null );
			self::sync( self::cart() );
		}
	}

	/**
	 * @param mixed $code Coupon code.
	 */
	public static function on_removed( $code ): void {
		$code = (string) $code;
		if ( '' === $code || ! self::cart() ) {
			return;
		}
		foreach ( self::cart()->get_cart() as $key => $item ) {
			if ( ( $item[ GiftConfig::ITEM_FLAG ] ?? '' ) === $code ) {
				self::cart()->remove_cart_item( $key );
			}
		}
	}

	/** Nothing is left to tell once the cart is empty or has become an order. */
	public static function on_emptied(): void {
		foreach ( array( self::WITHDRAWN, self::REFUSED, self::STOPPED ) as $name ) {
			if ( array() !== self::remembered( $name ) ) {
				WC()->session->set( $name, null );
			}
		}
	}

	/**
	 * Makes the cart hold exactly the gifts its coupons give: puts back one that was removed, takes
	 * out one whose coupon has left, and takes out a coupon whose gift the shop cannot supply.
	 *
	 * @param mixed $cart WC_Cart.
	 */
	public static function sync( $cart ): void {
		if ( self::$syncing || ! $cart instanceof \WC_Cart || self::cart() !== $cart ) {
			return;
		}
		self::$syncing = true;
		self::suppress_recalc( true );

		$applied = array_map( 'strval', $cart->get_applied_coupons() );
		foreach ( $cart->get_cart() as $key => $item ) {
			$code = (string) ( $item[ GiftConfig::ITEM_FLAG ] ?? '' );
			if ( '' !== $code && ! in_array( $code, $applied, true ) ) {
				$cart->remove_cart_item( $key );
			}
		}
		foreach ( $applied as $code ) {
			$id  = (int) wc_get_coupon_id_by_code( $code );
			$cfg = $id > 0 ? GiftConfig::read( $id ) : null;
			if ( null === $cfg || ! GiftConfig::is_active( $cfg ) ) {
				continue;
			}
			$key  = self::find_gift_key( $code );
			$here = self::available( $cfg, (string) $key );
			if ( $here && null === $key ) {
				$here = self::give( $code, $cfg );
				self::remember( self::REFUSED, $code, $here ? null : self::contents( $cart ) );
			}
			if ( ! $here ) {
				$cart->remove_coupon( $code ); // Its gift leaves with it, see on_removed().
				self::remember( self::WITHDRAWN, $code, true );
			}
		}

		self::suppress_recalc( false );
		self::$syncing = false;
	}

	/**
	 * The block checkout is about to place an order. It also sends requests that only update the form,
	 * and other plugins may send their own while the order is being placed.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed
	 */
	public static function on_rest_request( $response, $handler, $request ) {
		if ( self::is_order_request( $request ) ) {
			self::$ordering = true;
			self::$page     = self::page_state( $request->get_param( 'extensions' )[ CartNotes::EXTENSION ]['shown'] ?? null );
		}
		return $response;
	}

	/**
	 * The answer to the block checkout. Only one that names the coupon has told the shopper; an
	 * answer about something else, such as a missing field, has not.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed
	 */
	public static function on_rest_answer( $response, $handler, $request ) {
		if ( ! self::is_order_request( $request ) ) {
			return $response;
		}
		$codes          = self::untold( self::$page );
		self::$ordering = false;
		self::$page     = null;
		$answer         = rest_ensure_response( $response );
		$data           = is_wp_error( $answer ) ? array( $answer->get_error_messages(), $answer->get_error_data() ) : ( $answer->get_status() >= 400 ? $answer->get_data() : array() );
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			unset( $data['data']['cart'] ); // The cart has the note next to the totals, which such a client may not show.
		}
		$texts = array();
		array_walk_recursive(
			$data,
			static function ( $text ) use ( &$texts ): void {
				$texts[] = is_string( $text ) ? html_entity_decode( $text, ENT_QUOTES ) : '';
			}
		);
		foreach ( $codes as $code ) {
			if ( str_contains( implode( "\n", $texts ), self::withdrawn_text( $code ) ) ) {
				self::remember( self::WITHDRAWN, $code, false );
			}
		}
		return $response;
	}

	/** @param mixed $request WP_REST_Request. */
	private static function is_order_request( $request ): bool {
		return $request instanceof \WP_REST_Request && 'POST' === $request->get_method() && 1 === preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', $request->get_route() );
	}

	/**
	 * Before WooCommerce checks the cart. An order is refused while the page does not tell about a
	 * coupon that left with its gift, so none is placed at a higher total the shopper has not seen.
	 * WooCommerce may check several times for one order, and each time gets the same result.
	 */
	public static function before_check(): void {
		$cart = self::cart();
		if ( ! $cart ) {
			return;
		}
		$held = array( $cart->get_applied_coupons(), array_keys( $cart->get_cart() ) );
		self::sync( $cart );
		if ( array( $cart->get_applied_coupons(), array_keys( $cart->get_cart() ) ) !== $held ) {
			$cart->calculate_totals();
		}
		if ( self::$ordering ) {
			foreach ( self::untold( self::$page ) as $code ) {
				wc_add_notice( esc_html( self::withdrawn_text( $code ) ), 'error' );
			}
		}
	}

	/**
	 * The classic checkout has checked the cart and the form, and places the order when there is no error.
	 *
	 * Some checkouts do not draw the order review again, so they keep sending their first state. The
	 * message has told the shopper on such a page, so each page is stopped once for a coupon. The state
	 * of a page without a name is not used: it cannot be told from one that never changes.
	 *
	 * @param mixed $data   Posted data.
	 * @param mixed $errors WP_Error.
	 */
	public static function validate_order( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce-process-checkout-nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ) : '';
		$sent  = (bool) wp_verify_nonce( $nonce, 'woocommerce-process_checkout' );
		$page  = $sent && isset( $_POST[ self::SHOWN_FIELD ] ) && is_string( $_POST[ self::SHOWN_FIELD ] )
			? sanitize_text_field( wp_unslash( $_POST[ self::SHOWN_FIELD ] ) )
			: null;
		$name  = $sent && isset( $_POST[ self::PAGE_FIELD ] ) && is_string( $_POST[ self::PAGE_FIELD ] )
			? sanitize_text_field( wp_unslash( $_POST[ self::PAGE_FIELD ] ) )
			: '';
		$name  = 1 === preg_match( '/^[0-9a-f]{16}$/D', $name ) ? $name : '';
		foreach ( self::untold( '' === $name ? null : self::page_state( $page ) ) as $code ) {
			$stopped = (array) ( self::remembered( self::STOPPED )[ $code ] ?? array() );
			if ( '' !== $name && in_array( $name, $stopped, true ) ) {
				continue;
			}
			$errors->add( 'moksafocou_gift', esc_html( self::withdrawn_text( $code ) ) );
			self::remember( self::WITHDRAWN, $code, false );
			if ( '' !== $name ) {
				self::remember( self::STOPPED, $code, array_slice( array_merge( $stopped, array( $name ) ), -self::PAGES_KEPT ) );
			}
			WC()->session->set( 'refresh_totals', true );
		}
	}

	/** Part of the order review, so it changes together with the totals on the page. */
	public static function shown_field(): void {
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::SHOWN_FIELD ), esc_attr( self::shown() ) );
		if ( ! wp_doing_ajax() ) {
			self::page_field(); // For a template without the usual place for it.
		}
	}

	/** Outside the parts of the page that are drawn again, so payment forms are not loaded anew for it. */
	public static function page_field(): void {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( self::PAGE_FIELD ), esc_attr( bin2hex( random_bytes( 8 ) ) ) );
	}

	/** The withdrawn coupons a page tells about when it is drawn from the cart as it is now. */
	public static function shown(): string {
		$marks = array_map( array( self::class, 'mark' ), array_keys( self::remembered( self::WITHDRAWN ) ) );
		return array() === $marks ? '-' : implode( '.', $marks );
	}

	/** @param int|string $code Coupon code; PHP turns numeric array keys into numbers. */
	private static function mark( $code ): string {
		return substr( md5( (string) $code ), 0, 12 );
	}

	/**
	 * What a page sent, or null when it sent nothing usable.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function page_state( $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^(-|[0-9a-f]{12}(\.[0-9a-f]{12})*)$/D', $value ) ? $value : null;
	}

	/**
	 * Withdrawn coupons the shopper does not know about yet: those the page does not tell about or,
	 * when the page did not say, those no answer has named.
	 *
	 * @param string|null $page Page state.
	 * @return array<int,string>
	 */
	private static function untold( ?string $page ): array {
		$out = array();
		foreach ( self::remembered( self::WITHDRAWN ) as $code => $untold ) {
			if ( null === $page ? $untold : ! in_array( self::mark( $code ), explode( '.', $page ), true ) ) {
				$out[] = (string) $code;
			}
		}
		return $out;
	}

	private static function withdrawn_text( string $code ): string {
		/* translators: %s: coupon code. */
		return sprintf( __( 'The gift for coupon "%s" is no longer available, so the coupon has been removed from your cart. Please check the new total before you place your order.', 'moksa-coupons-for-woocommerce' ), $code );
	}

	/** @return array<int|string,mixed> Coupon code => value. */
	private static function remembered( string $name ): array {
		return WC()->session ? (array) WC()->session->get( $name, array() ) : array();
	}

	/**
	 * @param string $name  Session key.
	 * @param string $code  Coupon code.
	 * @param mixed  $value Value to keep, or null to forget the coupon.
	 */
	private static function remember( string $name, string $code, $value ): void {
		$all = self::remembered( $name );
		if ( ! WC()->session || ( $all[ $code ] ?? null ) === $value ) {
			return;
		}
		if ( null === $value ) {
			unset( $all[ $code ] );
		} else {
			$all[ $code ] = $value;
		}
		WC()->session->set( $name, array() === $all ? null : $all );
	}

	/** What the shopper has put in the cart. */
	private static function contents( \WC_Cart $cart ): string {
		$bought = array_filter( $cart->get_cart(), static fn( $item ): bool => empty( $item[ GiftConfig::ITEM_FLAG ] ) );
		return md5( (string) wp_json_encode( array_map( static fn( $item ) => $item['quantity'], $bought ) ) );
	}

	/**
	 * @param string                                                             $code Coupon code.
	 * @param array{enabled:bool,product_id:int,qty:int,mode:string,value:float} $cfg  Gift settings.
	 */
	private static function give( string $code, array $cfg ): bool {
		$product      = wc_get_product( $cfg['product_id'] );
		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : 0;
		$qty          = self::quantity( $product, $cfg );
		$notices      = wc_get_notices();
		$key          = self::cart()->add_to_cart(
			$variation_id ? $product->get_parent_id() : $product->get_id(),
			$qty,
			$variation_id,
			array(),
			array(
				GiftConfig::ITEM_FLAG  => $code,
				GiftConfig::ITEM_QTY   => $qty,
				GiftConfig::ITEM_BASE  => (float) $product->get_price(),
				GiftConfig::ITEM_MODE  => $cfg['mode'],
				GiftConfig::ITEM_VALUE => $cfg['value'],
			)
		);
		if ( ! $key ) {
			wc_set_notices( $notices ); // The shopper is told about the coupon, not about an item they did not add.
		}
		return (bool) $key;
	}

	/* ---------------- out of stock ---------------- */

	/**
	 * A coupon cannot be used while its gift cannot be supplied. Orders are left alone: what was sold
	 * does not change when the gift runs out later.
	 *
	 * @param mixed $valid     Validity so far.
	 * @param mixed $coupon    WC_Coupon.
	 * @param mixed $discounts WC_Discounts, when WooCommerce passes it.
	 * @return mixed
	 * @throws \Exception When the gift is out of stock.
	 */
	public static function is_valid( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $coupon instanceof \WC_Coupon || ! self::cart() || ( $discounts instanceof \WC_Discounts && ! $discounts->get_object() instanceof \WC_Cart ) ) {
			return $valid;
		}
		$cfg = GiftConfig::read( $coupon->get_id() );
		if ( ! GiftConfig::is_active( $cfg ) ) {
			return $valid;
		}
		$code    = $coupon->get_code();
		$refused = ( self::remembered( self::REFUSED )[ $code ] ?? '' ) === self::contents( self::cart() );
		if ( ! $refused && self::available( $cfg, (string) self::find_gift_key( $code ) ) ) {
			return $valid;
		}
		if ( in_array( $code, self::cart()->get_applied_coupons(), true ) ) {
			self::remember( self::WITHDRAWN, $code, true ); // WooCommerce takes it out itself when it is the first to ask.
		}
		if ( AutoApply::is_running() ) {
			self::$not_applied[ $code ] = true;
		}
		throw new \Exception( esc_html__( 'The gift for this coupon is out of stock, so the coupon cannot be used right now.', 'moksa-coupons-for-woocommerce' ) );
	}

	/** Automatic coupons are looked at again after every calculation, except the one that adding them causes. */
	public static function forget_automatic(): void {
		if ( ! AutoApply::is_running() ) {
			self::$not_applied = array();
		}
	}

	/** @return array<string,string> Coupon code => what to tell the shopper about its gift. */
	public static function notes(): array {
		$out = array();
		foreach ( array_keys( self::remembered( self::WITHDRAWN ) ) as $code ) {
			$out[ $code ] = self::withdrawn_text( (string) $code );
		}
		foreach ( array_keys( self::$not_applied ) as $code ) {
			/* translators: %s: coupon code. */
			$out[ $code ] = sprintf( __( 'The gift for the offer "%s" is out of stock, so the offer was not applied.', 'moksa-coupons-for-woocommerce' ), $code );
		}
		return $out;
	}

	/**
	 * @param array{enabled:bool,product_id:int,qty:int,mode:string,value:float} $cfg      Gift settings.
	 * @param string                                                             $own_line Cart item key of this coupon's gift, or ''.
	 */
	private static function available( array $cfg, string $own_line ): bool {
		$product = wc_get_product( $cfg['product_id'] );
		return $product instanceof \WC_Product && CartStock::can_supply( $product, self::quantity( $product, $cfg ), $own_line );
	}

	/**
	 * @param \WC_Product                                                        $product The gift.
	 * @param array{enabled:bool,product_id:int,qty:int,mode:string,value:float} $cfg     Gift settings.
	 */
	private static function quantity( \WC_Product $product, array $cfg ): int {
		return $product->is_sold_individually() ? 1 : $cfg['qty'];
	}

	/** @return array<int,string> Cart item keys of the gifts. */
	public static function gift_keys(): array {
		return self::cart() ? array_keys( array_filter( self::cart()->get_cart(), array( self::class, 'is_gift_item' ) ) ) : array();
	}

	/**
	 * Marks the gift on the order, so offers that count items leave it out there too.
	 *
	 * @param mixed $item   WC_Order_Item_Product.
	 * @param mixed $key    Cart item key.
	 * @param mixed $values Cart item.
	 */
	public static function mark_order_line( $item, $key, $values ): void {
		if ( $item instanceof \WC_Order_Item_Product && ! empty( $values[ GiftConfig::ITEM_FLAG ] ) ) {
			$item->update_meta_data( GiftConfig::ORDER_META, (string) $values[ GiftConfig::ITEM_FLAG ] );
		}
	}

	/* ---------------- pricing ---------------- */

	/**
	 * @param mixed $cart WC_Cart.
	 */
	public static function price_gifts( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$applied = $cart->get_applied_coupons();
		foreach ( $cart->get_cart() as $item ) {
			$code = (string) ( $item[ GiftConfig::ITEM_FLAG ] ?? '' );
			if ( '' === $code || ! in_array( $code, $applied, true ) ) {
				continue;
			}
			if ( ! isset( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
				continue;
			}
			$base  = (float) ( $item[ GiftConfig::ITEM_BASE ] ?? $item['data']->get_price() );
			$mode  = (string) ( $item[ GiftConfig::ITEM_MODE ] ?? 'free' );
			$value = (float) ( $item[ GiftConfig::ITEM_VALUE ] ?? 0 );
			$item['data']->set_price( GiftConfig::gift_price( $base, $mode, $value ) );
		}
	}

	/* ---------------- lock quantity / remove ---------------- */

	/**
	 * @param mixed $html
	 * @param mixed $cart_item_key
	 * @param mixed $cart_item
	 * @return mixed
	 */
	public static function lock_qty( $html, $cart_item_key, $cart_item = array() ) {
		if ( self::is_gift_item( $cart_item ) ) {
			return esc_html( (string) (int) ( $cart_item[ GiftConfig::ITEM_QTY ] ?? 1 ) );
		}
		return $html;
	}

	/**
	 * @param mixed $valid
	 * @param mixed $cart_item_key
	 * @param mixed $values
	 * @param mixed $quantity
	 * @return mixed
	 */
	public static function prevent_qty_change( $valid, $cart_item_key, $values, $quantity ) {
		if ( self::is_gift_item( $values ) && (int) $quantity !== (int) ( $values[ GiftConfig::ITEM_QTY ] ?? 1 ) ) {
			wc_add_notice( __( 'The gift quantity cannot be changed.', 'moksa-coupons-for-woocommerce' ), 'error' );
			return false;
		}
		return $valid;
	}

	/**
	 * @param mixed $value
	 * @param mixed $product
	 * @param mixed $cart_item
	 * @return mixed
	 */
	public static function lock_store_qty( $value, $product, $cart_item ) {
		if ( self::is_gift_item( $cart_item ) ) {
			return (int) ( $cart_item[ GiftConfig::ITEM_QTY ] ?? 1 );
		}
		return $value;
	}

	/**
	 * @param mixed $link
	 * @param mixed $cart_item_key
	 * @return mixed
	 */
	public static function hide_remove( $link, $cart_item_key ) {
		$cart = self::cart();
		$item = $cart ? $cart->get_cart_item( (string) $cart_item_key ) : null;
		return self::is_gift_item( $item ) ? '' : $link;
	}

	/* ---------------- helpers ---------------- */

	/**
	 * @param mixed $item
	 */
	private static function is_gift_item( $item ): bool {
		if ( ! is_array( $item ) || empty( $item[ GiftConfig::ITEM_FLAG ] ) ) {
			return false;
		}
		$applied = self::cart() ? self::cart()->get_applied_coupons() : array();
		return in_array( $item[ GiftConfig::ITEM_FLAG ], $applied, true );
	}

	private static function find_gift_key( string $code ): ?string {
		if ( ! self::cart() ) {
			return null;
		}
		foreach ( self::cart()->get_cart() as $key => $item ) {
			if ( ( $item[ GiftConfig::ITEM_FLAG ] ?? '' ) === $code ) {
				return (string) $key;
			}
		}
		return null;
	}

	private static function cart(): ?\WC_Cart {
		return ( function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) ? WC()->cart : null;
	}

	private static function suppress_recalc( bool $on ): void {
		$cart = self::cart();
		if ( ! $cart ) {
			return;
		}
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed' ) as $hook ) {
			if ( $on ) {
				remove_action( $hook, array( $cart, 'calculate_totals' ), 20 );
			} else {
				add_action( $hook, array( $cart, 'calculate_totals' ), 20, 0 );
			}
		}
	}
}
