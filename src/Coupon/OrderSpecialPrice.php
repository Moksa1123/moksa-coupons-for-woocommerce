<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

use Moksafocou\Modules\FreeGift\GiftConfig;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps Buy X Get Y, Nth-item and Mix & Match offers on an order when WooCommerce calculates its
 * coupons again, with the same calculation the cart uses.
 *
 * In a cart these coupons lower item prices and other coupons then discount the lowered price. An
 * order starts again from each line's subtotal, so here:
 * - other coupons are given the lowered price (lower());
 * - the saving is taken off the line totals before the order is added up (apply()).
 * The order ends up as checkout writes it: a WooCommerce discount of 0 on the coupon line, with the
 * saving in the coupon line's own meta.
 *
 * Only a recalculation of the coupons does this: adding or removing one, or writing them over REST.
 */
final class OrderSpecialPrice {

	/** Coupon-line meta: the offer's type and settings, used once the coupon itself is deleted. */
	public const CONFIG_META = '_moksafocou_offer_config';

	/** @var array<string,array{class:class-string,order_meta:string,line_meta:string}> Coupon type => its module. */
	private static array $types = array();

	/** @var \WeakMap<\WC_Discounts,array<int|string,array{name:string,quantity:int,total:float,full:float,left:float}>>|null */
	private static ?\WeakMap $plans = null;

	/** @var \WeakMap<\WC_Abstract_Order,array<int|string,float>>|null Orders whose coupons are being calculated again => full price of the lines put right first. */
	private static ?\WeakMap $pending = null;

	/** @var array<int,bool> Ids of orders whose stored offer line was deleted during this request. */
	private static array $deleted = array();

	/**
	 * @param string $type       Coupon type.
	 * @param string $module     Class with config() and plan().
	 * @param string $order_meta Order meta for the savings by line.
	 * @param string $line_meta  Coupon-line meta for the total saving.
	 */
	public static function register( string $type, string $module, string $order_meta, string $line_meta ): void {
		self::$types[ $type ] = array(
			'class'      => $module,
			'order_meta' => $order_meta,
			'line_meta'  => $line_meta,
		);
		if ( null !== self::$plans ) {
			return;
		}
		self::$plans   = new \WeakMap();
		self::$pending = new \WeakMap();
		// Ahead of OrderPercent, which works from the prices left after the offer.
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( self::class, 'lower' ), 50, 3 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( self::class, 'recalculating' ), 20, 4 );
		add_action( 'woocommerce_order_before_calculate_totals', array( self::class, 'apply' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_coupon_item', array( self::class, 'record_checkout' ), 10, 3 );
		add_action( 'woocommerce_before_delete_order_item', array( self::class, 'deleting' ) );
		if ( is_admin() ) {
			add_action( 'woocommerce_admin_order_totals_after_total', array( \Moksafocou\Admin\OrderCouponNotice::class, 'render' ) );
		}
	}

	/** Whether an enabled module owns this coupon type. */
	public static function owns( string $type ): bool {
		return isset( self::$types[ $type ] );
	}

	/**
	 * The code of another special-price coupon already on the order, or ''.
	 */
	public static function other_on( \WC_Abstract_Order $order, \WC_Coupon $coupon ): string {
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$code = $item instanceof \WC_Order_Item_Coupon ? (string) $item->get_code() : '';
			if ( '' !== $code && ! wc_is_same_coupon( $code, $coupon->get_code() ) && null !== self::offer_of( $item ) ) {
				return $code;
			}
		}
		return '';
	}

	/**
	 * Gives a coupon the item prices left after the offer. The items are copies WC_Discounts made for
	 * this one coupon.
	 *
	 * @param mixed $items     Items the coupon is about to be applied to.
	 * @param mixed $coupon    WC_Coupon.
	 * @param mixed $discounts WC_Discounts.
	 * @return mixed
	 */
	public static function lower( $items, $coupon, $discounts ) {
		$order = $discounts instanceof \WC_Discounts ? $discounts->get_object() : null;
		if ( ! is_array( $items ) || ! $order instanceof \WC_Abstract_Order ) {
			return $items;
		}
		if ( ! isset( self::$plans[ $discounts ] ) ) {
			$offer = self::find( $order );

			self::$plans[ $discounts ] = null === $offer ? array() : self::savings( $order, $offer );
		}
		$savings = self::$plans[ $discounts ];
		$settled = self::$pending[ $order ] ?? array();
		foreach ( $items as $index => $item ) {
			$price = $savings[ $item->key ]['left'] ?? $settled[ $item->key ] ?? null;
			if ( null === $price ) {
				continue;
			}
			$item->price = wc_add_number_precision( $price );
			if ( $item->price <= 0 ) {
				unset( $items[ $index ] );
			}
		}
		return $items;
	}

