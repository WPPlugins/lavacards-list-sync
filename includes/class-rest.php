<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The tab talks to these. Every route is for the logged-in member's own data only. */
final class Lavacards_LS_Rest {
	const NS = 'lavacards-list-sync/v1';

	public static function routes() {
		$r = array(
			'state'    => array( 'GET', 'state' ),
			'settings' => array( 'POST', 'settings' ),
			'catalog'  => array( 'GET', 'catalog' ),
			'link'     => array( 'POST', 'link' ),
			'unlink'   => array( 'POST', 'unlink' ),
			'used'     => array( 'POST', 'used' ),
			'run'      => array( 'POST', 'run' ),
			'item'     => array( 'GET', 'item' ),
			'hold'     => array( 'POST', 'hold' ),
		);
		if ( Lavacards_LS::host()->remote_woo() ) {   // app: the member connects their shop with a REST key
			$r['woo']     = array( 'POST', 'woo' );
			$r['woo-off'] = array( 'POST', 'woo_off' );
		}
		if ( Lavacards_LS::host()->own_whatnot() ) {  // plugin: the site keeps its own Whatnot key
			$r['whatnot']     = array( 'POST', 'whatnot' );
			$r['whatnot-off'] = array( 'POST', 'whatnot_off' );
		}
		foreach ( $r as $path => $def ) {
			register_rest_route(
				self::NS,
				'/' . $path,
				array(
					'methods'             => $def[0],
					'callback'            => array( __CLASS__, $def[1] ),
					'permission_callback' => array( __CLASS__, 'can' ),
				)
			);
		}
	}

	public static function can() {
		return is_user_logged_in() && Lavacards_LS::host()->can_use();
	}

	private static function uid() {
		return Lavacards_LS::account();
	}

	/* ---------------------------------------------------------------- reading */

	/** Everything the tab shows. */
	public static function state_for( $uid ) {
		$set    = Lavacards_LS::settings( $uid );
		$errors = Lavacards_LS::errors( $uid );
		$links  = array();
		foreach ( Lavacards_LS_Store::links( $uid ) as $l ) {
			$refs = array();
			foreach ( $l['refs'] as $shop => $r ) {
				$refs[ $shop ] = array(
					'ref'    => $r['ref'],
					'qty'    => $r['qty'],
					'price'  => $r['price'],
					'note'   => $r['note'],
					'synced' => $r['synced'] ? (int) strtotime( $r['synced'] . ' UTC' ) : 0,
				);
			}
			$links[] = array(
				'id'        => $l['id'],
				'title'     => $l['title'],
				'sku'       => $l['sku'],
				'qty'       => $l['master_qty'],
				'price'     => $l['master_price'],
				'waiting'   => $l['pending'] + $l['inflight'],
				'dirty'     => $l['dirty'],
				'overrides' => (object) $l['overrides'],
				'refs'      => (object) $refs,
			);
		}
		$shops = array();
		foreach ( Lavacards_LS::shops() as $shop => $cls ) {
			list( $ok, $why ) = $cls::ready( $uid );
			$shops[ $shop ]   = array(
				'label'     => Lavacards_LS::shop_label( $shop ),
				'connected' => $ok,
				'why'       => $why,
				'error'     => $errors[ $shop ] ?? '',
			);
			if ( method_exists( $cls, 'info' ) ) {
				$shops[ $shop ] += (array) $cls::info( $uid );
			}
		}
		$admin = Lavacards_LS::host()->is_admin();
		$last  = (int) get_option( Lavacards_LS::O_LAST );
		return array(
			'settings' => $set,
			'shops'    => $shops,
			'links'    => $links,
			'log'      => Lavacards_LS_Store::logs( $uid ),
			'checked'  => (int) Lavacards_LS::get( $uid, Lavacards_LS::K_RUN ),
			'now'      => time(),
			'every'    => Lavacards_LS::interval(),
			'admin'    => $admin ? array(
				'tick' => Lavacards_LS::tick_url(),
				'last' => $last,
			) : null,
		);
	}

