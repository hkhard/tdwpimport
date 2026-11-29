<?php
/**
 * Final Chip Sheet: WordPress user -> player matcher.
 *
 * Pure matching logic (no DB) so it can be unit tested. Order:
 *   1. Short name (player post title, e.g. "Hans KH") against the user's
 *      display name, nickname, login and "first last" name.
 *   2. Email (player_email meta) against the user's email.
 * Ambiguous results (more than one candidate) are reported, never guessed.
 *
 * @package Poker_Tournament_Import
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDWP_Final_Sheet_Matcher {

	const MATCHED   = 'matched';
	const AMBIGUOUS = 'ambiguous';
	const NONE      = 'none';

	/**
	 * Normalize a name for comparison: trim, lowercase, strip accents,
	 * collapse whitespace and drop punctuation except letters/digits/space.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function normalize( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		$map  = array(
			'å' => 'a', 'ä' => 'a', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a',
			'ö' => 'o', 'ø' => 'o', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o',
			'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
			'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
			'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
			'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss', 'æ' => 'ae',
		);
		$name = strtr( $name, $map );
		$name = preg_replace( '/[^a-z0-9 ]+/u', ' ', $name );
		$name = preg_replace( '/\s+/', ' ', $name );
		return trim( $name );
	}

	/**
	 * Match one user against a list of players.
	 *
	 * @param array $user    { display_name, nickname, user_login, first_name, last_name, user_email }.
	 * @param array $players List of { uuid, name, email }.
	 * @return array { status, uuid, candidates }
	 */
	public static function match( array $user, array $players ) {
		$user_names = array();
		foreach ( array( 'display_name', 'nickname', 'user_login' ) as $key ) {
			if ( ! empty( $user[ $key ] ) ) {
				$user_names[] = self::normalize( $user[ $key ] );
			}
		}
		$full = trim( ( $user['first_name'] ?? '' ) . ' ' . ( $user['last_name'] ?? '' ) );
		if ( '' !== $full ) {
			$user_names[] = self::normalize( $full );
		}
		$user_names = array_values( array_unique( array_filter( $user_names ) ) );

		// 1. Short name.
		$by_name = array();
		foreach ( $players as $player ) {
			$pname = self::normalize( $player['name'] ?? '' );
			if ( '' !== $pname && in_array( $pname, $user_names, true ) ) {
				$by_name[ $player['uuid'] ] = true;
			}
		}
		if ( 1 === count( $by_name ) ) {
			return array( 'status' => self::MATCHED, 'uuid' => (string) key( $by_name ), 'candidates' => array_keys( $by_name ) );
		}

		// 2. Email (also used to break a name tie).
		$email = strtolower( trim( $user['user_email'] ?? '' ) );
		if ( '' !== $email ) {
			$by_email = array();
			foreach ( $players as $player ) {
				if ( '' !== ( $player['email'] ?? '' ) && strtolower( trim( $player['email'] ) ) === $email ) {
					$by_email[ $player['uuid'] ] = true;
				}
			}
			if ( count( $by_name ) > 1 ) {
				$both = array_intersect_key( $by_name, $by_email );
				if ( 1 === count( $both ) ) {
					return array( 'status' => self::MATCHED, 'uuid' => (string) key( $both ), 'candidates' => array_keys( $by_name ) );
				}
			} elseif ( 1 === count( $by_email ) ) {
				return array( 'status' => self::MATCHED, 'uuid' => (string) key( $by_email ), 'candidates' => array_keys( $by_email ) );
			} elseif ( count( $by_email ) > 1 ) {
				return array( 'status' => self::AMBIGUOUS, 'uuid' => '', 'candidates' => array_keys( $by_email ) );
			}
		}

		if ( count( $by_name ) > 1 ) {
			return array( 'status' => self::AMBIGUOUS, 'uuid' => '', 'candidates' => array_keys( $by_name ) );
		}
		return array( 'status' => self::NONE, 'uuid' => '', 'candidates' => array() );
	}
}
