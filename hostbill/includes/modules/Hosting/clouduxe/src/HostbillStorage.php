<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill;

use Clouduxe\BillingModules\Core\LinkState;
use Clouduxe\BillingModules\Core\LinkStore;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelRef;

/**
 * The module's own storage in the HostBill database, through the PDO connection HostBill hands a module as
 * $this->db. Two tables, made by Test Connection only (never from a lifecycle call, see connect()), and never dropped:
 *  - hb_clouduxe_links: each HostBill account's LinkState (the Clouduxe order and service it is tied to, the panel
 *    suspension and the idempotency key generations), as JSON. It is a table of its own, not an account field,
 *    because HostBill's public samples say an account field set in Create is saved, but not that one set in a later
 *    call is, and a stale key generation would replay an old key;
 *  - hb_clouduxe_settings: this install's id, made once at random, which keeps two HostBill installs on one Clouduxe
 *    account apart, and the address the module was set up at.
 *
 * Without a PDO connection the module refuses every call, Create included, before anything is sent: it never falls
 * back to keeping the link somewhere it cannot lock. The API token stays in the app's settings: it is never stored
 * here.
 */
final class HostbillStorage implements LinkStore
{
    public const LINKS = 'hb_clouduxe_links';
    public const SETTINGS = 'hb_clouduxe_settings';

    /** @var \WeakMap<\PDO, true>|null the connections whose tables are known to exist, for the rest of the process */
    private static ?\WeakMap $ready = null;

    private function __construct(private readonly \PDO $db, private readonly bool $mayCreateTables)
    {
    }

    /**
     * @param mixed $db              what HostBill gave the module as $this->db
     * @param bool  $mayCreateTables only for Test Connection: CREATE TABLE commits any open transaction in MySQL, even
     *                               with IF NOT EXISTS, so the tables are never made from a lifecycle call, which
     *                               HostBill may run inside its own transaction
     * @throws ModuleException when it is not a PDO connection
     */
    public static function connect(mixed $db, bool $mayCreateTables = false): self
    {
        if (!$db instanceof \PDO) {
            throw ModuleException::configuration('Clouduxe: HostBill gave the module no database connection ($this->db is not PDO), so nothing was sent. The module keeps each account\'s link to Clouduxe in its own tables and does not run without them. Update HostBill, or contact Clouduxe support with your HostBill version.');
        }
        return new self($db, $mayCreateTables);
    }

    /** Whether both tables exist, from information_schema: a plain read, which commits nothing. */
    public function tablesExist(): bool
    {
        $row = $this->run(
            'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)',
            [self::LINKS, self::SETTINGS],
        )->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) && (int) ($row['n'] ?? 0) === 2;
    }

    public function installId(): string
    {
        $id = $this->setting('install_id');
        if ($id === null) {
            // When another request stored it first, this insert is ignored and both read back the one that landed.
            $this->run('INSERT IGNORE INTO `' . self::SETTINGS . '` (`name`, `value`) VALUES (?, ?)', ['install_id', bin2hex(random_bytes(6))]);
            $id = $this->setting('install_id');
        }
        if ($id === null || preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) {
            throw new \RuntimeException('The Clouduxe module could not store its install id.');
        }
        return $id;
    }

    public function panelAddress(): ?string
    {
        return $this->setting('panel_address');
    }

    public function recordPanelAddress(string $address): void
    {
        $this->ensureTables();
        $this->run(
            'INSERT INTO `' . self::SETTINGS . '` (`name`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['panel_address', substr($address, 0, 255)],
        );
    }

    public function load(PanelRef $ref): LinkState
    {
        $this->ensureTables();
        $row = $this->run('SELECT `state` FROM `' . self::LINKS . '` WHERE `account_id` = ?', [(int) $ref->serviceId])->fetch(\PDO::FETCH_ASSOC);
        return self::decode(is_array($row) ? ($row['state'] ?? null) : null);
    }

    /** In a transaction, under a row lock: merges what is stored into $state, then writes it (see LinkStore::save). */
    public function save(PanelRef $ref, LinkState $state): void
    {
        $this->ensureTables();
        $id = (int) $ref->serviceId;
        // Inside a transaction HostBill already opened, the row lock lasts until HostBill commits it.
        $own = !$this->db->inTransaction();
        if ($own && !$this->db->beginTransaction()) {
            throw new \RuntimeException('The Clouduxe module could not start a database transaction.');
        }
        try {
            $row = $this->run('SELECT `state` FROM `' . self::LINKS . '` WHERE `account_id` = ? FOR UPDATE', [$id])->fetch(\PDO::FETCH_ASSOC);
            $state->absorb(self::decode(is_array($row) ? ($row['state'] ?? null) : null));
            $this->run(
                'INSERT INTO `' . self::LINKS . '` (`account_id`, `state`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `state` = VALUES(`state`), `updated_at` = VALUES(`updated_at`)',
                [$id, (string) json_encode($state->toArray(), JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s')],
            );
            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function ensureTables(): void
    {
        self::$ready ??= new \WeakMap();
        if (isset(self::$ready[$this->db])) {
            return;
        }
        if ($this->tablesExist()) {
            self::$ready[$this->db] = true;
            return;
        }
        if (!$this->mayCreateTables || $this->db->inTransaction()) {
            throw ModuleException::configuration('Clouduxe: the module\'s tables do not exist yet, so nothing was sent. Run Test Connection on the Clouduxe app (Settings, Apps) once: it makes them.');
        }
        $this->run(
            'CREATE TABLE IF NOT EXISTS `' . self::LINKS . '` ('
            . '`account_id` INT UNSIGNED NOT NULL, '
            . '`state` TEXT NOT NULL, '
            . '`updated_at` DATETIME NULL, '
            . 'PRIMARY KEY (`account_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        );
        $this->run(
            'CREATE TABLE IF NOT EXISTS `' . self::SETTINGS . '` ('
            . '`name` VARCHAR(64) NOT NULL, '
            . '`value` VARCHAR(255) NOT NULL, '
            . 'PRIMARY KEY (`name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        );
        self::$ready[$this->db] = true;
    }

    private function setting(string $name): ?string
    {
        $this->ensureTables();
        $row = $this->run('SELECT `value` FROM `' . self::SETTINGS . '` WHERE `name` = ?', [$name])->fetch(\PDO::FETCH_ASSOC);
        $v = is_array($row) ? ($row['value'] ?? null) : null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Runs one statement, whatever error mode HostBill set on its connection: a statement that fails throws.
     *
     * @param list<mixed> $params
     */
    private function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        if (!$stmt instanceof \PDOStatement || !$stmt->execute($params)) {
            throw new \RuntimeException('The Clouduxe module\'s database query failed.');
        }
        return $stmt;
    }

    private static function decode(mixed $json): LinkState
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        return LinkState::fromArray(is_array($data) ? $data : []);
    }
}
