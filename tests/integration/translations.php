<?php
/**
 * An official language pack wins over the bundled translation, which fills what the pack lacks.
 *
 * Needs a throwaway WordPress in zh_TW with the plugin installed from a built zip (which holds
 * the .l10n.php). The pack has to be in place before WordPress starts, so writing and checking
 * are separate runs:
 *
 *   wp eval-file tests/integration/translations.php check bundled
 *   wp eval-file tests/integration/translations.php write mo        (or: write php)
 *   wp eval-file tests/integration/translations.php check pack
 *   wp eval-file tests/integration/translations.php remove
 *
 * @package Moksafocou\Tests
 */

$mfc_domain = 'moksa-coupons-for-woocommerce';
$mfc_pack   = WP_LANG_DIR . "/plugins/$mfc_domain-zh_TW";

if ( 'write' === $args[0] ) {
	require_once ABSPATH . WPINC . '/pomo/mo.php';
	wp_mkdir_p( WP_LANG_DIR . '/plugins' );
	$mo = new MO();
	$mo->add_entry( new Translation_Entry( array( 'singular' => 'Customer role', 'translations' => array( 'PACK' ) ) ) );
	$mo->export_to_file( "$mfc_pack.mo" );
	if ( 'php' === $args[1] ) {
		file_put_contents( "$mfc_pack.l10n.php", '<?php return ' . var_export( array( 'domain' => $mfc_domain, 'language' => 'zh_TW', 'messages' => array( 'Customer role' => 'PACK' ) ), true ) . ';' );
	}
	return;
}
if ( 'remove' === $args[0] ) {
	wp_delete_file( "$mfc_pack.mo" );
	wp_delete_file( "$mfc_pack.l10n.php" );
	return;
}

$mfc_official = translate( 'Customer role', $mfc_domain ); // phpcs:ignore
$mfc_bundled  = translate( 'Day and time', $mfc_domain ); // phpcs:ignore
$mfc_ok       = ( 'pack' === $args[1] ? 'PACK' : '顧客身分' ) === $mfc_official && '星期與時段' === $mfc_bundled;
printf( "%s %-8s %s / %s\n", $mfc_ok ? 'ok  ' : 'FAIL', $args[1], $mfc_official, $mfc_bundled );
exit( $mfc_ok ? 0 : 1 );
