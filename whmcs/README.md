# Clouduxe for WHMCS

Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers from WHMCS. When a customer orders
and pays, WHMCS orders the server on your Clouduxe account, paid from your Clouduxe wallet credit, and shows your
customer its address, status and power controls in the client area.

> **Beta:** the Clouduxe API is live, so the module connects as soon as you add an API token (see "Make the API token"). Ordering also needs **Order through the API** turned on in your Clouduxe API settings. The module is new: try it on a staging install before you sell with it.

## What it does

| In WHMCS | On Clouduxe |
|---|---|
| Create | Orders the plan set on the product, paid from wallet credit. A retried Create never orders twice. |
| Suspend | Marks the server suspended, powers it off and waits for the power-off to finish. If it fails or is still running, Suspend fails, so WHMCS tries again. Blocks your customer's power, reinstall and password actions. |
| Unsuspend | Clears the mark and boots the server. |
| Terminate | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Upgrade (Change Package) | Changes to the new product's plan. The charge for the rest of the period is paid from wallet credit. |
| Delete a service or client | Terminates the Clouduxe service first, through the same path as Terminate, so nothing keeps renewing. |
| Admin buttons | Boot, Restart, Shut down, Power off, Reinstall (same OS, needs SSH keys), Reset root password, Refresh details, Confirm panel moved. |
| Client area | Status, IP addresses, hostname, OS, region, traffic this period, and Restart, Boot, Shut down, Power off. Optionally reinstall (needs SSH keys) and password reset. |
| Daily cron | Copies each server's addresses into the service's Dedicated IP and Assigned IPs, and its traffic into bandwidth usage. |

If Terminate, Suspend or Unsuspend finds no stored link to Clouduxe (an order whose answer was lost), the module first
looks Clouduxe up for a service made for this WHMCS service and acts on it. Only when Clouduxe has nothing does it
answer that there is nothing to do.

## Requirements

