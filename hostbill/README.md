# Clouduxe for HostBill

Sell Clouduxe VPS and Dedicated servers to your customers from HostBill. When a customer's account is created, the
module orders the server on your Clouduxe account, paid from your Clouduxe wallet credit, and a client area widget
shows your customer its status, addresses and traffic.

> **Beta:** the Clouduxe API is live, so the module connects as soon as you add an API token (see "Make the API token"). Ordering also needs **Order through the API** turned on in your Clouduxe API settings. This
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
| Change password | Fails, and shows only "The new password was not applied to the server. Please ask support for a root password reset." Passwords are never sent to the server (see "How things behave"). |
| Server widget (client area) | Status, IP addresses, hostname, OS, region and traffic this period. Read only. |

If Terminate, Suspend or Unsuspend finds no stored link to Clouduxe (an order whose answer was lost), the module first
looks Clouduxe up for a service made for this account and acts on it. Only when Clouduxe has nothing does it answer
that there is nothing to do.

## Requirements

- HostBill on PHP 8.2 or later, with the curl, json and PDO MySQL extensions.
- HostBill must hand the module the account's id (`$this->account_details['id']`) and a PDO database connection
  (`$this->db`). Third-party HostBill modules use both, but HostBill's own public samples show neither (see
  "Sources"), so the module refuses every call, before anything is sent, when either is missing.
- Every account needs a domain (the server's hostname). Because the account id comes from outside HostBill's samples,
  the module checks it against two facts before it reads or sends anything (see "Which account the module acts on").
- HostBill on one host at a fixed path (see "What it can't do").
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-hostbill.zip` and unzip it into your HostBill folder. It adds
   `includes/modules/Hosting/clouduxe/`.
2. Activate the Clouduxe hosting module in HostBill's module settings.
3. Add the app and run **Test Connection** once (see "Add the app"). Test Connection makes the module's two tables
   (`hb_clouduxe_links` and `hb_clouduxe_settings`). No other call makes them: in MySQL, CREATE TABLE commits any open
   transaction, and HostBill may run a lifecycle call inside its own. Until the tables exist, every call is refused
   with a message that says to run Test Connection, and nothing is sent.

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
names any missing scope, and the first time it also makes the module's tables.

## Set up a product

1. Create a product and connect it to the Clouduxe module and app.
2. Fill in the module options:
   - **Plan:** pick from the VPS and Dedicated plans your Clouduxe account can order. The plan sets the region;
     `vps-nvme-4-mumbai` and `vps-nvme-4-singapore` are the same size in two regions. Make one product per plan and
     region.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`.
   - **Clouduxe billing cycle:** the period ordered on Clouduxe: 1 month, 3, 6, 12, 24 or 36 months. Pick the same
     length your customer pays for (see "Before you sell" below).
   - **Hostname domain:** for accounts whose domain is not a full hostname. Account 123 becomes `srv123.<this domain>`.
     When it is empty, the account's domain must be a full hostname such as `server1.example.com`.
   - **Confirm panel moved:** leave empty (see "Copies of HostBill" below).
3. Turn on the module's **Server** widget among the product's client functions, so your customers see their server
   in the client area.
4. The account's domain is the server's hostname.

### Before you sell

- **Create accounts only after payment.** Create orders the server and pays for it from your Clouduxe wallet credit
  at once. Set the product to create the account when the order is paid, never when it is placed, or an unpaid order
  spends your credit.
- **One billing cycle per product.** The Clouduxe billing cycle is fixed per product: the module cannot see which
  cycle your customer picked. Offer your customer only the cycle that matches it, or keep the Clouduxe cycle at
  1 month, which renews monthly from your wallet credit whatever your customer pays for.
- **Always run Terminate before you delete.** Deleting a product, an account or a client in HostBill does not call
  the module, so the server keeps running and renewing from your wallet credit. Terminate each Clouduxe account first,
  then delete.
- **Turn off client password changes** on Clouduxe products. They are never applied (see "How things behave").

### Which account the module acts on

The account id comes from `$this->account_details`, which HostBill's own samples never show. A wrong id would act on
another account's server, so before every call the module checks two things, and refuses with nothing read or sent
when either is missing or disagrees:

- The domain HostBill loaded the module with (`account_details`) must equal the account's own domain field. An account
  without a domain is refused.
- Create writes the account's Clouduxe reference (`hostbill:<install id>:<account id>`) into a hidden account field,
  `clouduxe_reference`. Every later call, and the client area widget, refuses when that field is empty or names
  another account. If an account was made before this field existed, run Create on it once: it finds the server
  already ordered for the account instead of ordering again, and writes the field.

### Copies of HostBill (staging, restored backups)

A copy of your HostBill database carries the same API token and the same account ids, so its cron could suspend or
terminate your live customers' servers. HostBill's public samples give a module no address of its HostBill, so the
module records where it runs, from facts a database copy cannot carry: the server's host name, the module's folder,
and a short hash of the machine id (`/etc/machine-id`) where the system has one, such as
`web1:/var/www/hostbill/includes/modules/hosting/clouduxe+3f9a0c12`. When it later runs somewhere else, every change
on Clouduxe pauses with a message that names the new place. Reading (the widget, Test Connection) still works.

What the check catches, and what it cannot:

- **Caught:** a copy on another machine with another host name; a copy in another folder; a copy on a machine with
  another machine id (most cloud images make a new one for every new machine), even when the host name was kept.
- **Caught:** a machine that reports no host name: the module cannot tell itself from a copy, so changes pause.
- **Not caught:** a full clone of the machine that keeps its host name, folder and machine id, such as a disk image
  or VM snapshot started a second time. It looks the same as the original in every way the module can see.
- **Not caught:** a copy run on the same machine, in the same folder, as the original (for example a database
  restored over the live one).

So the first step on any copy is always the same, whatever the check says: change the app's token to a sandbox token
(`cxk_test_`) before the copy's cron runs.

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
- **Passwords are never sent or shown.** HostBill's Change password fails, and the new password goes nowhere. HostBill
  may let a client start it, so whatever the reason, it shows only "The new password was not applied to the server.
  Please ask support for a root password reset.", which names no supplier; the detail goes to PHP's error log. Turn
  off client password changes on Clouduxe products. HostBill may keep an account password of its own for the account: it is not the server's password, so leave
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
| The Clouduxe billing cycle option holds | Pick a Clouduxe billing cycle in the product's module options, and save. |
| the module's tables do not exist yet | Run Test Connection on the Clouduxe app once: it makes them. |
| HostBill loaded the module for account ... with domain | Give the account a domain (its server's hostname) in HostBill. If it has one, contact Clouduxe support with your HostBill version. |
| This account has no Clouduxe reference yet | Run Create on the account once: it finds a server already ordered instead of ordering again. |
| stored Clouduxe reference is ... but HostBill loaded the module as | Nothing was sent. Contact Clouduxe support with your HostBill version. |
| changes are paused because this panel now runs at | See "Copies of HostBill" above. |
| changes are paused because the module could not tell where it runs | The machine reports no host name. Give it one. |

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
