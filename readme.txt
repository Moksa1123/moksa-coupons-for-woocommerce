=== Moksa Coupons for WooCommerce ===
Contributors: moksa0923
Tags: coupons, woocommerce, bogo, cart conditions, ai
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
WC requires at least: 10.7
WC tested up to: 11.4
Stable tag: 1.5.4
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

AI-first WooCommerce coupon toolkit: BOGO, cart conditions, role limits, scheduling, URL coupons, auto-apply and one-click templates.

== Description ==

Moksa Coupons for WooCommerce is a free, modular coupon toolkit that brings the premium coupon features merchants usually pay for — BOGO, cart conditions, scheduling, URL coupons and more — to every WooCommerce store, and makes every coupon action available to the WordPress Abilities API, the in-dashboard AI assistant and external AI tools over MCP.

Every feature is a separate module that is **off by default**; turn on only what you need under the plugin's own "Moksa coupon → Settings" screen.

= Coupon features =

* **BOGO (Buy X Get Y)** — buy N of a product/category, get M of a different product/category free or discounted. An item set on both sides counts as bought and is not discounted; for buy one get one free on the same item, use the Nth-item discount.
* **Nth-item discount** — every N of a chosen set (or the whole store) discounts the Nth item — free, percent or a fixed amount (e.g. half price on the 2nd item), once or repeating.
* **Mix & Match** — pick any N from a set for one fixed bundle total (any 3 for $299) or a percent off the whole set.
* **Cart conditions** — minimum subtotal / quantity, customer-history rules (first-order-only, min/max orders or spend; guests who are not logged in count as new customers), required/excluded products and categories.
* **Role restrictions** — limit a coupon to chosen user roles.
* **Scheduling** — start/end date-time and day-of-week / time-of-day windows, enforced at checkout.
* **Free gift** — auto-add a gift product to the cart when the coupon applies. While the gift is out of stock the coupon cannot be used, and the customer is told why.
* **Shipping override** — make a coupon set free shipping or a percentage/fixed shipping discount.
* **Stacking control** — allow or block combining a coupon with other coupons.
* **Discount cap** — cap the maximum amount a percentage coupon can discount.
* **Auto-apply** — apply qualifying coupons automatically, no code needed.
* **URL coupons** — a pretty `/coupon/<code>` link (with server-side QR) and an optional `?coupon=` apply, that auto-applies on click.
* **Coupon templates** — 50+ ready-made presets (new customer, spend-and-save, free shipping, BOGO, Nth-item, seasonal sales…) you can apply, tweak and create in one click.
* **Reports** — per-coupon usage and total discount, cached hourly.
* **Front-end coupon wall** — a `[moksafocou_coupons]` shortcode that lists your advertised coupons as copy-to-clipboard cards.

= AI, Abilities and MCP (optional) =

Every coupon action is registered as a WordPress Ability, so the same capability is reachable from:

* the **in-dashboard AI assistant** — create or look up coupons by typing in plain language (uses the WordPress AI Client, which you configure with your own provider);
* the **WordPress Abilities API** and REST API;
* an optional **MCP server** that exposes coupon abilities to external AI tools. It is served by the shared Moksa MCP endpoint (`/wp-json/moksa/v1/mcp`), which lists the tools of every Moksa plugin you have switched it on in; the older `/wp-json/moksafocou/v1/mcp` keeps working and lists coupon tools only.

These features are off by default and respect WordPress capabilities — every ability and REST route checks the current user's `manage_woocommerce` (or a coupon-specific) capability. Over external MCP, tools that change coupons are all off by default and are switched on one by one. Each needs its own capability (for example `delete_shop_coupons` to delete), and each runs in two steps: the change is first proposed with a summary, and only carried out when the AI tool confirms it with a one-time token (valid for 10 minutes, usable once). Recent changes made this way are listed on the settings screen.

Use a dedicated account with only the permissions it needs for the application password you give an AI tool. If the AI tool is set to approve tool calls automatically, switching on a change tool lets the AI confirm that change by itself — the site cannot tell the difference.

= Off by default, enable what you need =

