<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

defined( 'ABSPATH' ) || exit;

/** Loads the script that shows CartNotes in the block cart and checkout, and only there. */
final class CartNotesBlocks implements IntegrationInterface {

	public const NAME = 'moksafocou-notes';

	private const HANDLE = 'moksafocou-cart-notes';

	public function get_name(): string {
		return self::NAME;
	}

	public function initialize(): void {
		wp_register_script(
			self::HANDLE,
			\MOKSAFOCOU_PLUGIN_URL . 'src/Coupon/assets/js/cart-notes.js',
			array( 'wc-blocks-checkout', 'wp-data', 'wp-element', 'wp-plugins' ),
			\MOKSAFOCOU_VERSION,
			true
		);
		wp_register_style( self::HANDLE, false, array(), \MOKSAFOCOU_VERSION );
		wp_add_inline_style( self::HANDLE, '.moksafocou-cart-note{padding:12px 0;font-size:.875em;line-height:1.5;color:#7a5200}.wc-block-checkout .wc-block-components-totals-wrapper .moksafocou-cart-note{padding:12px 16px}' );
		wp_enqueue_style( self::HANDLE );
	}

	/** @return array<int,string> */
	public function get_script_handles(): array {
		return array( self::HANDLE );
	}

	/** @return array<int,string> */
	public function get_editor_script_handles(): array {
		return array();
	}

	/** @return array<string,mixed> */
	public function get_script_data(): array {
		return array();
	}
}
