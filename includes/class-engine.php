<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sync rules, run on every scheduled check (each minute in the app) for every member with links:
 *
 *  1. Sales in. Each shop's new orders are matched to links.
 *       Sold on the master   → the master already took it off; mark the link to push.
 *       Sold anywhere else   → add it to the link's "take off the master" count.
 *  2. Master first. Pending counts come off the master (Whatnot: atomic adjust with a retry-safe key;
 *     WooCommerce: read then write).
 *  3. Every 15 minutes, a full check: read every listing. If the master changed (restock, manual edit),
 *     push it; if another shop shows MORE than it should, lower it straight away. A shop showing less is
 *     left alone (it may be a sale we haven't seen yet) and fixed on the next push.
 *  4. Push. For each marked link, set every other shop to the master's count minus that shop's buffer,
 *     and, where price rules are included (lavacards_ls_push_prices), its price from the master's price.
 *
 * Nothing is lost if a shop is down: sold counts wait on the link and are retried on each check.
 */
final class Lavacards_LS_Engine {
	const FULL_EVERY = 900;   // seconds between full checks
	const BUDGET     = 50;    // seconds per run over all members

	/**
	 * One pass over every member with links. Returns how many members were checked.
	 * Skipped if the last pass was less than the check interval ago (the cron URL can't run it faster).
	 */
	public static function run_all() {
		$last = (int) get_option( Lavacards_LS::O_LAST );
		if ( $last && time() - $last < Lavacards_LS::interval() - 20 ) {
			return 0;
		}
		$lock = (int) get_option( Lavacards_LS::O_LOCK );
		if ( $lock && time() - $lock < 170 ) {
			return 0;
		}
		update_option( Lavacards_LS::O_LOCK, time(), false );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore
		}
		$start = time();
		$n     = 0;
		try {
			$ids = (array) Lavacards_LS::host()->members();
			shuffle( $ids );
			foreach ( $ids as $uid ) {
				if ( time() - $start > self::BUDGET ) {
					break;
				}
				if ( Lavacards_LS::allowed( (int) $uid ) ) {
					self::run_user( (int) $uid );
					++$n;
				}
			}
		} finally {
			delete_option( Lavacards_LS::O_LOCK );
			update_option( Lavacards_LS::O_LAST, time(), false );
		}
		return $n;
	}

	/**
	 * Check one member. $force_full runs the full check now.
	 * Returns array( sales, pushed, fixed, errors ).
	 */
	public static function run_user( $uid, $force_full = false ) {
		$out   = array(
			'sales'  => 0,
			'pushed' => 0,
			'fixed'  => 0,
			'errors' => 0,
		);
		$ulock = 'lavacards_ls_u_' . $uid;
		if ( get_transient( $ulock ) ) {
			return $out;   // a check for this member is already running (minute run + "Check now")
		}
		set_transient( $ulock, 1, 150 );
		try {
			$links = Lavacards_LS_Store::links( $uid );
			if ( ! $links ) {
				return $out;
			}
			$set    = Lavacards_LS::settings( $uid );
			$master = $set['master'];
			$used   = array();
			foreach ( $links as $l ) {
				foreach ( $l['refs'] as $shop => $r ) {
					$used[ $shop ] = true;
				}
			}

			/* 1. sales in */
			$state = Lavacards_LS::state( $uid );
			foreach ( Lavacards_LS::shops() as $shop => $cls ) {
				if ( empty( $used[ $shop ] ) ) {
					continue;
				}
				list( $ok, $why ) = $cls::ready( $uid );
				if ( ! $ok ) {
					Lavacards_LS::set_error( $uid, $shop, $why );
					++$out['errors'];
					continue;
				}
				$st    = isset( $state[ $shop ] ) && is_array( $state[ $shop ] ) ? $state[ $shop ] : array();
				$sales = $cls::sales( $uid, $st );
				if ( is_wp_error( $sales ) ) {
					if ( 'busy' !== $sales->get_error_code() ) {
						Lavacards_LS::set_error( $uid, $shop, $sales->get_error_message() );
					}
					++$out['errors'];
					continue;
				}
				Lavacards_LS::set_error( $uid, $shop, '' );
				$state[ $shop ] = $st;
				Lavacards_LS::save_state( $uid, $state );   // seen orders saved before acting, so a crash can't count twice
				foreach ( $sales as $s ) {
					$lid = Lavacards_LS_Store::link_by_ref( $uid, $shop, $s['ref'] );
					if ( ! $lid || ! isset( $links[ $lid ] ) ) {
						continue;
					}
					++$out['sales'];
					Lavacards_LS_Store::add_sale( $uid, $lid, $shop, $s['qty'] );
					$label = Lavacards_LS::shop_label( $shop );
					if ( $shop === $master ) {
						Lavacards_LS_Store::update_link( $lid, array( 'dirty' => 1 ) );
						Lavacards_LS_Store::log( $uid, $lid, 'sale', $shop, sprintf( 'Sold %d on %s (order %s). Updating the other shops.', $s['qty'], $label, $s['order'] ) );
					} else {
						Lavacards_LS_Store::add_pending( $lid, $s['qty'] );
						Lavacards_LS_Store::log( $uid, $lid, 'sale', $shop, sprintf( 'Sold %d on %s (order %s). Taking %d off %s first.', $s['qty'], $label, $s['order'], $s['qty'], Lavacards_LS::shop_label( $master ) ) );
					}
				}
			}
			$links = Lavacards_LS_Store::links( $uid );

			/* 2. master first */
			foreach ( $links as $lid => $l ) {
				if ( ! $l['pending'] && ! $l['inflight'] ) {
					continue;
				}
				$r = self::apply_pending( $uid, $l, $master );
				if ( is_wp_error( $r ) ) {
					++$out['errors'];
				}
			}
			$links = Lavacards_LS_Store::links( $uid );

			/* 3. full check */
			$cache   = array();
			$state   = Lavacards_LS::state( $uid );
			$is_full = $force_full || time() - (int) ( $state['full'] ?? 0 ) >= self::FULL_EVERY;
			if ( $is_full ) {
				$out['fixed'] += self::full_check( $uid, $links, $set, $cache, $out );
				$state         = Lavacards_LS::state( $uid );
				$state['full'] = time();
				Lavacards_LS::save_state( $uid, $state );
				$links = Lavacards_LS_Store::links( $uid );
			}

			/* 4. push */
			$out['pushed'] += self::push( $uid, $links, $set, $cache, $out );

			Lavacards_LS::put( $uid, Lavacards_LS::K_RUN, time() );
			if ( 0 === wp_rand( 0, 30 ) ) {
				Lavacards_LS_Store::trim_log( $uid );
			}
		} finally {
			delete_transient( $ulock );
		}
		return $out;
	}

	/** Take a link's sold-elsewhere count off the master. Returns true or WP_Error. */
	public static function apply_pending( $uid, $l, $master ) {
		$ref = $l['refs'][ $master ]['ref'] ?? '';
		if ( '' === $ref ) {
			Lavacards_LS_Store::log( $uid, $l['id'], 'error', $master, sprintf( '"%s" isn\'t linked on %s (the master), so sold units can\'t come off it. Link it or change the master.', $l['title'], Lavacards_LS::shop_label( $master ) ) );
			return new WP_Error( 'nomaster', 'No master listing.' );
		}
		$cls = Lavacards_LS::shops()[ $master ];
		// Whatnot: move the count to "in flight" with a fresh key first, so a retry after a timeout
		// sends the same key and Whatnot applies it only once.
		if ( 'whatnot' === $master ) {
			if ( ! $l['inflight'] && $l['pending'] ) {
				$l['inflight']     = $l['pending'];
				$l['inflight_key'] = wp_generate_uuid4();
				Lavacards_LS_Store::update_link(
					$l['id'],
					array(
						'inflight'     => $l['inflight'],
						'inflight_key' => $l['inflight_key'],
						'pending'      => 0,
					)
				);
				$l['pending'] = 0;
			}
			$delta = $l['inflight'];
			$res   = $cls::adjust( $uid, $ref, -$delta, $l['inflight_key'] );
		} else {
			$delta = $l['pending'];
			$res   = $cls::adjust( $uid, $ref, -$delta, '' );
		}
		if ( is_wp_error( $res ) ) {
			if ( self::note( $l['refs'][ $master ], $res ) ) {
				Lavacards_LS_Store::log( $uid, $l['id'], 'error', $master, sprintf( 'Couldn\'t take %d off "%s" on %s: %s We\'ll keep trying on each check.', $delta, $l['title'], Lavacards_LS::shop_label( $master ), $res->get_error_message() ) );
			}
			return $res;
		}
		$fields = array(
			'master_qty' => $res['qty'],
			'dirty'      => 1,
		);
		if ( 'whatnot' === $master ) {
			$fields['inflight']     = 0;
			$fields['inflight_key'] = '';
		} else {
			$fields['pending'] = 0;
		}
		Lavacards_LS_Store::update_link( $l['id'], $fields );
		Lavacards_LS_Store::mark_synced( $l['refs'][ $master ]['id'], $res['qty'] );
		if ( $res['clamped'] ) {
			Lavacards_LS_Store::log( $uid, $l['id'], 'warn', $master, sprintf( 'Possible oversell: %d sold elsewhere but %s had fewer left for "%s". Stock is now 0 everywhere; check the orders.', $delta, Lavacards_LS::shop_label( $master ), $l['title'] ) );
		} else {
			Lavacards_LS_Store::log( $uid, $l['id'], 'info', $master, sprintf( 'Took %d off "%s" on %s: %d left.', $delta, $l['title'], Lavacards_LS::shop_label( $master ), $res['qty'] ) );
		}
		return true;
	}

	/**
	 * Put a problem on a listing. Returns true when it's new (worth a line in the activity log), so a
	 * listing that stays stuck isn't logged every minute. "Busy" (rate limit) is never logged.
	 */
	public static function note( $ref_row, $err ) {
		$msg = mb_substr( $err->get_error_message(), 0, 255 );
		if ( (string) $ref_row['note'] === $msg ) {
			return false;
		}
		Lavacards_LS_Store::update_ref( $ref_row['id'], array( 'note' => $msg ) );
		return 'busy' !== $err->get_error_code();
	}

	/** Read listings for one shop, once per run. */
	private static function read( $uid, $shop, $refs, &$cache ) {
		$want = array();
		foreach ( $refs as $r ) {
			if ( ! array_key_exists( $r, $cache[ $shop ] ?? array() ) ) {
				$want[] = $r;
			}
		}
		if ( $want ) {
			$cls = Lavacards_LS::shops()[ $shop ];
			$got = $cls::read( $uid, $want );
			if ( is_wp_error( $got ) ) {
				return $got;
			}
			foreach ( $want as $r ) {
				$cache[ $shop ][ $r ] = $got[ $r ] ?? false;   // false = listing not found
			}
		}
		$out = array();
		foreach ( $refs as $r ) {
			$out[ $r ] = $cache[ $shop ][ $r ];
		}
		return $out;
	}

	private static function refs_for( $links, $shop ) {
		$r = array();
		foreach ( $links as $l ) {
			if ( isset( $l['refs'][ $shop ] ) ) {
				$r[] = $l['refs'][ $shop ]['ref'];
			}
		}
		return $r;
	}

	/** Every 15 minutes: compare every listing with the master. Returns how many shops were corrected. */
	private static function full_check( $uid, $links, $set, &$cache, &$out ) {
		$master = $set['master'];
		$fixed  = 0;
		$reads  = array();
		foreach ( Lavacards_LS::shops() as $shop => $cls ) {
			$refs = self::refs_for( $links, $shop );
			if ( ! $refs ) {
				continue;
			}
			list( $ok ) = $cls::ready( $uid );
			if ( ! $ok ) {
				continue;
			}
			$got = self::read( $uid, $shop, $refs, $cache );
			if ( is_wp_error( $got ) ) {
				if ( 'busy' !== $got->get_error_code() ) {
					Lavacards_LS::set_error( $uid, $shop, $got->get_error_message() );
				}
				++$out['errors'];
				if ( $shop === $master ) {
					return 0;   // no master numbers, nothing to compare with
				}
				continue;
			}
			$reads[ $shop ] = $got;
		}
		if ( empty( $reads[ $master ] ) ) {
			return 0;
		}
		foreach ( $links as $l ) {
			if ( $l['pending'] || $l['inflight'] || ! isset( $l['refs'][ $master ] ) ) {
				continue;   // sold units still to come off the master: wait for the next run
			}
			$m   = $reads[ $master ][ $l['refs'][ $master ]['ref'] ] ?? false;
			$off = self::off_reason( $m );
			if ( '' !== $off ) {
				// Off on the master: the other shops must show 0. Push does it (and notes why).
				$shows = 0 !== (int) $l['master_qty'];
				foreach ( $l['refs'] as $shop => $r ) {
					$o = $reads[ $shop ][ $r['ref'] ] ?? false;
					if ( $shop !== $master && false !== $o && (int) $o['qty'] > 0 ) {
						$shows = true;
					}
				}
				if ( $shows ) {
					Lavacards_LS_Store::update_link( $l['id'], array( 'dirty' => 1 ) );
				} elseif ( 'deleted' === $off ) {
					do_action( 'lavacards_ls_master_gone', $uid, $l );
				}
				continue;
			}
			if ( null === $m['qty'] ) {
				Lavacards_LS_Store::update_ref( $l['refs'][ $master ]['id'], array( 'note' => 'Stock not tracked on the master.' ) );
				continue;
			}
			$fields = array();
			if ( $m['qty'] !== $l['master_qty'] ) {
				$fields['dirty'] = 1;
				if ( null !== $l['master_qty'] ) {
					Lavacards_LS_Store::log( $uid, $l['id'], 'info', $master, sprintf( '"%s" changed on %s: %d → %d. Updating the other shops.', $l['title'], Lavacards_LS::shop_label( $master ), $l['master_qty'], $m['qty'] ) );
				}
			}
			if ( null !== $m['price'] && ( null === $l['master_price'] || abs( $m['price'] - $l['master_price'] ) > 0.004 ) ) {
				$fields['price_dirty'] = 1;
			}
			Lavacards_LS_Store::mark_synced( $l['refs'][ $master ]['id'], $m['qty'], $m['price'] );
			// Another shop showing MORE than it should is the dangerous direction: fix it now.
			if ( empty( $fields['dirty'] ) ) {
				foreach ( $l['refs'] as $shop => $r ) {
					if ( $shop === $master || ! isset( $reads[ $shop ] ) ) {
						continue;
					}
					$o = $reads[ $shop ][ $r['ref'] ] ?? false;
					if ( false === $o || null === $o['qty'] ) {
						continue;
					}
					$target = max( 0, $m['qty'] - self::hold( $l, $shop, $set ) );
					if ( $o['qty'] > $target ) {
						$res = Lavacards_LS::shops()[ $shop ]::set_qty( $uid, $r['ref'], $target );
						if ( is_wp_error( $res ) ) {
							Lavacards_LS_Store::update_ref( $r['id'], array( 'note' => mb_substr( $res->get_error_message(), 0, 255 ) ) );
							++$out['errors'];
							continue;
						}
						Lavacards_LS_Store::mark_synced( $r['id'], $target );
						Lavacards_LS_Store::log( $uid, $l['id'], 'warn', $shop, sprintf( '%s showed %d of "%s" but %s has %d: set it to %d.', Lavacards_LS::shop_label( $shop ), $o['qty'], $l['title'], Lavacards_LS::shop_label( $master ), $m['qty'], $target ) );
						++$fixed;
					}
				}
			}
			if ( $fields ) {
				Lavacards_LS_Store::update_link( $l['id'], $fields );
			}
		}
		return $fixed;
	}

	/** Units held back from a shop: the product's own hold-back if it has one, else the shop's. */
	public static function hold( $l, $shop, $set ) {
		$own = $l['overrides']['hold'][ $shop ] ?? null;
		if ( null !== $own && '' !== $own ) {
			return max( 0, (int) $own );
		}
		return max( 0, (int) ( $set['rules'][ $shop ]['buffer'] ?? 0 ) );
	}

	/** Set every other shop from the master for links marked to push. Returns listings updated. */
	/**
	 * Why a master product can't be sold right now, or '': 'deleted' (not found), or its shop status
	 * ('trash', 'draft', 'pending', 'private', 'future'). Shops that don't report a status are always live.
	 */
	public static function off_reason( $m ) {
		if ( false === $m ) {
			return 'deleted';
		}
		$st = (string) ( $m['status'] ?? 'publish' );
		return 'publish' === $st ? '' : $st;
	}

	private static function off_words( $why ) {
		$w = array(
			'deleted' => 'deleted',
			'trash'   => 'moved to the Trash',
			'draft'   => 'switched to Draft',
			'pending' => 'set to Pending review',
			'private' => 'made Private',
			'future'  => 'scheduled, not published yet',
		);
		return $w[ $why ] ?? 'unpublished';
	}

	private static function push( $uid, $links, $set, &$cache, &$out ) {
		$master = $set['master'];
		$todo   = array();
		foreach ( $links as $l ) {
			$wants_price = (bool) apply_filters( 'lavacards_ls_wants_prices', false, $l, $set );
			if ( ( $l['dirty'] || ( $l['price_dirty'] && $wants_price ) ) && ! $l['pending'] && ! $l['inflight'] && isset( $l['refs'][ $master ] ) && count( $l['refs'] ) > 1 ) {
				$todo[ $l['id'] ] = $l;
			}
		}
		if ( ! $todo ) {
			return 0;
		}
		list( $ok ) = Lavacards_LS::shops()[ $master ]::ready( $uid );
		if ( ! $ok ) {
			return 0;
		}
		$m_read = self::read( $uid, $master, self::refs_for( $todo, $master ), $cache );
		if ( is_wp_error( $m_read ) ) {
			if ( 'busy' !== $m_read->get_error_code() ) {
				Lavacards_LS::set_error( $uid, $master, $m_read->get_error_message() );
			}
			++$out['errors'];
			return 0;
		}
		$n = 0;
		foreach ( $todo as $l ) {
			$m   = $m_read[ $l['refs'][ $master ]['ref'] ] ?? false;
			$off = self::off_reason( $m );
			if ( '' === $off && null === $m['qty'] ) {
				Lavacards_LS_Store::update_ref( $l['refs'][ $master ]['id'], array( 'note' => 'Stock not tracked on the master.' ) );
				continue;
			}
			// Deleted, in the Trash or not published on the master: nothing may sell elsewhere.
			$qty = '' === $off ? (int) $m['qty'] : 0;
			if ( false !== $m ) {
				Lavacards_LS_Store::mark_synced( $l['refs'][ $master ]['id'], $m['qty'], $m['price'] );
			}
			if ( '' !== $off ) {
				Lavacards_LS_Store::update_ref( $l['refs'][ $master ]['id'], array( 'note' => ucfirst( self::off_words( $off ) ) . ' on ' . Lavacards_LS::shop_label( $master ) . ': 0 on the other shops.' ) );
				if ( 'deleted' === $off ) {
					do_action( 'lavacards_ls_master_gone', $uid, $l );
				}
			}
			$all_ok = true;
			foreach ( $l['refs'] as $shop => $r ) {
				if ( $shop === $master ) {
					continue;
				}
				$cls           = Lavacards_LS::shops()[ $shop ];
				list( $ready ) = $cls::ready( $uid );
				if ( ! $ready ) {
					$all_ok = false;
					continue;
				}
				$fields = array();
				if ( $l['dirty'] ) {
					$target = max( 0, $qty - self::hold( $l, $shop, $set ) );
					$res    = $cls::set_qty( $uid, $r['ref'], $target );
					if ( is_wp_error( $res ) ) {
						if ( self::note( $r, $res ) ) {
							Lavacards_LS_Store::log( $uid, $l['id'], 'error', $shop, sprintf( 'Couldn\'t set "%s" on %s: %s', $l['title'], Lavacards_LS::shop_label( $shop ), $res->get_error_message() ) );
						}
						++$out['errors'];
						$all_ok = false;
						continue;
					}
					$fields['qty'] = $target;
					if ( (int) $r['qty'] !== $target || null === $r['qty'] ) {
						if ( '' !== $off ) {
							Lavacards_LS_Store::log( $uid, $l['id'], 'warn', $shop, sprintf( '"%s" was %s on %s: set it to 0 on %s so it can\'t sell.', $l['title'], self::off_words( $off ), Lavacards_LS::shop_label( $master ), Lavacards_LS::shop_label( $shop ) ) );
						} else {
							Lavacards_LS_Store::log( $uid, $l['id'], 'info', $shop, sprintf( 'Set "%s" on %s to %d.', $l['title'], Lavacards_LS::shop_label( $shop ), $target ) );
						}
					}
					++$n;
				}
				if ( $fields ) {
					$fields['note']   = '';
					$fields['synced'] = gmdate( 'Y-m-d H:i:s' );
					Lavacards_LS_Store::update_ref( $r['id'], $fields );
				}
			}
			// Prices (where included): array( handled, ok, errors ). Not while the product is off.
			$pr             = '' !== $off ? array(
				'handled' => false,
				'ok'      => true,
				'errors'  => 0,
			) : (array) apply_filters(
				'lavacards_ls_push_prices',
				array(
					'handled' => false,
					'ok'      => true,
					'errors'  => 0,
				),
				$uid,
				$l,
				$m,
				$set
			);
			$out['errors'] += (int) ( $pr['errors'] ?? 0 );
			$done           = array( 'master_qty' => $qty );
			if ( false !== $m && null !== $m['price'] ) {
				$done['master_price'] = $m['price'];
			}
			if ( $all_ok ) {
				$done['dirty'] = 0;
			}
			if ( ! empty( $pr['handled'] ) && ! empty( $pr['ok'] ) && $all_ok ) {
				$done['price_dirty'] = 0;
			}
			if ( '' !== $off && $all_ok ) {
				$done['price_dirty'] = 0;   // priced again when it comes back (its qty change marks it dirty)
			}
			Lavacards_LS_Store::update_link( $l['id'], $done );
		}
		return $n;
	}
}
