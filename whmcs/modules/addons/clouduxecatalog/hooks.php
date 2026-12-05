<?php

/**
 * Hooks of the Clouduxe admin page (developers.whmcs.com/hooks-reference/):
 *  - DailyCronJob: compares each product made on the admin page with today's Clouduxe cost and stock, keeps each
 *    server's result for that server's Sync view, and writes one line to the activity log when a product sells below cost or has a sold-out
 *    plan. It never changes a price, a product or an option.
 */

declare(strict_types=1);

use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Whmcs\WhmcsStorage;
use Clouduxe\BillingModules\WhmcsCatalog\CatalogReader;
use Clouduxe\BillingModules\WhmcsCatalog\Sync;
use Clouduxe\BillingModules\WhmcsCatalog\WhmcsCatalogStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

add_hook('DailyCronJob', 1, static function (array $vars): void {
    if (defined('CLOUDUXE_WHMCS_CATALOG_MISSING_SERVER')) {
        return;
    }
    try {
        $store = new WhmcsCatalogStore();
        $totals = ['products' => 0, 'below' => 0, 'soldOut' => 0, 'gone' => 0, 'failed' => 0];
        foreach ($store->servers() as $s) {
            $serverId = $s['id'];
            if ($store->mappings($serverId) === []) {
                continue;
            }
            // Each server's counts are kept on their own, for that server's Sync view.
            $counts = ['at' => time(), 'products' => 0, 'below' => 0, 'soldOut' => 0, 'gone' => 0, 'failed' => 0];
            try {
                $server = WhmcsStorage::serverParams($serverId);
                if ($server === null) {
                    $counts['failed'] = 1;
                } else {
                    $reader = new CatalogReader(SdkGateway::connect($server['serverpassword']), $store, $serverId);
                    $counts = ['at' => time(), 'failed' => 0] + Sync::summary((new Sync($store))->report($reader->catalog(true), $serverId));
                }
            } catch (\Throwable $e) {
                $counts['failed'] = 1;
            }
            $store->cachePut(Sync::reportKey($serverId), (string) json_encode($counts), 8 * 86400);
            foreach (['products', 'below', 'soldOut', 'gone', 'failed'] as $k) {
                $totals[$k] += $counts[$k];
            }
        }
        if (($totals['below'] > 0 || $totals['soldOut'] > 0 || $totals['gone'] > 0 || $totals['failed'] > 0) && function_exists('logActivity')) {
            \logActivity('Clouduxe: daily check of ' . $totals['products'] . ' product(s): ' . $totals['below'] . ' below cost, ' . $totals['soldOut'] . ' with sold-out plans, '
                . $totals['gone'] . ' with a plan no longer listed' . ($totals['failed'] > 0 ? ', ' . $totals['failed'] . ' server(s) could not be read' : '')
                . '. Open Addons, Clouduxe, Sync. No price was changed.');
        }
    } catch (\Throwable $e) {
        // The cron must go on whatever happens here.
    }
});
