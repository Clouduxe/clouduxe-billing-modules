# Clouduxe billing panel modules

Provisioning modules that let you sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers
from the billing panel you already run. Each module orders, suspends, terminates, upgrades and powers servers through
the Clouduxe API, and shows your customers their server's details in your panel's client area.

| Panel | Folder | Status |
|---|---|---|
| WHMCS | [`whmcs/`](whmcs/README.md) | Ready |
| Blesta | `blesta/` | In progress |
| Paymenter | `paymenter/` | In progress |

## Layout

- `core/`: the shared PHP core every module uses. Ordering with idempotency keys, lifecycle, power, usage, error
  messages and retry rules, over the Clouduxe PHP SDK.
- `<panel>/`: one folder per panel, laid out as the panel's own tree.
- `bin/bundle.sh`: builds the drop-in zip for each panel, with the core and the SDK inside.

## Develop

PHP 8.2 or later and composer.

```bash
cd core && composer install && vendor/bin/phpunit
cd whmcs && composer install && vendor/bin/phpunit
bin/bundle.sh /path/to/clouduxe-php whmcs
```

The core requires `clouduxe/clouduxe-php`. To work against a local checkout of the SDK, add it as a path repository:
`composer config repositories.sdk path /path/to/clouduxe-php`.

## Security

- The API token lives only in the panel's own server settings. The modules never log it: log entries are scrubbed of
  tokens, passwords and customer details.
- Root passwords are never read or shown by a module. A password reset is emailed by Clouduxe.
- The modules only ever call `https://api.clouduxe.com/v1`.

## License

MIT
