<?php
/**
 * Unit tests for the Final Chip Sheet pure logic: user->player matching,
 * attendance permissions, RTEC diffing and template sanitizing.
 *
 * @package Poker_Tournament_Import\Tests
 */

use PHPUnit\Framework\TestCase;

require_once POKER_TOURNAMENT_IMPORT_PLUGIN_DIR . 'includes/class-final-sheet.php';

/**
 * @covers TDWP_Final_Sheet_Matcher
 * @covers TDWP_Final_Sheet
 */
class FinalSheetTest extends TestCase {

	private function players() {
		return array(
			array( 'uuid' => 'p-hans', 'name' => 'Hans KH', 'email' => 'hans@example.com' ),
			array( 'uuid' => 'p-will', 'name' => 'William A-å', 'email' => '' ),
			array( 'uuid' => 'p-john1', 'name' => 'John', 'email' => 'john1@example.com' ),
			array( 'uuid' => 'p-john2', 'name' => 'John', 'email' => 'john2@example.com' ),
			array( 'uuid' => 'p-rick', 'name' => 'Rickard Öh', 'email' => 'rick@example.com' ),
		);
	}

	private function sheet( $status = 'open', $ll = false ) {
		return array( 'status' => $status, 'settings' => array( 'last_longer_enabled' => $ll ) );
	}

	public function test_short_name_match_wins() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'display_name' => 'hans kh', 'user_email' => 'rick@example.com' ), $this->players() );
		$this->assertSame( 'matched', $r['status'] );
		$this->assertSame( 'p-hans', $r['uuid'], 'Short name is checked before email' );
	}

	public function test_accents_and_punctuation_are_ignored() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'nickname' => 'William A-a' ), $this->players() );
		$this->assertSame( 'p-will', $r['uuid'] );
		$r = TDWP_Final_Sheet_Matcher::match( array( 'first_name' => 'Rickard', 'last_name' => 'Oh' ), $this->players() );
		$this->assertSame( 'p-rick', $r['uuid'] );
	}

	public function test_email_fallback() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'display_name' => 'Somebody', 'user_email' => 'HANS@example.com' ), $this->players() );
		$this->assertSame( 'p-hans', $r['uuid'] );
	}

	public function test_ambiguous_name_is_not_guessed() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'display_name' => 'John' ), $this->players() );
		$this->assertSame( 'ambiguous', $r['status'] );
		$this->assertSame( '', $r['uuid'] );
	}

	public function test_ambiguous_name_resolved_by_email() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'display_name' => 'John', 'user_email' => 'john2@example.com' ), $this->players() );
		$this->assertSame( 'p-john2', $r['uuid'] );
	}

	public function test_no_match() {
		$r = TDWP_Final_Sheet_Matcher::match( array( 'display_name' => 'Nobody', 'user_email' => 'x@y.z' ), $this->players() );
		$this->assertSame( 'none', $r['status'] );
	}

	public function test_member_may_tick_own_attendance_when_open() {
		$this->assertTrue( TDWP_Final_Sheet::attendance_permission( $this->sheet(), 'p-hans', 'attending' ) );
	}

	public function test_member_blocked_when_locked_unlinked_or_disabled_field() {
		$this->assertSame( 'locked', TDWP_Final_Sheet::attendance_permission( $this->sheet( 'locked' ), 'p-hans', 'attending' ) );
		$this->assertSame( 'not_linked', TDWP_Final_Sheet::attendance_permission( $this->sheet(), '', 'attending' ) );
		$this->assertSame( 'field_disabled', TDWP_Final_Sheet::attendance_permission( $this->sheet(), 'p-hans', 'last_longer' ) );
		$this->assertTrue( TDWP_Final_Sheet::attendance_permission( $this->sheet( 'open', true ), 'p-hans', 'last_longer' ) );
		$this->assertSame( 'invalid_field', TDWP_Final_Sheet::attendance_permission( $this->sheet(), 'p-hans', 'points' ) );
	}

	public function test_admin_may_edit_when_locked() {
		$this->assertTrue( TDWP_Final_Sheet::attendance_permission( $this->sheet( 'locked' ), '', 'attending', true ) );
	}

	public function test_rtec_diff_only_reports_changes() {
		$d = TDWP_Final_Sheet::rtec_diff( array( 'a', 'b' ), array( 'b', 'c', 'c' ) );
		$this->assertSame( array( 'c' ), $d['add'] );
		$this->assertSame( array( 'a' ), $d['remove'] );
		$d = TDWP_Final_Sheet::rtec_diff( array( 'a' ), array( 'a' ) );
		$this->assertSame( array(), $d['add'] );
		$this->assertSame( array(), $d['remove'] );
	}

	public function test_template_sanitizer() {
		$this->assertArrayHasKey( 'error', TDWP_Final_Sheet::sanitize_template( array( 'header' => array() ) ) );
		$this->assertArrayHasKey( 'error', TDWP_Final_Sheet::sanitize_template( array( 'row' => array( '@password' ) ) ) );
		$t = TDWP_Final_Sheet::sanitize_template(
			array(
				'header' => array( array( 'Name', array( 'x' ) ) ),
				'row'    => array( '@name', "=A1\n+1", true ),
				'footer' => 'nope',
			)
		);
		$this->assertSame( array( array( 'Name', '' ) ), $t['header'] );
		$this->assertSame( array( '@name', '=A1 +1', '1' ), $t['row'] );
		$this->assertSame( array(), $t['footer'] );
	}

	public function test_default_template_loads() {
		$t = TDWP_Final_Sheet::default_template();
		$this->assertContains( '@attending', $t['row'] );
		$this->assertArrayNotHasKey( 'error', TDWP_Final_Sheet::sanitize_template( $t ) );
	}

	public function test_settings_sanitizer() {
		$s = TDWP_Final_Sheet::sanitize_settings( array( 'base_chips' => '-5', 'guest_view' => '1', 'hidden_columns' => array( '7', 7, 'x' ), 'rtec_event_id' => '12' ) );
		$this->assertSame( 0, $s['base_chips'] );
		$this->assertTrue( $s['guest_view'] );
		$this->assertSame( array( 7, 0 ), $s['hidden_columns'] );
		$this->assertSame( 12, $s['rtec_event_id'] );
		$this->assertSame( 0, $s['tournament_cost'] );
		$this->assertSame( 200, $s['ll_cost'], 'Defaults to a positive LL cost' );
		$s = TDWP_Final_Sheet::sanitize_settings( array( 'tournament_cost' => '-1', 'll_cost' => '0' ) );
		$this->assertSame( 0, $s['tournament_cost'] );
		$this->assertSame( 0, $s['ll_cost'], 'Kept as-is so save can reject it' );
	}

	public function test_tiers_sanitizer() {
		$this->assertSame( "1: 50/30/20\n13: 40/27/20/13", TDWP_Final_Sheet::sanitize_tiers( " 1 : 50 / 30 / 20 \n<script>\n13: 40/27/20/13" ) );
		$this->assertStringStartsWith( '1: 50/30/20', TDWP_Final_Sheet::sanitize_tiers( 'garbage' ) );
		$s = TDWP_Final_Sheet::sanitize_settings( array( 'prize_pool' => '-5' ) );
		$this->assertSame( 0, $s['prize_pool'] );
	}
}
