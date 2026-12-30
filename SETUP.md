# Setup — connect WooCommerce to your SellAIGo store

Takes ~5 minutes. You need admin access to both the SellAIGo platform and the
WooCommerce site.

## 1. Add an app for this shop in SellAIGo

Sign in at `https://admin.sellaigo.com`, open **Developers › Apps (OAuth)** and
add an app. Tick what it may use. The plugin's token carries exactly those
scopes, so a missing one makes that feature answer 403 ("You don't have
permission to do that"). For everything the plugin can do:

`orders.read orders.write customers.read customers.write products.read
products.write brands.write categories.write collections.write`

Copy three things:
- **Store SID** — your store's tenant id.
- **Client ID** (`wapp_…`).
- **Client Secret** (`wsk_…`) — shown **once**. If you lose it, rotate it.

## 2. Install the plugin (on WooCommerce)

Upload `sellaigo-for-woocommerce.zip` under *Plugins → Add New → Upload Plugin* and
activate it. (WooCommerce must be active.)

## 3. Configure

Open **SellAIGo** in the wp-admin menu and fill in:

| Field | Value |
| --- | --- |
| **Admin API base URL** | Filled in: `https://api.admin.sellaigo.com`. Change it only if you run SellAIGo on your own server (host only, `/api/v1` is added for you). |
| **Storefront API base URL** | Filled in: `https://api.sellaigo.com`. Blank means the same host as the admin API. |
| **Store SID** | From step 1. |
| **Client ID / Client Secret** | From step 1. |

Then:
1. Tick **Active**.
2. Choose what to sync: **Orders**, **Abandoned carts**, **Analytics**, **Fraud** (and the fraud action: block / hold / flag).
3. Pick which **order statuses** trigger a push.
4. **Save changes**.

## 4. Verify & sync

- **Verify connection** → checks credentials + scopes. A green status banner
  (`Connected to store "<sid>"`) means you're live.
- **Sync now** → backfills your recent orders to the platform.

## 5. Show platform content (optional)

The `[sellaigo_content]` and `[sellaigo_content_list]` shortcodes read public content
from the storefront API. They need the Store SID and the API address, not the
OAuth app.

If your store enforces storefront tokens (or you want to lift the limit of 120
requests a minute per IP address), mint a token in the platform admin under
**Storefront tokens** (`POST /storefront-tokens`) with the `read_content` scope,
and paste it into **SellAIGo → Advanced → Storefront token**.