Every feature is a separate module and ships turned off. The AI assistant, Abilities and MCP integrations build on the WordPress Abilities API and AI Client included in WordPress 7.0 (this plugin's minimum), but stay inactive until you switch them on; the core coupon features need no AI configuration at all.

= Source =

Source code and issue tracker: [github.com/Moksa1123/moksa-coupons-for-woocommerce](https://github.com/Moksa1123/moksa-coupons-for-woocommerce).

== Installation ==

1. Upload the plugin to `/wp-content/plugins/moksafocou`, or install it from the Plugins screen.
2. Activate it. WooCommerce must be active.
3. Open **Moksa coupon → Settings** (or, until you enable the independent menu, **WooCommerce → Coupon settings**) and switch on the modules you want. Everything is off by default.

== Frequently Asked Questions ==

= Does it work without the AI features? =

Yes. All coupon features (BOGO, conditions, scheduling, URL coupons, templates, etc.) work on a standard WooCommerce store with no AI configuration. The AI assistant, Abilities and MCP are optional and off by default.

= Does the plugin send my data anywhere? =

No, not on its own. The plugin makes no outbound requests. The only way data leaves your site is if you enable the optional AI assistant — then the natural-language text you type is sent to the AI provider you configured in WordPress's AI Client. See "External services" below.

= Why does my Buy X Get Y coupon not discount the same product? =

An item set both as the item to buy and as the gift counts as bought, so it is never discounted. The coupon editor points this out. For buy one get one free on the same product or category, use the "Nth-item discount" type: every 2 items, 1 free.

= Can a returning customer use a first-purchase coupon as a guest? =

Yes, if they check out without logging in. Order history is only known for logged-in customers, so guests count as new customers. To prevent this, require an account at checkout, or also limit the coupon to a user role.

= What happens to my coupons if I deactivate or delete the plugin? =

The coupons stay in WooCommerce, but the limits set with this plugin (conditions, roles, schedule, discount cap and so on) no longer work, so more people may be able to use them. When you click Deactivate, the plugin shows how many live coupons are affected so you can set them to draft first. Deleting the plugin also deletes those settings.

= What happens when I add or remove a coupon on an existing order? =

The order's coupons are calculated again with the same rules as the cart: maximum discount, tiers, Buy X Get Y, Nth-item and Mix & Match. Changing only a quantity does not recalculate them; add or remove a coupon to do so. Orders you do not edit stay as they are. The coupons are calculated with their current settings: if you have changed a coupon, or deleted a tier that has ended, the amount of an older order changes when you recalculate it. Tiers with dates are those of the day the order was placed. If a product on the order has been deleted, the order screen asks you to check the amount. If the coupon was deleted and the order was placed before 1.5.3, the original rules are not known; the order screen asks you to check the discount.

= Is it compatible with HPOS and block checkout? =

Yes. The plugin declares compatibility with WooCommerce High-Performance Order Storage and the cart/checkout blocks.

== External services ==

This plugin can connect to a third-party AI provider, but only when you, the site administrator, explicitly enable an optional feature, and only through infrastructure you configure yourself. The plugin bundles no AI SDK and ships with every AI/MCP feature turned OFF by default. The plugin makes no outbound HTTP requests of its own.

**AI coupon assistant (optional, off by default).** When you enable this feature, the natural-language text you type in the admin to create or query coupons — plus the coupon parameters needed to fulfil that request — is sent to the AI model provider you have configured in WordPress's AI Client (WordPress 7.0+). The plugin does not choose a provider, does not include or transmit any API keys of its own, and makes no AI request unless you enable the feature and configure a provider. Which provider receives the text, and the terms and privacy policy that apply, depend entirely on the AI Client connector you set up. Please review your chosen provider's terms of service and privacy policy.

**External MCP server (optional, off by default).** When you enable this feature, the plugin exposes coupon abilities to external AI tools over the Model Context Protocol. This is an inbound, authenticated endpoint: a request must come from a logged-in user with the `manage_woocommerce` capability. The plugin does not send your data to any external service through this feature; it only answers authorised incoming requests. Tools that change coupons stay off over external MCP until you switch them on one by one. For each call the plugin keeps a short log on your own site (time, account, tool name, outcome and a fingerprint of the arguments — never the arguments themselves); nothing is sent anywhere.

== Screenshots ==

1. One-click coupon templates, grouped by goal with a category sidebar and a recently-used row.
2. Quick-configure a template — code, discount, usage limits, expiry, description — before creating the coupon.
3. Modular settings: switch on only the coupon features you need. Everything is off by default.
4. Every advanced coupon setting in one tabbed panel on the coupon editor (schedule, role, cart and customer conditions, BOGO, gift, shipping, stacking, URL, front-end).
5. Coupon management hub with at-a-glance counts, quick links and per-coupon reports.
6. Front-end coupon wall rendered by the [moksafocou_coupons] shortcode.

== Changelog ==

= 1.5.4 =
* Fix: wrong amount when staff added or removed a coupon on an order that has a Nth-item or Mix & Match offer and a product priced at 0. The free product was not counted as an item, so the customer could be charged too much or too little. Checkout itself was right.
* To check past orders: look for orders with such an offer and a product priced at 0 whose coupons were changed in the admin or over the REST API while 1.5.3 was active. Compare the order total with what the customer paid. The update does not change existing orders; adding or removing a coupon calculates the offer again.
* Fix: when a gift runs out, a classic checkout page that does not update its order summary (some themes and checkout plugins) is stopped once with the reason, and the next try goes through. Before, it was stopped until the page was reloaded.
* Fix: the Buy X Get Y message about a gift with variations looks at the variations the customer can still choose.
* Note: since 1.5.3, tiers look at prices after the member or wholesale prices of other plugins, so a cart may reach a lower tier than in 1.5.1.

= 1.5.3 =
* Fix: a coupon added to an order, or recalculated on one, now follows its maximum discount and its tiers. Before, an order edited in the admin could get a larger discount than the coupon allows.
* Fix: Buy X Get Y, Nth-item and Mix & Match discounts are kept and worked out again when coupons are added to or removed from an order. Orders are not changed until someone edits their coupons.
* Change: when coupons on an order are recalculated, tiers with dates are those of the day the order was placed, not of today. The current settings of the coupon are used.
* Fix: in shops that enter prices with tax, removing a Buy X Get Y, Nth-item or Mix & Match coupon from an order brings back the right full price. Before, the amount due could be too high.
* Fix: when a product on an order has been deleted, the discount of these offers is kept, and staff are asked to check the amount.
* Change: minimum and maximum spend, tiers and subtotal rules now look at the subtotal before special-price offers (Buy X Get Y, Nth-item, Mix & Match). A coupon with a minimum spend may start to apply, a tier may be reached sooner, and a coupon with a maximum spend may stop applying.
* Fix: a free gift no longer counts as one of the items of an Nth-item or Mix & Match offer.
* Change: a coupon with a free gift cannot be used while the gift is out of stock, even if it also gives a discount. If the gift runs out while the coupon is in the cart, both are removed, and the customer sees the reason and the new total before ordering. Orders already placed do not change.
* Fix: the order note about coupon effects also lists the savings of Nth-item and Mix & Match coupons.
* Fix: a gift removed in the block cart is added back while its coupon is applied, and it no longer shows a remove button.
* New: the block cart and checkout show the messages the classic cart already had, such as "add the gift to your cart".
* New: the coupon editor points out items set on both sides of a Buy X Get Y coupon. They count as bought and are not discounted, as before.
* New: before the plugin is deactivated, the Plugins screen shows how many live coupons depend on it.
* Fix: coupon reports include the savings of Buy X Get Y, Nth-item and Mix & Match coupons instead of showing 0.
* Fix: updating an order keeps the coupons already applied to it. Coupon conditions are checked when a coupon is first added to an order.
* Fix: a coupon added to an order in the admin or over the REST API is checked against that order's customer and items, not against the person adding it. When it does not apply, the message names the condition.
* Fix: the moksafocou_coupon_allowed_for_user filter (used by membership and tier add-ons) now receives the order's customer when staff add a coupon to an order.
* Change: coupons that cannot be combined are now also checked on orders. To swap one coupon for another over the REST API, remove the old one first, then add the new one.
* Note: to give a discount the conditions do not allow, staff can still edit the order amount.
* Fix: saving the settings page no longer overwrites a value that someone else changed while the page was open. The page says which setting changed and shows the current value.
* Fix: the settings import and tools buttons of other Moksa plugins keep working when this plugin provides the shared settings component.
* Change: the shared settings component is updated (moksa-kit 1.3.2), and the AI assistant also includes the tools of Moksa Group Buy when it is installed.
* The bundled translation now uses less memory.

= 1.5.1 =
* Change: a destructive action confirmed in the AI assistant or through MCP runs once even when the same confirmation is sent several times at the same moment. Which request goes ahead is now decided by the database, whatever object cache the site uses.
* Change: the MCP endpoint (and the older /moksafocou/v1/mcp address) accepts application passwords on sites where the theme or another plugin checks the logged-in user before the REST API starts.
* Change: the shared AI assistant and MCP server components are updated (moksa-ai 1.3.16, moksa-mcp 1.1.4).

= 1.5.0 =
* Change: admin and front-end pages that have nothing to do with coupons load far less of this plugin's code. The coupon editor fields, the settings screen, the shortcode and the schedulers are loaded only on the pages that use them.
* Change: the shared AI assistant and MCP server components are updated (moksa-ai 1.3.15, moksa-mcp 1.1.3) and load their parts only when a request needs them. Admin pages no longer start the WordPress Abilities API just to show the assistant button, so the plugins' ability code is loaded only when the assistant, the REST API or MCP actually uses it. Abilities, MCP tools and the dashboard assistant work as before.
* Change: the plugin no longer ships an unused Composer autoloader.

= 1.4.3 =
* Change: the settings this plugin reads on most pages are loaded together with the other Moksa plugins' settings in one database query, and settings that were never saved are no longer looked up again on every page.
* Change: the coupon settings screen no longer loads the Command Palette and the block editor scripts it does not use, so it opens with far less JavaScript. Every other admin page keeps them.
* Change: the "On this page" list is removed from the settings screens; the search box stays.
* Change: the shared Moksa settings component is updated to 1.3.0.

= 1.4.2 =
* Change: when a WordPress.org language pack is installed, strings it has not translated yet are filled in from the bundled Traditional Chinese translation instead of showing in English; the language pack still wins where it has a string. This also applies to the block editor strings.
* Change: on a settings tab with only one section, the "On this page" list is no longer shown, so the settings use the full width.
* Change: the save bar at the bottom of the settings screens lines up with the sections above it.
* Change: the category list on the coupon templates screen has more space between entries, and the hovered entry is easier to see.
* Change: the shared Moksa settings component is updated to 1.2.3.

= 1.4.1 =
* New: a search box on the settings screens finds a setting by name or description, and an "On this page" list jumps to each section.
* New: each section shows how many of its features are switched on, also while the section is folded.
* Change: if the settings could not be saved in the background (the save address is unavailable), the screen now saves them the classic way instead of asking you to try again.
* Change: the shared Moksa settings component is updated to 1.2.2.

= 1.4.0 =
* New: the settings screens save without reloading the page. Only the settings you changed are sent, a counter shows how many changes are not saved yet, the save button stays in view at the bottom, Ctrl/Cmd+S saves, and the browser warns you before you leave with unsaved changes.
* New: if someone else saved the same setting after you opened the page, you are shown their value and can keep yours or use theirs. Nothing is saved until you choose.
* New: every value is checked on the server before anything is written; if one value is not accepted, nothing on that save is changed and the setting is highlighted.
* New: the list of recent MCP changes is loaded only when you open it, so the settings screen opens faster.
* Change: switching a module on or off asks you to reload the page to see its menus and screens.
* Change: only administrators can choose which change tools AI may use over MCP; shop managers see the list but cannot change it.
* Change: a ?coupon= link whose code cannot be used now leaves the page unchanged, the same as an unknown code.
* Fix: without JavaScript, every settings tab is shown instead of only the first.
* Fix: the "20% off specific products" suggestion showed a broken percentage in English.
* Fix: the shared Moksa AI component checks permissions again before carrying out a change it proposed, rejects changes that have no confirmation step, and no longer shows "Array" in its confirmation reply.
* Faster: over MCP, the tool list is answered from cache without loading every ability.
* Compatibility: PHP 8.6.

= 1.3.2 =
* Security: with "Coupon URLs" switched on, coupons were made publicly queryable, so a visitor who was not logged in could list published coupon codes through archive, feed, search and oEmbed URLs. Coupons are now never public content; coupon links (/coupon/your-code) and ?coupon= links keep working as before. Update as soon as possible if you use coupon URLs.

= 1.3.1 =
* Fix: the shared Moksa AI component no longer changes other plugins' abilities. It used to rewrite every ability's input and output schema on the site, which broke tools such as Novamira's execute-ability ("output[data] is not of type string"). Now only the input schema of Moksa's own abilities is adjusted for AI models.
* Fix: on sites with a persistent object cache (Redis/Memcached), one-time tasks (upgrade, coupon index build, rewrite-rule flush) no longer repeat on every request, and first activation no longer re-enables a module the owner had switched off.
* Compatibility: WordPress 7.2. Line-style admin menu icon; coupons are never picked by the new /random URL.
* Fix: the QR code preview on the coupon edit screen showed only part of the code.
* Fix: the coupon cards block settings in the editor are now translated.

= 1.3.0 =
* New: one MCP endpoint for the whole site, /wp-json/moksa/v1/mcp, shared by every Moksa plugin you have switched MCP on in. The old /wp-json/moksafocou/v1/mcp keeps working and lists coupon tools only.
* New: over MCP, tools that change coupons are switched on one by one in Settings → AI and external openness. Each needs its own permission (for example "delete coupons" to delete), and each runs in two steps: the change is proposed with a summary first, and only carried out when the AI tool confirms it with a one-time token (valid for 10 minutes, usable once). The old all-or-nothing "Allow external MCP to make changes" switch is gone; after updating, every change tool starts switched off.
* New: the settings screen lists the latest changes made over MCP (time, account, tool, result). Only a fingerprint of what was sent is kept, never the content.
* Fix: an automatically applied coupon is no longer forced into a cart that already holds an "individual use only" coupon, and an "individual use only" coupon is no longer applied automatically on top of a code the customer entered. The customer's own coupon is always kept.
* Fix: when a customer applies an "individual use only" coupon, the automatically applied coupon it removes no longer comes straight back.
* Fix: a coupon issued to one customer no longer shows up in the public coupon list, even when it was copied from a template marked "show in list".
* Improvement: looking up coupons (auto-apply, URL coupon codes, My coupons, expiry reminders, reports) now uses an index instead of searching every coupon, which is faster on stores with many coupons. The index is built in the background right after the update.
* Improvement: the shared QR code is written in a form that survives output escaping; it scans the same.
* Improvement: uninstalling removes this plugin's settings by name instead of a database pattern match.
* Removed: leftover code of the plugin's old built-in chat window, which the shared Moksa AI chat replaced earlier, and its two settings.
* Tested with WooCommerce 11.3.

= 1.2.1 =
* Auto-apply: a coupon the plugin added automatically is now taken back out of the cart once it can no longer apply - for example after it is set to draft, trashed or deleted. The block cart never ran WooCommerce's own clean-up, so such a coupon stayed in the cart as a NT$0 line until checkout refused it. Coupons the customer typed in are not touched.
* Tiered discounts: the "add NT$X more to upgrade" prompt and the tier shown on the coupon line ("(18% off)") can now be switched off separately, in both the block and the classic cart and checkout. Use the moksafocou_tiers_show_nudge filter for the prompt and moksafocou_tiers_label_current for the coupon line. In 1.2.0, turning the prompt off in the block cart also removed the tier from the coupon line.

= 1.2.0 =
* Tiered discounts now work in the block cart and checkout, which WooCommerce uses by default. The "add NT$X more to upgrade your discount" line and a progress bar appear under the totals; until now they were only shown on the classic cart and checkout, so on most stores they did not appear at all.
* Tiered discounts: the coupon line now names the tier the cart has reached, for example "Store-wide offer (18% off)" — or "82 折" on Traditional Chinese sites. A discount of NT$247 under a coupon advertised at 15% no longer leaves customers guessing that they had already moved up a tier. Works on both the block and the classic checkout.
* Tiered discounts: each tier can have an optional start and end date (site timezone, both inclusive). An opening-offer tier can end on 31 December and its replacement start on 1 January, and the ladder switches over at midnight with nothing to schedule. A tier outside its dates is neither applied nor shown as the next tier to reach. A tier whose end date is before its start date is kept as entered and a warning is shown, rather than being removed.
* Auto-apply: when the box is ticked on a coupon that cannot be applied automatically — one with a per-customer limit, an email restriction or an overall usage limit — the coupon screen now says which setting is in the way and why, and a notice appears on save. Previously the coupon simply never appeared in the cart.
* Tested with WooCommerce 11.1.

= 1.1.2 =
* Fix: on the WordPress plugin-update screen the AI assistant button appeared a second time inside the update progress frame. It is no longer loaded inside admin iframes.
* Fix: attributes in the AI assistant panel are now escaped as attributes, not only as text.
* Settings screens use a wider layout (up to 1500px).

= 1.1.1 =
* WordPress 7.1 compatibility: tested against 7.1. Read-only coupon tools now also declare the unified `public` flag introduced in 7.1, so AI clients and MCP adapters can discover them without channel-by-channel configuration. Tools that change or delete coupons are the other way round: whether an MCP client is offered them now follows the plugin's own "expose destructive abilities" setting, which is off by default — so a third-party MCP adapter cannot offer a destructive tool you have not asked for. Every tool is still gated by its own capability check.
* Fix: the coupon-cards block preview in the editor rendered without its stylesheet. WordPress 7.1 always renders the post editor inside an iframe, and the card styles are now declared on the block itself, so the preview matches the front end.
* Internal: the settings-screen presentation layer moved into a shared bundled library. No change to behaviour or to stored settings.

= 1.1.0 =
* Fix: the assistant could fail with a "Bad Request (400)" before it ran anything, so no question could be answered at all. Several coupon tools described a field as accepting more than one data type, which one of the supported AI providers rejects outright — and it rejects the whole set of tools, not just those. Every field now declares a single type.
* Fix: asking how many coupons there are could produce a made-up number. The list tool returns at most 50 rows, and the count it reported was the number of rows returned, which reads as a total. It now also reports the real total, and there is a dedicated counting tool for "how many" questions.
* New: a tool that reports how many coupons exist, broken down by enabled, disabled and expired.
* Advanced rule values may now arrive as a JSON string as well as a native value, so a rule written by an assistant is stored correctly instead of being silently saved as an unmatched single entry.

= 1.0.2 =
* Fix: the coupon-cards block title/description and the AI assistant's Clear / Close / Send / Confirm / Cancel controls now render in English (they could show Traditional Chinese regardless of site language). The block's text domain was also corrected so its strings localise properly.

= 1.0.1 =
* Bundle the Traditional Chinese (zh_TW) translation so the plugin is localized on install; community translations continue on translate.wordpress.org.

= 1.0.0 =
First public release. A free, modular, AI-first WooCommerce coupon toolkit — every feature is a separate module, off by default, enabled under "Moksa coupon → Settings".

Coupon types & discounts:
* BOGO (Buy X Get Y), Nth-item discount and Mix & Match set-price mechanics — at most one special-price coupon per cart, and their savings show transparently on the created order.
* Tiered discounts (ladder by subtotal / quantity / weight, percent or fixed, best-for-cart wins), a percentage discount cap, free gift, shipping override (free / percent / fixed), stacking control and auto-apply.

Conditions & rules:
* Cart conditions (minimum subtotal / quantity, customer-history, required / excluded products and categories), scheduling (date-time + day/time windows), role restrictions, shipping-region and payment-method conditions — all enforced at checkout, classic and block.
* A visual AND/OR advanced rule builder with 25 condition types.

Distribution & front-end:
* URL coupons with a pretty /coupon/<code> link and server-side QR plus an optional ?coupon= apply, 50+ one-click coupon templates, a [moksafocou_coupons] front-end coupon wall (shortcode + Gutenberg block) with eligibility hints and a live expiry countdown, a cart "you saved $X" savings summary and a free-shipping threshold nudge.

Management:
* An independent "Moksa coupon" admin menu with a dashboard, per-coupon / revenue / per-campaign reports, a consolidated tabbed coupon-settings metabox with type icons, a live editor summary, coupon-list status / bulk / duplicate tools, CSV import / export, a "My coupons" My Account page, post-purchase remarketing coupons and expiry-reminder emails.

AI, Abilities & MCP (optional, off by default):
* Every coupon action is a capability-checked WordPress Ability, reachable from an in-dashboard AI assistant (WordPress 7.0 AI Client), the REST API and an optional self-built MCP server. Tools that change coupons are switched on one by one over external MCP, each with its own capability, and run as a propose / apply confirmation flow.

Platform integration:
* Companion-plugin hooks so a separate points / membership / group-buy plugin can own value, identity and attribution: a moksafocou_coupon_redeemed event on paid orders and a moksafocou_coupon_allowed_for_user filter (e.g. for VIP-gated coupons).

Quality:
* A single source of truth for coupon-type labels (no raw slugs in reports / emails), cached reports and a bounded customer-history lookup, first-run safe-default module seeding, a soft cross-module dependency advisory, a prefix-based uninstall cleanup, and a WordPress.org-clean build.

== Upgrade Notice ==

= 1.5.4 =
Fixes a wrong amount when staff change the coupons of an order that has a Nth-item or Mix & Match offer and a product priced at 0. See the changelog for which orders to check.

= 1.5.3 =
Discount caps, tiers and offers now also apply when you edit an order's coupons. Minimum and maximum spend use the subtotal before Buy X Get Y, Nth-item and Mix & Match offers, so check coupons with a maximum spend.

= 1.5.1 =
Confirmed AI and MCP actions run exactly once, and MCP works with application passwords on more sites.

= 1.5.0 =
Much less code is loaded on pages that are not about coupons.

= 1.4.3 =
Fewer database queries on every admin page and a much lighter coupon settings screen.

= 1.4.2 =
Strings missing from the WordPress.org language pack fall back to the bundled Traditional Chinese translation, and the settings screens get tidier spacing.

= 1.4.1 =
Settings screens get a search box, a section list and per-section on/off counts.

= 1.4.0 =
Settings save without reloading the page, with an unsaved-changes counter and a warning when someone else changed the same setting.

= 1.3.2 =
Security fix: if you use coupon URLs, published coupon codes could be listed by visitors. Update immediately.

= 1.3.1 =
Fixes a conflict where the shared Moksa AI component changed other plugins' AI abilities, and repeated background tasks on sites with Redis or Memcached.

= 1.3.0 =
One MCP endpoint for all Moksa plugins. MCP tools that change coupons are now switched on one by one (all off after updating; re-enable under Settings → AI and external openness). Purge any page cache after updating.

= 1.2.1 =
Auto-applied coupons that have been drafted or deleted no longer linger in the block cart. The tier upgrade prompt and the tier on the coupon line can be switched off separately.

= 1.2.0 =
Tiered discounts now show their upgrade prompt and current tier in the block cart and checkout, and tiers can have start and end dates. If you added your own CSS or script to show the tier, remove it after updating or it will appear twice.

= 1.1.2 =
Small fixes: the AI assistant button no longer appears twice on the plugin-update screen, and settings screens use a wider layout.

= 1.1.1 =
Compatibility with WordPress 7.1, plus a fix for the coupon-cards block preview in the editor.

= 1.0.0 =
First public release.
