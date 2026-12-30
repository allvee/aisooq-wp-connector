=== SellAIGo for WooCommerce ===
Contributors: sellaigo
Tags: woocommerce, fraud prevention, cash on delivery, abandoned cart, order management
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.1
WC tested up to: 11.4
Stable tag: 3.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop fake and repeat orders at checkout, and run your WooCommerce orders, unfinished carts, customers and products from your SellAIGo account.

== Description ==

SellAIGo for WooCommerce connects your shop to your own store on [SellAIGo](https://sellaigo.com), a commerce platform for running orders, delivery, customers and marketing in one place. It is made for shops that sell with cash on delivery, where a fake order costs you the delivery both ways.

**Checks before an order is placed**

* **Your own list.** Block a phone number, an email or an IP address (or a range), or always allow one. A person you allow passes every other check.
* **Repeat orders.** Refuse a second order from the same phone or email for as many hours as you choose. A cancelled order, or an online payment that was never finished, does not count.
* **Fake details.** A made-up name, a wrong phone number or a nonsense address is caught while the customer types, and again when the order is placed.
* **Too many tries.** An IP address that keeps failing the checks is stopped for a while.
* **Courier record.** Refuse a number whose past parcels were mostly not received. You choose the percentage and how many parcels count as enough to judge by.
* **A clear answer.** A customer who is refused sees why, with buttons to call you, message you on WhatsApp or open Messenger. You can change every sentence.
* **A record.** Every refused checkout is listed, with the reason, so you can see whether a rule is turning away real customers.

You decide whether a failed check refuses the order, puts it on hold or only adds a note. Every check is off until you switch it on. Your own list and the repeat-order check work inside your shop and send nothing anywhere. If SellAIGo cannot be reached, the order goes through: a problem on our side never closes your checkout.

**Your shop in SellAIGo**

* **Orders** appear in SellAIGo as they come in, and are updated, not doubled, when something changes.
* **Unfinished carts** are sent after a wait you set, so your team can follow up.
* **Customers, products, categories and brands** can be copied one way or both ways.
* **Analytics events** go to SellAIGo, which passes them on to the ad accounts you connected there.
* **Content** from SellAIGo, such as an FAQ or a list of store locations, can be shown with the shortcodes `[sellaigo_content]` and `[sellaigo_content_list]`.

Sending happens in the background with automatic retries, so your checkout never waits for it.

**You need a SellAIGo account** for everything except your own list and the repeat-order check.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Open **SellAIGo** in the admin menu.
3. Sign in at [admin.sellaigo.com](https://admin.sellaigo.com) (or create your store there), open **Developers, Apps (OAuth)** and add an app for this shop. Tick what it may use: orders, plus customers, products, brands, categories and collections if you will copy those.
4. Copy the Store SID, Client ID and Client secret into the plugin, save, and press **Verify**.
5. Choose what to send under **Sync**, and which checks to use under **Fraud & courier**.

Nothing leaves your site before step 4. Once you are connected, new orders are sent; every other kind of sending is off until you switch it on.

== External services ==

This plugin connects to SellAIGo, the service it is made for. It contacts no other service. The connection is made only after you enter your own credentials.

**SellAIGo admin API** (`https://api.admin.sellaigo.com`, or the address you enter) receives:

* your Store SID, Client ID and Client secret, to sign in, when you press Verify and about once an hour while the plugin is in use;
* each new or changed order, if order sending is on: items, prices, notes, payment and delivery method, the customer's name, phone, email and addresses, IP address, browser, and how the visitor reached your shop (landing page, referrer, campaign tags and ad click ids from first-party cookies);
* unfinished checkouts, if you switch that on: the cart and whatever contact details the visitor typed;
* customers, products, categories, brands and redirects, if you switch those on;
* a phone number, when you ask for its courier record or switch on the courier check. SellAIGo looks it up with BDCourier and Bangladeshi courier companies.

**SellAIGo storefront API** (`https://api.sellaigo.com`, or the address you enter) receives:

* the name, phone and address typed at checkout, with the visitor's IP address and browser, if you switch on checkout screening;
* shop events (page view, product view, add to cart, checkout, purchase) with the visitor's IP address, browser and ad cookies, if you switch on analytics. SellAIGo passes these to the ad and analytics accounts you connected there, such as Meta, TikTok and Google;
* requests for the content you show with the shortcodes. These carry your Store SID and nothing about the visitor.

SellAIGo's [terms of service](https://sellaigo.com/en/terms) and [privacy policy](https://sellaigo.com/en/privacy).

The plugin adds a suggested text to your site's privacy policy guide, and takes part in WordPress's personal data export and erasure.

== Frequently Asked Questions ==

= Does it work without a SellAIGo account? =

Partly. Your own block and allow list and the repeat-order check run inside your shop. Everything else needs a SellAIGo store.

= Can it turn away a real customer? =

Any rule can. Each one is off until you switch it on, a refused customer always sees how to reach you, every refusal is recorded with its reason, and a number on your allow list passes all the checks. Choose "on hold" instead of "refuse" while you are learning which rules suit your shop.

= Do my products have to match the ones in SellAIGo? =

No. An order is sent with its own product names, codes and prices.

= Can one shop connect to several SellAIGo stores? =

No. One WooCommerce shop connects to one SellAIGo store.

= Does it work with the block checkout and with High-Performance Order Storage? =

Yes, with both.

= I used the older SellAIGo Connector or AI Sooq Connector =

Deactivate the older plugin first. This one then takes over its settings, block list, unfinished carts and order links. The old shortcodes keep working.

= Where is the source code? =

In this plugin: nothing is minified or compiled. Development is on [GitHub](https://github.com/allvee/aisooq-wp-connector).

== Screenshots ==

1. Connect your shop in three steps.
2. Choose which checks run at checkout.
3. Every refused checkout, with the reason, and one press to block or allow.

== Changelog ==

= 3.0.2 =

* The new SellAIGo logo and colours.

= 3.0.0 =

* New name: SellAIGo for WooCommerce. Settings, block list, unfinished carts and order links from the earlier versions are carried over, and the earlier shortcodes keep working.
* The addresses of SellAIGo are filled in, and the settings page explains how to connect step by step.
* The attribution cookies are set only on a connected shop that uses them.
* Courier marks are drawn by the plugin. No admin page loads anything from another site.
* The checkout sentences follow your site's language. You can still write your own.

= 2.17.0 =

* New: shortcodes that show content from SellAIGo, kept in a cache so the page still has it when the service is down.

= 2.16.0 =

* New: redesigned settings, blocked checkouts, failed syncs and unfinished carts screens, which also work on a phone.

The full history is in CHANGELOG.md on GitHub.

== Upgrade Notice ==

= 3.0.0 =
New name and setup guide. Your settings, block list and order links are carried over.
