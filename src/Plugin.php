<?php

declare( strict_types=1 );

namespace Moksafocou;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin bootstrap (singleton). Wires the settings tab and the module registry
 * once WooCommerce is ready, after a hard requirements check.
 */
final class Plugin {

	private static ?self $instance = null;

	private ModuleRegistry $modules;

	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->modules = new ModuleRegistry();
	}

	public function __clone() {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function __wakeup(): void {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function modules(): ModuleRegistry {
		return $this->modules;
	}

	public static function version(): string {
		return MOKSAFOCOU_VERSION;
	}

	public static function path( string $relative = '' ): string {
		return MOKSAFOCOU_PLUGIN_DIR . ltrim( $relative, '/' );
	}

	public static function url( string $relative = '' ): string {
		return MOKSAFOCOU_PLUGIN_URL . ltrim( $relative, '/' );
	}

	public static function file(): string {
		return MOKSAFOCOU_PLUGIN_FILE;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// 自帶的繁中翻譯（官方語言包優先）。放在需求檢查之前：需求不符的提示也要翻好。
		Support\BundledTranslations::init();

		if ( ! Compatibility\Requirements::met() ) {
			Compatibility\Requirements::register_admin_notice();
			return;
		}

		// The stored version is already in memory (autoloaded); the upgrade code loads only when it differs.
		if ( MOKSAFOCOU_VERSION !== (string) get_option( 'moksafocou_db_version', '' ) ) {
			Support\Upgrade::maybe_run();
		}

		add_action( 'woocommerce_init', [ $this, 'on_woocommerce_init' ] );
		add_filter( 'plugin_action_links_' . MOKSAFOCOU_PLUGIN_BASENAME, [ $this, 'plugin_action_links' ] );
	}

	/**
	 * @param array<int,string> $links
	 * @return array<int,string>
	 */
	public function plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( Settings\SettingsScreen::url() ),
			esc_html__( 'Settings', 'moksa-coupons-for-woocommerce' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Always-on wiring. Hooks name their class and method as strings, so a class file is read only
	 * when its hook actually fires: pages that never reach coupon code do not load it.
	 */
	public function on_woocommerce_init(): void {
		// Our own settings screen (always-on). Register the save handler unconditionally,
		// and — when the independent AdminMenu is off — a fallback menu under WooCommerce
		// so the toggles stay reachable (you need them to turn the independent menu on).
		// moksa-kit joins on our settings pages and for REST only.
		add_action( 'admin_post_moksafocou_save_settings', array( Settings\SettingsScreen::class, 'handle' ) );
		add_action( 'current_screen', array( Settings\SettingsScreen::class, 'on_screen' ) );
		add_action( 'rest_api_init', array( Settings\SettingsScreen::class, 'register_kit' ), 0 );
		if ( ! $this->modules->is_enabled( 'adminmenu' ) ) {
			add_action( 'admin_menu', array( Settings\SettingsScreen::class, 'register_fallback' ) );
		}
		add_action( 'load-plugins.php', array( Admin\DeactivationNotice::class, 'on_plugins_screen' ) );
		add_action( 'wp_ajax_moksafocou_affected_coupons', array( Admin\DeactivationNotice::class, 'answer' ) );
		Modules\CouponCore\Module::boot();

		// URL-coupon rewrite lifecycle is always-on (must run even when the module is
		// off, so toggling it off can remove the now-stale /coupon/ rewrite rule).
		$lifecycle = Modules\UrlCoupons\Lifecycle::class;
		foreach ( array( 'moksafocou_url_enabled', 'moksafocou_url_endpoint' ) as $option ) {
			add_action( 'add_option_' . $option, array( $lifecycle, 'schedule_flush' ) );
			add_action( 'update_option_' . $option, array( $lifecycle, 'schedule_flush' ) );
		}
		// Endpoint slug is a plain WC text field → force sanitize_title on save.
		add_filter( 'woocommerce_admin_settings_sanitize_option_moksafocou_url_endpoint', array( $lifecycle, 'sanitize_endpoint' ), 10, 3 );
		// Flush late on init (after WC re-registers the CPT at init:5), only when one is due.
		add_action(
			'init',
			static function () use ( $lifecycle ): void {
				$due = (bool) get_transient( 'moksafocou_url_flush' )
					|| ( 'yes' === get_option( 'moksafocou_url_enabled', 'no' ) && MOKSAFOCOU_VERSION !== (string) get_option( 'moksafocou_url_rewrite_version', '' ) );
				if ( $due ) {
					$lifecycle::maybe_flush();
				}
			},
			99
		);

		// Always-on: type + sanitize + auth for the coupon meta WooCommerce already
		// round-trips through REST `meta_data`. Pure hardening, opens no new surface.
		Coupon\Meta\RestMeta::register();
		// Always-on: a clean grouped `moksafocou` field on the coupon REST resource so
		// external callers read/write our settings without digging through meta_data.
		add_action( 'rest_api_init', array( Coupon\Meta\CouponSettings::class, 'register_rest_field' ) );
		// Always-on: record a private order note for special-effect coupons (BOGO /
		// shipping override / free gift) whose saving WooCommerce itself does not show.
		add_action( 'woocommerce_checkout_order_processed', array( Coupon\OrderCouponNote::class, 'on_classic' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( Coupon\OrderCouponNote::class, 'on_block' ), 20, 1 );
		// Always-on integration points for sibling Moksa plugins (points / membership /
		// group-buy commission). moksafocou only announces / gates — it stores no value,
		// computes no commission, defines no tier. See platform-plan/README.md §3.5.
		add_action( 'woocommerce_order_status_completed', array( Coupon\CouponRedeemed::class, 'fire' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( Coupon\CouponRedeemed::class, 'fire' ), 20, 1 );
		Coupon\OrderCoupons::boot();
		add_filter( 'woocommerce_coupon_is_valid', array( Coupon\CouponGate::class, 'gate' ), 9, 3 );
		add_filter( 'woocommerce_coupon_error', array( Coupon\CouponGate::class, 'block_error' ), 9, 3 );
		// Always-on (admin): show applied coupons in the order-list quick-preview, which
		// WooCommerce core omits.
		if ( is_admin() ) {
			add_filter( 'woocommerce_admin_order_preview_get_order_details', array( Admin\OrderCouponPreview::class, 'add_coupons' ), 10, 2 );
		}
		// Always-on: the shared daily / hourly cron heartbeat. Modules attach time-based work to it.
		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( 'moksafocou_cron_daily' ) || ! wp_next_scheduled( 'moksafocou_cron_hourly' ) ) {
					Support\Cron::ensure_scheduled();
				}
			}
		);
		// Always-on: the coupon lookup index (private taxonomy) that replaces meta queries.
		Support\CouponIndex::boot();
		// Always-on: remember every option we write, so uninstall can delete them by name.
		add_action(
			'added_option',
			static function ( $name ): void {
				if ( is_string( $name ) && ( str_starts_with( $name, 'moksafocou_' ) || str_starts_with( $name, 'moforcoupon_' ) ) ) {
					Support\OptionRegistry::track( $name );
				}
			}
		);
		add_action(
			'init',
			static function (): void {
				if ( 'yes' !== get_option( 'moksafocou_option_registry_backfilled' ) ) {
					Support\OptionRegistry::maybe_backfill();
				}
			},
			20
		);
		$this->modules->boot();
	}
}
