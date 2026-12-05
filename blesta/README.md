# Clouduxe for Blesta

Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers from Blesta. When a customer's order
is paid and Blesta activates the service, the module orders the server on your Clouduxe account, paid from your
Clouduxe wallet credit, and shows your customer its address, status and power controls on the service page.

## What it does

| In Blesta | On Clouduxe |
|---|---|
| Activate (a paid pending service, or an admin activating one) | Orders the package's plan, paid from wallet credit. A retried activation never orders twice. |
| Suspend | Powers the server off, marks it suspended and blocks your customer's power, reinstall and password actions. |
| Unsuspend | Clears the mark and boots the server. |
| Cancel | Terminates the service at once. The current period is not refunded; the server and its data are deleted. |
| Package change (upgrade) | Changes to the new package's plan. The charge for the rest of the period is paid from wallet credit. |
| Configurable option change | A new value of the option named `plan` changes the plan the same way. |
| Admin tab "Clouduxe" | Details, traffic this period, and Boot, Restart, Shut down, Power off, Reinstall (same OS), Reset root password, Refresh. |
| Client tab "Server" | Status, IP addresses, hostname, OS, region, traffic, and Restart, Boot, Shut down, Power off. Optionally reinstall and password reset. |

## Requirements

- Blesta 6.0 or later, on PHP 8.2 or later with the curl and json extensions.
- A Clouduxe account with wallet credit in its billing currency, and ordering through the API switched on (Clouduxe
  panel, API settings).

## Install

1. Download `clouduxe-blesta.zip` and unzip it into your Blesta folder. It adds `components/modules/clouduxe/`.
2. In Blesta, open Settings, Modules, Available, and install **Clouduxe**. Installing creates two small tables,
   `clouduxe_services` and `clouduxe_settings`.

## Make the API token

In the Clouduxe panel, open API tokens and make a token for Blesta with exactly these scopes, and no others:

| Scope | Used for |
|---|---|
| `services:read` | Reading service status, addresses, traffic and the token check |
| `services:write` | Power actions, and marking a service suspended |
| `services:lifecycle` | Plan changes |
| `services:destructive` | Reinstall, password reset and cancellation |
| `orders:read` | Listing plans, and finding an order again after a lost answer |
| `orders:write` | Ordering servers |

Make the token as the account owner: password resets need an owner's token. If your Blesta server has a fixed IP
address, add it to the token's IP allowlist. Treat the token like a password.

## Add the token to Blesta

Open Settings, Modules, Installed, Clouduxe, **Add API token**. Give it a name and paste the token. Saving checks the
token with Clouduxe and names any missing scope. Blesta stores the token encrypted, and the module never writes it to
a log. To change it later, edit the row: leaving the token field empty keeps the saved one.

## Set up a package

1. Create a package with the module **Clouduxe** and your API token row.
2. Fill in the module options:
   - **Plan:** pick from the plans your Clouduxe account can order. The plan sets the region; `vps-nvme-4-mumbai` and
     `vps-nvme-4-singapore` are the same size in two regions.
   - **Operating system:** the image id new servers get, such as `ubuntu-24.04`. Leave empty for a proxy.
   - **Billing cycle:** "Match the service's term" orders the same length on Clouduxe as your customer pays for. Clouduxe
     has 1, 3, 6, 12, 24 and 36 month periods, so match only pricing with those terms (1 month, 3 months, 6 months,
     1 year, 2 years, 3 years). Pick a fixed length to always order, for example, 1 month.
   - **Hostname domain:** for customers who enter no full hostname. Service 123 becomes `srv123.<this domain>`.
   - **Customer reinstall and password reset:** tick to let customers do these from the Server tab.
3. Your customer enters a **Hostname** on the order form.

### Let customers choose the region or OS

Add configurable options to the package. Blesta passes them to the module by option **name**, so use these names:

- `plan`, with one value per region, such as `vps-nvme-4-mumbai` (label Mumbai) and `vps-nvme-4-singapore` (label
  Singapore). It overrides the package's Plan.
- `os`, such as `ubuntu-24.04` and `debian-12`.

### DDoS-protected proxies

