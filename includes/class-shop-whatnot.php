<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whatnot Seller API (REST v2) for List & Sync. The key comes from the host: the member's Account tab
 * key in the app, or the key pasted into List & Sync on a breaker's own site.
 * The key needs Read for Orders and Write for Inventory (write:inventory) to change stock (and prices, where price rules are included).
 * Whatnot allows about 2 requests a second per token, so every call is spaced 0.55 s apart.
 *
 * Ref format: "{product_id}:{variant_id}".
 */
final class Lavacards_LS_Whatnot {
	const API            = 'https://api.whatnot.com/seller-api/rest/v2';
	const ORDERS_PER_RUN = 8;   // order-item lookups per member per run
	const CATALOG_STEP   = 3;   // variant lookups per linker request (keeps each request short)

	private static $last = 0.0;

	public static function key( $uid ) {
		return (string) Lavacards_LS::host()->whatnot_key( $uid );
	}

	/**
	 * Check a pasted key before saving it: it must read orders (needed to see sales).
	 * Returns true or WP_Error. Write for Inventory can only be proven by a real stock change.
	 */
	public static function test_key( $key ) {
		$res = wp_remote_get(
			self::API . '/orders?limit=1',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'net', 'Could not reach Whatnot (' . $res->get_error_message() . ').' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code ) {
			return new WP_Error( 'auth', 'Whatnot didn\'t accept that token. Copy it again from Whatnot.' );
		}
		if ( 403 === $code ) {
			return new WP_Error( 'auth', 'That token can\'t read orders. Give it Read for Orders and Write for Inventory.' );
		}
		if ( $code >= 300 ) {
			return new WP_Error( 'whatnot', 'Whatnot returned an error (' . $code . ').' );
		}
		return true;
	}

	/** array( bool ready, string why-not ) */
	public static function ready( $uid ) {
		if ( '' === self::key( $uid ) ) {
			return array( false, Lavacards_LS::host()->whatnot_missing() );
		}
		return array( true, '' );
	}

	public static function parse( $ref ) {
		$p = explode( ':', (string) $ref, 2 );
		if ( 2 !== count( $p ) || ! preg_match( '/^[1-9][0-9]{0,18}$/', $p[0] ) || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/', $p[1] ) ) {
			return null;
		}
		return array( $p[0], $p[1] );
	}

	public static function valid_ref( $ref ) {
		return null !== self::parse( $ref );
	}

