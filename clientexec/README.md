# Clouduxe for Clientexec

Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers from Clientexec. When a customer's
package is activated, the plugin orders the server on your Clouduxe account, paid from your Clouduxe wallet credit,
and shows your customer its address, status and power buttons on a Server tab of the package.

> **Beta:** the Clouduxe API is live, so the module connects as soon as you add an API token (see "Make the API token"). Ordering also needs **Order through the API** turned on in your Clouduxe API settings. The module is new: try it on a staging install before you sell with it.

## What it does

| In Clientexec | On Clouduxe |
|---|---|
| Create (activation, or the Create action) | Orders the package's plan, paid from wallet credit. A retried create never orders twice. |
| Suspend | Marks the server suspended, powers it off and waits for the power-off to finish. If it fails or is still running, the action fails with the reason: check the package's status in Clientexec, and run Suspend again once the cause is fixed. Until Clouduxe shows the server stopped, the admin action list keeps offering Suspend (to run it again) and PowerOff, even while the package shows suspended. Hides your customer's buttons. |
| UnSuspend | Clears the mark and boots the server. |
| Delete | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Package change (upgrade) | Changes to the new package's plan. The charge for the rest of the period is paid from wallet credit. |
| Boot, Restart, Shutdown, PowerOff | Power actions, from the package's action list in the admin. |
| Reinstall | Reinstalls the current operating system, with the SSH keys set on the package. |
| ResetPassword | Clouduxe emails a new root password to your Clouduxe account's owner address. |
| Clouduxe tab (admin) | Status, addresses, hostname, OS, region and traffic this period: the same fields your customer sees, so a screenshot or a staff login on the tab shows no Clouduxe ids. |
| Server tab (client area) | Status, addresses, hostname, OS, traffic, and Restart, Boot, Shut down, Power off. Optionally Reset root password and Reinstall. |

The admin action list shows only what fits the server's state on Clouduxe right now. If Delete, Suspend or UnSuspend
finds no stored link to Clouduxe (an order whose answer was lost), the plugin first looks Clouduxe up for a service
made for this package and acts on it. Only when Clouduxe has nothing does it answer that there is nothing to do.

## Requirements

- Clientexec 7.3 or later (the plugin follows the Clientexec plugin developer kit, written for 7.3), on PHP 8.2 or
  later with the curl and json extensions.
- The Clientexec URL set in Clientexec's settings, and Clientexec on one host at a fixed path (see "Copies of
  Clientexec").
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-clientexec.zip` and unzip it into your Clientexec folder. It adds `plugins/server/clouduxe/`.
2. Nothing else to install: the plugin carries everything it needs. The kit has no install step, so the plugin makes
   its two tables (`clouduxe_links` and `clouduxe_settings`) the first time it runs, only after information_schema
   says one is missing, and never while Clientexec has a database transaction open (in MySQL, CREATE TABLE commits
   it). A call that finds the tables missing inside a transaction is refused with nothing sent. Run **Test
   Connection** once after adding the server, so the tables exist before the first order.

## Make the API token

In the Clouduxe panel, open API tokens and make a token for Clientexec with exactly these scopes, and no others:

| Scope | Used for |
|---|---|
| `services:read` | Reading service status, addresses, traffic and the token check |
| `services:write` | Power actions, and marking a service suspended |
| `services:lifecycle` | Plan changes |
| `services:destructive` | Reinstall, password reset and termination |
| `orders:read` | Listing plans, and finding an order again after a lost answer |
| `orders:write` | Ordering servers |

Make the token as the account owner: password resets and reinstalls need an owner's token. If your Clientexec server
has a fixed IP address, add it to the token's IP allowlist. Treat the token like a password.

Do not change the token while orders are being set up: a re-run Create under a new token may not find the order the
old token placed. Wait until every pending package shows its server.

## Add the server

In the Clientexec admin, add a server and pick **Clouduxe** as its plugin. Paste the API token in **API Token**. Turn
on **Domain Passwords are Encrypted** in Clientexec's settings so Clientexec stores the token encrypted; the plugin
never writes it to a log. Save, then use **Test Connection**: it names any missing scope.

## Set up a package

1. Create a package on the Clouduxe server.
2. Fill in the package's plugin settings:
   - **Plan:** pick from the plans your Clouduxe account can order. The plan sets the region; `vps-nvme-4-mumbai` and
     `vps-nvme-4-singapore` are the same size in two regions. Make one package per plan and region. Create checks
     the plan's kind against the package: a package with a Proxy profile needs a proxy plan, any other needs a VPS or
     Dedicated plan, and a mismatch is refused before anything is ordered.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`. Leave empty for a proxy.
   - **Clouduxe billing cycle:** the period ordered on Clouduxe: 1, 3, 6, 12, 24 or 36 months. Pick the same length
     your customer pays for (see "Before you sell" below).
   - **Hostname domain:** for packages whose domain is not a full hostname. Package 123 becomes
     `srv123.<this domain>`. When it is empty, the package's domain must be a full hostname such as
     `server1.example.com`.
   - **Customer password reset and reinstall:** tick to show your customer Reset root password, and Reinstall when
     SSH key ids are set.
   - **SSH key ids for reinstall:** ids from your Clouduxe SSH key library. Reinstall (admin and customer) is off
     without them.