	/**
	 * Notes that this order's coupons are being calculated again, and keeps the record on the line.
	 *
	 * @param mixed $coupon Coupon about to be applied again.
	 * @param mixed $code   Its code.
	 * @param mixed $item   WC_Order_Item_Coupon.
	 * @param mixed $order  The order.
	 * @return mixed
	 */
	public static function recalculating( $coupon, $code, $item, $order ) {
		if ( $order instanceof \WC_Abstract_Order && ! isset( self::$pending[ $order ] ) ) {
			self::$pending[ $order ] = self::settle( $order, true );
		}
		if ( $coupon instanceof \WC_Coupon && $item instanceof \WC_Order_Item_Coupon && wc_get_coupon_id_by_code( (string) $code ) ) {
			self::record( $item, $coupon );
		}
		return $coupon;
	}

	/**
	 * Takes the offer's saving off the line totals, after the other coupons and before the sums.
	 * WooCommerce does not announce a recalculation when the last coupon was removed, so that is
	 * recognised here.
	 *
	 * @param mixed $and_taxes Unused.
	 * @param mixed $order     The order.
	 */
	public static function apply( $and_taxes, $order ): void {
		if ( ! $order instanceof \WC_Abstract_Order ) {
			return;
		}
		if ( ! isset( self::$pending[ $order ] ) ) {
			$on_order = self::has_saving( $order->get_items( 'coupon' ) );
			$removed  = ! $on_order && self::has_record( $order ) && self::was_removed( $order );
			if ( $on_order || $removed ) {
				self::settle( $order, $removed );
			}
			if ( ! $removed ) {
				return;
			}
		}
		unset( self::$pending[ $order ] );

		$offer   = self::find( $order );
		$savings = null === $offer ? array() : self::savings( $order, $offer );
		foreach ( self::lines( $order ) as $key => $line ) {
			if ( isset( $savings[ $key ] ) ) {
				self::take_off( $order, $line, $savings[ $key ]['full'], $savings[ $key ]['left'] );
			}
		}

		foreach ( self::$types as $type => $module ) {
			if ( null !== $offer && $type === $offer['type'] && array() !== $savings ) {
				$order->update_meta_data( $module['order_meta'], array_values( array_map( static fn( array $row ): array => array_slice( $row, 0, 3 ), $savings ) ) );
			} elseif ( $order->meta_exists( $module['order_meta'] ) ) {
				$order->delete_meta_data( $module['order_meta'] );
			}
		}
		if ( null !== $offer ) {
			$offer['item']->update_meta_data( self::$types[ $offer['type'] ]['line_meta'], wc_format_decimal( (string) array_sum( array_column( $savings, 'total' ) ) ) );
		}
	}

	/**
	 * Puts right the subtotals checkout may have written with tax in them.
	 *
	 * @return array<int|string,float> Full price of the lines put right.
	 */
	private static function settle( \WC_Abstract_Order $order, bool $totals ): array {
		$out = array();
		foreach ( self::$types as $module ) {
			$out += OrderFullPrice::settle( $order, $module['order_meta'], self::lines( $order ), $totals );
		}
		return $out;
	}

	/**
	 * Notes an offer's coupon line just before its row is deleted.
	 *
	 * @param mixed $item_id Order item id.
	 */
	public static function deleting( $item_id ): void {
		$item = \WC_Order_Factory::get_order_item( (int) $item_id );
		if ( $item instanceof \WC_Order_Item_Coupon && self::has_saving( array( $item ) ) ) {
			self::$deleted[ (int) $item->get_order_id() ] = true;
		}
	}

	/**
	 * Whether the offer was taken off the order in this request. Depending on its version WooCommerce
	 * deletes the stored line before it recalculates, or after.
	 */
	private static function was_removed( \WC_Abstract_Order $order ): bool {
		return isset( self::$deleted[ $order->get_id() ] )
			|| self::has_saving( (array) $order->get_data_store()->read_items( $order, 'coupon' ) );
	}

