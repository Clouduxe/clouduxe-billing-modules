<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\WhmcsCatalog;

use Clouduxe\BillingModules\Core\ApiFailure;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\Gateway;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\ServiceManager;

/**
 * Reads the catalog and the account through the Clouduxe API for one WHMCS server's token, keeping plans for a few
 * minutes in the module's own table so a page view does not call the API every time. The cache is keyed by the WHMCS
 * server id, never by anything made from the token.
 *
 * Every API failure becomes a ModuleException carrying the module's usual admin message.
 */
final class CatalogReader
{
    public const TTL = 300;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(
        private readonly Gateway $api,
        private readonly Store $store,
        private readonly int $serverId,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Every plan this account can order. $fresh skips the cache (used right before anything is created). */
    public function catalog(bool $fresh = false): Catalog
    {
        $key = $this->cacheKey('plans');
        if (!$fresh) {
            $cached = $this->store->cacheGet($key);
            $data = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($data) && is_array($data['plans'] ?? null)) {
                return new Catalog($data['plans']);
            }
        }
        $catalog = new Catalog($this->read(fn (): array => $this->api->listPlans()));
        $this->store->cachePut($key, (string) json_encode(['plans' => $catalog->toArray(), 'at' => ($this->clock)()]), self::TTL);
        return $catalog;
    }

    /** When the cached catalog was read, as a Unix time, or null with nothing cached. */
    public function cachedAt(): ?int
    {
        $cached = $this->store->cacheGet($this->cacheKey('plans'));
        $data = is_string($cached) ? json_decode($cached, true) : null;
        return is_array($data) && is_int($data['at'] ?? null) ? $data['at'] : null;
    }

    /**
     * What an order for one plan may carry: its images (id => name, ids fitting Catalog::ID_PATTERN only) and, for a
     * proxy, its protection profiles.
     *
     * @return array{images: array<string, string>, profiles: list<string>}
     */
    public function planForm(string $planId, bool $fresh = false): array
    {
        $key = $this->cacheKey('plan:' . $planId);
        if (!$fresh) {
            $cached = $this->store->cacheGet($key);
            $data = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($data) && is_array($data['images'] ?? null) && is_array($data['profiles'] ?? null)) {
                return ['images' => $data['images'], 'profiles' => array_values($data['profiles'])];
            }
        }
        $plan = $this->read(fn (): array => $this->api->getPlan($planId));
        $form = is_array($plan['orderForm'] ?? null) ? $plan['orderForm'] : [];
        $images = [];
        foreach ((is_array($form['images'] ?? null) ? $form['images'] : []) as $img) {
            if (is_array($img) && is_string($img['id'] ?? null) && preg_match(Catalog::ID_PATTERN, $img['id']) === 1) {
                $name = Catalog::plainText($img['name'] ?? null);
                $images[$img['id']] = $name !== '' ? $name : $img['id'];
            }
        }
        $profiles = [];
        foreach ((is_array($form['profiles'] ?? null) ? $form['profiles'] : []) as $p) {
            if (is_string($p) && preg_match(Catalog::ID_PATTERN, $p) === 1) {
                $profiles[] = $p;
            }
        }
        $out = ['images' => $images, 'profiles' => $profiles];
        $this->store->cachePut($key, (string) json_encode($out), self::TTL);
        return $out;
    }

    /** Forgets everything cached for this server, and nothing of another (server 1's prefix "api:1:" never matches "api:10:"). */
    public function forget(): void
    {
        $this->store->cacheForget(self::cachePrefix($this->serverId));
    }

    /** The start of every cache name of one server's API answers. */
    public static function cachePrefix(int $serverId): string
    {
        return 'api:' . $serverId . ':';
    }

    private function cacheKey(string $what): string
    {
        return self::cachePrefix($this->serverId) . $what;
    }

    /**
     * The connection: whether the token works and holds the module's scopes (the same check and words as the server's
     * Test Connection), the account's billing currency, whether API ordering is on, and the wallet balances. The
     * account and wallet are best effort: a token that may not read them leaves them null, quietly. Kept for TTL
     * seconds like the plans; forget() or $fresh reads it again.
     *
     * @return array{ok: bool, message: string, currency: ?string, apiOrdering: ?bool, wallet: ?list<array{amount: int, currency: string}>}
     */
    public function connection(bool $fresh = false): array
    {
        $key = $this->cacheKey('conn');
        if (!$fresh) {
            $cached = $this->store->cacheGet($key);
            $data = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($data) && is_bool($data['ok'] ?? null) && is_string($data['message'] ?? null)) {
                return $data + ['currency' => null, 'apiOrdering' => null, 'wallet' => null];
            }
        }
        $out = $this->readConnection();
        $this->store->cachePut($key, (string) json_encode($out), self::TTL);
        return $out;
    }

    /** @return array{ok: bool, message: string, currency: ?string, apiOrdering: ?bool, wallet: ?list<array{amount: int, currency: string}>} */
    private function readConnection(): array
    {
        $out = ['ok' => false, 'message' => '', 'currency' => null, 'apiOrdering' => null, 'wallet' => null];
        try {
            $out['message'] = (new ServiceManager($this->api, new NoLinks()))->testConnection()->adminMessage;
            $out['ok'] = true;
        } catch (ModuleException $e) {
            $out['message'] = $e->getMessage();
            if ($e->errorCode !== 'cx_configuration') {
                // No answer, or the token refused: nothing else will work either.
                return $out;
            }
        }
        try {
            $account = $this->read(fn (): array => $this->api->getAccount());
            $currency = $account['billingCurrency'] ?? null;
            $out['currency'] = is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $currency : null;
            $out['apiOrdering'] = is_bool($account['apiOrdering'] ?? null) ? $account['apiOrdering'] : null;
        } catch (ModuleException) {
            // Account reads are for the owner's tokens; the plans still carry the currency.
        }
        try {
            $wallet = $this->read(fn (): array => $this->api->getWallet());
            $balances = [];
            foreach ((is_array($wallet['balances'] ?? null) ? $wallet['balances'] : []) as $b) {
                if (is_array($b) && is_int($b['amount'] ?? null) && is_string($b['currency'] ?? null) && preg_match('/\A[A-Z]{3}\z/', $b['currency']) === 1) {
                    $balances[] = ['amount' => $b['amount'], 'currency' => $b['currency']];
                }
            }
            $out['wallet'] = $balances;
        } catch (ModuleException) {
            // The token's scopes may not include the wallet: it is left out of the page.
        }
        return $out;
    }

    /** @param \Closure(): array $call */
    private function read(\Closure $call): array
    {
        try {
            return $call();
        } catch (ApiFailure $f) {
            throw ErrorCatalog::fromFailure($f);
        }
    }
}