	public static function state() {
		return rest_ensure_response( self::state_for( self::uid() ) );
	}

	/** One page of a shop for the linker. */
	public static function catalog( WP_REST_Request $req ) {
		$uid  = self::uid();
		$shop = (string) $req->get_param( 'shop' );
		$cls  = Lavacards_LS::shops()[ $shop ] ?? null;
		if ( ! $cls ) {
			return new WP_Error( 'shop', 'Unknown shop.', array( 'status' => 400 ) );
		}
		list( $ok, $why ) = $cls::ready( $uid );
		if ( ! $ok ) {
			return new WP_Error( 'shop', $why, array( 'status' => 400 ) );
		}
		$page = $cls::catalog_page( $uid, (string) $req->get_param( 'page' ) );
		if ( is_wp_error( $page ) ) {
			return new WP_Error( 'shop', $page->get_error_message(), array( 'status' => 502 ) );
		}
		foreach ( $page['items'] as &$it ) {
			$it['linked'] = (bool) Lavacards_LS_Store::link_by_ref( $uid, $shop, $it['ref'] );
		}
		return rest_ensure_response( $page );
	}

	/* ---------------------------------------------------------------- changing */

	public static function settings( WP_REST_Request $req ) {
		$uid  = self::uid();
		$set  = Lavacards_LS::settings( $uid );
		$in   = (array) $req->get_json_params();
		$was  = $set['master'];
		$mark = array();
		if ( isset( $in['master'] ) && isset( Lavacards_LS::shops()[ $in['master'] ] ) ) {
			$set['master'] = $in['master'];
		}
		if ( isset( $in['rules'] ) && is_array( $in['rules'] ) ) {
			foreach ( Lavacards_LS::shops() as $shop => $cls ) {
				if ( ! isset( $in['rules'][ $shop ] ) || ! is_array( $in['rules'][ $shop ] ) ) {
					continue;
				}
				$r   = $in['rules'][ $shop ];
				$old = $set['rules'][ $shop ];
				$new = array_merge( $old, array( 'buffer' => max( 0, min( 999, (int) ( $r['buffer'] ?? 0 ) ) ) ) );
				if ( $new['buffer'] !== (int) $old['buffer'] ) {
					$mark['dirty'] = 1;
				}
				$set['rules'][ $shop ] = $new;
			}
		}
		if ( $set['master'] !== $was ) {
			$mark['dirty']       = 1;
			$mark['price_dirty'] = 1;
			Lavacards_LS_Store::log( $uid, 0, 'info', '', sprintf( 'Master shop changed from %s to %s.', Lavacards_LS::shop_label( $was ), Lavacards_LS::shop_label( $set['master'] ) ) );
		}
		Lavacards_LS::save_settings( $uid, $set );
		if ( $mark ) {
			foreach ( Lavacards_LS_Store::links( $uid ) as $l ) {
				Lavacards_LS_Store::update_link( $l['id'], $mark );
			}
		}
		return rest_ensure_response( self::state_for( $uid ) );
	}

