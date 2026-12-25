<?php

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Admin\OrderCouponPreview;
use PHPUnit\Framework\TestCase;

/**
 * Pure tests for the order-preview coupon saving resolver. The filter callback + HTML
 * render touch WC_Order and are verified live, not here.
 */
final class OrderCouponPreviewTest extends TestCase {

	public function test_sum_saving_adds_numeric_ignores_rest(): void {
		$this->assertSame( 50.0, OrderCouponPreview::sum_saving( array( '50' ) ) );
		$this->assertSame( 80.0, OrderCouponPreview::sum_saving( array( '50', 30, '0' ) ) );
		$this->assertSame( 0.0, OrderCouponPreview::sum_saving( array() ) );
		$this->assertSame( 25.5, OrderCouponPreview::sum_saving( array( '25.5', '', null, 'x' ) ) );
	}
}
