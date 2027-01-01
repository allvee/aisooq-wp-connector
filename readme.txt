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

**An order form on the product page**

* **Four things and nothing else:** name, phone number, full address and a note. The customer pays on delivery, and the order is an ordinary WooCommerce order.
* On the page or in a popup, in Bangla or English, with an order button that stays on the screen if you want one. Put it anywhere with `[sellaigo_order_form product="123"]`.
* **Delivery charge from the address.** The district is read from what the customer wrote, so nobody picks one from a list.
* **Offers:** take more and save, free delivery from a number of pieces, and one more product with one tick.
* **Limits:** the most pieces of a product in one order, and the smallest order you accept.
* Prices, stock, your block list and your fraud rules are checked by your shop when the order is placed, and a double tap makes one order.

**Couriers**

* Book one order or many from the orders list, with the courier accounts you connected in SellAIGo.
* See where each parcel is, take one back, show it to the customer, and mark the order completed when it is delivered.
* Print labels, invoices and packing slips on A4, A5, A6 or a label printer.

**Confirm by SMS**, if you choose: a link after the order, or a code before it in the order form, through SellAIGo. When no SMS can be sent, the order goes on.

**What it costs.** The plugin is free, and so is everything in it. Only SMS cost money, and only if you switch them on: some are free when you first connect, then each has a price, paid in advance on SellAIGo's site. The SMS screen shows both before you send any. With an SMS account of your own in SellAIGo you pay SellAIGo nothing; that company charges you.

**Orders in your own Google Sheet**, if you choose, a row for each, through a script you paste into the sheet yourself.

All of these are off until you switch them on.

**Your shop in SellAIGo**

* **Orders** appear in SellAIGo as they come in, and are updated, not doubled, when something changes.
* **Unfinished carts** are sent after a wait you set, so your team can follow up.
* **Customers, products, categories and brands** can be copied one way or both ways.
* **Analytics events** go to SellAIGo, which passes them on to the ad accounts you connected there.
* **Content** from SellAIGo, such as an FAQ or a list of store locations, can be shown with the shortcodes `[sellaigo_content]` and `[sellaigo_content_list]`.

Sending happens in the background with automatic retries, so your checkout never waits for it.

**You need a SellAIGo account** for everything except your own list, the repeat-order check, the order form and the Google Sheet.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Open **SellAIGo** in the admin menu.
3. Sign in at [admin.sellaigo.com](https://admin.sellaigo.com) (or create your store there), open **Developers, Apps (OAuth)** and add an app for this shop. Tick what it may use: orders, plus customers, products, brands, categories and collections if you will copy those.
4. Copy the Store SID, Client ID and Client secret into the plugin, save, and press **Verify**.
5. Choose what to send under **Sync**, and which checks to use under **Fraud & courier**.

Nothing leaves your site before step 4. Once you are connected, new orders are sent; every other kind of sending is off until you switch it on.

== External services ==

This plugin connects to SellAIGo, the service it is made for. The connection is made only after you enter your own credentials. It contacts one other service, Google, and only if you set up the Google Sheet.

**SellAIGo admin API** (`https://api.admin.sellaigo.com`, or the address you enter) receives:

* your Store SID, Client ID and Client secret, to sign in, when you press Verify and about once an hour while the plugin is in use;
* each new or changed order, if order sending is on: items, prices, notes, payment and delivery method, the customer's name, phone, email and addresses, IP address, browser, and how the visitor reached your shop (landing page, referrer, campaign tags and ad click ids from first-party cookies);
* unfinished checkouts, if you switch that on: the cart and whatever contact details the visitor typed;
* customers, products, categories, brands and redirects, if you switch those on;
* which order to book with which courier, to take back, to print or to text about, when you use those. SellAIGo hands the name, phone, address and amount to the courier you chose, and the text to your own SMS company there, or to the one SellAIGo uses;
* the phone number typed into the order form, if you choose to ask for a code before the order. SellAIGo hands it, with the code, to your own SMS company there, or to the one SellAIGo uses;
* your shop's address, when the SMS screen or a page that sends SMS asks what is left of your SMS, so that the free ones are given once;
* a phone number, when you ask for its courier record or switch on the courier check. SellAIGo looks it up with BDCourier and Bangladeshi courier companies.

**SellAIGo storefront API** (`https://api.sellaigo.com`, or the address you enter) receives:

* the name, phone and address typed at checkout, with the visitor's IP address and browser, if you switch on checkout screening;
* shop events (page view, product view, add to cart, checkout, purchase) with the visitor's IP address, browser and ad cookies, if you switch on analytics. SellAIGo passes these to the ad and analytics accounts you connected there, such as Meta, TikTok and Google;
* requests for the content you show with the shortcodes. These carry your Store SID and nothing about the visitor.

**Google Apps Script** (`https://script.google.com`, which answers from `https://script.googleusercontent.com`) receives, only if you switch the sheet on: each order's number, date, status, products, amounts, note and parcel, with the customer's name, phone and address. They go to a script you published in your own Google account. Google's [terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy).

SellAIGo's [terms of service](https://sellaigo.com/en/terms) and [privacy policy](https://sellaigo.com/en/privacy).

The plugin adds a suggested text to your site's privacy policy guide, and takes part in WordPress's personal data export and erasure.

== Frequently Asked Questions ==

= Does it work without a SellAIGo account? =

Partly. Your own block and allow list, the repeat-order check, the order form and the Google Sheet run inside your shop. Everything else needs a SellAIGo store.

= Can it turn away a real customer? =

Any rule can. Each one is off until you switch it on, a refused customer always sees how to reach you, every refusal is recorded with its reason, and a number on your allow list passes all the checks. Choose "on hold" instead of "refuse" while you are learning which rules suit your shop.

= Can the order form take part of the money in advance? =

No. WooCommerce's payment methods charge an order's whole total, and the plugin does not work around that. A customer who wants to pay first can use your ordinary checkout.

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
