# Clouduxe for HostBill

Sell Clouduxe VPS and Dedicated servers to your customers from HostBill. When a customer's account is created, the
module orders the server on your Clouduxe account, paid from your Clouduxe wallet credit, and a client area widget
shows your customer its status, addresses and traffic.

> **Preview:** ordering, plan changes and termination start working when the Clouduxe public API opens them. This
> module is built from HostBill's public developer samples only (see "Sources"), and it refuses to run, rather than
> guess, wherever those samples leave a gap. Try it with a sandbox token before you sell with it.

## What it does

| In HostBill | On Clouduxe |
|---|---|
| Create | Orders the product's plan, paid from wallet credit. A retried create never orders twice. |
| Suspend | Marks the server suspended, powers it off and waits for the power-off to finish. If it fails or is still running, Suspend fails, so HostBill shows the error and you run it again. |
| Unsuspend | Clears the mark and boots the server. |
| Terminate | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Change package (upgrade) | Changes to the new product's plan. The charge for the rest of the period is paid from wallet credit. |
| Change password | Fails with the reason: passwords are never sent to the server (see "How things behave"). |
| Server widget (client area) | Status, IP addresses, hostname, OS, region and traffic this period. Read only. |

If Terminate, Suspend or Unsuspend finds no stored link to Clouduxe (an order whose answer was lost), the module first
looks Clouduxe up for a service made for this account and acts on it. Only when Clouduxe has nothing does it answer
that there is nothing to do.

## Requirements

- HostBill on PHP 8.2 or later, with the curl, json and PDO MySQL extensions.
- HostBill must hand the module the account's id (`$this->account_details['id']`) and a PDO database connection
  (`$this->db`). Third-party HostBill modules use both, but HostBill's own public samples show neither (see
  "Sources"), so the module refuses every call, before anything is sent, when either is missing.
- HostBill on one host at a fixed path (see "What it can't do").
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-hostbill.zip` and unzip it into your HostBill folder. It adds
   `includes/modules/Hosting/clouduxe/`.
2. Activate the Clouduxe hosting module in HostBill's module settings. It makes its two
   tables (`hb_clouduxe_links` and `hb_clouduxe_settings`) the first time it runs.

## Make the API token

In the Clouduxe panel, open API tokens and make a token for HostBill with exactly these scopes, and no others:

| Scope | Used for |
|---|---|
| `services:read` | Reading service status, addresses, traffic and the token check |
| `services:write` | Powering off on suspension, booting on unsuspension, and marking a service suspended |
| `services:lifecycle` | Plan changes |
| `services:destructive` | Termination |
| `orders:read` | Listing plans, and finding an order again after a lost answer |
| `orders:write` | Ordering servers |

If your HostBill server has a fixed IP address, add it to the token's IP allowlist. Treat the token like a password.

Do not change the token while orders are being set up: a re-run Create under a new token may not find the order the
old token placed. Wait until every pending account shows its server.

## Add the app

In HostBill, open Settings, Apps, and add an app for **Clouduxe**. Paste the API token in the field labelled
**Clouduxe API token** (HostBill's Password field). The module never writes it to a log. Use **Test Connection**: it
names any missing scope.

## Set up a product

1. Create a product and connect it to the Clouduxe module and app.
2. Fill in the module options:
   - **Plan:** pick from the VPS and Dedicated plans your Clouduxe account can order. The plan sets the region;
     `vps-nvme-4-mumbai` and `vps-nvme-4-singapore` are the same size in two regions. Make one product per plan and
     region.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`.
   - **Clouduxe billing cycle:** the period ordered on Clouduxe: 1, 3, 6, 12, 24 or 36 months. Pick the same length
     your customer pays for.
   - **Hostname domain:** for accounts whose domain is not a full hostname. Account 123 becomes `srv123.<this domain>`.
     When it is empty, the account's domain must be a full hostname such as `server1.example.com`.
   - **Confirm panel moved:** leave empty (see "Copies of HostBill" below).
3. Turn on the module's **Server** widget among the product's client functions, so your customers see their server
   in the client area.
4. The account's domain is the server's hostname.

### Copies of HostBill (staging, restored backups)

A copy of your HostBill database carries the same API token and the same account ids, so its cron could suspend or
terminate your live customers' servers. HostBill's public samples give a module no address of its HostBill, so the
module records where it runs: the server's host name and the module's folder, such as
`web1:/var/www/hostbill/includes/modules/hosting/clouduxe`. When it later runs on another host or in another folder,
every change on Clouduxe pauses with a message that names the new place.

- On a copy: do not confirm. Change the app's token to a sandbox token (`cxk_test_`) instead.
- If you really moved HostBill: enter the place the message names in the **Confirm panel moved** option of any
  Clouduxe product, and save. The next change records it and runs.
- A host whose name changes on every deploy (some containers), or a deploy that puts HostBill in a new folder each
  release, pauses after each deploy until you confirm. Give it a fixed host name and path.

## How things behave

- **Create answers as soon as the order is paid.** The server is then built: a VPS in minutes, a Dedicated server can
  take hours. The address shows in the widget when the server is ready. An order Clouduxe holds for review shows as
  "Waiting for review".
- **A retried create is safe.** Each action sends an idempotency key made from your HostBill account id and the
  action, so Clouduxe answers the first outcome instead of ordering or charging twice. Before ordering, the module also
  looks for an order already made for the account and takes it over.