	/** One Seller API call with the account's token (spaced for the rate limit). */
	public static function api( $uid, $method, $path, $query = array(), $body = null ) {
		$key = self::key( $uid );
		if ( '' === $key ) {
			return new WP_Error( 'nokey', Lavacards_LS::host()->whatnot_missing() );
		}
		$wait = 0.55 - ( microtime( true ) - self::$last );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
		self::$last = microtime( true );
		$args       = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' ), $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'net', 'Could not reach Whatnot (' . $res->get_error_message() . ').' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$json = is_array( $json ) ? $json : array();
		if ( 401 === $code ) {
			return new WP_Error( 'auth', 'Whatnot refused your token. ' . Lavacards_LS::host()->whatnot_fix() );
		}
		if ( 403 === $code ) {
			if ( 0 === strpos( $path, '/inventory' ) || ( false !== strpos( $path, '/variants' ) && 'GET' !== $method ) ) {
				return new WP_Error( 'nowrite', 'Whatnot won\'t let us change stock: give your token Write for Inventory, or ask Whatnot support to switch on inventory writes for your shop.' );
			}
			return new WP_Error( 'auth', 'Whatnot refused this request (403). Check your token\'s permissions.' );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'busy', 'Whatnot asked us to slow down. Trying again next minute.' );
		}
		if ( $code >= 300 ) {
			$m = (string) ( $json['message'] ?? $json['detail'] ?? $json['error'] ?? '' );
			return new WP_Error( 'whatnot', 'Whatnot returned an error (' . $code . ( '' !== $m && is_string( $m ) ? ': ' . $m : '' ) . ').' );
		}
		return $json;
	}

	private static function item_from_variant( $product, $v ) {
		$opts = array();
		foreach ( (array) ( $v['selected_options'] ?? array() ) as $o ) {
			if ( ! empty( $o['value'] ) ) {
				$opts[] = (string) $o['value'];
			}
		}
		$title = trim( (string) ( $product['title'] ?? '' ) ) . ( $opts ? ' – ' . implode( ' / ', $opts ) : '' );
		$qty   = $v['inventory']['available_quantity'] ?? null;
		return array(
			'ref'     => (string) $product['id'] . ':' . (string) $v['id'],
			'title'   => '' !== $title ? $title : 'Whatnot product ' . $product['id'],
			'sku'     => (string) ( $v['sku'] ?? '' ),
			'qty'     => null === $qty ? null : (int) $qty,
			'price'   => isset( $v['price']['amount'] ) ? (float) $v['price']['amount'] : null,
			'tracked' => null !== $qty,
		);
	}

	/**
	 * One page of the shop for the linker: up to 25 products and their variants.
	 * Whatnot's product list also returns every show item, giveaway and break spot ever made. Those have
	 * no photo (Whatnot won't put a listing in the shop without one), so they're skipped without
	 * reading their variants. Listings with a "woo-" external ID are skipped too: another sync made
	 * them and counts their sales (Lava's Sealed Sync), and linking them here would count sales twice.
	 * Returns array( items, next, skipped( nophoto, other ) ) or WP_Error. $cursor '' = first page.
	 */
	/**
	 * One small step of the linker's catalog load.
	 *
	 * Each request makes at most one product-list call plus CATALOG_STEP variant calls,
	 * so it returns in a couple of seconds. The page script keeps asking with the
	 * returned "next" cursor until it is empty. The cursor is "<offset>~<Whatnot cursor>":
	 * how far into the current 25-product list page we are, and that page's cursor.
	 * The list page itself is kept for 10 minutes so the next steps don't fetch it again.
	 */
	public static function catalog_page( $uid, $cursor ) {
		$cursor = (string) $cursor;
		$offset = 0;
		$wn     = $cursor;
		if ( preg_match( '/^([0-9]{1,3})~(.*)$/s', $cursor, $m ) ) {
			$offset = (int) $m[1];
			$wn     = $m[2];
		}
		$cache = 'lavacards_ls_cat_' . md5( $uid . '|' . $wn );
		$list  = get_transient( $cache );
		if ( ! is_array( $list ) ) {
			$q = array( 'limit' => 25 );
			if ( '' !== $wn ) {
				$q['cursor'] = $wn;
			}
			$list = self::api( $uid, 'GET', '/products', $q );
			if ( is_wp_error( $list ) ) {
				return $list;
			}
			set_transient( $cache, $list, 10 * MINUTE_IN_SECONDS );
		}
		$products = array_values( (array) ( $list['data'] ?? array() ) );
		$items    = array();
		$skipped  = array(
			'nophoto' => 0,
			'other'   => 0,
		);
		$calls    = 0;
		$i        = $offset;
		for ( $n = count( $products ); $i < $n && $calls < self::CATALOG_STEP; $i++ ) {
			$p = $products[ $i ];
			if ( empty( $p['id'] ) ) {
				continue;
			}
			if ( empty( $p['media'] ) ) {
				++$skipped['nophoto'];
				continue;
			}
			if ( 0 === strpos( (string) ( $p['external_id'] ?? '' ), 'woo-' ) ) {
				++$skipped['other'];
				continue;
			}
			++$calls;
			$vs = self::api( $uid, 'GET', '/products/' . rawurlencode( (string) $p['id'] ) . '/variants', array( 'limit' => 50 ) );
			if ( is_wp_error( $vs ) ) {
				return $vs;
			}
			foreach ( (array) ( $vs['data'] ?? array() ) as $v ) {
				if ( ! empty( $v['id'] ) ) {
					$items[] = self::item_from_variant( $p, $v );
				}
			}
		}
		if ( $i < count( $products ) ) {
			$next = $i . '~' . $wn;            // more of this list page
		} else {
			delete_transient( $cache );
			$after = (string) ( $list['next_cursor'] ?? '' );
			$next  = '' === $after ? null : '0~' . $after;
		}
		return array(
			'items'   => $items,
			'next'    => $next,
			'skipped' => $skipped,
		);
	}

	/** Current stock and price for listings: array( ref => array( qty, price ) ). Missing refs are left out. */
	public static function read( $uid, $refs ) {
		$by = array();
		foreach ( $refs as $ref ) {
			$p = self::parse( $ref );
			if ( $p ) {
				$by[ $p[0] ][ $p[1] ] = $ref;
			}
		}
		$out = array();
		foreach ( $by as $pid => $want ) {
			$cursor = '';
			for ( $page = 0; $page < 4 && $want; $page++ ) {
				$q = array( 'limit' => 50 );
				if ( '' !== $cursor ) {
					$q['cursor'] = $cursor;
				}
				$vs = self::api( $uid, 'GET', '/products/' . rawurlencode( (string) $pid ) . '/variants', $q );
				if ( is_wp_error( $vs ) ) {
					if ( in_array( $vs->get_error_code(), array( 'auth', 'nokey', 'busy', 'net' ), true ) ) {
						return $vs;
					}
					break;   // e.g. product deleted: its refs stay missing
				}
				foreach ( (array) ( $vs['data'] ?? array() ) as $v ) {
					$vid = (string) ( $v['id'] ?? '' );
					if ( isset( $want[ $vid ] ) ) {
						$q2                   = $v['inventory']['available_quantity'] ?? null;
						$out[ $want[ $vid ] ] = array(
							'qty'   => null === $q2 ? null : (int) $q2,
							'price' => isset( $v['price']['amount'] ) ? (float) $v['price']['amount'] : null,
						);
						unset( $want[ $vid ] );
					}
				}
				$cursor = (string) ( $vs['next_cursor'] ?? '' );
				if ( '' === $cursor ) {
					break;
				}
			}
		}
		return $out;
	}

	private static function inventory_result( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$r = $res['results'][0] ?? null;
		if ( ! is_array( $r ) ) {
			return new WP_Error( 'whatnot', 'Whatnot gave an empty answer to a stock change.' );
		}
		$status = (string) ( $r['status'] ?? '' );
		if ( 'not_editable' === $status ) {
			return new WP_Error( 'locked', 'Whatnot won\'t let us change stock on this listing right now (it may be in a live show or set up as an auction).' );
		}
		if ( 'applied' !== $status ) {
			return new WP_Error( 'whatnot', 'Whatnot didn\'t apply the stock change (' . ( '' !== $status ? $status : 'no status' ) . ').' );
		}
		return array(
			'qty'     => (int) ( $r['new_quantity'] ?? 0 ),
			'clamped' => in_array( 'result_clamped_to_zero', (array) ( $r['warnings'] ?? array() ), true ),
		);
	}

	public static function set_qty( $uid, $ref, $qty ) {
		$p = self::parse( $ref );
		if ( ! $p ) {
			return new WP_Error( 'ref', 'Bad Whatnot listing reference.' );
		}
		$res = self::api(
			$uid,
			'POST',
			'/inventory/set',
			array(),
			array(
				'items' => array(
					array(
						'variant_id'      => $p[1],
						'quantity'        => max( 0, (int) $qty ),
						'idempotency_key' => wp_generate_uuid4(),
					),
				),
			)
		);
		$r   = self::inventory_result( $res );
		return is_wp_error( $r ) ? $r : true;
	}

	/** Change stock by $delta (negative = sold). $key makes a retry safe: Whatnot applies the same key once. */
	public static function adjust( $uid, $ref, $delta, $key ) {
		$p = self::parse( $ref );
		if ( ! $p ) {
			return new WP_Error( 'ref', 'Bad Whatnot listing reference.' );
		}
		$res = self::api(
			$uid,
			'POST',
			'/inventory/adjust',
			array(),
			array(
				'items' => array(
					array(
						'variant_id'      => $p[1],
						'delta'           => (int) $delta,
						'idempotency_key' => (string) $key,
					),
				),
			)
		);
		return self::inventory_result( $res );
	}

	/**
	 * New sales since we started watching: list of array( ref, qty, order ). Orders already seen are skipped.
	 * $st is this shop's slice of the member's state: since (unix), seen (order id => time).
	 */
	public static function sales( $uid, &$st ) {
		if ( empty( $st['since'] ) ) {
			$st = array(
				'since' => time(),
				'seen'  => array(),
			);
		}
		$seen   = is_array( $st['seen'] ?? null ) ? $st['seen'] : array();
		$orders = self::api( $uid, 'GET', '/orders', array( 'limit' => 50 ) );
		if ( is_wp_error( $orders ) ) {
			return $orders;
		}
		$sales = array();
		$calls = 0;
		foreach ( array_reverse( (array) ( $orders['data'] ?? array() ) ) as $o ) {   // oldest first
			$oid = (string) ( $o['id'] ?? '' );
			if ( '' === $oid || isset( $seen[ $oid ] ) ) {
				continue;
			}
			$created = (int) strtotime( (string) ( $o['created_at'] ?? '' ) );
			if ( $created < (int) $st['since'] - 60 || ! empty( $o['cancelled_at'] ) ) {
				$seen[ $oid ] = $created;
				continue;
			}
			if ( $calls >= self::ORDERS_PER_RUN ) {
				break;   // the rest next minute
			}
			++$calls;
			$items = self::api( $uid, 'GET', '/orders/' . rawurlencode( $oid ) . '/items', array( 'limit' => 50 ) );
			if ( is_wp_error( $items ) ) {
				break;   // not marked seen: tried again next minute
			}
			foreach ( (array) ( $items['data'] ?? array() ) as $it ) {
				if ( empty( $it['product_id'] ) || empty( $it['variant_id'] ) ) {
					continue;
				}
				$sales[] = array(
					'ref'   => (string) $it['product_id'] . ':' . (string) $it['variant_id'],
					'qty'   => max( 1, (int) ( $it['quantity'] ?? 1 ) ),
					'order' => $oid,
				);
			}
			$seen[ $oid ] = $created;
		}
		arsort( $seen );
		$st['seen'] = array_slice( $seen, 0, 400, true );
		return $sales;
	}
}