	private static function has_record( \WC_Abstract_Order $order ): bool {
		foreach ( self::$types as $module ) {
			if ( $order->meta_exists( $module['order_meta'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether one of the coupon lines has a saving of an offer on it.
	 *
	 * @param array<int|string,mixed> $items Coupon lines.
	 */
	private static function has_saving( array $items ): bool {
		foreach ( $items as $item ) {
			foreach ( self::$types as $module ) {
				if ( $item instanceof \WC_Order_Item_Coupon && $item->meta_exists( $module['line_meta'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Whether a product on the order no longer exists. */
	public static function misses_product( \WC_Abstract_Order $order ): bool {
		foreach ( self::lines( $order ) as $line ) {
			if ( ! $line->get_product() instanceof \WC_Product ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $item   WC_Order_Item_Coupon.
	 * @param mixed $code   Coupon code.
	 * @param mixed $coupon WC_Coupon.
	 */
	public static function record_checkout( $item, $code, $coupon ): void {
		if ( $item instanceof \WC_Order_Item_Coupon && $coupon instanceof \WC_Coupon ) {
			self::record( $item, $coupon );
		}
	}

	private static function record( \WC_Order_Item_Coupon $item, \WC_Coupon $coupon ): void {
		$type = $coupon->get_discount_type();
		if ( self::owns( $type ) ) {
			$item->update_meta_data(
				self::CONFIG_META,
				array(
					'type'   => $type,
					'config' => self::$types[ $type ]['class']::config( $coupon->get_id() ),
				)
			);
		} elseif ( $item->meta_exists( self::CONFIG_META ) ) {
			$item->delete_meta_data( self::CONFIG_META );
		}
	}

	/**
	 * The offer on the order: the first special-price coupon line, as in a cart.
	 *
	 * @return array{type:string,config:array<string,mixed>,item:\WC_Order_Item_Coupon}|null
	 */
	private static function find( \WC_Abstract_Order $order ): ?array {
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$offer = $item instanceof \WC_Order_Item_Coupon ? self::offer_of( $item ) : null;
			if ( null !== $offer ) {
				return $offer + array( 'item' => $item );
			}
		}
		return null;
	}

	/**
	 * The coupon's current settings, or the ones on record when it no longer exists.
	 *
	 * @return array{type:string,config:array<string,mixed>}|null
	 */
	private static function offer_of( \WC_Order_Item_Coupon $item ): ?array {
		$id = wc_get_coupon_id_by_code( (string) $item->get_code() );
		if ( $id ) {
			$type = ( new \WC_Coupon( $id ) )->get_discount_type();
			return self::owns( $type ) ? array(
				'type'   => $type,
				'config' => self::$types[ $type ]['class']::config( $id ),
			) : null;
		}
		$record = $item->get_meta( self::CONFIG_META, true );
		return is_array( $record ) && is_array( $record['config'] ?? null ) && self::owns( (string) ( $record['type'] ?? '' ) ) ? $record : null;
	}

	/**
	 * What the offer takes off each line, in the prices the shop enters (with or without tax): the
	 * saving, the line's full price and what is left of it. Not rounded: WooCommerce rounds each line
	 * when it adds them up, for a cart and an order alike.
	 *
	 * The offer cannot be worked out again without all its products. When one no longer exists, the
	 * savings on record stand.
	 *
	 * @param \WC_Abstract_Order                             $order Order.
	 * @param array{type:string,config:array<string,mixed>,item:\WC_Order_Item_Coupon} $offer Offer on the order.
	 * @return array<int|string,array{name:string,quantity:int,total:float,full:float,left:float}>
	 */
	private static function savings( \WC_Abstract_Order $order, array $offer ): array {
		$units  = array();
		$prices = array();
		$lines  = self::lines( $order );
		foreach ( $lines as $key => $line ) {
			$product = $line->get_product();
			$qty     = (int) $line->get_quantity();
			if ( $qty <= 0 || self::is_gift( $line, $product ) ) {
				continue;
			}
			$price          = self::unit_price( self::entered_subtotal( $order, $line ), $qty );
			$prices[ $key ] = $price * $qty;
			if ( $product instanceof \WC_Product ) {
				$units[] = array(
					'key'     => (string) $key,
					'qty'     => $qty,
					'price'   => $price,
					'product' => $product,
				);
			}
		}
		$module = self::$types[ $offer['type'] ];
		if ( $offer['item']->meta_exists( $module['line_meta'] ) && self::misses_product( $order ) ) {
			$kept = array();
			foreach ( OrderFullPrice::match( OrderFullPrice::record( $order, $module['order_meta'] ), array_intersect_key( $lines, $prices ) ) as $key => $row ) {
				$total        = min( (float) $row['total'], $prices[ $key ] );
				$kept[ $key ] = array(
					'name'     => (string) $row['name'],
					'quantity' => (int) $row['quantity'],
					'total'    => $total,
					'full'     => $prices[ $key ],
					'left'     => $prices[ $key ] - $total,
				);
			}
			return $kept;
		}
		$plan = $module['class']::plan( $offer['config'], $units );
		$out  = array();
		foreach ( $plan['rewards'] as $key => $reward ) {
			$total = (float) $reward['unit_discount'] * (int) $reward['disc_qty'];
			if ( $total > 0.0 ) {
				$out[ $key ] = array(
					'name'     => $lines[ $key ]->get_name(),
					'quantity' => (int) $reward['disc_qty'],
					'total'    => $total,
					'full'     => $prices[ $key ],
					'left'     => max( 0.0, $prices[ $key ] - $total ),
				);
			}
		}
		return $out;
	}

	/**
	 * Whether a line is a coupon's gift, which was not bought. Orders from before gifts were marked
	 * show one by its price: nothing, for a product that is not free itself.
	 *
	 * @param \WC_Order_Item_Product $line    Order line.
	 * @param mixed                  $product Its product, or false when it no longer exists.
	 */
	private static function is_gift( \WC_Order_Item_Product $line, $product ): bool {
		if ( $line->meta_exists( GiftConfig::ORDER_META ) ) {
			return true;
		}
		return (float) $line->get_subtotal() <= 0.0 && ( ! $product instanceof \WC_Product || (float) $product->get_price() > 0.0 );
	}

	/** @return array<int|string,\WC_Order_Item_Product> Keyed as WC_Discounts keys them. */
	private static function lines( \WC_Abstract_Order $order ): array {
		$out = array();
		foreach ( $order->get_items() as $stored_key => $line ) {
			if ( $line instanceof \WC_Order_Item_Product ) {
				$out[ $line->get_id() ? $line->get_id() : $stored_key ] = $line;
			}
		}
		return $out;
	}

	/** A line's subtotal as the shop enters prices. With tax, the stored tax is rounded, so the sum is too. */
	private static function entered_subtotal( \WC_Abstract_Order $order, \WC_Order_Item_Product $line ): float {
		return $order->get_prices_include_tax()
			? round( (float) $line->get_subtotal() + (float) $line->get_subtotal_tax(), wc_get_price_decimals() )
			: (float) $line->get_subtotal();
	}

	/**
	 * The price of one item. The tax stored on an order line is rounded, so
	 * the subtotal can be a fraction off a multiple of the price.
	 */
	public static function unit_price( float $subtotal, int $qty, ?int $decimals = null ): float {
		$decimals = $decimals ?? wc_get_price_decimals();
		$rounded  = round( $subtotal / $qty, $decimals );
		return abs( $rounded * $qty - $subtotal ) <= 0.5 / 10 ** $decimals + 0.000001 ? $rounded : $subtotal / $qty;
	}

	/**
	 * Sets a line's total to what the offer leaves, less what the other coupons took.
	 *
	 * Order lines are stored without tax, so the subtotal is written again from the full price.
	 */
	private static function take_off( \WC_Abstract_Order $order, \WC_Order_Item_Product $line, float $full, float $left ): void {
		$others = (float) $line->get_subtotal() - (float) $line->get_total();
		if ( OrderFullPrice::holds_tax( $order, $line ) ) {
			$rates = OrderFullPrice::rates( $order, $line );
			$line->set_subtotal( (string) ( $full - array_sum( \WC_Tax::calc_tax( $full, $rates, true ) ) ) );
			$left -= array_sum( \WC_Tax::calc_tax( $left, $rates, true ) );
		}
		$line->set_total( (string) max( 0.0, $left - $others ) );
	}
}