3. The package's domain is the server's hostname.
4. Leave the package's **package name on server** empty, or set it to the same plan id as the Plan setting. On a
   package change Clientexec hands the plugin the new package's name on server; when it names another plan than the
   new package's Plan setting, the change is refused with a message that says so, and nothing is sent.

### Before you sell

- **Activate only after payment.** Create orders the server and pays for it from your Clouduxe wallet credit at once.
  Set Clientexec to activate Clouduxe packages when the invoice is paid, never when the order is placed, or an unpaid
  order spends your credit.
- **One billing cycle per package.** The Clouduxe billing cycle is fixed per package: the plugin is not handed the
  cycle your customer picked. Offer your customer only the cycle that matches it, or keep the Clouduxe cycle at
  1 month, which renews monthly from your wallet credit whatever your customer pays for.
- **Always run Delete before you remove anything.** Removing a package, a product or a customer in Clientexec without
  running the plugin's Delete action does not reach Clouduxe, so the server keeps running and renewing from your wallet
  credit. Run Delete on each Clouduxe package first, then remove it.
- **No password changes on Clouduxe packages.** A password typed into the package, or a client password change if you
  allow one, is never applied to the server; it fails with a message that the new password was not applied, which
  names no supplier, so it is safe whoever sees it. Turn off client password changes on these packages, and use the
  ResetPassword action instead.

### DDoS-protected proxies

Set **Proxy profile** and **Proxy ports** (such as `tcp:25565, udp:27015-27030`, at most 15 ranges) on the package.
Then create two package custom fields your customer fills in at signup, for the origin IP address and port of the
server to protect, and enter their names in the server's **Origin IP Custom Field** and **Origin Port Custom Field**.

The origin must be the IPv4 address of an active server the same customer already has with you through this plugin.
The plugin checks this against Clouduxe before ordering and refuses anything else, so a customer can never protect,
or point traffic at, another customer's server. Clouduxe also refuses any address outside your Clouduxe account.

The origin is checked again on UnSuspend and on a package change: if the address no longer belongs to one of the same
customer's servers (that server was terminated and its address given to someone else), the plugin refuses and keeps
the proxy as it is.

A proxy has no power state, so suspending it marks it suspended but traffic keeps being protected until you delete it.

### Copies of Clientexec (staging, restored backups)

A copy of your Clientexec database carries the same API token and the same package ids, so its automation could
suspend or delete your live customers' servers. The plugin records the address it first changed something at, and
pauses every change on Clouduxe, with a message that says so, while it runs at another. Reading (the tabs, Test
Connection) still works. The address joins two things:

- the Clientexec URL in Clientexec's settings, which a database copy carries with it;
- where the plugin runs, which a database copy cannot carry: the machine's host name, the plugin's folder, and a
  short hash of the machine id (`/etc/machine-id`) where the system has one. For example
  `billing.example.com on web1:/var/www/clientexec/plugins/server/clouduxe+3f9a0c12`.

What the check catches, and what it cannot:

- **Caught:** a copy whose Clientexec URL setting was changed; a copy on another machine with another host name; a
  copy in another folder; a copy on a machine with another machine id (most cloud images make a new one for every new
  machine), even when the URL setting and host name were kept.
- **Caught:** an empty Clientexec URL setting, or a machine that reports no host name: the plugin cannot tell itself
  from a copy, so changes pause until the URL is set.
- **Not caught:** a full clone of the machine that keeps its URL setting, host name, folder and machine id, such as a
  disk image or VM snapshot started a second time. It looks the same as the original in every way the plugin can see.
- **Not caught:** a copy run on the same machine, in the same folder, with the same URL setting (for example a
  database restored over the live one).

So the first step on any copy is always the same, whatever the check says: change the server's token to a sandbox
token (`cxk_test_`) before the copy's automation runs.

Because the address includes the host name and folder, Clientexec on several web nodes, or with its cron on another
host, runs changes only on the host that recorded first, and a deploy into a new folder each release pauses after
every deploy until confirmed. Run Clientexec on one host at a fixed path.

- On a copy: do not confirm. Change the server's token to a sandbox token (`cxk_test_`) instead.
- If you really moved Clientexec: run the **ConfirmMoved** action on any Clouduxe package. It shows in the action list
  only while the addresses differ.

## How things behave

- **Create answers as soon as the order is paid.** The server is then built: a VPS in minutes, a Dedicated server can
  take hours. The address shows on the Server and Clouduxe tabs when the server is ready. An order Clouduxe holds for
  review shows as "Waiting for review".
- **A retried create is safe.** Each action sends an idempotency key made from your Clientexec package id and the
  action, so Clouduxe answers the first outcome instead of ordering or charging twice. Before ordering, the plugin also
  looks for an order already made for the package and takes it over.
- **Suspension is yours.** Clouduxe has no suspension you can set, so a Clientexec suspension powers the server off
  and hides your customer's buttons. If Clouduxe suspends a service itself (an overdue invoice on your Clouduxe
  account), UnSuspend says so: pay the Clouduxe invoice first.
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. Clientexec switches the package before
  the plugin hears of the change, so a downgrade fails afterwards with a message that the server stays on its plan:
  move the package back to its old package so Clientexec and Clouduxe agree, and ask Clouduxe support for the
  downgrade. Offer only upgrade paths to avoid this. A VPS gets its new memory and disk at its next power cycle:
  restart it once the change is applied. A plan change already waiting is not sent again.
- **Passwords are never shown or set in Clientexec.** ResetPassword asks Clouduxe to email the new password to your
  Clouduxe account's owner address, not to your customer. Send it on to your customer yourself. A password typed into
  the package in the admin is not sent to the server, and the change says so. If the same update also changed the
  package, the message says that part was handled, so running it again does not send it twice.
- **Customer actions are checked twice.** Clientexec lets only the package's own customer reach the Server tab and its
  action, on an active package. The plugin checks the customer again and requires its own form token, tied to the
  login session and the package, before anything is sent.
- **Where the link lives.** The plugin's `clouduxe_links` table holds, for each package, the Clouduxe order and
  service ids and the customer it was saved for. Leave it alone: it is how the plugin finds the server.
  `clouduxe_settings` holds this install's id (which keeps two Clientexec installs on one Clouduxe account apart), the
  address it was set up at, and the secret for its form tokens.

## What it can't do

These are left out on purpose, because Clientexec's public developer kit does not give the plugin what it would need
to do them safely:

