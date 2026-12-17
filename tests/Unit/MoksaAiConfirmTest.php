<?php
/**
 * Shared moksa-ai: the confirm step re-runs the ability's own permission check, reports how each
 * confirmation ended, and abilities marked destructive are recognised from their annotations.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksa\AI\Agent;
use Moksa\AI\Host;
use Moksa\AI\Registry;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/McpStubs.php';
foreach ( array( 'Registry', 'Agent', 'Once', 'Host' ) as $moksafocou_ai_class ) {
	require_once dirname( __DIR__, 2 ) . '/lib/moksa-ai/src/' . $moksafocou_ai_class . '.php';
}

final class MoksaAiConfirmTest extends TestCase {

	/** @var int How many times the apply handler ran. */
	private int $applied = 0;

	/** @var bool What the ability's own permission check answers. */
	private bool $allowed = true;

	protected function setUp(): void {
		mcp_stub_reset();
		$this->applied               = 0;
		$this->allowed               = true;
		$GLOBALS['__mcp']['user']    = 7;
		$GLOBALS['__mcp']['actions'] = array();
		$GLOBALS['__ai_abilities']   = array(
			'demo/delete-thing' => new \McpFakeAbility(
				'demo/delete-thing',
				array( 'annotations' => array( 'destructive' => true ) ),
				fn( $a ) => 'should not run directly',
				fn( $a ) => $this->allowed && 5 === ( $a['id'] ?? 0 )
			),
			'demo/list-things'  => new \McpFakeAbility(
				'demo/list-things',
				array( 'annotations' => array( 'readonly' => true ) ),
				fn( $a ) => array()
			),
		);
		$GLOBALS['__mcp']['filters']['moksa_ai_destructive_handlers'] = array(
			fn( array $h ) => array(
				'demo/delete-thing' => array(
					'prepare' => fn( array $a ) => array( 'summary' => 'Delete ' . ( $a['id'] ?? '?' ) ),
					'apply'   => function ( array $p ) {
						++$this->applied;
						return 'deleted';
					},
				),
			),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ai_abilities'] );
	}

	/** A pending confirmation as Agent::prepare_confirm stores it. */
	private function token( array $data ): string {
		$token = 'tok' . wp_generate_password( 20, false, false );
		set_transient( Agent::CONFIRM_PREFIX . $token, $data, 300 );
		return $token;
	}

	private function confirm( string $token ): array {
		return (array) Host::confirm( new \WP_REST_Request( (string) json_encode( array( 'token' => $token ) ) ) )->get_data();
	}

	/** @return array<int,string> Outcomes reported through moksa_ai_confirm_result. */
	private function outcomes(): array {
		$out = array();
		foreach ( $GLOBALS['__mcp']['actions'] as $action ) {
			if ( 'moksa_ai_confirm_result' === $action[0] ) {
				$this->assertSame( 'demo/delete-thing', $action[1] );
				$this->assertSame( 7, $action[3] );
				$out[] = $action[2];
			}
		}
		return $out;
	}

	private function pending( array $over = array() ): array {
		return array_merge(
			array(
				'user'    => 7,
				'ability' => 'demo/delete-thing',
				'args'    => array( 'id' => 5 ),
				'params'  => array( 'summary' => 'Delete 5' ),
			),
			$over
		);
	}

	public function test_confirm_runs_when_the_ability_still_allows_it(): void {
		$res = $this->confirm( $this->token( $this->pending() ) );
		$this->assertSame( 'deleted', $res['reply'] ?? null );
		$this->assertSame( 1, $this->applied );
		$this->assertSame( array( 'applied' ), $this->outcomes() );
	}

	public function test_permission_lost_after_the_proposal_blocks_the_change(): void {
		$token         = $this->token( $this->pending() );
		$this->allowed = false;
		$res           = $this->confirm( $token );
		$this->assertArrayHasKey( 'error', $res );
		$this->assertSame( 0, $this->applied );
		$this->assertSame( array( 'denied' ), $this->outcomes() );
	}

	public function test_permission_is_checked_against_the_proposed_arguments(): void {
		$res = $this->confirm( $this->token( $this->pending( array( 'args' => array( 'id' => 6 ) ) ) ) );
		$this->assertArrayHasKey( 'error', $res );
		$this->assertSame( 0, $this->applied );
	}

	public function test_an_ability_that_is_no_longer_registered_is_refused(): void {
		$token = $this->token( $this->pending() );
		unset( $GLOBALS['__ai_abilities']['demo/delete-thing'] );
		$this->assertArrayHasKey( 'error', $this->confirm( $token ) );
		$this->assertSame( 0, $this->applied );
		$this->assertSame( array( 'denied' ), $this->outcomes() );
	}

	public function test_a_pending_confirmation_without_arguments_is_treated_as_expired(): void {
		$data = $this->pending();
		unset( $data['args'] );
		$res = $this->confirm( $this->token( $data ) );
		$this->assertSame( Registry::string( 'confirmStale' ), $res['error'] ?? null );
		$this->assertSame( 0, $this->applied );
		$this->assertSame( array( 'stale' ), $this->outcomes() );
	}

	public function test_another_user_cannot_confirm(): void {
		$token                    = $this->token( $this->pending() );
		$GLOBALS['__mcp']['user'] = 8;
		$this->assertArrayHasKey( 'error', $this->confirm( $token ) );
		$this->assertSame( 0, $this->applied );
	}

	public function test_a_token_runs_once(): void {
		$token = $this->token( $this->pending() );
		$this->confirm( $token );
		$this->assertArrayHasKey( 'error', $this->confirm( $token ) );
		$this->assertSame( 1, $this->applied );
	}

	public function test_a_claimed_token_stays_spent_even_when_the_cache_still_returns_it(): void {
		$token = $this->token( $this->pending() );
		$saved = $GLOBALS['__mcp']['transients'];
		$this->confirm( $token );
		$name = 'moksa_ai_cf_' . substr( hash( 'sha256', $token ), 0, 32 );
		$this->assertArrayHasKey( $name, $GLOBALS['__mcp']['locks'] );
		$this->assertSame( \Moksa\AI\Once::HOOK, $GLOBALS['__mcp']['cron'][0]['hook'] );

		$GLOBALS['__mcp']['transients'] = $saved;
		$this->assertArrayHasKey( 'error', $this->confirm( $token ) );
		$this->assertSame( 1, $this->applied );
	}

	public function test_release_only_takes_its_own_names(): void {
		$GLOBALS['__mcp']['locks']['other_lock'] = 1;
		$GLOBALS['__mcp']['locks'][ 'moksa_ai_cf_' . str_repeat( 'b', 32 ) ] = 1;
		\Moksa\AI\Once::release( 'other_lock' );
		\Moksa\AI\Once::release( 'moksa_ai_cf_' . str_repeat( 'b', 32 ) );
		$this->assertSame( array( 'other_lock' => 1 ), $GLOBALS['__mcp']['locks'] );
	}

	public function test_destructive_annotation_is_recognised(): void {
		$this->assertTrue( Registry::marked_destructive( 'demo/delete-thing' ) );
		$this->assertFalse( Registry::marked_destructive( 'demo/list-things' ) );
		$this->assertFalse( Registry::marked_destructive( 'demo/missing' ) );
	}

	/** An ability whose permission depends on the id and whose schema requires an integer id. */
	private function by_id_ability( bool $allowed ): object {
		return new class( $allowed ) {
			public function __construct( private bool $allowed ) {}
			public function get_meta(): array {
				return array( 'annotations' => array( 'destructive' => true ) );
			}
			public function check_permissions( $args ) {
				return $this->allowed && is_int( $args['id'] ?? null );
			}
			public function validate_input( $args ) {
				return is_int( $args['id'] ?? null ) ? true : new \WP_Error( 'ability_invalid_input', 'id must be an integer' );
			}
		};
	}

	public function test_check_tells_bad_arguments_from_missing_permission(): void {
		$GLOBALS['__ai_abilities']['demo/by-id'] = $this->by_id_ability( true );
		$this->assertTrue( Registry::check( 'demo/by-id', array( 'id' => 3 ) ) );

		$bad = Registry::check( 'demo/by-id', array( 'id' => 'abc' ) );
		$this->assertSame( 'moksa_ai_invalid_input', $bad->get_error_code() );
		$this->assertSame( 'id must be an integer', $bad->get_error_message() );

		$GLOBALS['__ai_abilities']['demo/by-id'] = $this->by_id_ability( false );
		$no = Registry::check( 'demo/by-id', array( 'id' => 3 ) );
		$this->assertSame( 'moksa_ai_forbidden', $no->get_error_code() );
		$this->assertSame( Registry::string( 'noPermission' ), $no->get_error_message() );

		$this->assertSame( 'moksa_ai_unsupported', Registry::check( 'demo/missing', array() )->get_error_code() );
	}

	public function test_validation_never_blocks_an_allowed_call(): void {
		// Permission passes on its own; the input would fail validation but is not checked.
		$ability = new class() {
			public function get_meta(): array {
				return array();
			}
			public function check_permissions( $args ) {
				return true;
			}
			public function validate_input( $args ) {
				return new \WP_Error( 'ability_invalid_input', 'never consulted' );
			}
		};
		$GLOBALS['__ai_abilities']['demo/lenient'] = $ability;
		$this->assertTrue( Registry::check( 'demo/lenient', array( 'amount' => null ) ) );
		$this->assertTrue( Registry::permitted( 'demo/lenient', array( 'amount' => null ) ) );
	}

	public function test_confirm_reports_bad_arguments_separately(): void {
		$GLOBALS['__ai_abilities']['demo/delete-thing'] = $this->by_id_ability( true );
		$res = $this->confirm( $this->token( $this->pending( array( 'args' => array( 'id' => 'abc' ) ) ) ) );
		$this->assertSame( 'id must be an integer', $res['error'] ?? null );
		$this->assertSame( 0, $this->applied );
		$this->assertSame( array( 'invalid_input' ), $this->outcomes() );
	}

	/** An ability with prepare_input() (WP 7.2+) that casts a numeric-string id to int. */
	private function preparing_ability( bool $prepare_fails = false ): object {
		return new class( $prepare_fails ) {
			public function __construct( private bool $fails ) {}
			public function get_meta(): array {
				return array( 'annotations' => array( 'destructive' => true ) );
			}
			public function prepare_input( $args ) {
				if ( $this->fails ) {
					return new \WP_Error( 'ability_invalid_input', 'cannot prepare' );
				}
				return array( 'id' => (int) ( $args['id'] ?? 0 ) );
			}
			public function check_permissions( $args ) {
				return is_int( $args['id'] ?? null ) || 'raw' === ( $args['id'] ?? null );
			}
			public function validate_input( $args ) {
				return true;
			}
		};
	}

	public function test_permission_check_sees_prepared_input_when_available(): void {
		$GLOBALS['__ai_abilities']['demo/prep'] = $this->preparing_ability();
		$this->assertTrue( Registry::check( 'demo/prep', array( 'id' => '12' ) ) );
	}

	public function test_input_that_cannot_be_prepared_is_checked_as_given(): void {
		$GLOBALS['__ai_abilities']['demo/prep'] = $this->preparing_ability( true );
		$this->assertTrue( Registry::check( 'demo/prep', array( 'id' => 'raw' ) ) );
		$this->assertSame( 'moksa_ai_forbidden', Registry::check( 'demo/prep', array( 'id' => '12' ) )->get_error_code() );
	}

	public function test_confirm_reply_can_come_from_an_array_result(): void {
		$GLOBALS['__mcp']['filters']['moksa_ai_destructive_handlers'][] = fn( array $h ) => array(
			'demo/delete-thing' => array(
				'prepare' => fn( array $a ) => array( 'summary' => 'x' ),
				'apply'   => fn( array $p ) => array(
					'id'    => 5,
					'reply' => 'Updated coupon X.',
				),
			),
		);
		$res = $this->confirm( $this->token( $this->pending() ) );
		$this->assertSame( 'Updated coupon X.', $res['reply'] ?? null );
	}

	public function test_permitted_needs_an_explicit_true(): void {
		$GLOBALS['__ai_abilities']['demo/maybe'] = new \McpFakeAbility( 'demo/maybe', array(), fn( $a ) => 'x', fn( $a ) => 1 );
		$this->assertFalse( Registry::permitted( 'demo/maybe', array() ) );
		$this->assertTrue( Registry::permitted( 'demo/delete-thing', array( 'id' => 5 ) ) );
		$this->assertFalse( Registry::permitted( 'demo/missing', array() ) );
	}
}
