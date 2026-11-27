# Data and privacy

Everything the extension stores: database tables, cookies, browser storage, data on orders and other items in the shop, with purpose, retention and consent, and what uninstalling deletes. It describes what the code does; whether that fits your shop's legal requirements (for example your privacy notice and your cookie consent) is for you to assess.

Short version:
- Shopper-related data exists only for *recently viewed* (with consent), for Store API sessions of headless frontends, and for statistics and order attribution (only where *Count recommendation statistics* is switched on).
- Statistics are anonymous daily totals: no customer, session, IP address or device data. The user agent is read to drop bots, never stored.
- No `localStorage` or `sessionStorage`, no third-party services, no data leaves the shop.

**Contents:** [Database tables](#database-tables) · [Cookies](#cookies) · [Browser storage](#browser-storage) · [Order data](#order-data) · [Other stored items](#other-stored-items) · [Uninstalling](#uninstalling)

## Database tables

Twelve tables, created by the extension's migrations. "Personal data" means the row can be linked to a customer, a context token or an order.

| Table | Purpose | Personal data | Retention | Consent |
|---|---|---|---|---|
| `mn_recommendation_setup` | Recommendation setups: name, type, type rules, maximum number of products, exclusions, active flag. | No | Until a user deletes the setup. | Not needed (shop configuration). |
| `mn_recommendation_setup_translation` | The setups' translatable heading per language. | No | Deleted with its setup or language. | Not needed (shop configuration). |
| `mn_recommendation_product_assignment` | Setups assigned to a product, with their order. | No | Deleted with the product or the setup, or when a user removes the assignment. | Not needed (shop configuration). |
| `mn_recommendation_category_assignment` | Setups assigned to a category, with their order. | No | Deleted with the category or the setup, or when a user removes the assignment. | Not needed (shop configuration). |
| `mn_recommendation_placement_setting` | Per placement and sales channel: the chosen setup, whether it's switched on, and the product box settings. | No | Deleted with the sales channel. When its setup is deleted, the row stays, without a setup and switched off. | Not needed (shop configuration). |
| `mn_recommendation_recently_viewed` | Logged-in customers' recently viewed products: customer id, product id, time of the view; at most 20 products per customer. | Yes (customer id) | Entries older than 30 days are deleted daily by the scheduled task `mn_recommendations.purge_recently_viewed`. Deleted at once when the customer withdraws consent or clears the list, and with the customer account. | Written only with the consent *Recently viewed products* (storefront cookie `mn-recently-viewed`) or the Store API consent `recentlyViewed`. |
| `mn_recommendation_co_purchase` | *Customers also bought*: per sales channel, pairs of products and the number of orders that contained both (orders of the last 90 days, pairs in at least 3 orders). | No (counts only, no order or customer reference) | Replaced completely on every rebuild (daily by the scheduled task `mn_recommendations.co_purchase_index`, or `bin/console mn:recommendations:index-co-purchase`). Deleted with the sales channel. | Not needed (anonymous counts). |
| `mn_recommendation_api_session` | Store API only: per context token (stored as a SHA-256 hash, never the token itself) the sales channel, the customer id when logged in, the consent statements, a guest's recently viewed list, the recommendation interactions used for order attribution (at most 10, product, setup, placement, page type and time), and a counter for the report limit. | Yes (pseudonymous: token hash; customer id when logged in) | Deleted by the daily scheduled task `mn_recommendations.purge_recently_viewed` 30 days after its last change, or 24 hours after its last change when neither consent was given. Deleted with the customer account and the sales channel. Inside the row, interactions count for 24 hours without statistics consent and 7 days with it; recently viewed entries for 30 days. | Recently viewed entries only with the consent `recentlyViewed`. Interactions and the report counter are written without consent where counting is on and expire with the visit (24 hours); with the consent `statistics` they are used for 7 days. |
| `mn_recommendation_daily_stat` | Statistics: impressions, clicks and add to cart per day, sales channel, setup, placement and page type. | No (anonymous totals) | Deleted after 13 months by the daily scheduled task `mn_recommendations.purge_statistics`. Deleted with the sales channel. Kept when a setup is deleted. | Not needed (anonymous totals). Written only where *Count recommendation statistics* is on. |
| `mn_recommendation_monthly_stat` | Statistics: the same totals per month, built from the daily totals so long periods load fast. | No (anonymous totals) | Months older than the 13-month retention are deleted by `mn_recommendations.purge_statistics`. Deleted with the sales channel. | Not needed (anonymous totals). |
| `mn_recommendation_monthly_rollup` | Statistics: bookkeeping of which months have been totalled (row count and sums per month and sales channel). | No | As `mn_recommendation_monthly_stat`. | Not needed. |
| `mn_recommendation_order_line_origin` | Which recommendation an order line came from; see [Order data](#order-data). | Yes (part of the order) | As long as the order line: deleted with it. Kept when the setup is deleted (the setup's name is stored with it). | Written only where counting is on. Interactions within the same visit count without consent; up to 7 days back only with the consent *Recommendation statistics* (cookie `mn-recommendation-statistics`) or the Store API consent `statistics`. |

*Customers also bought* also uses a temporary table `mn_recommendation_co_purchase_build` while it rebuilds; it is dropped at the end of the rebuild (MySQL also removes it if the connection ends first).

## Cookies

All cookies are first-party. The two consent cookies are set and removed by Shopware's cookie consent; the extension adds their entries to it. The extension writes the other two itself, for the path `/`, with `SameSite=Lax`, and `Secure` on HTTPS.

| Cookie | Purpose | Contents | Retention | Consent |
|---|---|---|---|---|
| `mn-recently-viewed` | Consent for *Recently viewed products* (cookie group *Comfort features*). | `1` | 30 days (Shopware's consent cookie); removed when the shopper withdraws consent. | It is the consent: set only when the shopper accepts the entry. |
| `mn-recently-viewed-list` | A guest's recently viewed list (logged-in customers' lists are stored in the database). Written by the server, `HttpOnly`. | Up to 20 product ids with the time of the view. | 30 days from the last view; deleted when consent is withdrawn or the list is cleared, and when the list is moved into the customer's list on login. | Set only with the consent `mn-recently-viewed`. |
| `mn-recommendation-statistics` | Consent for *Recommendation statistics* (cookie group *Statistics*). The entry is offered only in sales channels where counting is on. | `1` | 30 days (Shopware's consent cookie); removed when the shopper withdraws consent. | It is the consent: set only when the shopper accepts the entry. |
| `mn-recommendation-origins` | Remembers which recommendations the shopper clicked or added to the cart from, so an order can be attributed. Written by the browser, read by the server once when an order is placed. | Up to 10 entries: product id, setup id, placement, page type, time; plus the time of the last page view. No customer data. | Without consent: a session cookie, emptied after 30 minutes without a page view, entries older than 24 hours dropped. With consent: 7 days. Deleted when consent is withdrawn. Only created where counting is on (by a click or an add to cart from a recommendation); after counting is switched off, existing cookies are no longer extended and expire on their own. | Session cookie without consent; kept for 7 days only with `mn-recommendation-statistics`. |

Shopware's own cookies (for example the session and the cookie preferences) are not listed here; the extension sets no others.

## Browser storage

None. The extension's storefront scripts don't use `localStorage` or `sessionStorage` (the origin cookie above replaces them), and its administration scripts don't either.

## Order data

Where counting is on, each product line of a placed order that came from a recommendation gets one row in `mn_recommendation_order_line_origin`. Nothing else is written on orders: no custom fields, no line item payload.

| Field | Content |
|---|---|
| `order_line_item_id`, `order_line_item_version_id` | The order line. |
| `order_id`, `order_version_id` | The order. |
| `sales_channel_id` | The order's sales channel. |
| `setup_id`, `setup_name` | The setup the product was recommended by, and its name at the time of the order. |
| `placement` | Where it was shown (for example `cart`, or the element). |
| `page_type` | The type of page it was shown on (product, category, home, landing, other). |
| `ordered_at` | The order time. |
| `line_total_gross`, `currency_factor` | The line's gross total in the order currency and the currency factor, for revenue in the statistics. |
| `created_at` | When the row was written. |

- **Shown:** in the administration's order detail (which recommendation each line came from) and, summed up, in the statistics.
- **Retention:** as long as the order line; deleting an order deletes its rows. Orders created in the administration are not attributed.
- **Consent:** see the table row above: the same visit without consent, up to 7 days back with statistics consent.

## Other stored items

| Item | Where | Purpose | Retention |
|---|---|---|---|
| Plugin configuration `MnRecommendations.config.trackingEnabled` | Shopware's system configuration, for all sales channels or per sales channel | *Count recommendation statistics* switch. | Until changed; deleted on uninstall without keeping user data. |
| Role privileges | Shopware's roles (`acl_role`) | The *Recommendations* privileges (`mn_recommendation_setup.viewer`, `.editor`, `.creator`, `.deleter` and what they include) are stored in a role when it is saved. A migration adds `mn_recommendation_statistics:read` to every role that has the *Recommendations* viewer privilege. | Until the role is changed or deleted; uninstalling doesn't remove them (see [Uninstalling](#uninstalling)). |
| Shopping Experiences elements | Shopware's layouts (`cms_block`, `cms_slot` of type `mn-recommendations`) | The *Recommendations* element where a user placed it, with its settings (setup id, source, presentation, box layout and settings). | Until a user removes it from the layout; uninstalling doesn't remove it. |
| Scheduled tasks | Shopware's `scheduled_task` | `mn_recommendations.co_purchase_index`, `mn_recommendations.purge_recently_viewed`, `mn_recommendations.purge_statistics`, each daily. | Registered on activation, removed by Shopware on deactivation. |
| Migrations | Shopware's `migration` | Which of the extension's migrations have run. | Removed on uninstall without keeping user data. |
| Log entries | The shop's log, as configured | Warnings when something fails: the OpenSearch search of rule-based recommendations, writing statistics, a Store API session, attributing an order (with the order id). | As the shop's log retention. |

## Uninstalling

Uninstalling first deactivates the extension. Deactivating alone deletes no data; Shopware removes the extension's scheduled tasks and registers them again on the next activation. The database, configuration, scheduled-task, role, layout and storefront effects below were observed on Shopware 6.7.16.0 with `plugin:deactivate`, `plugin:uninstall` with and without `--keep-user-data`, installing again and `composer remove`.

**Without keeping user data** (`bin/console plugin:uninstall MnRecommendations`, or uninstalling in the administration without the option to keep the data):
- the twelve tables in [Database tables](#database-tables) are dropped with all their rows: setups, assignments, placements, recently viewed lists, Store API sessions, co-purchase data, statistics and the origins of order lines;
- the plugin configuration `MnRecommendations.config.trackingEnabled` is deleted for every sales channel;
- the records of the extension's migrations are deleted, so installing again starts from empty tables.

**Keeping user data** (`bin/console plugin:uninstall MnRecommendations --keep-user-data`, or the corresponding option in the administration): tables, configuration and migration records stay. Installing the same or a newer version again continues with them.

**In both cases these stay** and can be removed by hand if you want:
- **Role privileges** in roles (see [Other stored items](#other-stored-items)). Without the extension they grant nothing.
- **Shopping Experiences elements** of type `mn-recommendations` in layouts, with their settings. Without the extension the storefront renders only the empty block around them (no heading, no products); remove the element from your layouts before uninstalling.
- **Cookies in shoppers' browsers** stay until they expire (at most 30 days; `mn-recommendation-origins` at most 7 days). The extension's entries disappear from the cookie consent.
- **Order data outside the extension's tables:** none; orders themselves are unchanged.
- **Built files** in the shop's `public/` directory (`public/bundles/mnrecommendations` and the extension's script in compiled theme folders) stay after `composer remove`; they contain no data.
