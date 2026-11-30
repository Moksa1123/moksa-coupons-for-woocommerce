<?php
/**
 * ?coupon= apply: a code that is not applied leaves no notice and starts no session; a code that
 * is applied starts the session so the cart keeps it. Links to the pretty endpoint keep the
 * WooCommerce notices.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Modules\UrlCoupons\UrlHandler;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/WcCartStubs.php';

final class UrlQuietApplyTest extends TestCase {

	private function apply( string $code, bool $quiet ): array {
		$m = new \ReflectionMethod( UrlHandler::class, 'apply_to_cart' );
		return $m->invoke( null, $code, $quiet );
	}

	public function test_rejected_code_leaves_no_trace_when_quiet(): void {
		wc_stub_reset( array( 'good' ) );
		$GLOBALS['__wc']['notices'] = array( 'notice' => array( array( 'notice' => 'Earlier notice' ) ) );

		$this->assertFalse( $this->apply( 'BAD', true )['applied'] );
		$this->assertFalse( $GLOBALS['__wc']['cookie_started'], 'no session cookie for a code that was not applied' );
		$this->assertSame( array( 'notice' => array( array( 'notice' => 'Earlier notice' ) ) ), $GLOBALS['__wc']['notices'], 'only the notices of this apply are taken back' );
	}

	public function test_applied_code_starts_the_session_when_quiet(): void {
		wc_stub_reset( array( 'good' ) );
		$this->assertTrue( $this->apply( 'GOOD', true )['applied'] );
		$this->assertTrue( $GLOBALS['__wc']['cookie_started'] );
		$this->assertSame( array( 'good' ), $GLOBALS['__wc']['cart_codes'] );
	}

	public function test_pretty_link_keeps_woocommerce_notices(): void {
		wc_stub_reset( array( 'good' ) );
		$this->assertFalse( $this->apply( 'bad', false )['applied'] );
		$this->assertTrue( $GLOBALS['__wc']['cookie_started'] );
		$this->assertNotEmpty( $GLOBALS['__wc']['notices']['error'] ?? array() );
	}
}
