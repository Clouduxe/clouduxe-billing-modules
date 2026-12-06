# Clouduxe for Paymenter

Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers from Paymenter. When a customer's
order is paid, the extension orders the server on your Clouduxe account, paid from your Clouduxe wallet credit, and
shows your customer its address, status and power buttons on the service page.

> **Beta:** the Clouduxe API is live, so the module connects as soon as you add an API token (see "Make the API token"). Ordering also needs **Order through the API** turned on in your Clouduxe API settings. The module is new: try it on a staging install before you sell with it.

## What it does

| In Paymenter | On Clouduxe |
|---|---|
| Create server (after payment, or "Trigger Extension Action") | Orders the product's plan, paid from wallet credit. A retried create never orders twice. |
| Suspend server | Marks the server suspended, powers it off and waits for the power-off to finish. If it fails or is still running, the job fails (see "Check Failed jobs after a suspension"). Hides your customer's power buttons. |
| Unsuspend server | Clears the mark and boots the server. |
| Terminate server | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Upgrade server | Changes to the new product's plan. The charge for the rest of the period is paid from wallet credit. |
| Service page | Status, IP addresses, hostname, OS, region, traffic this period, and Restart, Boot, Shut down, Power off. Optionally Reset root password. |

If Terminate, Suspend or Unsuspend finds no stored link to Clouduxe (an order whose answer was lost), the extension
first looks Clouduxe up for a service made for this Paymenter service and acts on it. Only when Clouduxe has nothing
does it answer that there is nothing to do.

## Requirements