Set **Proxy profile** and **Proxy ports** (such as `tcp:25565, udp:27015-27030`, at most 15 ranges) on the package.
Your customer then enters an **Origin IP** and **Origin port** on the order form: the server to protect.

The origin must be the IPv4 address of an active server the same customer already has with you through this module.
The module checks this against Clouduxe when the service is activated and refuses anything else, so a customer can
never protect, or point traffic at, another customer's server. Clouduxe also refuses any address outside your Clouduxe
account. A refused origin leaves the service pending, and Blesta emails you the reason.

A proxy has no power state, so suspending it in Blesta marks it suspended but traffic keeps being protected until you
cancel it.

## How things behave

- **The server is ordered on activation.** A new order is added as a pending service with nothing ordered; once it is
  paid, Blesta's provisioning task activates it and the module orders the server. A VPS is built in minutes, a
  Dedicated server can take hours; the Clouduxe tab shows the order until the server exists, then its address. An order
  Clouduxe holds for review shows as "Waiting for review".
- **Add services as Pending.** To add a service by hand, add it as Pending and then activate it, or add it with Use
  module unticked. Blesta gives a service its id only once it is saved, and the module ties every Clouduxe order to
  that id: that is what keeps a retried order from being placed twice. A service added as Active with Use module
  ticked is refused with this message, and nothing is ordered.
- **A retried activation is safe.** Each action sends an idempotency key made from your Blesta service id and the
  action. If an answer is lost, the service stays pending and Blesta tries again on its next provisioning run, up to
  its retry limit (after that, activate the service yourself): Clouduxe answers the first outcome instead of ordering
  or charging twice. Before ordering, the module also looks for an order already made for the
  service and takes it over.
- **Suspension is yours.** Clouduxe has no suspension you can set, so a Blesta suspension powers the server off and
  blocks your customer's controls. If Clouduxe suspends a service itself (an overdue invoice on your Clouduxe account),
  Unsuspend says so: pay the Clouduxe invoice first.
- **Upgrades only.** Clouduxe offers moves to a bigger plan through the API. A downgrade fails with a message; ask
  Clouduxe support for it. A VPS gets its new memory and disk at its next power cycle: restart it once the change is
  applied.
- **Passwords are never shown in Blesta.** Reset root password asks Clouduxe to email the new password to your Clouduxe
  account's owner address, not to your customer. Send it on to your customer yourself. A reinstall without SSH keys
  sets a new password the module never reads: run Reset root password once the reinstall finishes.

## Test it

1. Make a sandbox token (it starts `cxk_test_`) with the same scopes, and add it as a second API token row. Sandbox
   servers and money are simulated.
2. Make a test package on that row, order it as a test client, and pay the invoice (or activate the service).
3. Open the service's Clouduxe tab: it shows the order, then the service and its address.
4. Try Suspend, Unsuspend, the power buttons and Cancel.
5. Read Tools, Logs, Module: each action is logged under `api.clouduxe.com`, with the token and customer details left
   out.

## When something fails

Every error names what went wrong, the Clouduxe error code and a request id. Quote the request id to Clouduxe support.

| Message | What to do |
|---|---|
| wallet credit does not cover this | Add credit in the Clouduxe panel. Blesta retries the pending service on its next run, up to its retry limit; after that, activate it yourself. |
| Ordering through the API is switched off | Switch it on in the Clouduxe panel, API settings. |
| The API token is missing a scope | Make a token with the scopes above and save it on the API token row. |
| This plan is sold out | Pick another plan or region, or try later. |
| The outcome is not known. Run it again | Activate the service again: it will not run twice. |
| has no Clouduxe match | The service's term is not a Clouduxe period. Set a fixed billing cycle on the package. |
| This action is not open on the Clouduxe API for this module yet | Update the module to the latest release. |

## Uninstall

Uninstall the module in Blesta, then remove `components/modules/clouduxe/`. The tables `clouduxe_services` and
`clouduxe_settings` are kept: they hold only the links between Blesta services and Clouduxe services. Drop them if you
no longer need them. Your Clouduxe servers keep running until you cancel them.
