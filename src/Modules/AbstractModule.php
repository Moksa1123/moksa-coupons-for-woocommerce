<?php

declare( strict_types=1 );

namespace Moksafocou\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point for every feature module. A module must declare its slug,
 * label and category, and wire its hooks in boot().
 */
abstract class AbstractModule {

	abstract public function slug(): string;

	abstract public function label(): string;

	abstract public function category(): string;

	abstract public function boot(): void;

	/**
	 * Runs $setup on the coupon edit screen only, both when it is shown and when it is saved
	 * (post.php / post-new.php for shop_coupon). Field classes are then not read on other admin pages.
	 */
	protected static function on_coupon_edit( callable $setup ): void {
		if ( ! is_admin() ) {
			return;
		}
		$run = static function () use ( $setup ): void {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'shop_coupon' === $screen->post_type ) {
				$setup();
			}
		};
		add_action( 'load-post.php', $run );
		add_action( 'load-post-new.php', $run );
	}

	public function name(): string {
		return ucfirst( str_replace( '_', ' ', $this->slug() ) );
	}

	public function tagline(): string {
		return '';
	}

	/**
	 * Module keys this one needs to be fully useful. Enabling a module whose requirement is off
	 * isn't an error (it just does less), so this drives a soft advisory rather than a hard block.
	 *
	 * @return array<int,string>
	 */
	public function requires(): array {
		return array();
	}
}