- **Suspension is yours.** Clouduxe has no suspension you can set, so a HostBill suspension powers the server off. If
  Clouduxe suspends a service itself (an overdue invoice on your Clouduxe account), Unsuspend says so: pay the
  Clouduxe invoice first.
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. HostBill loads the new product before the
  module hears of a change, so a downgrade fails with a message that the server stays on its plan: move the account
  back to its old product so HostBill and Clouduxe agree, and ask Clouduxe support for the downgrade. Offer only
  upgrade paths to avoid this. A VPS gets its new memory and disk at its next power cycle. A plan change already
  waiting is not sent again.
- **Passwords are never sent or shown.** HostBill's Change password fails with the reason, and the new password goes
  nowhere. HostBill may keep an account password of its own for the account: it is not the server's password, so leave
  it out of your welcome email. Root password resets run in the Clouduxe panel, and Clouduxe emails the new password
  to your Clouduxe account's owner address.
- **Where the link lives.** The module's `hb_clouduxe_links` table holds, for each account, the Clouduxe order and
  service ids. Leave it alone: it is how the module finds the server. `hb_clouduxe_settings` holds this install's id
  (which keeps two HostBill installs on one Clouduxe account apart) and the place it was set up at.

## What it can't do

These are left out on purpose, because HostBill's public developer samples do not give the module what it would need
to do them safely:

- **No DDoS-protected proxies.** A proxy's origin must be checked to be the same client's own server. The samples show
  no client id the module can trust and no way to list a client's other accounts, so a proxy plan is refused at
  Create and left out of the plan list.
- **No customer buttons.** The samples show a widget that renders a template, but not how it receives a form post or
  how a form is tied to the visitor. The widget is read only: no power, reinstall or password reset for your
  customers.
- **No admin power, reinstall or password reset buttons.** The samples show no custom admin action for a hosting
  module. Run these in the Clouduxe panel.
- **No plan or OS choice at order.** The samples do not show how a configurable option reaches a hosting module, so a
  choice your customer makes is not guessed at: one product per plan, region and image.
- **No "match the billing cycle" option.** The samples hand a module no billing cycle, so the Clouduxe cycle is a fixed
  product option.
- **One host at a fixed path only.** The samples give a module no address of its HostBill, so the copy check uses the
  host name and the module's folder. HostBill on several web nodes, or with its cron on another host, runs changes
  only on the host that recorded first and pauses on the others; "Confirm panel moved" holds one place, so confirming
  one host only moves the pause to the other. Releases deployed to a new folder each time pause after every deploy.

## Test it

1. Make a sandbox token (it starts `cxk_test_`) with the same scopes, and add it as a second Clouduxe app.
   Sandbox servers and money are simulated.
2. Make a test product on that app, order it as a test client, and create the account.
3. Open the account in the client area: the widget shows "Your server is being set up", then the server and its
   address.
4. Try Suspend, Unsuspend and Terminate.
5. Failures are also written to PHP's error log as `Clouduxe HostBill module`, with the account id, never the token or
   client details.

## When something fails

Every error names what went wrong, the Clouduxe error code and a request id. Quote the request id to Clouduxe support.

| Message | What to do |
|---|---|
| HostBill did not give this account's id to the module | Your HostBill does not hand modules the account id: contact Clouduxe support with your HostBill version. |
| HostBill gave the module no database connection | The same, for the database connection. |
| wallet credit does not cover this | Add credit in the Clouduxe panel, then run Create again. |
| Ordering through the API is switched off | Switch it on in the Clouduxe panel, API settings. |
| The API token is missing a scope | Make a token with the scopes above and save it in the app. |
| is a proxy plan | Pick a VPS or Dedicated plan: this module sells no proxies. |
| This plan is sold out | Pick another plan or region, or try later. |
| The outcome is not known. Run it again | Run Create again: it will not run twice. |
| Set the Clouduxe billing cycle | Pick a Clouduxe billing cycle in the product's module options. |
| changes are paused because this panel now runs at | See "Copies of HostBill" above. |

## Uninstall

Terminate or move the Clouduxe accounts, then deactivate the module and remove `includes/modules/Hosting/clouduxe/`.
The module's two tables stay, so a reinstall finds its links again; drop `hb_clouduxe_links` and
`hb_clouduxe_settings` yourself only once nothing is left on Clouduxe. Your Clouduxe servers keep running until you
terminate them.

## Sources

HostBill's own developer documentation (dev.hostbillapp.com) is behind a client login and was not used. The module is
built from these public sources, used as evidence of HostBill's module interface only:

- The HostBill OOP dev kit samples, published as part of HostBill's documentation: github.com/tallship/oop_devkit,
  `includes/modules/Hosting/simpleexample/class.simpleexample.php` and
  `includes/modules/Hosting/advancedexample/class.advancedexample.php` (the HostingModule methods, `connect()`,
  `$options` with "select" and "loadable" types, `$details`, `$serverFields`, `addInfo()` and `addError()`), and
  `widgets/rebootsample/widget.rebootsample.php` (a client area widget). This is the primary source.
- An example module from HostBill's former public wiki, in github.com/hackersrage/hostbill-modules
  (`Other/Nettica/class.example2.php`), which uses `$this->db` as a PDO connection.
- Third-party HostBill hosting modules, as evidence that HostBill hands a hosting module `$this->account_details` with
  the account id and domain: github.com/hostingsimple/paneldns-hostbill and github.com/fibacloud/Hostbill. Because
  this is not in HostBill's own samples, the module refuses every call when the id is missing.
