<?php
/**
 * Which coupons count as already held by the order being written.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Coupon\OrderCoupons;
use PHPUnit\Framework\TestCase;

final class OrderCouponsTest extends TestCase {

	private static function coupon( string $code ): \WC_Coupon {
		return new class( $code ) extends \WC_Coupon {
			private string $code;
			public function __construct( string $code ) {
				$this->code = $code;
			}
			public function get_code(): string {
				return $this->code;
			}
		};
	}

	/** @param array<int,string> $stored Codes the data store returns. */
	private static function discounts_for_order( int $id, array $stored ): object {
		$order = new class( $id, $stored ) {
			private int $id;
			private array $stored;
			public function __construct( int $id, array $stored ) {
				$this->id     = $id;
				$this->stored = $stored;
			}
			public function get_id(): int {
				return $this->id;
			}
			public function get_order_number(): string {
				return (string) $this->id;
			}
			public function get_data_store(): object {
				return new class( $this->stored ) {
					private array $stored;
					public function __construct( array $stored ) {
						$this->stored = $stored;
					}
					public function read_items( $order, string $type ): array {
						return array_map(
							static function ( string $code ): object {
								return new class( $code ) {
									private string $code;
									public function __construct( string $code ) {
										$this->code = $code;
									}
									public function get_code(): string {
										return $this->code;
									}
								};
							},
							$this->stored
						);
					}
				};
			}
		};
		return new class( $order ) {
			private object $order;
			public function __construct( object $order ) {
				$this->order = $order;
			}
			public function get_object(): object {
				return $this->order;
			}
		};
	}

	public function test_a_stored_coupon_is_already_applied_whatever_its_case(): void {
		$this->assertTrue( OrderCoupons::already_applied( self::discounts_for_order( 5, array( 'VIP10' ) ), self::coupon( 'vip10' ) ) );
	}

	public function test_a_coupon_the_order_does_not_hold_is_checked(): void {
		$this->assertFalse( OrderCoupons::already_applied( self::discounts_for_order( 5, array( 'vip10' ) ), self::coupon( 'other' ) ) );
	}

	public function test_a_new_order_has_no_applied_coupons(): void {
		$this->assertFalse( OrderCoupons::already_applied( self::discounts_for_order( 0, array( 'vip10' ) ), self::coupon( 'vip10' ) ) );
	}

	public function test_a_cart_is_always_checked(): void {
		$cart = new class() {
			public function get_object(): object {
				return new \stdClass();
			}
		};
		$this->assertFalse( OrderCoupons::already_applied( $cart, self::coupon( 'vip10' ) ) );
		$this->assertFalse( OrderCoupons::already_applied( null, self::coupon( 'vip10' ) ) );
	}
}
