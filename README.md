# Clouduxe billing panel modules

Provisioning modules that let you sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers
from the billing panel you already run. Each module orders, suspends, terminates, upgrades and powers servers through
the Clouduxe API, and shows your customers their server's details in your panel's client area.

To install a module, use its own repository in the table below: each one is ready to drop into your panel, with
everything it needs inside. This repository is where the modules are built and tested.

| Panel | Install from | Source here | Status |
|---|---|---|---|
| WHMCS | [Clouduxe/clouduxe-whmcs](https://github.com/Clouduxe/clouduxe-whmcs) | [`whmcs/`](whmcs/README.md) | Beta |
| Blesta | [Clouduxe/clouduxe-blesta](https://github.com/Clouduxe/clouduxe-blesta) | [`blesta/`](blesta/README.md) | Beta |
| Paymenter | [Clouduxe/clouduxe-paymenter](https://github.com/Clouduxe/clouduxe-paymenter) | [`paymenter/`](paymenter/README.md) | Beta |
| Clientexec | [Clouduxe/clouduxe-clientexec](https://github.com/Clouduxe/clouduxe-clientexec) | [`clientexec/`](clientexec/README.md) | Beta |
| HostBill | [Clouduxe/clouduxe-hostbill](https://github.com/Clouduxe/clouduxe-hostbill) | [`hostbill/`](hostbill/README.md) | Beta (VPS and Dedicated only) |

**Beta:** the Clouduxe API is live, so each module connects as soon as you add an API token. Ordering also needs
**Order through the API** turned on in your Clouduxe API settings. The modules are new: try them on a staging install
before you sell with them.

## Layout

- `core/`: the shared PHP core every module uses. Ordering with idempotency keys, lifecycle, power, usage, error
  messages and retry rules, over the Clouduxe PHP SDK.
- `<panel>/`: one folder per panel, laid out as the panel's own tree.
- `bin/bundle.sh`: builds the drop-in zip for each panel, with the core and the SDK inside.

## Develop

PHP 8.2 or later and composer (8.3 or later for the Paymenter folder, as Paymenter itself requires).

The core requires `clouduxe/clouduxe-php` ^1.0. To work against a local checkout of the SDK instead of the published
package, add it as a path repository with an explicit version, in `core/` and in each panel folder you test (a path
repository is not inherited from a dependency):

```bash
composer config repositories.sdk '{"type": "path", "url": "/path/to/clouduxe-php", "options": {"versions": {"clouduxe/clouduxe-php": "1.0.0"}}}'
```

Then:

```bash
cd core && composer install && vendor/bin/phpunit
cd whmcs && composer install && vendor/bin/phpunit
cd blesta && composer install && vendor/bin/phpunit
cd paymenter && composer install && vendor/bin/phpunit
cd clientexec && composer install && vendor/bin/phpunit
cd hostbill && composer install && vendor/bin/phpunit
bin/bundle.sh /path/to/clouduxe-php
```

## Security

- The API token lives only in the panel's own server settings. The modules never log it: log entries are scrubbed of
  tokens, passwords and customer details.
- Root passwords are never read or shown by a module. A password reset is emailed by Clouduxe. Reinstall runs only
  with SSH keys set on the product (Linux images only), so it never sets a password nobody receives.
- A plan or OS chosen at order comes only from options whose values you defined; free-text values are refused.
- Client-area actions carry the module's own form token, tied to the session and the service.
- A copy of a panel (staging, a restored backup) pauses all changes on Clouduxe until an admin confirms the panel
  really moved. On a copy, use a sandbox token instead.
- A proxy's origin must be one of the same customer's own servers, at order and again on unsuspend and plan change.
- The modules only ever call `https://api.clouduxe.com/v1`.

## License

MIT
