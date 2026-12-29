<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List & Sync core, shared by the app module (app.lava.cards, one account per member) and the
 * WordPress plugin (a breaker's own WooCommerce site, one account for the site). Everything that
 * differs between the two lives in the host object set with Lavacards_LS::set_host():
 *   storage (user meta or site options), who may use it, which accounts the minute run checks,
 *   which shop classes exist, where the Whatnot key comes from, and encryption.
 */
final class Lavacards_LS {
	const O_TICK  = 'lavacards_ls_tick';       // secret for the cron URL
	const O_LAST  = 'lavacards_ls_last_run';   // unix time of the last finished run over all accounts
	const O_LOCK  = 'lavacards_ls_running';
	const K_SET   = 'lavacards_ls_settings';   // account: master shop, per-shop rules
	const K_STATE = 'lavacards_ls_state';      // account: per-shop order watermarks and seen orders
	const K_ERR   = 'lavacards_ls_errors';     // account: last problem per shop
	const K_ON    = 'lavacards_ls_on';         // account flag: has links, so the minute run checks it
	const K_RUN   = 'lavacards_ls_checked';    // account: unix time of its last check
	const CRON    = 'lavacards_ls_run';

	/** @var object */
	private static $host;

	public static function set_host( $host ) {
		self::$host = $host;
	}

	public static function host() {
		return self::$host;
	}

	/* ================================================================ host pass-throughs */

	/** The account the current request acts for (member id in the app, 0 on a breaker's site). */
	public static function account() {
		return (int) self::$host->account();
	}

	public static function allowed( $uid ) {
		return (bool) self::$host->allowed( $uid );
	}

	public static function get( $uid, $key ) {
		return self::$host->get( $uid, $key );
	}

	public static function put( $uid, $key, $value ) {
		self::$host->put( $uid, $key, $value );
	}

	public static function del( $uid, $key ) {
		self::$host->del( $uid, $key );
	}

	/** shop key => class name. */
	public static function shops() {
		return self::$host->shops();
	}

	public static function shop_label( $shop ) {
		$l = array(
			'woo'     => 'WooCommerce',
			'whatnot' => 'Whatnot',
			'ebay'    => 'eBay',
		);
		return $l[ $shop ] ?? $shop;
	}

	public static function encrypt( $plain ) {
		return self::$host->encrypt( (string) $plain );
	}

	public static function decrypt( $stored ) {
		return self::$host->decrypt( (string) $stored );
	}

	/* ================================================================ settings */

	/** Each shop's rule. Price rules (where included) add their fields through the lavacards_ls_default_rule filter. */
	public static function default_rule() {
		return (array) apply_filters(
			'lavacards_ls_default_rule',
			array(
				'buffer' => 0,      // units held back from this shop
			)
		);
	}

	public static function settings( $uid ) {
		$s = self::get( $uid, self::K_SET );
		$s = is_array( $s ) ? $s : array();
		$s = wp_parse_args(
			$s,
			array(
				'master'   => '',
				'currency' => self::$host->currency(),
				'rules'    => array(),
			)
		);
		if ( ! isset( self::shops()[ $s['master'] ] ) ) {
			$s['master'] = self::$host->default_master( $uid );
		}
		foreach ( array_keys( self::shops() ) as $shop ) {
			$r                   = isset( $s['rules'][ $shop ] ) && is_array( $s['rules'][ $shop ] ) ? $s['rules'][ $shop ] : array();
			$s['rules'][ $shop ] = wp_parse_args( $r, self::default_rule() );
		}
		return $s;
	}

	public static function save_settings( $uid, $s ) {
		self::put( $uid, self::K_SET, $s );
	}

	public static function state( $uid ) {
		$st = self::get( $uid, self::K_STATE );
		return is_array( $st ) ? $st : array();
	}

	public static function save_state( $uid, $st ) {
		self::put( $uid, self::K_STATE, $st );
	}

	public static function errors( $uid ) {
		$e = self::get( $uid, self::K_ERR );
		return is_array( $e ) ? $e : array();
	}

	/**
	 * Remember a shop's current problem ('' clears it). Logs only when the message changes,
	 * so a token that stays broken doesn't fill the activity log every minute.
	 */
	public static function set_error( $uid, $shop, $msg ) {
		$e   = self::errors( $uid );
		$old = $e[ $shop ] ?? '';
		if ( $old === $msg ) {
			return;
		}
		if ( '' === $msg ) {
			unset( $e[ $shop ] );
			Lavacards_LS_Store::log( $uid, 0, 'ok', $shop, self::shop_label( $shop ) . ' is working again.' );
		} else {
			$e[ $shop ] = $msg;
			Lavacards_LS_Store::log( $uid, 0, 'error', $shop, $msg );
		}
		self::put( $uid, self::K_ERR, $e );
	}

	/* ================================================================ the minute run */

	public static function schedules( $s ) {
		$s['lavacards_ls_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (List & Sync)',
		);
		return $s;
	}

	/** Seconds between scheduled checks (the app: every minute; the free plugin: hourly). */
	public static function interval() {
		$h = self::host();
		return method_exists( $h, 'interval' ) ? max( 60, (int) $h->interval() ) : 60;
	}

	public static function tick_secret() {
		$t = (string) get_option( self::O_TICK );
		if ( strlen( $t ) < 20 ) {
			$t = strtolower( wp_generate_password( 32, false ) );
			update_option( self::O_TICK, $t, false );
		}
		return $t;
	}

	public static function tick_url() {
		return add_query_arg( 'lavacards_ls_tick', self::tick_secret(), home_url( '/' ) );
	}

	/** The cron URL (cron-job.org or the host's cron, every minute): runs a check, says "ok". */
	public static function maybe_tick() {
		if ( ! isset( $_GET['lavacards_ls_tick'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$given = sanitize_text_field( wp_unslash( $_GET['lavacards_ls_tick'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		nocache_headers();
		header( 'X-Cache-Enabled: False' );
		header( 'Content-Type: text/plain; charset=utf-8' );
		if ( ! hash_equals( self::tick_secret(), $given ) ) {
			status_header( 403 );
			echo 'no';
			exit;
		}
		ignore_user_abort( true );
		$n = Lavacards_LS_Engine::run_all();
		echo 'ok ' . (int) $n;
		exit;
	}
}