- Paymenter 1.6 or later on PHP 8.3 or later (Paymenter's own requirement), with the curl and json extensions.
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-paymenter.zip` and unzip it into your Paymenter folder. It adds
   `extensions/Servers/Clouduxe/`.
2. Nothing else to install: the extension carries everything it needs. If you run `composer dump-autoload -o`
   afterwards, composer may note that it skips the files under `extensions/Servers/Clouduxe/src` and `lib`; that is
   expected, the extension loads them itself.

## Make the API token

In the Clouduxe panel, open API tokens and make a token for Paymenter with exactly these scopes, and no others:

| Scope | Used for |
|---|---|
| `services:read` | Reading service status, addresses, traffic and the token check |
| `services:write` | Power actions, and marking a service suspended |
| `services:lifecycle` | Plan changes |
| `services:destructive` | Password reset and termination |
| `orders:read` | Listing plans, and finding an order again after a lost answer |
| `orders:write` | Ordering servers |

Make the token as the account owner: password resets need an owner's token. If your Paymenter server has a fixed IP
address, add it to the token's IP allowlist. Treat the token like a password.

Do not change the token while orders are being set up: a re-run Create under a new token may not find the order the
old token placed. Wait until every pending order shows its service.

## Add the server

In the Paymenter admin, open Servers, New, and pick **Clouduxe**. Paste the API token. Paymenter stores it encrypted,
and the extension never writes it to a log. Leave **Confirm panel moved** empty (see "Copies of Paymenter" below).
Save, then use the server's connection test to check the token: it names any missing scope.

## Set up a product

1. Create a product and pick the Clouduxe server.
2. Fill in the product's server settings:
   - **Plan:** pick from the plans your Clouduxe account can order. The plan sets the region; `vps-nvme-4-mumbai` and
     `vps-nvme-4-singapore` are the same size in two regions.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`. Leave empty for a proxy.
   - **Billing cycle:** "Match the plan's billing period" orders the same length on Clouduxe as your customer pays for.
     Clouduxe has 1, 3, 6, 12, 24 and 36 month periods, so match only recurring plans of 1, 3 or 6 months, or 1, 2 or
     3 years. Pick a fixed length for anything else, for example, 1 month.
   - **Hostname domain:** for customers who enter no full hostname. Service 123 becomes `srv123.<this domain>`. When
     it is empty, the hostname is required at checkout.
   - **Customer password reset:** tick to show your customer a Reset root password button.
3. Your customer enters a **Hostname** at checkout.

### Let customers choose the region or OS

Add **select** (or radio) configurable options to the product, and set their environment variables:

- Environment variable `plan`, with one value per region whose environment variable is the plan id, such as
  `vps-nvme-4-mumbai` (shown as Mumbai) and `vps-nvme-4-singapore` (shown as Singapore). It overrides the product's
  Plan.
- Environment variable `os`, with values such as `ubuntu-24.04` and `debian-12`.

List every value other than the product's own Plan or Operating system in the product's **Allowed plans** or
**Allowed images** setting (ids separated by commas). The extension refuses a value not on the list, and any `plan` or
`os` option that is not a select or radio option, before anything is ordered, so your customer can never pick a plan
or image you do not sell.

### DDoS-protected proxies

Set **Proxy profile** and **Proxy ports** (such as `tcp:25565, udp:27015-27030`, at most 15 ranges) on the product.
Your customer then enters an **Origin IP** and **Origin port** at checkout: the server to protect.

The origin must be the IPv4 address of an active server the same customer already has with you through this extension.
The extension checks this against Clouduxe before ordering and refuses anything else, so a customer can never protect,
or point traffic at, another customer's server. Clouduxe also refuses any address outside your Clouduxe account.

A proxy has no power state, so suspending it in Paymenter marks it suspended but traffic keeps being protected until you
terminate it.

The origin is checked again on Unsuspend and on an upgrade: if the address no longer belongs to one of the same
customer's servers (that server was terminated and its address given to someone else), the extension refuses and
keeps the proxy as it is.

### Copies of Paymenter (staging, restored backups)

A copy of your Paymenter database carries the same API token and the same service ids, so its queue could suspend or
terminate your live customers' servers. The extension records the address (`APP_URL`) it first ran at. When
Paymenter runs at another address, every change on Clouduxe pauses with a message that says so.

- On a copy: do not confirm. Change the server's token to a sandbox token (`cxk_test_`) instead.
- If you really moved Paymenter: enter the new address, such as `billing.example.com`, in the Clouduxe server's
  **Confirm panel moved** field and save.

## How things behave

- **Create answers as soon as the order is paid.** The server is then built: a VPS in minutes, a Dedicated server can
  take hours. The address shows on the service page when the server is ready. An order Clouduxe holds for review shows
  as "Waiting for review". If nothing is on Clouduxe six hours after the service was made (a failed Create), the page
  tells your customer set-up is delayed and to contact support.
- **Jobs end inside Paymenter's time limit.** Paymenter stops a job after 120 seconds. Each call waits at most 15
  seconds and is retried once, and no new call starts after 60 seconds, so a slow answer ends the job with "Stopped
  before your panel's time limit ... Run it again" instead of being cut off.
- **A retried create is safe.** Paymenter runs Create once, as a queued job; a failure shows under Failed jobs with the
  reason. Fix the cause, then run Trigger Extension Action, Create server on the service. Each action sends an
  idempotency key made from your Paymenter service id and the action, so Clouduxe answers the first outcome instead of
  ordering or charging twice. Before ordering, the extension also looks for an order already made for the service and
  takes it over.
- **Suspension is yours.** Clouduxe has no suspension you can set, so a Paymenter suspension powers the server off and
  hides your customer's buttons. If Clouduxe suspends a service itself (an overdue invoice on your Clouduxe account),
  Unsuspend says so: pay the Clouduxe invoice first.
- **Check Failed jobs after a suspension.** Paymenter marks a service Suspended before its suspend job runs, and runs
  that job once. If the power-off fails or is still running, the job fails with a message that starts "Clouduxe:
  Paymenter shows this service as Suspended, but", and the server may still be running. Fix the cause and run Suspend
  server again. The failure is also written to the application log.
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. Paymenter switches the product before
  the extension hears of an upgrade, so a downgrade fails afterwards with a message that the server stays on its plan:
  move the service back to its old product so Paymenter and Clouduxe agree, and ask Clouduxe support for the
  downgrade. Offer only upgrade paths in your products to avoid this. A VPS gets its new memory and disk at its next
  power cycle: restart it once the change is applied. A plan change already waiting is not sent again.
- **Passwords are never shown in Paymenter.** Reset root password asks Clouduxe to email the new password to your
  Clouduxe account's owner address, not to your customer. Send it on to your customer yourself. The server-created
  email carries no password.
- **No reinstall or admin power buttons in Paymenter.** Paymenter's service page buttons take no input and ask for no
  confirmation, so a reinstall, which erases the disk, is not offered there. Paymenter's admin area has no per-service
  buttons for extensions. Use the Clouduxe panel for reinstalls and admin power actions.
- **Where the link lives.** Each service gets a property, `clouduxe_link`, holding the Clouduxe order and service ids.
  Leave it alone: it is how the extension finds the server. Paymenter also gets two global settings:
  `clouduxe_install_id`, which keeps two Paymenter installs on one Clouduxe account apart, and
  `clouduxe_panel_address`, the address it was set up at.

## Test it

1. Make a sandbox token (it starts `cxk_test_`) with the same scopes, and add it as a second Clouduxe server.
   Sandbox servers and money are simulated.
2. Make a test product on that server, order it as a test customer, and pay the invoice.
3. Open the service page: it shows "Your server is being set up", then the server and its address.
4. Try Suspend, Unsuspend, the power buttons and Terminate.
5. Read the application log (`storage/logs`): each action is logged as `Clouduxe` with the service id, never the token
   or customer details.

## When something fails

Every error names what went wrong, the Clouduxe error code and a request id. Quote the request id to Clouduxe support.

| Message | What to do |
|---|---|
| wallet credit does not cover this | Add credit in the Clouduxe panel, then run Create server again. |
| Ordering through the API is switched off | Switch it on in the Clouduxe panel, API settings. |
| The API token is missing a scope | Make a token with the scopes above and save it on the server. |
| This plan is sold out | Pick another plan or region, or try later. |
| The outcome is not known. Run it again | Run Create server again: it will not run twice. |
| has no Clouduxe match | The plan's billing period is not a Clouduxe period. Set a fixed billing cycle on the product. |
| not on this product's allowed plan list | Add the value to the product's Allowed plans (or Allowed images), or fix the option's values. |
| changes are paused because this panel now runs at | See "Copies of Paymenter" above. |
| This action is not open on the Clouduxe API for this module yet | Update the extension to the latest release. |

## Uninstall

Delete the Clouduxe servers in the Paymenter admin, then remove `extensions/Servers/Clouduxe/`. Your Clouduxe servers
keep running until you terminate them.
