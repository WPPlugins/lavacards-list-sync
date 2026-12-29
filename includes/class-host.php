<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A breaker's own WordPress site: the whole site is one account (0). Settings live in options,
 * WooCommerce is this site's own shop, and the Whatnot token is pasted into List & Sync.
 */
final class Lavacards_LS_Host_Site {
	const O_KEY = 'lavacards_ls_whatnot_key';   // encrypted Whatnot access token

	public function account() {
		return 0;
	}

	public function allowed( $uid ) {
		return class_exists( 'WooCommerce' );
	}

	public function can_use() {
		return current_user_can( 'manage_woocommerce' );
	}

	public function is_admin() {
		return current_user_can( 'manage_woocommerce' );
	}

	public function get( $uid, $key ) {
		return get_option( $key, '' );
	}

	public function put( $uid, $key, $value ) {
		update_option( $key, $value, false );
	}

	public function del( $uid, $key ) {
		delete_option( $key );
	}

	/**
	 * Seconds between scheduled checks: every minute. Sites can change it with the
	 * lavacards_ls_interval filter (for example to check less often); never below a minute.
	 */
	public function interval() {
		return max( 60, (int) apply_filters( 'lavacards_ls_interval', MINUTE_IN_SECONDS ) );
	}

	/** Run a check in the background now (after linking products). */
	public function soon() {
		Lavacards_LS_Site::run_soon();
	}

	/** The site is checked by the scheduled run once something is linked. */
	public function members() {
		return get_option( Lavacards_LS::K_ON ) ? array( 0 ) : array();
	}

	public function shops() {
		return array(
			'woo'     => 'Lavacards_LS_Woo',
			'whatnot' => 'Lavacards_LS_Whatnot',
		);
	}

	public function default_master( $uid ) {
		return 'woo';
	}

	public function currency() {
		return function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
	}

	public function remote_woo() {
		return false;
	}

	public function own_whatnot() {
		return true;
	}

	public function whatnot_key( $uid ) {
		$stored = (string) get_option( self::O_KEY, '' );
		return '' === $stored ? '' : $this->decrypt( $stored );
	}

	public function set_whatnot_key( $uid, $key ) {
		if ( '' === $key ) {
			delete_option( self::O_KEY );
		} else {
			update_option( self::O_KEY, $this->encrypt( $key ), false );
		}
	}

	public function whatnot_missing() {
		return 'Connect Whatnot in WooCommerce → List & Sync first.';
	}

	public function whatnot_fix() {
		return 'Paste a new token in WooCommerce → List & Sync.';
	}

	/* ---------------------------------------------------------------- encryption */

	private function key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|lava_sync', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public function encrypt( $plain ) {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'lsy1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $this->key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** Plain text, or '' if it can't be opened (for example after the site's salts changed). */
	public function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, 'lsy1:' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );
		return false === $plain ? '' : $plain;
	}
}
