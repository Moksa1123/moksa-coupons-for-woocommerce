<?php
/**
 * moksa-kit settings screen (Admin\Field / Validator / Store / Screen): normalizing field arrays,
 * server-side validation, and the all-or-nothing save with per-field versions.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksa\Kit\Admin\Field;
use Moksa\Kit\Admin\Screen;
use Moksa\Kit\Admin\Store;
use Moksa\Kit\Admin\Validator;
use Moksa\Kit\Tokens;
use Moksafocou\Settings\SettingsScreen;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/KitAdminStubs.php';

final class KitAdminScreenTest extends TestCase {

	/** @var array<int,array> */
	private array $audit = array();

	protected function setUp(): void {
		mcp_stub_reset();
		$GLOBALS['__mfc_test_can'] = true;
		$this->audit               = array();
		$audit                     = &$this->audit;
		Screen::register(
			array(
				'api'        => 1,
				'id'         => 'demo',
				'prefix'     => 'demo_',
				'rest_ns'    => 'demo/v1',
				'capability' => 'manage_woocommerce',
				'pages'      => array( 'main' ),
				'fields'     => static fn( string $page ): array => self::demo_fields(),
				'audit'      => static function ( $id, $old, $new, $source ) use ( &$audit ): void {
					$audit[] = array( $id, $old, $new, $source );
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__mfc_test_can'] );
	}

	private static function demo_fields(): array {
		return array(
			array(
				'id'      => 'demo_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'id'       => 'demo_path',
				'type'     => 'text',
				'sanitize' => 'slug',
				'default'  => 'coupon',
			),
			array(
				'id'      => 'demo_mode',
				'type'    => 'select',
				'default' => 'a',
				'options' => array(
					'a' => 'A',
					'b' => 'B',
				),
			),
			array(
				'id'   => 'demo_days',
				'type' => 'number',
				'min'  => 0,
				'max'  => 365,
			),
			array(
				'id'         => 'demo_tools',
				'type'       => 'multiselect',
				'options_cb' => static fn(): array => array(
					'x' => 'X',
					'y' => 'Y',
				),
			),
			array(
				'id'   => 'demo_key',
				'type' => 'secret',
			),
			array(
				'id'  => 'demo_admin_only',
				'type' => 'text',
				'cap' => 'manage_options',
			),
			array(
				'id'   => 'demo_log',
				'type' => 'mcp_audit',
			),
			array(
				'id'   => 'other_plugin_option',
				'type' => 'text',
			),
		);
	}

	private function screen(): array {
		return Screen::get( 'demo' );
	}

	private function payload(): array {
		return Screen::payload( $this->screen(), 'main' );
	}

	/* ---------- Field ---------- */

	public function test_moksa_format_maps_types(): void {
		$this->assertSame( 'toggle', Field::normalize( array( 'id' => 'a', 'type' => 'checkbox' ) )['type'] );
		$this->assertSame( 'slug', Field::normalize( array( 'id' => 'a', 'type' => 'text', 'sanitize' => 'slug' ) )['type'] );
		$this->assertSame( 'display', Field::normalize( array( 'id' => 'a', 'type' => 'mcp_audit' ) )['type'] );
		$this->assertTrue( Field::normalize( array( 'id' => 'a', 'type' => 'text' ) )['empty_default'] );
		$this->assertNull( Field::normalize( array( 'type' => 'text' ) ) );
		$custom = Field::normalize( array( 'id' => 'a', 'type' => 'role_map', 'sanitize' => 'strval' ) );
		$this->assertSame( 'custom', $custom['type'] );
	}

	public function test_wc_format_maps_types(): void {
		$this->assertSame( 'secret', Field::normalize( array( 'id' => 'a', 'type' => 'password' ), 'wc' )['type'] );
		$this->assertSame( 'toggle', Field::normalize( array( 'id' => 'a', 'type' => 'checkbox' ), 'wc' )['type'] );
		$this->assertSame( 'display', Field::normalize( array( 'id' => 'a', 'type' => 'title' ), 'wc' )['type'] );
		$num = Field::normalize(
			array(
				'id'                => 'a',
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 1 ),
			),
			'wc'
		);
		$this->assertSame( 1, $num['min'] );
		$this->assertFalse( $num['empty_default'] );
	}

	public function test_every_coupon_setting_is_understood_by_the_kit(): void {
		foreach ( SettingsScreen::groups() as $group ) {
			foreach ( $group['fields'] as $raw ) {
				if ( 'mcp_tools' === ( $raw['type'] ?? '' ) ) {
					$raw['type']       = 'multiselect';
					$raw['options_cb'] = static fn(): array => array();
				}
				$field = Field::normalize( $raw );
				if ( 'mcp_audit' === ( $raw['type'] ?? '' ) ) {
					$this->assertFalse( Field::writable( $field ), 'the MCP log is display only' );
					continue;
				}
				$this->assertTrue( Field::writable( $field ), "{$raw['id']} must be writable through the kit" );
			}
		}
	}

	/* ---------- Validator ---------- */

	private function clean( array $raw, $value ): array {
		return Validator::clean( Field::normalize( $raw ), $value );
	}

	public function test_toggle_accepts_only_known_spellings(): void {
		$f = array( 'id' => 'a', 'type' => 'checkbox' );
		$this->assertSame( 'yes', $this->clean( $f, 'yes' )['value'] );
		$this->assertSame( 'yes', $this->clean( $f, true )['value'] );
		$this->assertSame( 'no', $this->clean( $f, '' )['value'] );
		$this->assertSame( 'bad_format', $this->clean( $f, 'maybe' )['code'] );
	}

	public function test_select_and_multiselect_reject_unknown_choices(): void {
		$sel = array( 'id' => 'a', 'type' => 'select', 'options' => array( 'x' => 'X' ) );
		$this->assertSame( 'x', $this->clean( $sel, 'x' )['value'] );
		$this->assertSame( 'invalid_choice', $this->clean( $sel, 'z' )['code'] );

		$multi = array( 'id' => 'a', 'type' => 'multiselect', 'options_cb' => static fn(): array => array( 'x' => 1, 'y' => 1 ) );
		$this->assertSame( array( 'y', 'x' ), $this->clean( $multi, array( 'y', 'x', 'y' ) )['value'] );
		$this->assertSame( 'invalid_choice', $this->clean( $multi, array( 'x', 'evil' ) )['code'] );
		$this->assertSame( 'bad_format', $this->clean( $multi, 'x' )['code'] );
	}

	public function test_options_that_look_like_a_callable_are_still_plain_options(): void {
		$sel = array( 'id' => 'a', 'type' => 'select', 'options' => array( 'strtoupper', 'trim' ) );
		$this->assertSame( '0', $this->clean( $sel, '0' )['value'] );
	}

	public function test_number_range_and_integer(): void {
		$f = array( 'id' => 'a', 'type' => 'number', 'min' => 0, 'max' => 10 );
		$this->assertSame( 5, $this->clean( $f, '5' )['value'] );
		$this->assertSame( 'out_of_range', $this->clean( $f, '11' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( $f, '1.5' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( $f, 'abc' )['code'] );
		$f['step'] = 'any';
		$this->assertSame( 1.5, $this->clean( $f, '1.5' )['value'] );
	}

	public function test_text_rules(): void {
		$this->assertSame( 'coupon', $this->clean( array( 'id' => 'a', 'type' => 'text', 'default' => 'coupon' ), '' )['value'], 'empty text falls back to the default' );
		$this->assertSame( 'required', $this->clean( array( 'id' => 'a', 'type' => 'text', 'required' => true ), '' )['code'] );
		$this->assertSame( 'too_long', $this->clean( array( 'id' => 'a', 'type' => 'text', 'maxlength' => 3 ), 'abcd' )['code'] );
		$this->assertSame( 'deal-now', $this->clean( array( 'id' => 'a', 'type' => 'text', 'sanitize' => 'slug' ), 'Deal Now' )['value'] );
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'text', 'pattern' => '[0-9]+' ), '12a' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'email' ), 'nope' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'url' ), 'javascript:alert(1)' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'color' ), 'red' )['code'] );
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'text' ), array( 'x' ) )['code'] );
	}

	public function test_plugin_validate_callback_returns_its_code(): void {
		$f = array(
			'id'       => 'a',
			'type'     => 'text',
			'validate' => static fn( $v ) => 'forbidden' === $v ? 'reserved_word' : true,
		);
		$this->assertSame( 'reserved_word', $this->clean( $f, 'forbidden' )['code'] );
		$this->assertTrue( $this->clean( $f, 'ok' )['ok'] );
	}

	public function test_secret_shapes(): void {
		$f = array( 'id' => 'a', 'type' => 'secret' );
		$this->assertSame( array( 'action' => 'clear' ), $this->clean( $f, array( 'action' => 'clear' ) )['value'] );
		$this->assertSame( 'sk', $this->clean( $f, array( 'action' => 'replace', 'value' => ' sk ' ) )['value']['value'] );
		$this->assertSame( 'bad_format', $this->clean( $f, 'sk-plain' )['code'] );
		$this->assertSame( 'required', $this->clean( $f, array( 'action' => 'replace', 'value' => '' ) )['code'] );
	}

	public function test_secret_is_stored_exactly_as_given(): void {
		$f   = array( 'id' => 'a', 'type' => 'secret' );
		$key = 'ab%2Fcd<ef>  gh&ij';
		$this->assertSame( $key, $this->clean( $f, array( 'action' => 'replace', 'value' => $key ) )['value']['value'] );
		$this->assertSame( 'bad_format', $this->clean( $f, array( 'action' => 'replace', 'value' => "sk\nx" ) )['code'] );
	}

	public function test_number_must_be_finite(): void {
		$f = array( 'id' => 'a', 'type' => 'number' );
		$this->assertSame( 'out_of_range', $this->clean( $f, '1e999' )['code'] );
		$this->assertSame( 'out_of_range', $this->clean( $f, '1e30' )['code'] );
	}

	/* ---------- payload ---------- */

	public function test_payload_lists_only_writable_prefixed_fields(): void {
		$fields = $this->payload()['fields'];
		$this->assertArrayHasKey( 'demo_enabled', $fields );
		$this->assertArrayNotHasKey( 'demo_log', $fields, 'display-only rows are not writable' );
		$this->assertArrayNotHasKey( 'other_plugin_option', $fields, 'an id outside the prefix is dropped' );
	}

	public function test_payload_hides_fields_the_user_cannot_change(): void {
		$GLOBALS['__mfc_test_can'] = static fn( string $cap ): bool => 'manage_options' !== $cap;
		$this->assertArrayNotHasKey( 'demo_admin_only', $this->payload()['fields'] );
	}

	public function test_secret_never_reaches_the_browser(): void {
		$GLOBALS['__mcp']['options']['demo_key'] = 'sk-live-secret';
		$field                                   = $this->payload()['fields']['demo_key'];
		$this->assertSame( array( 'set' => true ), $field['value'] );
		$this->assertSame( '0', $field['base'], 'a secret version is its rev token, not a hash of the value' );
		$this->assertStringNotContainsString( substr( md5( 'sk-live-secret' ), 0, 6 ), (string) json_encode( $this->payload() ) );
	}

	public function test_version_ignores_int_vs_string(): void {
		$this->assertSame( Store::hash( 5 ), Store::hash( '5' ) );
		$this->assertNotSame( Store::hash( 'a' ), Store::hash( 'b' ) );
	}

	/* ---------- save ---------- */

	private function save( array $changes, array $base = array(), array $force = array() ) {
		return Screen::save( $this->screen(), 'main', $changes, $base, $force );
	}

	private function base( string $id ): string {
		return $this->payload()['fields'][ $id ]['base'];
	}

	public function test_saves_only_the_sent_fields_and_returns_new_versions(): void {
		$GLOBALS['__mcp']['options']['demo_mode'] = 'a';
		$before                                   = $this->base( 'demo_mode' );
		$result                                   = $this->save( array( 'demo_mode' => 'b' ), array( 'demo_mode' => $before ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'b', $GLOBALS['__mcp']['options']['demo_mode'] );
		$this->assertArrayNotHasKey( 'demo_enabled', $GLOBALS['__mcp']['options'], 'an unsent field is not touched' );
		$this->assertSame( array( 'demo_mode' => 'b' ), $result['saved'] );
		$this->assertNotSame( $before, $result['base']['demo_mode'] );
		$this->assertSame( array( array( 'demo_mode', 'a', 'b', 'rest' ) ), $this->audit );
	}

	public function test_unregistered_id_is_rejected_before_anything_else(): void {
		$result = $this->save(
			array(
				'demo_mode'           => 'b',
				'other_plugin_option' => 'x',
			)
		);
		$this->assertSame( 'moksa_unknown_field', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['__mcp']['options'], 'nothing is written' );

		$this->assertSame( 'moksa_unknown_field', $this->save( array( 'siteurl' => 'https://evil.test' ) )->get_error_code() );
		$this->assertSame( 'moksa_unknown_field', $this->save( array( 'demo_log' => 'x' ) )->get_error_code(), 'display rows are not writable' );
	}

	public function test_field_capability_blocks_the_whole_batch(): void {
		$GLOBALS['__mfc_test_can'] = static fn( string $cap ): bool => 'manage_options' !== $cap;
		$result                    = $this->save(
			array(
				'demo_mode'       => 'b',
				'demo_admin_only' => 'x',
			)
		);
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['__mcp']['options'] );
	}

	public function test_conflict_returns_409_with_the_current_value_and_writes_nothing(): void {
		$GLOBALS['__mcp']['options']['demo_mode'] = 'a';
		$stale                                    = $this->base( 'demo_mode' );
		$GLOBALS['__mcp']['options']['demo_mode'] = 'b'; // Someone else saved meanwhile.

		$result = $this->save(
			array(
				'demo_mode'    => 'a',
				'demo_enabled' => 'yes',
			),
			array( 'demo_mode' => $stale )
		);
		$this->assertSame( 'moksa_conflict', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( 'demo_mode', $data['conflicts'][0]['id'] );
		$this->assertSame( 'b', $data['conflicts'][0]['current'] );
		$this->assertArrayNotHasKey( 'demo_enabled', $GLOBALS['__mcp']['options'], 'the other change waits too' );

		$forced = $this->save( array( 'demo_mode' => 'a' ), array( 'demo_mode' => $stale ), array( 'demo_mode' ) );
		$this->assertIsArray( $forced, '"keep mine" overwrites' );
		$this->assertSame( 'a', $GLOBALS['__mcp']['options']['demo_mode'] );
	}

	public function test_two_people_changing_different_fields_do_not_conflict(): void {
		$GLOBALS['__mcp']['options']['demo_mode'] = 'a';
		$mode_base                                = $this->base( 'demo_mode' );
		$GLOBALS['__mcp']['options']['demo_days'] = 30; // Another field changed meanwhile.
		$this->assertIsArray( $this->save( array( 'demo_mode' => 'b' ), array( 'demo_mode' => $mode_base ) ) );
	}

	public function test_invalid_value_writes_nothing(): void {
		$result = $this->save(
			array(
				'demo_mode' => 'b',
				'demo_days' => '999',
			)
		);
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( array( 'demo_days' => 'out_of_range' ), $result->get_error_data()['errors'] );
		$this->assertSame( array(), $GLOBALS['__mcp']['options'] );
	}

	public function test_secret_replace_renews_its_rev_and_conflicts_leak_nothing(): void {
		$GLOBALS['__mcp']['options']['demo_key'] = 'sk-old';
		$stale                                   = $this->base( 'demo_key' );

		$ok = $this->save( array( 'demo_key' => array( 'action' => 'replace', 'value' => 'sk-new' ) ), array( 'demo_key' => $stale ) );
		$this->assertSame( 'sk-new', $GLOBALS['__mcp']['options']['demo_key'] );
		$this->assertSame( array( 'set' => true ), $ok['saved']['demo_key'] );
		$this->assertNotSame( $stale, $ok['base']['demo_key'] );
		$this->assertSame( array( array( 'demo_key', '', '*', 'rest' ) ), $this->audit, 'the audit never sees a secret' );

		$late = $this->save( array( 'demo_key' => array( 'action' => 'clear' ) ), array( 'demo_key' => $stale ) );
		$data = $late->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( array(), $data['conflicts'], 'secrets are not listed with values' );
		$this->assertSame( array( 'demo_key' ), $data['secret_changed'] );
		$this->assertStringNotContainsString( 'sk-new', (string) json_encode( $data ) );
		$this->assertSame( 'sk-new', $GLOBALS['__mcp']['options']['demo_key'] );
	}

	public function test_reload_flag_follows_after_save(): void {
		mcp_stub_reset();
		Screen::register(
			array(
				'api'        => 1,
				'id'         => 'demo2',
				'prefix'     => 'demo_',
				'rest_ns'    => 'demo/v1',
				'capability' => 'manage_woocommerce',
				'pages'      => array( 'main' ),
				'fields'     => static fn(): array => array(
					array(
						'id'         => 'demo_enabled',
						'type'       => 'checkbox',
						'after_save' => 'reload',
					),
				),
			)
		);
		$screen = Screen::get( 'demo2' );
		$this->assertTrue( Screen::save( $screen, 'main', array( 'demo_enabled' => 'yes' ), array(), array() )['reload'] );
		$this->assertFalse( Screen::save( $screen, 'main', array( 'demo_enabled' => 'yes' ), array(), array() )['reload'], 'an unchanged value needs no reload' );
	}

	public function test_classic_post_fills_absent_toggles_and_keeps_empty_secrets(): void {
		$GLOBALS['__mcp']['options']['demo_enabled'] = 'yes';
		$GLOBALS['__mcp']['options']['demo_tools']   = array( 'x' );
		$GLOBALS['__mcp']['options']['demo_key']     = 'sk-keep';

		$result = Screen::save_posted( 'demo', 'main', array( 'demo_mode' => 'b', 'demo_key' => '' ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'no', $GLOBALS['__mcp']['options']['demo_enabled'], 'an unticked box is absent from the post' );
		$this->assertSame( array(), $GLOBALS['__mcp']['options']['demo_tools'] );
		$this->assertSame( 'sk-keep', $GLOBALS['__mcp']['options']['demo_key'] );

		Screen::save_posted( 'demo', 'main', array( 'demo_key__clear' => '1' ) );
		$this->assertSame( '', $GLOBALS['__mcp']['options']['demo_key'] );
	}

	public function test_classic_post_requires_the_page_capability(): void {
		$GLOBALS['__mfc_test_can'] = false;
		$this->assertSame( 'moksa_forbidden', Screen::save_posted( 'demo', 'main', array( 'demo_mode' => 'b' ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['__mcp']['options'] );
	}

	public function test_unknown_page_has_no_fields(): void {
		$this->assertSame( array(), Screen::fields( $this->screen(), 'nope' ) );
	}

	/* ---------- on-demand content ---------- */

	private function lazy_screen(): array {
		Screen::register(
			array(
				'api'        => 1,
				'id'         => 'demo3',
				'prefix'     => 'demo_',
				'rest_ns'    => 'demo/v1',
				'capability' => 'manage_woocommerce',
				'pages'      => array( 'main' ),
				'fields'     => static fn(): array => array(
					array(
						'id'      => 'demo_log',
						'type'    => 'mcp_audit',
						'lazy_cb' => static fn(): array => array(
							'html' => '<table><tr><td>ok</td></tr></table><script>alert(1)</script>',
							'rows' => 1,
						),
					),
					array(
						'id'      => 'demo_secret_log',
						'type'    => 'mcp_audit',
						'cap'     => 'manage_options',
						'lazy_cb' => static fn(): array => array( 'rows' => 2 ),
					),
					array(
						'id'   => 'demo_plain',
						'type' => 'text',
					),
				),
			)
		);
		return Screen::get( 'demo3' );
	}

	public function test_lazy_returns_filtered_html_and_data(): void {
		$out = Screen::lazy( $this->lazy_screen(), 'main', 'demo_log', null );
		$this->assertSame( 1, $out['rows'] );
		$this->assertStringNotContainsString( '<script', $out['html'], 'html passes through wp_kses_post' );
	}

	public function test_lazy_only_for_registered_fields_with_a_callback(): void {
		$screen = $this->lazy_screen();
		$this->assertSame( 404, Screen::lazy( $screen, 'main', 'demo_plain', null )->get_error_data()['status'] );
		$this->assertSame( 404, Screen::lazy( $screen, 'main', 'nope', null )->get_error_data()['status'] );
		$this->assertSame( 404, Screen::lazy( $screen, 'other', 'demo_log', null )->get_error_data()['status'] );
	}

	public function test_lazy_checks_the_field_capability(): void {
		$screen                    = $this->lazy_screen();
		$GLOBALS['__mfc_test_can'] = static fn( string $cap ): bool => 'manage_options' !== $cap;
		$this->assertSame( 403, Screen::lazy( $screen, 'main', 'demo_secret_log', null )->get_error_data()['status'] );
	}

	/* ---------- SettingsUi::row ---------- */

	public function test_row_escapes_description_and_drops_unknown_attributes(): void {
		$html = \Moksa\Kit\SettingsUi::row(
			'<label for="a">Name</label>',
			'<input id="a">',
			'<b>desc</b>',
			array(
				'data-depends' => 'demo_enabled"><x',
				'onclick'      => 'alert(1)',
			)
		);
		$this->assertStringContainsString( '&lt;b&gt;desc&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'data-depends="demo_enabled&quot;&gt;&lt;x"', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
	}

	/* ---------- rows ---------- */

	private function rows_field( array $extra = array() ): array {
		return array_merge(
			array(
				'id'      => 'a',
				'type'    => 'rows',
				'columns' => array(
					'role' => array(
						'type'    => 'select',
						'options' => array(
							'vip'  => 'VIP',
							'gold' => 'Gold',
						),
					),
					'rate' => array(
						'type' => 'number',
						'min'  => 0,
						'max'  => 10,
						'step' => 'any',
					),
				),
			),
			$extra
		);
	}

	public function test_rows_validate_every_cell_and_drop_blank_rows(): void {
		$out = $this->clean(
			$this->rows_field(),
			array(
				array(
					'role' => 'vip',
					'rate' => '1.5',
				),
				array(
					'role' => '',
					'rate' => '',
				),
			)
		);
		$this->assertSame(
			array(
				array(
					'role' => 'vip',
					'rate' => 1.5,
				),
			),
			$out['value']
		);
		$this->assertSame( 'invalid_choice', $this->clean( $this->rows_field(), array( array( 'role' => 'admin', 'rate' => '1' ) ) )['code'] );
		$this->assertSame( 'out_of_range', $this->clean( $this->rows_field(), array( array( 'role' => 'vip', 'rate' => '99' ) ) )['code'] );
		$this->assertSame( 'bad_format', $this->clean( $this->rows_field(), array( array( 'role' => 'vip', 'evil' => '1' ) ) )['code'], 'unknown column' );
		$this->assertSame( 'bad_format', $this->clean( $this->rows_field(), array( array( 'role' => array( 'x' ) ) ) )['code'] );
		$this->assertSame( 'too_long', $this->clean( $this->rows_field( array( 'max_rows' => 1 ) ), array( array( 'role' => 'vip' ), array( 'role' => 'gold' ) ) )['code'] );
	}

	public function test_only_row_lists_may_nest(): void {
		$shallow = new \ReflectionMethod( \Moksa\Kit\Admin\Rest::class, 'shallow' );
		$fields  = array(
			'demo_rows'   => array( 'type' => 'rows' ),
			'demo_custom' => array( 'type' => 'custom' ),
		);
		$this->assertTrue( $shallow->invoke( null, array( 'demo_rows' => array( array( 'a' => '1' ) ) ), $fields ) );
		$this->assertFalse( $shallow->invoke( null, array( 'demo_custom' => array( array( 'a' => '1' ) ) ), $fields ), 'nested value for a non-row field' );
		$this->assertFalse( $shallow->invoke( null, array( 'demo_rows' => array( array( 'a' => array( 'x' ) ) ) ), $fields ), 'three levels' );
	}

	public function test_row_choices_are_resolved_once(): void {
		$calls = 0;
		$field = $this->rows_field();
		unset( $field['columns']['role']['options'] );
		$field['columns']['role']['options_cb'] = static function () use ( &$calls ): array {
			++$calls;
			return array( 'vip' => 'VIP' );
		};
		$rows = array_fill( 0, 50, array( 'role' => 'vip', 'rate' => '1' ) );
		$this->assertTrue( $this->clean( $field, $rows )['ok'] );
		$this->assertSame( 1, $calls );
	}

	public function test_classic_post_leaves_a_row_list_the_form_did_not_show(): void {
		mcp_stub_reset();
		Screen::register(
			array(
				'api'        => 1,
				'id'         => 'demo4',
				'prefix'     => 'demo_',
				'rest_ns'    => 'demo/v1',
				'capability' => 'manage_woocommerce',
				'pages'      => array( 'main' ),
				'fields'     => fn(): array => array( array_merge( $this->rows_field(), array( 'id' => 'demo_rows' ) ) ),
			)
		);
		$GLOBALS['__mcp']['options']['demo_rows'] = array( array( 'role' => 'vip', 'rate' => 2 ) );
		Screen::save_posted( 'demo4', 'main', array() );
		$this->assertSame( array( array( 'role' => 'vip', 'rate' => 2 ) ), $GLOBALS['__mcp']['options']['demo_rows'], 'not on the form: untouched' );
		Screen::save_posted( 'demo4', 'main', array( 'demo_rows__present' => '1' ) );
		$this->assertSame( array(), $GLOBALS['__mcp']['options']['demo_rows'], 'shown with no rows: emptied' );
	}

	public function test_rows_field_without_columns_is_refused(): void {
		$this->assertSame( 'bad_format', $this->clean( array( 'id' => 'a', 'type' => 'rows' ), array() )['code'] );
	}

	/* ---------- inline / repeater markup ---------- */

	public function test_inline_escapes_words_and_keeps_controls(): void {
		$html = \Moksa\Kit\SettingsUi::inline( '<b>%1$s</b> points per NT$ %2$s', array( '<input name="x">', '<input name="y">' ) );
		$this->assertStringContainsString( '&lt;b&gt;<input name="x">&lt;/b&gt; points per NT$ <input name="y">', $html );
	}

	public function test_repeater_escapes_id_and_label(): void {
		$html = \Moksa\Kit\SettingsUi::repeater( 'demo_rows"><x', array( '<div class="mowp-repeater__row">r</div>' ), '<div>__i__</div>', '<Add>' );
		$this->assertStringContainsString( 'data-moksa-rows="demo_rows&quot;&gt;&lt;x"', $html );
		$this->assertStringContainsString( '&lt;Add&gt;', $html );
		$this->assertStringContainsString( '<template class="mowp-repeater__tpl"><div>__i__</div></template>', $html );
	}

	public function test_tokens_include_reduced_motion(): void {
		$css = Tokens::css();
		$this->assertStringContainsString( '--moksa-accent:', $css );
		$this->assertStringContainsString( 'prefers-reduced-motion', $css );
	}
}
