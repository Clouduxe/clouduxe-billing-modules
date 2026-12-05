<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Clientexec;

use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\PanelRef;
use Illuminate\Database\Capsule\Manager as Db;

/**
 * The plugin's own storage in the Clientexec database, through Clientexec's query builder (imported as Db, as the
 * Clientexec plugin developer kit shows). The kit has no install step: the two tables are made on first use, only
 * when information_schema says one is missing and never inside an open transaction, and they are never dropped.
 *  - clouduxe_links: each user package's LinkState (the Clouduxe order and service it is tied to, the panel
 *    suspension and the idempotency key generations), as JSON, and the customer it was saved for. It is a table of
 *    its own because a package custom field is edited by hand in the admin, and a stale copy would replay old keys;
 *  - clouduxe_settings: this install's id, made once at random, which keeps two Clientexec installs on one Clouduxe
 *    account apart; the address the plugin was set up at; the secret for the plugin's own form tokens.
 *
 * The API token stays in the server's settings, which Clientexec encrypts: it is never stored here.
 */
final class ClientexecStorage implements LinkStore
{
    public const LINKS = 'clouduxe_links';
    public const SETTINGS = 'clouduxe_settings';

    private static bool $ready = false;

    /**
     * Makes the two tables when information_schema says one is missing. CREATE TABLE commits any open transaction in
     * MySQL, even with IF NOT EXISTS, so it never runs while Clientexec has one open: the call is refused instead,
     * and the next call outside a transaction makes them.
     */
    public static function ensureTables(): void
    {
        if (self::$ready) {
            return;
        }
        $found = Db::select(
            'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)',
            [self::LINKS, self::SETTINGS],
        );
        if ((int) (((array) ($found[0] ?? []))['n'] ?? 0) === 2) {
            self::$ready = true;
            return;
        }
        if (Db::connection()->transactionLevel() > 0) {
            throw new \RuntimeException('The Clouduxe plugin\'s tables are missing and cannot be made inside an open transaction. Run Test Connection on the Clouduxe server once to make them.');
        }
        Db::statement(
            'CREATE TABLE IF NOT EXISTS `' . self::LINKS . '` ('
            . '`package_id` INT UNSIGNED NOT NULL, '
            . '`customer_id` INT UNSIGNED NULL, '
            . '`state` TEXT NOT NULL, '
            . '`updated_at` DATETIME NULL, '
            . 'PRIMARY KEY (`package_id`), KEY `clouduxe_links_customer` (`customer_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        Db::statement(
            'CREATE TABLE IF NOT EXISTS `' . self::SETTINGS . '` ('
            . '`name` VARCHAR(64) NOT NULL, '
            . '`value` VARCHAR(255) NOT NULL, '
            . 'PRIMARY KEY (`name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        self::$ready = true;
    }

    /** This install's id: 12 hex characters, made once and kept. */
    public function installId(): string
    {
        $id = $this->madeOnce('install_id', static fn (): string => bin2hex(random_bytes(6)));
        if (preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) {
            throw new \RuntimeException('The Clouduxe plugin could not store its install id.');
        }
        return $id;
    }

    /** The secret for the plugin's own form tokens, made once and kept. */
    public function formSecret(): string
    {
        return $this->madeOnce('form_secret', static fn (): string => FormToken::newSecret());
    }

    public function panelAddress(): ?string
    {
        return $this->setting('panel_address');
    }

    public function recordPanelAddress(string $address): void
    {
        self::ensureTables();
        Db::statement(
            'INSERT INTO `' . self::SETTINGS . '` (`name`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['panel_address', substr($address, 0, 255)],
        );
    }

    public function load(PanelRef $ref): LinkState
    {
        self::ensureTables();
        return self::decode(Db::table(self::LINKS)->where('package_id', (int) $ref->serviceId)->value('state'));
    }

    /** In a transaction, under a row lock: merges what is stored into $state, then writes it (see LinkStore::save). */
    public function save(PanelRef $ref, LinkState $state): void
    {
        self::ensureTables();
        $id = (int) $ref->serviceId;
        $customer = $ref->clientId === null ? null : (int) $ref->clientId;
        // The row is made first, outside the lock, so two first saves for one package never both insert: each then
        // locks the one row, merges and updates it.
        Db::statement('INSERT IGNORE INTO `' . self::LINKS . '` (`package_id`, `state`, `updated_at`) VALUES (?, ?, ?)', [$id, '{}', date('Y-m-d H:i:s')]);
        Db::connection()->transaction(static function () use ($id, $customer, $state): void {
            $row = Db::table(self::LINKS)->where('package_id', $id)->lockForUpdate()->first(['state']);
            $state->absorb(self::decode($row->state ?? null));
            $values = ['state' => (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')];
            if ($customer !== null && $customer > 0) {
                $values['customer_id'] = $customer;
            }
            Db::table(self::LINKS)->where('package_id', $id)->update($values);
        });
    }

    /**
     * The packages the plugin holds a link for that were saved for this customer, other than $excludePackageId.
     * The caller checks each against Clientexec: a row only says who the package belonged to when it was saved.
     *
     * @return list<int>
     */
    public function linkedPackageIds(int $customerId, int $excludePackageId): array
    {
        if ($customerId < 1) {
            return [];
        }
        self::ensureTables();
        $ids = Db::table(self::LINKS)->where('customer_id', $customerId)->where('package_id', '!=', $excludePackageId)->pluck('package_id');
        $out = [];
        foreach ($ids as $id) {
            $out[] = (int) $id;
        }
        return $out;
    }

    /** A setting made once by $make and kept; when two requests race, both read back the one that landed. */
    private function madeOnce(string $name, \Closure $make): string
    {
        $v = $this->setting($name);
        if ($v !== null) {
            return $v;
        }
        // When another request stored it first, this insert is ignored and both read back the one that landed.
        Db::statement('INSERT IGNORE INTO `' . self::SETTINGS . '` (`name`, `value`) VALUES (?, ?)', [$name, $make()]);
        $v = $this->setting($name);
        if ($v === null) {
            throw new \RuntimeException('The Clouduxe plugin could not store its settings.');
        }
        return $v;
    }

    private function setting(string $name): ?string
    {
        self::ensureTables();
        $v = Db::table(self::SETTINGS)->where('name', $name)->value('value');
        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function decode(mixed $json): LinkState
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }
}
