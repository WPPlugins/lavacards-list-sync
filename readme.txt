=== lava.cards List & Sync for Whatnot ===
Contributors: lavacards
Tags: whatnot, woocommerce, inventory sync, stock sync, trading cards
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep WooCommerce stock and Whatnot Buy It Now listings in step. A sale on either side comes off the other within a minute.

== Description ==

You sell the same sealed boxes, packs, singles and slabs in your WooCommerce shop and on Whatnot. List & Sync keeps one stock count for both.

* **Link products once.** List & Sync loads both shops and suggests matches by SKU and title. Tick the right pairs and link them.
* **Pick a master.** The master is where your real count lives: this WooCommerce shop or Whatnot. You can change it any time.
* **Sales on the master** are pushed to the other shop. **Sales anywhere else** come off the master first, then the new count goes everywhere.
* **Fast:** a sale in this shop is sent to Whatnot straight away, and both shops are checked every minute. **Check now** runs a check any time.
* **Hold back** a few units from Whatnot so a last unit can't sell twice in the same minute, for example during a live show.
* **Used one in a break?** One button takes it off every shop.
* **List & Sync box on every product page:** linked or not, stock and price in each shop, last synced, any problem, sales per shop (30 days and all time), a hold-back just for that product, Check now, used in a break, Unlink and recent activity.
* **Activity log** of every sale, stock change and problem, with clear messages when something needs fixing (for example a Whatnot listing that's in a live show).
* **Each check reads every listing**, so restocks and manual edits on the master are caught too.

List & Sync keeps stock in step and never changes your prices.

Want more? **List & Sync Pro** is a separate add-on from lava.cards (not on WordPress.org) that adds other features: Whatnot prices that follow yours (a % and/or $ markup, or a fixed price per product), creating Whatnot listings from WooCommerce products, and Whatnot categories. This plugin works fully without it and syncs stock just as fast.

List & Sync never holds stock itself. It only stores which products are linked and a log of what it did.

This plugin is made by lava.cards, an Australian card breaking business. It is not made by or connected with Whatnot.

= What you need =

* WooCommerce, with "Manage stock" turned on for the products you link.
* A Whatnot seller account and an access token with **Read** for Orders and **Write** for Inventory. Some sellers need Whatnot support to switch on stock changes through the API.
* Whatnot listings must be Buy It Now (fixed price). Auctions and break spots aren't stock you can sync.

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Go to **WooCommerce → List & Sync**.
3. Paste your Whatnot access token and press **Connect Whatnot**.
4. Choose the master shop.
5. Press **Link products**, tick the matches and press **Link**. Whatnot is set to the master's count in a minute or two.
6. Optional: set a hold-back under **Stock buffer**.

== Frequently Asked Questions ==

= Which shop should be the master? =

The one you update when stock arrives. Most breakers use WooCommerce.

= What happens if Whatnot is down or my token stops working? =

Sold units wait in List & Sync and are applied when Whatnot answers again. Nothing is lost. The problem shows once in the activity log, not on every check.

= Can it sell break spots or auctions? =

No. Only Buy It Now listings have stock that can be synced.

= Does it work with variations? =

Yes. Each WooCommerce variation can be linked to a Whatnot variant.

= How often does it check? =

A sale in this shop is sent to Whatnot straight away. Both shops are checked every minute while your site gets visits, and whenever you press **Check now**. On a quiet site, point a free cron service or your host's cron at the check URL shown on the settings page so Whatnot sales are picked up every minute even with no visitors. Developers can change the interval with the `lavacards_ls_interval` filter (in seconds, at least 60).

= Is eBay supported? =

Not yet. eBay support is planned for List & Sync Pro, through a lava.cards account, because eBay sign-in needs app keys that can't be shared inside a plugin.

= Is this made by Whatnot? =

No. It uses Whatnot's Seller API with your own access token.

== External services ==

This plugin connects to the **Whatnot Seller API** (https://api.whatnot.com/seller-api/rest/v2) with the access token you paste in, to read your orders and products and to change stock on the Whatnot listings you link. It sends only the requests needed for that: your token, product and variant IDs and stock counts. Nothing is sent until you connect Whatnot. Whatnot terms: https://www.whatnot.com/terms. Whatnot privacy policy: https://www.whatnot.com/privacy.

The plugin doesn't send anything to lava.cards. The links to lava.cards on the settings page (including the List & Sync Pro link) are ordinary links.

== Screenshots ==

1. Connect Whatnot, pick the master shop and set a hold-back.
2. Linked products with stock on both shops, and the activity log of every sale and change.
3. Linking products: matches suggested by SKU and title, ticked and linked in one go.
4. The List & Sync box on a WooCommerce product page: stock in each shop, sales, hold-back and recent activity.

== Changelog ==

= 0.6.2 =
* Fix: a WooCommerce sale picked up by the cron check URL could be missed until the next full check (up to 15 minutes). The check URL now runs after WooCommerce has loaded.
* Clearer wording under the check URL.

= 0.6.1 =
* Loading your Whatnot listings to link them now happens in short steps, so the page never waits long on one request.
* Tested with WordPress 7.2.

= 0.6.0 =
* Checks every minute, and a sale in this shop is sent to Whatnot straight away (was hourly).
* Settings page shows the check URL for a cron service, so quiet sites stay up to date.

= 0.5.1 =
* Code notes for the plugin's own database tables (no change in behaviour).

= 0.5.0 =
* A linked product moved to the Trash, switched to Draft or deleted in WooCommerce is set to 0 on Whatnot straight away, so it can't sell. Restore or publish it and the stock goes back.

= 0.4.0 =
* List & Sync box on each WooCommerce product page: status, stock and price per shop, sales per shop, this product's own hold-back, Check now, used in a break, Unlink and recent activity.
* Hold back can now be set per product.

= 0.3.1 =
* Linking is much faster on busy Whatnot accounts: show items, giveaways and break spots (no photo) are skipped, and listings another sync already manages (external ID starting "woo-") aren't offered, so their sales can't be counted twice.

= 0.3.0 =
* Price rules moved to the List & Sync Pro add-on. This plugin only changes stock; it never changes your prices.

= 0.2.0 =
* Checks every hour (and on Check now), so the plugin is light on your site and on Whatnot. New links are pushed straight away.
* Each check now reads every listing, so restocks and manual edits are caught on the same check.
* Hooks for add-ons: lavacards_ls_interval, lavacards_ls_sale_queued, lavacards_ls_page_after, lavacards_ls_show_pro, lavacards_ls_assets, lavacards_ls_default_rule, lavacards_ls_wants_prices, lavacards_ls_push_prices.

= 0.1.0 =
* First version: WooCommerce ↔ Whatnot stock sync, master shop, WooCommerce sales picked up, hold back, price rules, used in a break, activity log.
