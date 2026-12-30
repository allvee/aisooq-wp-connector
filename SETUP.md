# Setup — connect WooCommerce to your SellAIGo store

Takes ~5 minutes. You need admin access to both the SellAIGo platform and the
WooCommerce site.

## 1. Register an OAuth app (on the SellAIGo platform)

Grant the app the scopes for every feature you plan to enable — the plugin's
token carries exactly the app's registered scopes, so a missing scope makes
that feature 403 ("You don't have permission to do that"). Register the full
set below (harmless if a feature stays off); orders-only is not enough once you
turn on product/customer/catalog sync. You can do this from the platform admin,
or via the API:

```bash
curl -X POST https://<your-admin-host>/api/v1/apps \
  -H "X-Store-Sid: <your-sid>" \
  -H "Authorization: Bearer <your admin token>" \
  -d '{
    "name": "WooCommerce — <shop name>",
    "redirectUri": "https://<shop>/wp-admin/",
    "scopes": ["orders.read", "orders.write",
               "customers.read", "customers.write",
               "products.read", "products.write",
               "brands.write", "categories.write", "collections.write"]
  }'
```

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
| **Admin API base URL** | Your admin API host, e.g. `https://api.admin.yourdomain.com` (host only — `/api/v1` is added for you). |
| **Storefront API base URL** | Your storefront/client API host, e.g. `https://api.yourdomain.com`. Leave **blank** if it's the same host as the admin API. |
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

## Where do I find my host URLs?

They're the public domains your SellAIGo platform is served on:
- Admin API — usually `api.admin.<yourdomain>`
- Storefront API — usually `api.<yourdomain>`

If your whole platform runs on a single domain, put that in **Admin API base
URL** and leave **Storefront API base URL** blank.

## Notes

- One WooCommerce site connects to **one** SellAIGo store (one OAuth app = one
  store). Use a separate app per store.
- The access token lasts 1 hour and is refreshed automatically — you never
  handle it.
- Fraud screening **fails open**: if the platform is unreachable, checkout
  proceeds so sales aren't blocked.
- Logs: *WooCommerce → Status → Logs*, source `sellaigo-for-woocommerce` (enable
  **Debug logging** in settings for verbose output).

See [README.md](./README.md) for the full architecture and endpoint reference.
