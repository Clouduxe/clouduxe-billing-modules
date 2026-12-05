# Clouduxe for WHMCS

Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers from WHMCS. When a customer orders
and pays, WHMCS orders the server on your Clouduxe account, paid from your Clouduxe wallet credit, and shows your
customer its address, status and power controls in the client area.

## What it does

| In WHMCS | On Clouduxe |
|---|---|
| Create | Orders the plan set on the product, paid from wallet credit. A retried Create never orders twice. |
| Suspend | Powers the server off, marks it suspended and blocks your customer's power, reinstall and password actions. |
| Unsuspend | Clears the mark and boots the server. |
| Terminate | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Upgrade (Change Package) | Changes to the new product's plan. The charge for the rest of the period is paid from wallet credit. |
| Admin buttons | Boot, Restart, Shut down, Power off, Reinstall (same OS), Reset root password, Refresh details. |
| Client area | Status, IP addresses, hostname, OS, region, traffic this period, and Restart, Boot, Shut down, Power off. Optionally reinstall and password reset. |
| Daily cron | Copies each server's addresses into the service's Dedicated IP and Assigned IPs, and its traffic into bandwidth usage. |

## Requirements

- WHMCS 8.11 or later running on PHP 8.2 or later, with the curl and json extensions.
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-whmcs.zip` and unzip it into your WHMCS root folder. It adds `modules/servers/clouduxe/`.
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

## Add the server

In WHMCS, open System Settings, Servers, Add New Server:

- **Module:** Clouduxe
- **Name:** anything, such as Clouduxe
- **Hostname:** `api.clouduxe.com` (shown only; the module always calls the Clouduxe API and never sends the token
  anywhere else)
- **Password:** the API token. WHMCS keeps server passwords encrypted. Leave Username and Access Hash empty.

Click **Test Connection**. It checks the token and names any missing scope. Then put the server in a server group.

## Set up a product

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
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. A downgrade fails with a message; ask
  Clouduxe support for it. A VPS gets its new memory and disk at its next power cycle: restart it once the change is
  applied.
- **Passwords are never shown in WHMCS.** Reset root password asks Clouduxe to email the new password to your Clouduxe
  account's owner address, not to your customer. Send it on to your customer yourself. A reinstall without SSH keys
  sets a new password the module never reads: run Reset root password once the reinstall finishes.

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
| This action is not open on the Clouduxe API for this module yet | Update the module to the latest release. |

## Uninstall

Remove `modules/servers/clouduxe/`. The two `mod_clouduxe_*` tables hold only the links between WHMCS services and
Clouduxe services; drop them if you no longer need them. Your Clouduxe servers keep running until you terminate them.