- WHMCS 8.11 or later running on PHP 8.2 or later, with the curl and json extensions. PHP 8.1 is not supported: the
  Clouduxe PHP SDK and the shared core bundled with the module need 8.2.
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-whmcs.zip` and unzip it into your WHMCS root folder. It adds `modules/servers/clouduxe/`,
   including `hooks.php` (the upgrade check and the delete hooks), which WHMCS loads from the module's folder, and
   `modules/addons/clouduxecatalog/`, the Clouduxe admin page. Keep both folders: the admin page uses the module's files.
2. Nothing else to install: the module carries everything it needs. On first use it creates two small tables,
   `mod_clouduxe_services` and `mod_clouduxe_settings`.

## Make the API token

In the Clouduxe panel, open API tokens and make a token for WHMCS with exactly these scopes, and no others:

| Scope | Used for |
|---|---|
| `services:read` | Reading service status, addresses, traffic and the token check |
| `services:write` | Power actions, and marking a service suspended |
| `services:lifecycle` | Plan changes |
| `services:destructive` | Reinstall, password reset and termination |
| `orders:read` | Listing plans, and finding an order again after a lost answer |
| `orders:write` | Ordering servers |

Make the token as the account owner: password resets need an owner's token. If your WHMCS server has a fixed IP
address, add it to the token's IP allowlist.

Treat the token like a password. Never paste it into a ticket, a product description or a custom field.

Do not change the token while orders are being set up: a retried Create under a new token may not find the order the
old token placed. Wait until every pending order shows its service.

## Add the server

In WHMCS, open System Settings, Servers, Add New Server:

- **Module:** Clouduxe
- **Name:** anything, such as Clouduxe
- **Hostname:** `api.clouduxe.com` (shown only; the module always calls the Clouduxe API and never sends the token
  anywhere else)
- **Password:** the API token. WHMCS keeps server passwords encrypted. Leave Username and Access Hash empty.

Click **Test Connection**. It checks the token and names any missing scope. Then put the server in a server group.

## Set up with the Clouduxe admin page

The quickest way to sell Clouduxe. It makes the same products the manual steps below make by hand.

1. Open System Settings, Addon Modules, find **Clouduxe**, click **Activate**, then **Configure** and tick the admin
   roles that may use it. Activating creates two more tables, `mod_clouduxe_catalog` and `mod_clouduxe_cache`.
2. Open Addons, **Clouduxe**. The page uses the token of the server you added above (pick the server if you have more
   than one) and shows whether it is connected, your Clouduxe billing currency and, if the token may read it, your
   wallet credit.
3. The catalog lists every plan by type and size, with regions side by side: what Clouduxe charges you for each
   billing cycle, in your billing currency, excluding tax. Sold-out plans are marked.
4. Tick the sizes (or single regions) to sell and click **Choose what to sell**. Pick the product group, the regions,
   the operating systems, the billing cycles and your pricing: a markup percent, a fixed amount a month on top of
   cost, or your own typed prices, with optional rounding up to .00 or .99.
5. **Preview prices** shows your cost, your price and your margin for every region and cycle. A price below cost is
   refused unless you tick "Allow prices below cost". Click **Create these products**.

Each size becomes one product per Clouduxe server in WHMCS (type Server, or Other for a proxy) with module Clouduxe,
your server group, the billing cycle "Match the service's billing cycle", automatic setup on first payment, and
configurable options named **Plan** (one entry per region) and **Operating System**. The product's price is the
cheapest region's; a dearer region adds its difference on its Plan entry, so your customer pays that region's price.

A new product cannot be ordered until it is fully set up: it stays hidden, retired and out of stock, with every cycle
off in every currency, until its options and prices are written. If Create stops part way, run it again: it finishes
the same product and never makes a second one. It finishes only a product it started itself, which carries a marker in
an unused module setting until it opens, so a product you made or paused by hand is never taken over.

Running it again for a size that already has a product adds missing regions and systems. A new region is priced from
the product's live price on every cycle the product is sold on, so it is never below its own cost; a region with no
Clouduxe price on one of those cycles is refused. Prices change only if you tick "Update prices on products that
already exist": then every region on the product is priced again for the ticked cycles, and the other cycles keep their
prices. The preview shows what your customers will pay. A product's price changes (and a new region with its price)
are written in one database transaction, here and in Sync, so customers never see some prices changed and others not.

Prices go in the WHMCS currency you pick. Your other WHMCS currencies get the new products switched off (WHMCS's -1.00)
until you set their prices on the product's Pricing tab. If you switch another currency on, set each region's extra on
the Plan option in that currency too. A product stays in the currency it was made in. If the currency you pick is not
your Clouduxe billing currency, nothing is converted for you: you type the prices, and your WHMCS exchange rates are
shown only as a suggestion of your cost in that currency. Setup fees you set on a product are kept when prices change.

Leave WHMCS's automatic product price updates from exchange rates off for these products. That update rewrites a
product's prices in your other currencies from its default-currency price: it can switch on a currency this page left
off (-1.00) at prices nobody checked against your cost, overwrite prices you typed, and convert the product's price and
each region's extra separately, so a region can end up below cost. It runs without the preview and below-cost check
this page and Sync give you. Sync still reads every currency and shows such a price in red, but it does not stop it.

A product's price changes are all or nothing only when WHMCS's tables use InnoDB, the default for current MySQL and
MariaDB. If one of them does not, the admin page says so on every page, and a change that fails part way may be saved
in part: check the product in Sync after any error.

**Sync** compares each product's live WHMCS prices, in every currency it is on, with today's Clouduxe cost and stock:
the margin of every region and cycle, products now below cost in red, and sold-out plans. It never changes a price by
itself. Tick products and
use **Apply my markup again** (new prices from today's costs and the product's own markup), **Hide sold-out plans**
(hides the region's Plan entry, or, when every plan is sold out, hides the whole product and sets stock control on with
none in stock so it cannot be ordered), or **Show plans back in stock** (undoes exactly what hiding changed, putting back
the product's earlier visibility, stock control and quantity, once Clouduxe has stock again). Each shows a preview
first. WHMCS's daily cron runs the same check and writes one line to the activity log when something needs you.

## Set up a product by hand

The alternative to the admin page, or to fine-tune a product it made.

1. Create a product of type **Server** (or Other), and on its Module Settings tab pick **Clouduxe** and the server
   group.
2. Fill in the settings:
   - **Plan:** pick from the list your Clouduxe account can order. The plan sets the region; `vps-nvme-4-mumbai` and
     `vps-nvme-4-singapore` are the same size in two regions.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`. Leave empty for a proxy.
   - **Billing cycle:** "Match the service's billing cycle" orders the same length on Clouduxe as your customer pays
     for (monthly, quarterly, semi-annually, annually, biennially, triennially). Pick a fixed length to always order,
     for example, 1 month.
   - **Hostname domain:** for customers who enter no full hostname. The server becomes
     `srv<service id>.<this domain>`.
   - **Customer reinstall and password reset:** tick to let customers do these from the client area.
   - **SSH key ids for reinstall:** up to 10 key ids from your Clouduxe SSH key library, separated by commas. Every
     reinstall puts these keys on the server for root. Reinstall, for you and your customers, stays off while this is
     empty, because a reinstall without a key sets a new root password that nobody receives. Reinstall offers Linux
     images only.
3. Choose **Automatically set up the product as soon as the first payment is received**.

### Let customers choose the region or OS

Add configurable options to the product, using WHMCS's `value|Display name` format so the module receives the value:

- An option named **Plan** with one entry per region, such as `vps-nvme-4-mumbai|Mumbai` and
  `vps-nvme-4-singapore|Singapore`. It overrides the product's Plan setting.
