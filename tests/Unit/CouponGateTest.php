<?php
/**
 * Which user a gated coupon is checked for.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Coupon\CouponGate;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CouponGateTest extends TestCase {

	private static function customer_id( $discounts ): int {
		$method = new ReflectionMethod( CouponGate::class, 'customer_id' );
		$method->setAccessible( true );
		return (int) $method->invoke( null, $discounts );
	}

	private static function discounts( object $target ): object {
		return new class( $target ) {
			private object $target;
			public function __construct( object $target ) {
				$this->target = $target;
			}
			public function get_object(): object {
				return $this->target;
			}
		};
	}

	public function test_order_uses_its_customer(): void {
		$order = new class() {
			public function get_customer_id(): int {
				return 42;
			}
			public function get_order_number(): string {
				return '1';
			}
		};
		$this->assertSame( 42, self::customer_id( self::discounts( $order ) ) );
	}

	public function test_guest_order_is_a_guest(): void {
		$order = new class() {
			public function get_customer_id(): int {
				return 0;
			}
			public function get_order_number(): string {
				return '2';
			}
		};
		$this->assertSame( 0, self::customer_id( self::discounts( $order ) ) );
	}

	public function test_cart_and_no_argument_use_the_current_user(): void {
		$current = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$this->assertSame( $current, self::customer_id( self::discounts( new \stdClass() ) ) );
		$this->assertSame( $current, self::customer_id( null ) );
	}
}