	public static function woo( WP_REST_Request $req ) {
		$uid = self::uid();
		$in  = (array) $req->get_json_params();
		$url = Lavacards_LS_Woo::clean_url( $in['url'] ?? '' );
		$ck  = trim( (string) ( $in['ck'] ?? '' ) );
		$cs  = trim( (string) ( $in['cs'] ?? '' ) );
		if ( '' === $url ) {
			return new WP_Error( 'woo', 'Enter your shop\'s address, starting https:// (for example https://lava.cards).', array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/^ck_[a-f0-9]{20,64}$/i', $ck ) || ! preg_match( '/^cs_[a-f0-9]{20,64}$/i', $cs ) ) {
			return new WP_Error( 'woo', 'That doesn\'t look like a WooCommerce key: the consumer key starts ck_ and the secret starts cs_.', array( 'status' => 400 ) );
		}
		$c    = array(
			'url' => $url,
			'ck'  => $ck,
			'cs'  => $cs,
		);
		$test = Lavacards_LS_Woo::test( $c );
		if ( is_wp_error( $test ) ) {
			return new WP_Error( 'woo', $test->get_error_message(), array( 'status' => 400 ) );
		}
		Lavacards_LS_Woo::save_creds( $uid, $c );
		Lavacards_LS::set_error( $uid, 'woo', '' );
		Lavacards_LS_Store::log( $uid, 0, 'info', 'woo', 'Connected WooCommerce shop ' . $url . '.' );
		return rest_ensure_response( self::state_for( $uid ) );
	}

	public static function woo_off() {
		$uid = self::uid();
		Lavacards_LS_Woo::forget( $uid );
		$st = Lavacards_LS::state( $uid );
		unset( $st['woo'] );
		Lavacards_LS::save_state( $uid, $st );
		Lavacards_LS_Store::log( $uid, 0, 'info', 'woo', 'Disconnected WooCommerce. The API key is deleted from lava.cards (you can also revoke it in WooCommerce).' );
		return rest_ensure_response( self::state_for( $uid ) );
	}

	/** Plugin only: save the site's own Whatnot key after checking it can read orders. */
	public static function whatnot( WP_REST_Request $req ) {
		$uid = self::uid();
		$in  = (array) $req->get_json_params();
		$key = trim( (string) ( $in['key'] ?? '' ) );
		if ( strlen( $key ) < 20 || strlen( $key ) > 500 || preg_match( '/\s/', $key ) ) {
			return new WP_Error( 'whatnot', 'Paste the whole access token you made in Whatnot.', array( 'status' => 400 ) );
		}
		$test = Lavacards_LS_Whatnot::test_key( $key );
		if ( is_wp_error( $test ) ) {
			return new WP_Error( 'whatnot', $test->get_error_message(), array( 'status' => 400 ) );
		}
		Lavacards_LS::host()->set_whatnot_key( $uid, $key );
		Lavacards_LS::set_error( $uid, 'whatnot', '' );
		Lavacards_LS_Store::log( $uid, 0, 'info', 'whatnot', 'Connected Whatnot.' );
		return rest_ensure_response( self::state_for( $uid ) );
	}

	public static function whatnot_off() {
		$uid = self::uid();
		Lavacards_LS::host()->set_whatnot_key( $uid, '' );
		$st = Lavacards_LS::state( $uid );
		unset( $st['whatnot'] );
		Lavacards_LS::save_state( $uid, $st );
		Lavacards_LS_Store::log( $uid, 0, 'info', 'whatnot', 'Disconnected Whatnot. The token is deleted from this site (you can also delete it in Whatnot).' );
		return rest_ensure_response( self::state_for( $uid ) );
	}

	/** Body: links: [ { title, sku, refs: { woo: "p12", whatnot: "123:abc" } } ] */
	public static function link( WP_REST_Request $req ) {
		$uid   = self::uid();
		$in    = (array) $req->get_json_params();
		$made  = 0;
		$fails = array();
		foreach ( array_slice( (array) ( $in['links'] ?? array() ), 0, 200 ) as $row ) {
			$refs = array();
			foreach ( Lavacards_LS::shops() as $shop => $cls ) {
				$ref = (string) ( $row['refs'][ $shop ] ?? '' );
				if ( '' !== $ref && $cls::valid_ref( $ref ) ) {
					$refs[ $shop ] = $ref;
				}
			}
			$title = sanitize_text_field( (string) ( $row['title'] ?? '' ) );
			if ( count( $refs ) < 2 ) {
				$fails[] = sprintf( '"%s": pick a listing in each shop.', $title );
				continue;
			}
			$id = Lavacards_LS_Store::create_link( $uid, $title, sanitize_text_field( (string) ( $row['sku'] ?? '' ) ), $refs );
			if ( is_wp_error( $id ) ) {
				$fails[] = $id->get_error_message();
				continue;
			}
			++$made;
		}
		if ( $made ) {
			$st = Lavacards_LS::state( $uid );
			foreach ( array_keys( Lavacards_LS::shops() ) as $shop ) {   // start watching orders from now
				if ( empty( $st[ $shop ]['since'] ) ) {
					$st[ $shop ] = array(
						'since' => time(),
						'last'  => time(),
						'seen'  => array(),
					);
				}
			}
			Lavacards_LS::save_state( $uid, $st );
			Lavacards_LS_Store::log( $uid, 0, 'info', '', sprintf( 'Linked %d product%s. Stock in the other shops will match the master in a minute or two.', $made, 1 === $made ? '' : 's' ) );
			$h = Lavacards_LS::host();
			if ( method_exists( $h, 'soon' ) ) {
				$h->soon();   // push the new links now, not at the next scheduled check
			}
		}
		$state           = self::state_for( $uid );
		$state['made']   = $made;
		$state['failed'] = $fails;
		return rest_ensure_response( $state );
	}

	public static function unlink( WP_REST_Request $req ) {
		$uid = self::uid();
		$l   = Lavacards_LS_Store::link( $uid, (int) $req->get_param( 'id' ) );
		if ( $l ) {
			Lavacards_LS_Store::delete_link( $uid, $l['id'] );
			Lavacards_LS_Store::log( $uid, 0, 'info', '', sprintf( 'Unlinked "%s". Its listings stay as they are in each shop.', $l['title'] ) );
		}
		return rest_ensure_response( self::state_for( $uid ) );
	}

	/** "Used in a break": take units off the master (opened on stream, damaged, kept). */
	public static function used( WP_REST_Request $req ) {
		$uid = self::uid();
		$l   = Lavacards_LS_Store::link( $uid, (int) $req->get_param( 'id' ) );
		$qty = max( 1, min( 100, (int) $req->get_param( 'qty' ) ) );
		if ( ! $l ) {
			return new WP_Error( 'link', 'That link is gone.', array( 'status' => 404 ) );
		}
		Lavacards_LS_Store::add_pending( $l['id'], $qty );
		Lavacards_LS_Store::log( $uid, $l['id'], 'info', '', sprintf( 'Used %d of "%s" in a break. Taking it off every shop.', $qty, $l['title'] ) );
		Lavacards_LS_Engine::run_user( $uid );
		return rest_ensure_response( self::state_for( $uid ) );
	}

	/**
	 * One shop listing (or several, e.g. a product's variations) for the product page box:
	 * link, stock and price in each shop, last synced, problems, sales, hold-back, recent activity.
	 * ?shop=woo&refs=p12,v12:34
	 */
	public static function item( WP_REST_Request $req ) {
		$uid  = self::uid();
		$shop = (string) $req->get_param( 'shop' );
		$shop = isset( Lavacards_LS::shops()[ $shop ] ) ? $shop : 'woo';
		$set  = Lavacards_LS::settings( $uid );
		$out  = array();
		foreach ( array_slice( array_filter( array_map( 'trim', explode( ',', (string) $req->get_param( 'refs' ) ) ) ), 0, 50 ) as $ref ) {
			$out[] = self::item_data( $uid, $shop, $ref, $set );
		}
		$shops = array();
		foreach ( Lavacards_LS::shops() as $s => $cls ) {
			list( $ok )  = $cls::ready( $uid );
			$shops[ $s ] = array(
				'label'     => Lavacards_LS::shop_label( $s ),
				'connected' => $ok,
			);
		}
		return rest_ensure_response(
			array(
				'items'   => $out,
				'master'  => $set['master'],
				'shops'   => $shops,
				'rules'   => $set['rules'],
				'checked' => (int) Lavacards_LS::get( $uid, Lavacards_LS::K_RUN ),
				'every'   => Lavacards_LS::interval(),
				'now'     => time(),
			)
		);
	}

	public static function item_data( $uid, $shop, $ref, $set ) {
		$lid = Lavacards_LS_Store::link_by_ref( $uid, $shop, $ref );
		$l   = $lid ? Lavacards_LS_Store::link( $uid, $lid ) : null;
		if ( ! $l ) {
			return array(
				'ref'    => $ref,
				'linked' => false,
			);
		}
		$refs = array();
		foreach ( $l['refs'] as $s => $r ) {
			$refs[ $s ] = array(
				'ref'    => $r['ref'],
				'qty'    => $r['qty'],
				'price'  => $r['price'],
				'note'   => $r['note'],
				'synced' => $r['synced'] ? (int) strtotime( $r['synced'] . ' UTC' ) : 0,
				'url'    => 'whatnot' === $s ? self::whatnot_url( $uid, $r['ref'] ) : '',
				'hold'   => $s === $set['master'] ? null : Lavacards_LS_Engine::hold( $l, $s, $set ),
				'own'    => isset( $l['overrides']['hold'][ $s ] ),
			);
		}
		return array(
			'ref'       => $ref,
			'linked'    => true,
			'id'        => $l['id'],
			'title'     => $l['title'],
			'qty'       => $l['master_qty'],
			'price'     => $l['master_price'],
			'waiting'   => $l['pending'] + $l['inflight'],
			'dirty'     => $l['dirty'],
			'overrides' => (object) array_diff_key( $l['overrides'], array( 'hold' => 1 ) ),
			'refs'      => (object) $refs,
			'sales'     => (object) Lavacards_LS_Store::sales_stats( $uid, $l['id'] ),
			'log'       => Lavacards_LS_Store::logs_for_link( $uid, $l['id'], 6 ),
		);
	}

	/** The listing's page in the Whatnot seller dashboard (from the API), kept a day. */
	private static function whatnot_url( $uid, $ref ) {
		$pid = explode( ':', (string) $ref, 2 )[0];
		$key = 'lavacards_ls_wnurl_' . md5( $uid . '|' . $pid );
		$url = get_transient( $key );
		if ( false === $url ) {
			$p   = Lavacards_LS_Whatnot::api( $uid, 'GET', '/products/' . rawurlencode( $pid ) );
			$url = is_array( $p ) && ! empty( $p['url'] ) && 0 === strpos( (string) $p['url'], 'https://www.whatnot.com/' ) ? (string) $p['url'] : '';
			set_transient( $key, $url, is_array( $p ) ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		}
		return (string) $url;
	}

	/** This product's own hold-back on one shop (empty = use the shop's). */
	public static function hold( WP_REST_Request $req ) {
		$uid  = self::uid();
		$l    = Lavacards_LS_Store::link( $uid, (int) $req->get_param( 'id' ) );
		$shop = (string) $req->get_param( 'shop' );
		if ( ! $l || ! isset( Lavacards_LS::shops()[ $shop ] ) ) {
			return new WP_Error( 'link', 'That link is gone.', array( 'status' => 404 ) );
		}
		$q = trim( (string) $req->get_param( 'qty' ) );
		$o = $l['overrides'];
		if ( '' === $q ) {
			unset( $o['hold'][ $shop ] );
		} else {
			$o['hold'][ $shop ] = max( 0, min( 999, (int) $q ) );
		}
		if ( empty( $o['hold'] ) ) {
			unset( $o['hold'] );
		}
		Lavacards_LS_Store::update_link(
			$l['id'],
			array(
				'overrides' => $o,
				'dirty'     => 1,
			)
		);
		$h = Lavacards_LS::host();
		if ( method_exists( $h, 'soon' ) ) {
			$h->soon();
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function run( WP_REST_Request $req ) {
		$uid          = self::uid();
		$res          = Lavacards_LS_Engine::run_user( $uid, (bool) $req->get_param( 'full' ) );
		$st           = self::state_for( $uid );
		$st['result'] = $res;
		return rest_ensure_response( $st );
	}
}
