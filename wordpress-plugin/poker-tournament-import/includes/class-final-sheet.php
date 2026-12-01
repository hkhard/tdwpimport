<?php
/**
 * Final Chip Sheet.
 *
 * An Excel-like sheet (evaluated client side with HyperFormula) that
 * distributes chips for the season final. Admins edit the template and
 * settings, members tick their own attendance, and registrations made via
 * "Registrations for the Events Calendar" (RTEC) mark players as attending.
 *
 * Storage:
 *   {prefix}tdwp_final_sheets            one row per sheet (template + settings)
 *   {prefix}tdwp_final_sheet_attendance  per sheet+player attendance state
 *   {prefix}tdwp_final_sheet_log         audit log of attendance changes
 *
 * The server never evaluates formulas; it only stores raw cell text.
 *
 * @package Poker_Tournament_Import
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-final-sheet-matcher.php';

class TDWP_Final_Sheet {

	const DB_VERSION   = '1';
	const REST_NS      = 'tdwp/v1';
	const CRON_HOOK    = 'tdwp_final_sheet_rtec_sync';
	const USER_META    = 'tdwp_player_uuid';
	const USER_MANUAL  = 'tdwp_player_uuid_manual';
	const FIELDS       = array( 'attending', 'last_longer' );

	/** @var TDWP_Final_Sheet|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'maybe_create_tables' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_shortcode( 'tdwp_final_sheet', array( $this, 'render_shortcode' ) );
		add_action( 'admin_menu', array( $this, 'add_admin_page' ), 30 );

		// RTEC integration: react immediately, and poll as a safety net
		// (RTEC deletes registrations in some paths without firing an action).
		add_action( 'rtec_after_registration_submit', array( $this, 'on_rtec_submit' ), 20, 1 );
		add_action( 'rtec_after_unregistration', array( $this, 'on_rtec_unregister' ), 20, 2 );
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( $this, 'sync_all_rtec' ) );
		add_action( 'init', array( $this, 'schedule_cron' ), 30 );

		// Re-match a user whenever their profile changes.
		add_action( 'profile_update', array( $this, 'clear_user_match' ) );
		add_action( 'user_register', array( $this, 'clear_user_match' ) );
	}

	/* ---------------------------------------------------------------------
	 * Schema
	 * ------------------------------------------------------------------- */

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'tdwp_final_sheet' . ( 'sheets' === $name ? 's' : '_' . $name );
	}

	public function maybe_create_tables() {
		if ( get_option( 'tdwp_final_sheet_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::create_tables();
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$sheets  = self::table( 'sheets' );
		$att     = self::table( 'attendance' );
		$log     = self::table( 'log' );

		dbDelta(
			"CREATE TABLE {$sheets} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				title VARCHAR(255) NOT NULL DEFAULT '',
				season_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				settings LONGTEXT NOT NULL,
				template LONGTEXT NOT NULL,
				rtec_snapshot LONGTEXT NOT NULL,
				version INT(11) UNSIGNED NOT NULL DEFAULT 1,
				status VARCHAR(20) NOT NULL DEFAULT 'open',
				updated_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY season_id (season_id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$att} (
				sheet_id BIGINT(20) UNSIGNED NOT NULL,
				player_uuid VARCHAR(64) NOT NULL,
				attending TINYINT(1) NOT NULL DEFAULT 0,
				last_longer TINYINT(1) NOT NULL DEFAULT 0,
				source VARCHAR(20) NOT NULL DEFAULT 'manual',
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (sheet_id,player_uuid)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$log} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				sheet_id BIGINT(20) UNSIGNED NOT NULL,
				player_uuid VARCHAR(64) NOT NULL,
				field VARCHAR(20) NOT NULL,
				value TINYINT(1) NOT NULL,
				source VARCHAR(20) NOT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY sheet_id (sheet_id)
			) {$charset};"
		);
		update_option( 'tdwp_final_sheet_db_version', self::DB_VERSION );
	}

	/* ---------------------------------------------------------------------
	 * Pure helpers (unit tested)
	 * ------------------------------------------------------------------- */

	public static function default_settings() {
		return array(
			'base_chips'          => 5000,
			'chip_factor'         => 25000,
			'season_tournaments'  => 0,
			'tournament_cost'     => 0,
			'll_cost'             => 200,
			'prize_pool'          => 0,
			'payout_tiers'        => "1: 50/30/20\n13: 40/27/20/13\n16: 35/25/18/13/9\n21: 30/22/17/13/10/8",
			'guest_view'          => false,
			'last_longer_enabled' => false,
			'hidden_columns'      => array(),
			'rtec_event_id'       => 0,
		);
	}

	public static function default_template() {
		$json = file_get_contents( __DIR__ . '/data/final-sheet-default-template.json' );
		$tpl  = json_decode( (string) $json, true );
		return is_array( $tpl ) ? $tpl : array( 'header' => array(), 'row' => array(), 'footer' => array() );
	}

	/**
	 * Validate and normalize settings from a request.
	 */
	public static function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::default_settings();
		$out['base_chips']          = isset( $input['base_chips'] ) ? max( 0, (int) $input['base_chips'] ) : $out['base_chips'];
		$out['tournament_cost']     = isset( $input['tournament_cost'] ) ? max( 0, (int) $input['tournament_cost'] ) : $out['tournament_cost'];
		$out['chip_factor']         = isset( $input['chip_factor'] ) ? max( 1, (int) $input['chip_factor'] ) : $out['chip_factor'];
		$out['season_tournaments']  = isset( $input['season_tournaments'] ) ? max( 0, (int) $input['season_tournaments'] ) : 0;
		$out['ll_cost']             = isset( $input['ll_cost'] ) ? (int) $input['ll_cost'] : $out['ll_cost'];
		$out['guest_view']          = ! empty( $input['guest_view'] );
		$out['last_longer_enabled'] = ! empty( $input['last_longer_enabled'] );
		$out['rtec_event_id']       = isset( $input['rtec_event_id'] ) ? absint( $input['rtec_event_id'] ) : 0;
		$out['prize_pool']          = isset( $input['prize_pool'] ) ? max( 0, (int) $input['prize_pool'] ) : 0;
		if ( isset( $input['payout_tiers'] ) ) {
			$out['payout_tiers'] = self::sanitize_tiers( (string) $input['payout_tiers'] );
		}
		$hidden                     = isset( $input['hidden_columns'] ) && is_array( $input['hidden_columns'] ) ? $input['hidden_columns'] : array();
		$out['hidden_columns']      = array_values( array_unique( array_map( 'absint', $hidden ) ) );
		return $out;
	}

	/**
	 * Keep only valid tier lines ("from: p1/p2/..."); fall back to the default.
	 */
	public static function sanitize_tiers( $text ) {
		$lines = array();
		foreach ( preg_split( '/[\r\n;]+/', $text ) as $line ) {
			if ( preg_match( '/^\s*(\d+)\s*[:=]\s*([\d.,]+(?:\s*\/\s*[\d.,]+)*)\s*$/', $line, $m ) ) {
				$lines[] = (int) $m[1] . ': ' . preg_replace( '/\s+/', '', $m[2] );
			}
		}
		$lines = array_slice( $lines, 0, 30 );
		return $lines ? implode( "\n", $lines ) : self::default_settings()['payout_tiers'];
	}

	/**
	 * Validate a template: {header: [[cell]], row: [cell], footer: [[cell]]}.
	 * Cells are scalars stored as strings; limits stop abuse.
	 *
	 * @return array|WP_Error-like array('error' => msg)
	 */
	public static function sanitize_template( $tpl ) {
		if ( ! is_array( $tpl ) || ! isset( $tpl['row'] ) || ! is_array( $tpl['row'] ) ) {
			return array( 'error' => 'Template must contain a player row.' );
		}
		$max_rows = 200;
		$max_cols = 52;
		$cell     = function ( $v ) {
			if ( is_bool( $v ) ) {
				return $v ? '1' : '0';
			}
			if ( null === $v || is_array( $v ) || is_object( $v ) ) {
				return '';
			}
			$v = (string) $v;
			$v = str_replace( array( "\r", "\n", "\t" ), ' ', $v );
			if ( function_exists( 'wp_check_invalid_utf8' ) ) {
				$v = wp_check_invalid_utf8( $v );
			}
			return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 2000 ) : substr( $v, 0, 2000 );
		};
		$rows = function ( $list ) use ( $cell, $max_rows, $max_cols ) {
			$list = is_array( $list ) ? array_slice( array_values( $list ), 0, $max_rows ) : array();
			return array_map(
				function ( $r ) use ( $cell, $max_cols ) {
					return is_array( $r ) ? array_map( $cell, array_slice( array_values( $r ), 0, $max_cols ) ) : array();
				},
				$list
			);
		};
		$row = array_map( $cell, array_slice( array_values( $tpl['row'] ), 0, $max_cols ) );
		$bad = array();
		foreach ( $row as $v ) {
			if ( preg_match( '/^@\s*([a-z_]+)\s*$/i', $v, $m ) && ! in_array( strtolower( $m[1] ), array( 'rank', 'name', 'tournaments', 'points', 'attending', 'last_longer' ), true ) ) {
				$bad[] = $v;
			}
		}
		if ( $bad ) {
			return array( 'error' => 'Unknown binding: ' . implode( ', ', $bad ) );
		}
		return array(
			'header' => $rows( $tpl['header'] ?? array() ),
			'row'    => $row,
			'footer' => $rows( $tpl['footer'] ?? array() ),
		);
	}

	/**
	 * Decide whether a user may change an attendance field.
	 *
	 * @param array  $sheet    Loaded sheet.
	 * @param string $my_uuid  The user's matched player uuid ('' if none).
	 * @param string $field    attending|last_longer.
	 * @param bool   $is_admin Admin may always edit.
	 * @return true|string     True or an error code.
	 */
	public static function attendance_permission( array $sheet, $my_uuid, $field, $is_admin = false ) {
		if ( ! in_array( $field, self::FIELDS, true ) ) {
			return 'invalid_field';
		}
		if ( 'last_longer' === $field && empty( $sheet['settings']['last_longer_enabled'] ) ) {
			return 'field_disabled';
		}
		if ( $is_admin ) {
			return true;
		}
		if ( 'open' !== $sheet['status'] ) {
			return 'locked';
		}
		if ( '' === (string) $my_uuid ) {
			return 'not_linked';
		}
		return true;
	}

	/**
	 * Diff two RTEC registration snapshots (lists of player uuids).
	 */
	public static function rtec_diff( array $before, array $after ) {
		$before = array_values( array_unique( $before ) );
		$after  = array_values( array_unique( $after ) );
		return array(
			'add'    => array_values( array_diff( $after, $before ) ),
			'remove' => array_values( array_diff( $before, $after ) ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Sheets
	 * ------------------------------------------------------------------- */

	private static function hydrate( $row ) {
		if ( ! $row ) {
			return null;
		}
		$row               = (array) $row;
		$row['id']         = (int) $row['id'];
		$row['season_id']  = (int) $row['season_id'];
		$row['version']    = (int) $row['version'];
		$row['settings']   = array_merge( self::default_settings(), (array) json_decode( $row['settings'], true ) );
		$row['template']   = json_decode( $row['template'], true );
		$row['rtec_snapshot'] = (array) json_decode( $row['rtec_snapshot'] ?: '[]', true );
		return $row;
	}

	public function get_sheet( $id ) {
		global $wpdb;
		$t = self::table( 'sheets' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ) );
	}

	public function list_sheets() {
		global $wpdb;
		$t = self::table( 'sheets' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$t} ORDER BY id DESC" );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public function create_sheet( $title, $season_id ) {
		global $wpdb;
		$wpdb->insert(
			self::table( 'sheets' ),
			array(
				'title'         => $title,
				'season_id'     => (int) $season_id,
				'settings'      => wp_json_encode( self::default_settings() ),
				'template'      => wp_json_encode( self::default_template() ),
				'rtec_snapshot' => '[]',
				'version'       => 1,
				'status'        => 'open',
				'updated_by'    => get_current_user_id(),
				'updated_at'    => current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/* ---------------------------------------------------------------------
	 * Players and matching
	 * ------------------------------------------------------------------- */

	/** All player posts as {uuid, name, email}. */
	public function all_players() {
		$cached = wp_cache_get( 'all_players', 'tdwp_final_sheet' );
		if ( false !== $cached ) {
			return $cached;
		}
		$posts = get_posts(
			array(
				'post_type'      => 'player',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $posts as $p ) {
			$uuid = (string) get_post_meta( $p->ID, 'player_uuid', true );
			if ( '' === $uuid ) {
				continue;
			}
			$out[] = array(
				'uuid'  => $uuid,
				'name'  => $p->post_title,
				'email' => (string) get_post_meta( $p->ID, 'player_email', true ),
			);
		}
		wp_cache_set( 'all_players', $out, 'tdwp_final_sheet', 300 );
		return $out;
	}

	public function clear_user_match( $user_id ) {
		if ( ! get_user_meta( $user_id, self::USER_MANUAL, true ) ) {
			delete_user_meta( $user_id, self::USER_META );
			delete_user_meta( $user_id, 'tdwp_player_match_status' );
		}
	}

	/**
	 * Player uuid for a WP user, matched automatically and cached in user meta.
	 */
	public function player_for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return '';
		}
		$uuid = (string) get_user_meta( $user_id, self::USER_META, true );
		if ( '' !== $uuid ) {
			return $uuid;
		}
		$status = get_user_meta( $user_id, 'tdwp_player_match_status', true );
		if ( $status && (int) get_user_meta( $user_id, 'tdwp_player_match_at', true ) > time() - HOUR_IN_SECONDS ) {
			return ''; // Recently tried and failed; don't re-scan on every request.
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		$result = TDWP_Final_Sheet_Matcher::match(
			array(
				'display_name' => $user->display_name,
				'nickname'     => get_user_meta( $user_id, 'nickname', true ),
				'user_login'   => $user->user_login,
				'first_name'   => get_user_meta( $user_id, 'first_name', true ),
				'last_name'    => get_user_meta( $user_id, 'last_name', true ),
				'user_email'   => $user->user_email,
			),
			$this->all_players()
		);
		update_user_meta( $user_id, 'tdwp_player_match_status', $result['status'] );
		update_user_meta( $user_id, 'tdwp_player_match_at', time() );
		if ( TDWP_Final_Sheet_Matcher::MATCHED === $result['status'] ) {
			update_user_meta( $user_id, self::USER_META, $result['uuid'] );
			return $result['uuid'];
		}
		return '';
	}

	/** Players on the sheet: season standings merged with attendance. */
	public function sheet_players( array $sheet ) {
		global $wpdb;
		$standings = array();
		if ( $sheet['season_id'] > 0 && class_exists( 'Poker_Series_Standings_Calculator' ) ) {
			$calc      = new Poker_Series_Standings_Calculator();
			// An uncached season run can be slow on big seasons; don't let the
			// PHP time limit kill the REST request before the result is cached.
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			$standings = (array) $calc->calculate_season_standings( $sheet['season_id'] );
		}
		$t = self::table( 'attendance' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE sheet_id = %d", $sheet['id'] ), ARRAY_A );
		$att  = array();
		foreach ( (array) $rows as $r ) {
			$att[ $r['player_uuid'] ] = $r;
		}
		$players = array();
		foreach ( $standings as $s ) {
			$uuid      = (string) $s['player_id'];
			$points    = isset( $s['season_points'] ) ? $s['season_points'] : ( $s['total_points'] ?? 0 );
			$players[] = array(
				'uuid'        => $uuid,
				'rank'        => (int) ( $s['rank'] ?? 0 ),
				'name'        => (string) ( $s['player_name'] ?? '' ),
				'tournaments' => (int) ( $s['tournaments_played'] ?? 0 ),
				'points'      => round( (float) $points, 2 ),
				'attending'   => isset( $att[ $uuid ] ) ? (int) $att[ $uuid ]['attending'] : 0,
				'last_longer' => isset( $att[ $uuid ] ) ? (int) $att[ $uuid ]['last_longer'] : 0,
				'source'      => isset( $att[ $uuid ] ) ? $att[ $uuid ]['source'] : '',
			);
		}
		return $players;
	}

	public function season_tournament_count( $season_id ) {
		if ( $season_id <= 0 ) {
			return 0;
		}
		return count(
			get_posts(
				array(
					'post_type'      => 'tournament',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_query
					'meta_query'     => array( array( 'key' => '_season_id', 'value' => $season_id ) ),
				)
			)
		);
	}

	/**
	 * Write one attendance field and log it.
	 */
	public function set_attendance( $sheet_id, $uuid, $field, $value, $source, $user_id ) {
		global $wpdb;
		$t     = self::table( 'attendance' );
		$value = $value ? 1 : 0;
		$now   = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$t} (sheet_id, player_uuid, {$field}, source, user_id, updated_at)
				 VALUES (%d, %s, %d, %s, %d, %s)
				 ON DUPLICATE KEY UPDATE {$field} = VALUES({$field}), source = VALUES(source), user_id = VALUES(user_id), updated_at = VALUES(updated_at)",
				$sheet_id,
				$uuid,
				$value,
				$source,
				$user_id,
				$now
			)
		);
		$wpdb->insert(
			self::table( 'log' ),
			array(
				'sheet_id'    => $sheet_id,
				'player_uuid' => $uuid,
				'field'       => $field,
				'value'       => $value,
				'source'      => $source,
				'user_id'     => $user_id,
				'created_at'  => $now,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * RTEC
	 * ------------------------------------------------------------------- */

	public static function rtec_available() {
		global $wpdb;
		$t = $wpdb->prefix . 'rtec_registrations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
	}

	/** Map RTEC registrations for an event to player uuids. */
	public function rtec_registered_players( $event_id, &$unmatched = null ) {
		global $wpdb;
		$unmatched = array();
		if ( $event_id <= 0 || ! self::rtec_available() ) {
			return array();
		}
		$t = $wpdb->prefix . 'rtec_registrations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, first_name, last_name, email FROM {$t} WHERE event_id = %d", $event_id ), ARRAY_A );
		$players = $this->all_players();
		$uuids   = array();
		foreach ( (array) $rows as $r ) {
			$uuid = (int) $r['user_id'] > 0 ? $this->player_for_user( (int) $r['user_id'] ) : '';
			if ( '' === $uuid ) {
				$full   = trim( $r['first_name'] . ' ' . $r['last_name'] );
				$result = TDWP_Final_Sheet_Matcher::match(
					array(
						'display_name' => $full,
						'nickname'     => $r['first_name'],
						'user_email'   => $r['email'],
					),
					$players
				);
				$uuid = TDWP_Final_Sheet_Matcher::MATCHED === $result['status'] ? $result['uuid'] : '';
			}
			if ( '' === $uuid ) {
				$unmatched[] = trim( $r['first_name'] . ' ' . $r['last_name'] ) . ' <' . $r['email'] . '>';
				continue;
			}
			$uuids[] = $uuid;
		}
		return array_values( array_unique( $uuids ) );
	}

	/**
	 * Apply RTEC changes since the last sync. Only *changes* are applied so a
	 * later manual tick still wins ("last change wins").
	 */
	public function sync_rtec( array $sheet ) {
		global $wpdb;
		$event_id = (int) $sheet['settings']['rtec_event_id'];
		if ( $event_id <= 0 ) {
			return array( 'add' => array(), 'remove' => array(), 'unmatched' => array() );
		}
		$now  = $this->rtec_registered_players( $event_id, $unmatched );
		$diff = self::rtec_diff( $sheet['rtec_snapshot'], $now );
		foreach ( $diff['add'] as $uuid ) {
			$this->set_attendance( $sheet['id'], $uuid, 'attending', 1, 'rtec', 0 );
		}
		foreach ( $diff['remove'] as $uuid ) {
			$this->set_attendance( $sheet['id'], $uuid, 'attending', 0, 'rtec', 0 );
		}
		$wpdb->update( self::table( 'sheets' ), array( 'rtec_snapshot' => wp_json_encode( $now ) ), array( 'id' => $sheet['id'] ) );
		update_option( 'tdwp_final_sheet_unmatched_' . $sheet['id'], $unmatched, false );
		$diff['unmatched'] = $unmatched;
		return $diff;
	}

	private function sync_event( $event_id ) {
		foreach ( $this->list_sheets() as $sheet ) {
			if ( (int) $sheet['settings']['rtec_event_id'] === (int) $event_id ) {
				$this->sync_rtec( $sheet );
			}
		}
	}

	public function on_rtec_submit( $submission ) {
		$data = is_object( $submission ) && method_exists( $submission, 'get_data' ) ? $submission->get_data() : array();
		if ( ! empty( $data['event_id'] ) ) {
			$this->sync_event( (int) $data['event_id'] );
		}
	}

	public function on_rtec_unregister( $ids, $event_id = 0 ) {
		if ( $event_id ) {
			$this->sync_event( (int) $event_id );
		}
	}

	public function sync_all_rtec() {
		foreach ( $this->list_sheets() as $sheet ) {
			if ( 'open' === $sheet['status'] && $sheet['settings']['rtec_event_id'] > 0 ) {
				$this->sync_rtec( $sheet );
			}
		}
	}

	public function cron_schedules( $schedules ) {
		if ( ! isset( $schedules['tdwp_5min'] ) ) {
			$schedules['tdwp_5min'] = array( 'interval' => 300, 'display' => 'Every 5 minutes' );
		}
		return $schedules;
	}

	public function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'tdwp_5min', self::CRON_HOOK );
		}
	}

	/* ---------------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------------- */

	public function register_routes() {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			self::REST_NS,
			'/final-sheets',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'rest_list' ), 'permission_callback' => $admin ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'rest_create' ), 'permission_callback' => $admin ),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/final-sheets/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'rest_get' ), 'permission_callback' => '__return_true' ),
				array( 'methods' => 'POST', 'callback' => array( $this, 'rest_save' ), 'permission_callback' => $admin ),
				array( 'methods' => 'DELETE', 'callback' => array( $this, 'rest_delete' ), 'permission_callback' => $admin ),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/final-sheets/(?P<id>\d+)/attendance',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_attendance' ),
				'permission_callback' => 'is_user_logged_in',
			)
		);
		register_rest_route(
			self::REST_NS,
			'/final-sheets/(?P<id>\d+)/sync',
			array( 'methods' => 'POST', 'callback' => array( $this, 'rest_sync' ), 'permission_callback' => $admin )
		);
		register_rest_route(
			self::REST_NS,
			'/final-sheets/link-user',
			array( 'methods' => 'POST', 'callback' => array( $this, 'rest_link_user' ), 'permission_callback' => $admin )
		);
	}

	public function rest_list() {
		return rest_ensure_response(
			array_map(
				function ( $s ) {
					return array( 'id' => $s['id'], 'title' => $s['title'], 'season_id' => $s['season_id'], 'status' => $s['status'] );
				},
				$this->list_sheets()
			)
		);
	}

	public function rest_create( WP_REST_Request $req ) {
		$title = sanitize_text_field( (string) $req->get_param( 'title' ) );
		$id    = $this->create_sheet( '' === $title ? __( 'Final', 'poker-tournament-import' ) : $title, absint( $req->get_param( 'season_id' ) ) );
		return rest_ensure_response( array( 'id' => $id ) );
	}

	public function rest_delete( WP_REST_Request $req ) {
		global $wpdb;
		$id = absint( $req['id'] );
		$wpdb->delete( self::table( 'sheets' ), array( 'id' => $id ) );
		$wpdb->delete( self::table( 'attendance' ), array( 'sheet_id' => $id ) );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/** Payload used by both the admin editor and the public view. */
	public function payload( array $sheet ) {
		$is_admin = current_user_can( 'manage_options' );
		$user_id  = get_current_user_id();
		$my_uuid  = $this->player_for_user( $user_id );
		$players  = $this->sheet_players( $sheet );
		$attending = 0;
		foreach ( $players as &$p ) {
			$p['is_me'] = '' !== $my_uuid && $p['uuid'] === $my_uuid;
			$attending += $p['attending'];
			if ( ! $is_admin ) {
				unset( $p['source'] );
			}
		}
		unset( $p );

		$season_title = $sheet['season_id'] ? get_the_title( $sheet['season_id'] ) : '';
		$settings     = $sheet['settings'];
		if ( ! $is_admin ) {
			$settings = array(
				'last_longer_enabled' => $settings['last_longer_enabled'],
				'hidden_columns'      => $settings['hidden_columns'],
				'payout_tiers'        => $settings['payout_tiers'],
			);
		}
		$out = array(
			'id'           => $sheet['id'],
			'title'        => $sheet['title'],
			'season_id'    => $sheet['season_id'],
			'season_title' => $season_title,
			'status'       => $sheet['status'],
			'version'      => $sheet['version'],
			'settings'     => $settings,
			'template'     => $sheet['template'],
			'players'      => $players,
			'names'        => array(
				'BASE_CHIPS'         => (int) $sheet['settings']['base_chips'],
				'TOURNAMENT_COST'    => (int) $sheet['settings']['tournament_cost'],
				'LL_COST'            => (int) $sheet['settings']['ll_cost'],
				'PRIZE_POOL'         => (int) $sheet['settings']['prize_pool'],
				'CHIP_FACTOR'        => (int) $sheet['settings']['chip_factor'],
				'SEASON_TOURNAMENTS' => (int) $sheet['settings']['season_tournaments'] > 0 ? (int) $sheet['settings']['season_tournaments'] : $this->season_tournament_count( $sheet['season_id'] ),
				'PLAYER_COUNT'       => count( $players ),
				'ATTENDING_COUNT'    => $attending,
			),
			'me'           => array(
				'logged_in'   => $user_id > 0,
				'player_uuid' => $my_uuid,
				'on_sheet'    => in_array( $my_uuid, wp_list_pluck( $players, 'uuid' ), true ),
				'is_admin'    => $is_admin,
			),
		);
		if ( $is_admin ) {
			$out['unmatched'] = (array) get_option( 'tdwp_final_sheet_unmatched_' . $sheet['id'], array() );
			$out['rtec']      = self::rtec_available();
		}
		return $out;
	}

	public function rest_get( WP_REST_Request $req ) {
		$sheet = $this->get_sheet( absint( $req['id'] ) );
		if ( ! $sheet ) {
			return new WP_Error( 'not_found', __( 'Sheet not found.', 'poker-tournament-import' ), array( 'status' => 404 ) );
		}
		if ( ! is_user_logged_in() && empty( $sheet['settings']['guest_view'] ) ) {
			return new WP_Error( 'login_required', __( 'Please log in to view this sheet.', 'poker-tournament-import' ), array( 'status' => 401 ) );
		}
		try {
			return rest_ensure_response( $this->payload( $sheet ) );
		} catch ( \Throwable $e ) {
			// Return JSON instead of WordPress' HTML "critical error" page.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'TDWP Final Sheet ' . POKER_TOURNAMENT_IMPORT_VERSION . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
			return new WP_Error( 'final_sheet_error', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	public function rest_save( WP_REST_Request $req ) {
		global $wpdb;
		$sheet = $this->get_sheet( absint( $req['id'] ) );
		if ( ! $sheet ) {
			return new WP_Error( 'not_found', 'Sheet not found.', array( 'status' => 404 ) );
		}
		if ( (int) $req->get_param( 'version' ) !== $sheet['version'] ) {
			return new WP_Error( 'conflict', __( 'Someone else saved this sheet. Reload to get the latest version.', 'poker-tournament-import' ), array( 'status' => 409 ) );
		}
		$template = self::sanitize_template( $req->get_param( 'template' ) );
		if ( isset( $template['error'] ) ) {
			return new WP_Error( 'invalid_template', $template['error'], array( 'status' => 400 ) );
		}
		$settings = self::sanitize_settings( $req->get_param( 'settings' ) );
		if ( $settings['ll_cost'] <= 0 ) {
			return new WP_Error( 'invalid_ll_cost', __( 'Last Longer cost must be more than 0.', 'poker-tournament-import' ), array( 'status' => 400 ) );
		}
		$status = in_array( $req->get_param( 'status' ), array( 'open', 'locked' ), true ) ? $req->get_param( 'status' ) : $sheet['status'];
		$wpdb->update(
			self::table( 'sheets' ),
			array(
				'title'      => sanitize_text_field( (string) $req->get_param( 'title' ) ),
				'season_id'  => absint( $req->get_param( 'season_id' ) ),
				'settings'   => wp_json_encode( $settings ),
				'template'   => wp_json_encode( $template ),
				'status'     => $status,
				'version'    => $sheet['version'] + 1,
				'updated_by' => get_current_user_id(),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $sheet['id'], 'version' => $sheet['version'] )
		);
		$sheet = $this->get_sheet( $sheet['id'] );
		if ( (int) $sheet['settings']['rtec_event_id'] > 0 ) {
			$this->sync_rtec( $sheet );
		}
		return rest_ensure_response( $this->payload( $this->get_sheet( $sheet['id'] ) ) );
	}

	public function rest_attendance( WP_REST_Request $req ) {
		$sheet = $this->get_sheet( absint( $req['id'] ) );
		if ( ! $sheet ) {
			return new WP_Error( 'not_found', 'Sheet not found.', array( 'status' => 404 ) );
		}
		$is_admin = current_user_can( 'manage_options' );
		$field    = sanitize_key( (string) $req->get_param( 'field' ) );
		$user_id  = get_current_user_id();
		// Members can only ever change their own row; the row comes from the
		// server-side match, never from the request.
		$uuid = $this->player_for_user( $user_id );
		if ( $is_admin && $req->get_param( 'player_uuid' ) ) {
			$uuid = sanitize_text_field( (string) $req->get_param( 'player_uuid' ) );
		}
		$allowed = self::attendance_permission( $sheet, $uuid, $field, $is_admin );
		if ( true !== $allowed ) {
			return new WP_Error( $allowed, __( 'You cannot change this attendance.', 'poker-tournament-import' ), array( 'status' => 403 ) );
		}
		$players = wp_list_pluck( $this->sheet_players( $sheet ), 'uuid' );
		if ( ! in_array( $uuid, $players, true ) ) {
			return new WP_Error( 'not_on_sheet', __( 'You are not on this season\'s standings.', 'poker-tournament-import' ), array( 'status' => 403 ) );
		}
		$this->set_attendance( $sheet['id'], $uuid, $field, (bool) $req->get_param( 'value' ), $is_admin && $uuid !== $this->player_for_user( $user_id ) ? 'admin' : 'manual', $user_id );
		return rest_ensure_response( $this->payload( $sheet ) );
	}

	public function rest_sync( WP_REST_Request $req ) {
		$sheet = $this->get_sheet( absint( $req['id'] ) );
		if ( ! $sheet ) {
			return new WP_Error( 'not_found', 'Sheet not found.', array( 'status' => 404 ) );
		}
		// A manual resync re-applies the full registration list.
		$sheet['rtec_snapshot'] = array();
		$diff                   = $this->sync_rtec( $sheet );
		return rest_ensure_response( array( 'sync' => $diff, 'sheet' => $this->payload( $this->get_sheet( $sheet['id'] ) ) ) );
	}

	public function rest_link_user( WP_REST_Request $req ) {
		$user_id = absint( $req->get_param( 'user_id' ) );
		$uuid    = sanitize_text_field( (string) $req->get_param( 'player_uuid' ) );
		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'invalid_user', 'Unknown user.', array( 'status' => 400 ) );
		}
		if ( '' === $uuid ) {
			delete_user_meta( $user_id, self::USER_MANUAL );
			$this->clear_user_match( $user_id );
		} else {
			update_user_meta( $user_id, self::USER_META, $uuid );
			update_user_meta( $user_id, self::USER_MANUAL, 1 );
		}
		return rest_ensure_response( array( 'user_id' => $user_id, 'player_uuid' => $uuid ) );
	}

	/* ---------------------------------------------------------------------
	 * UI
	 * ------------------------------------------------------------------- */

	private function enqueue_common() {
		wp_enqueue_script( 'tdwp-hyperformula', POKER_TOURNAMENT_IMPORT_PLUGIN_URL . 'assets/vendor/hyperformula/hyperformula.full.min.js', array(), '3.5.0', true );
		wp_enqueue_script( 'tdwp-final-sheet-engine', POKER_TOURNAMENT_IMPORT_PLUGIN_URL . 'assets/js/final-sheet-engine.js', array( 'tdwp-hyperformula' ), POKER_TOURNAMENT_IMPORT_VERSION, true );
		wp_enqueue_script( 'tdwp-final-sheet-view', POKER_TOURNAMENT_IMPORT_PLUGIN_URL . 'assets/js/final-sheet-view.js', array( 'tdwp-final-sheet-engine' ), POKER_TOURNAMENT_IMPORT_VERSION, true );
		wp_enqueue_style( 'tdwp-final-sheet', POKER_TOURNAMENT_IMPORT_PLUGIN_URL . 'assets/css/final-sheet.css', array(), POKER_TOURNAMENT_IMPORT_VERSION );
		wp_localize_script(
			'tdwp-final-sheet-view',
			'tdwpFinalSheet',
			array(
				'restUrl' => esc_url_raw( rest_url( self::REST_NS . '/final-sheets' ) ),
				// Plain-permalink fallback used when /wp-json/ returns HTML.
				'restRouteUrl' => esc_url_raw( add_query_arg( 'rest_route', '/' . self::REST_NS . '/final-sheets__PATH__', home_url( '/index.php' ) ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'attending'   => __( 'Attending', 'poker-tournament-import' ),
					'lastLonger'  => __( 'Last longer', 'poker-tournament-import' ),
					'locked'      => __( 'Attendance is closed.', 'poker-tournament-import' ),
					'notLinked'   => __( 'Your account is not linked to a player. Contact an admin.', 'poker-tournament-import' ),
					'notOnSheet'  => __( 'You are not in this season\'s standings.', 'poker-tournament-import' ),
					'loginToTick' => __( 'Log in to register your attendance.', 'poker-tournament-import' ),
					'nobody'      => __( 'No one has registered yet.', 'poker-tournament-import' ),
					'saveFailed'  => __( 'Could not save. Please try again.', 'poker-tournament-import' ),
				),
			)
		);
	}

	public function render_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'tdwp_final_sheet' );
		$id   = absint( $atts['id'] );
		if ( ! $id ) {
			return '';
		}
		$this->enqueue_common();
		return '<div class="tdwp-final-sheet" data-sheet-id="' . esc_attr( $id ) . '" data-mode="view"><p class="tdwp-fs-loading">' . esc_html__( 'Loading…', 'poker-tournament-import' ) . '</p></div>';
	}

	public function add_admin_page() {
		$hook = add_submenu_page(
			'poker-tournament-import',
			__( 'Final Chips', 'poker-tournament-import' ),
			__( 'Final Chips', 'poker-tournament-import' ),
			'manage_options',
			'tdwp-final-sheet',
			array( $this, 'render_admin_page' )
		);
		add_action(
			'admin_enqueue_scripts',
			function ( $current ) use ( $hook ) {
				if ( $current !== $hook ) {
					return;
				}
				$this->enqueue_common();
				wp_enqueue_script( 'tdwp-final-sheet-admin', POKER_TOURNAMENT_IMPORT_PLUGIN_URL . 'assets/js/final-sheet-admin.js', array( 'tdwp-final-sheet-view' ), POKER_TOURNAMENT_IMPORT_VERSION, true );
				$seasons = get_posts( array( 'post_type' => 'tournament_season', 'posts_per_page' => -1, 'post_status' => 'publish', 'orderby' => 'date', 'order' => 'DESC' ) );
				$events  = post_type_exists( 'tribe_events' ) ? get_posts( array( 'post_type' => 'tribe_events', 'posts_per_page' => 100, 'post_status' => 'publish', 'orderby' => 'date', 'order' => 'DESC' ) ) : array();
				wp_localize_script(
					'tdwp-final-sheet-admin',
					'tdwpFinalSheetAdmin',
					array(
						'seasons' => array_map( function ( $p ) { return array( 'id' => $p->ID, 'title' => $p->post_title ); }, $seasons ),
						'events'  => array_map( function ( $p ) { return array( 'id' => $p->ID, 'title' => $p->post_title ); }, $events ),
						'players' => $this->all_players(),
						'defaultTemplate' => self::default_template(),
						'users'   => array_map(
							function ( $u ) {
								return array( 'id' => $u->ID, 'name' => $u->display_name, 'email' => $u->user_email, 'player_uuid' => (string) get_user_meta( $u->ID, self::USER_META, true ), 'manual' => (bool) get_user_meta( $u->ID, self::USER_MANUAL, true ) );
							},
							get_users( array( 'number' => 500, 'fields' => array( 'ID', 'display_name', 'user_email' ) ) )
						),
					)
				);
			}
		);
	}

	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Final Chips', 'poker-tournament-import' ) . '</h1>';
		echo '<div id="tdwp-final-sheet-admin" class="tdwp-final-sheet" data-mode="admin"><p>' . esc_html__( 'Loading…', 'poker-tournament-import' ) . '</p></div></div>';
	}
}