- **No plan or OS choice at signup.** The kit says addons reach a server plugin under `$args['package']['addons']`,
  but not what value they carry, and none of Clientexec's own public server plugins reads one. A plan or image your
  customer could set is not guessed at: make one package per plan, region and image.
- **No "match the billing cycle" setting.** A server plugin is not handed the package's billing cycle, so the
  Clouduxe cycle is a fixed package setting.
- **No customer actions through "Registered Actions For Customer".** That list runs the same action methods the admin
  uses, with no form of the plugin's own. Customer actions go only through the Server tab, where the plugin checks its
  form token.
- **No reinstall to another OS from the admin.** Admin actions take no input, so the admin Reinstall keeps the current
  OS. Your customer may pick another Linux image on the Server tab, when the package allows it.

## Test it

1. Make a sandbox token (it starts `cxk_test_`) with the same scopes, and add it as a second Clouduxe server.
   Sandbox servers and money are simulated.
2. Make a test package on that server, order it as a test customer, and activate it.
3. Open the package's Server tab: it shows "Your server is being set up", then the server and its address.
4. Try Suspend, UnSuspend, the power actions and Delete.
5. Read the Clientexec log: each action is logged as `plugin_clouduxe` with the package id, never the token or
   customer details.

## When something fails

Every error names what went wrong, the Clouduxe error code and a request id. Quote the request id to Clouduxe support.

| Message | What to do |
|---|---|
| wallet credit does not cover this | Add credit in the Clouduxe panel, then run Create again. |
| Ordering through the API is switched off | Switch it on in the Clouduxe panel, API settings. |
| The API token is missing a scope | Make a token with the scopes above and save it on the server. |
| This plan is sold out | Pick another plan or region, or try later. |
| The outcome is not known. Run it again | Run Create again: it will not run twice. |
| Set the Clouduxe billing cycle on the package | Pick a Clouduxe billing cycle in the package's plugin settings. |
| this package has no id or no customer yet | Save the package to a customer first. |
| changes are paused because this panel now runs at | See "Copies of Clientexec" above. |
| changes are paused because Clientexec gave no address of its own | Set the Clientexec URL in Clientexec's settings (or give the machine a host name), then run the action again. |
| tables are missing and cannot be made inside an open transaction | Run Test Connection on the Clouduxe server once: it makes them. |
| plan not changed. Clientexec names the new package's plan | Make the new package's "package name on server" empty or equal to its Plan setting, then run the change again. |
| nothing was changed. The server is already on plan | The new package has the same Plan setting as the old one. If the change should change the server, fix the new package's Plan. |
| is a ... plan, but the package is set up as a | Fix the package's Plan or Proxy profile so they agree. |
| This action is not open on the Clouduxe API for this module yet | Update the plugin to the latest release. |

## Uninstall

Delete the Clouduxe packages and servers in the Clientexec admin, then remove `plugins/server/clouduxe/`. The plugin's
two tables stay, so a reinstall finds its links again; drop `clouduxe_links` and `clouduxe_settings` yourself only once
nothing is left on Clouduxe. Your Clouduxe servers keep running until you terminate them.

## Sources

Built from Clientexec's public developer material only:

- Clientexec plugin developer kit, github.com/clientexec/plugin-dev-kit: `reference/server/create.md` (the
  ServerPlugin methods, `$args`, `package_vars_values`, panels and the panelaction route, `getAvailableActions`),
  `reference/common/conventions.md` (settings, encryptable secrets, logging, view escaping, the `Db` query builder,
  code style) and `reference/snapins/create.md` (tables made with `CREATE TABLE IF NOT EXISTS` on first use).
- Clientexec's own public server plugins, as worked examples of package custom fields and settings:
  github.com/clientexec/vultr-server, github.com/clientexec/hetznercloud-server,
  github.com/clientexec/virtualizor-server and github.com/clientexec/sample-server.