- An option named **Operating System**, such as `ubuntu-24.04|Ubuntu 24.04` and `debian-12|Debian 12`.

### DDoS-protected proxies

Set **Proxy profile** and **Proxy ports** (such as `tcp:25565, udp:27015-27030`, at most 15 ranges) on the product,
and add two custom fields your customer fills in at order: **Origin IP** and **Origin Port**, the server to protect.

The origin must be the IPv4 address of an active server the same customer already has with you through this module.
The module checks this against Clouduxe before ordering and refuses anything else, so a customer can never protect,
or point traffic at, another customer's server. Clouduxe also refuses any address outside your Clouduxe account.

A proxy has no power state, so suspending it in WHMCS marks it suspended but traffic keeps being protected until you
terminate it.

The origin is checked again on Unsuspend and on a plan change: if the address no longer belongs to one of the same
customer's servers (that server was terminated and its address given to someone else), the module refuses and keeps
the proxy as it is.

### Copies of WHMCS (staging, restored backups)

A copy of your WHMCS database carries the same API token and the same service ids, so its cron could suspend or
terminate your live customers' servers. The module records the System URL it first ran at. When WHMCS runs at
another System URL, every change on Clouduxe pauses with a message that says so.

- On a copy: do not confirm. Change the server's token to a sandbox token (`cxk_test_`) instead.
- If you really moved WHMCS: open any Clouduxe service in the admin area and click **Confirm panel moved (never on a
  copy)**.

## How things behave

- **Create answers as soon as the order is paid.** The server is then built: a VPS in minutes, a Dedicated server can
  take hours. The address appears in WHMCS when the server is ready (on the next page view, Refresh details, or the
  daily cron). An order held for review shows as "Waiting for review".
- **A retried Create is safe.** Each action sends an idempotency key made from your WHMCS service id and the action.
  If an answer is lost, run the action again: Clouduxe answers the first outcome instead of ordering or charging twice.
  Before ordering, the module also looks for an order already made for the service and takes it over.
- **Suspension is yours.** Clouduxe has no suspension you can set, so a WHMCS suspension powers the server off and
  blocks your customer's controls. If Clouduxe suspends a service itself (an overdue invoice on your Clouduxe account),
  Unsuspend says so: pay the Clouduxe invoice first.
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. When your customer orders an upgrade
  in the cart, the module checks the new product's plan first and refuses one Clouduxe would refuse, before WHMCS
  switches the product or its price. If you change the package yourself in the admin area and Clouduxe refuses, the
  message says the server stays on its plan: move the service back to its old product so WHMCS and Clouduxe agree.
  Ask Clouduxe support for a downgrade. A VPS gets its new memory and disk at its next power cycle: restart it once
  the change is applied. A plan change already waiting is not sent again.
- **Passwords are never shown in WHMCS.** Reset root password asks Clouduxe to email the new password to your Clouduxe
  account's owner address, not to your customer. Send it on to your customer yourself. Reinstall needs the product's
  SSH key ids and sets no password your customer could need.
- **Client-area buttons carry their own form token.** Every client action is a POST with a token the module ties to
  your customer's session and that service, and the module refuses an action without it, whatever WHMCS itself
  checks.

## Test it

1. Make a sandbox token (it starts `cxk_test_`) with the same scopes, and use it on a second WHMCS server entry.
   Sandbox servers and money are simulated.
2. Make a test product on that server, order it as a test client, and accept the order.
3. Check the service page: the Clouduxe fields show the order, then the service and its address.
4. Try Suspend, Unsuspend, the power buttons and Terminate.
5. Read Utilities, Logs, Module Log: each action is logged as `clouduxe`, with the token and customer details removed.

## When something fails

Every error names what went wrong, the Clouduxe error code and a request id. Quote the request id to Clouduxe support.
Common ones:

| Message | What to do |
|---|---|
| wallet credit does not cover this | Add credit in the Clouduxe panel, then run Create again. |
| Ordering through the API is switched off | Switch it on in the Clouduxe panel, API settings. |
| The API token is missing a scope | Make a token with the scopes above and save it on the server. |
| This plan is sold out | Pick another plan or region, or try later. |
| The outcome is not known. Run it again | Run the same action again: it will not run twice. |
| changes are paused because this panel now runs at | See "Copies of WHMCS" above. |
| Reinstall is off for this product | Set the SSH key ids in the product's module settings. |
| This action is not open on the Clouduxe API for this module yet | Update the module to the latest release. |

## Uninstall

Deactivate the Clouduxe addon, then remove `modules/addons/clouduxecatalog/` and `modules/servers/clouduxe/`. The
`mod_clouduxe_*` tables hold only the links between WHMCS services and Clouduxe services, and which products the admin
page made; deactivating keeps them, so drop them yourself if you no longer need them. Your Clouduxe servers keep running
until you terminate them.
