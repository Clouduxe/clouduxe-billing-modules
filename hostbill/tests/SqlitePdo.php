<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill\Tests;

/**
 * An in-memory SQLite connection that answers the MySQL statements HostbillStorage sends, so its table rules can be
 * tested without a MySQL server. It records every CREATE TABLE it is asked to run.
 */
final class SqlitePdo extends \PDO
{
    /** @var list<string> */
    public array $creates = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'information_schema.TABLES')) {
            $query = "SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'table' AND name IN (?, ?)";
        } elseif (str_starts_with($query, 'CREATE TABLE')) {
            $this->creates[] = $query;
            $query = (string) preg_replace('/ ENGINE=InnoDB DEFAULT CHARSET=utf8mb4\z/', '', $query);
        } else {
            $query = str_replace(['INSERT IGNORE', ' FOR UPDATE'], ['INSERT OR IGNORE', ''], $query);
            $query = (string) preg_replace_callback(
                '/ ON DUPLICATE KEY UPDATE (.+)\z/',
                function (array $m) use ($query): string {
                    $key = str_contains($query, 'hb_clouduxe_links') ? 'account_id' : 'name';
                    return ' ON CONFLICT(`' . $key . '`) DO UPDATE SET ' . preg_replace('/VALUES\((`[a-z_]+`)\)/', 'excluded.$1', $m[1]);
                },
                $query,
            );
        }
        return parent::prepare($query, $options);
    }
}
