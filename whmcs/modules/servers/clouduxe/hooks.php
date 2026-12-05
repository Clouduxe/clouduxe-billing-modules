<?php

/**
 * WHMCS hooks for the Clouduxe module (developers.whmcs.com/hooks-reference/):
 *  - ShoppingCartValidateUpgrade: refuses an upgrade or downgrade order whose new product's plan Clouduxe would refuse,
 *    before WHMCS switches the product and its price.
 *  - ServiceDelete (after a service is deleted) and PreDeleteClient (before a client is deleted): neither can stop the
 *    deletion, so each terminates the Clouduxe service through the same path as TerminateAccount. Otherwise the server
 *    would keep renewing from your Clouduxe wallet with nothing in WHMCS to show for it. A failure is written to the
 *    activity log and the module log, so it can be finished by hand in the Clouduxe panel.
 */

declare(strict_types=1);

use Clouduxe\BillingModules\Whmcs\Module;
use Clouduxe\BillingModules\Whmcs\WhmcsStorage;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

/** Terminates the Clouduxe service tied to a WHMCS service, with the token of the server it was tied through. */
function clouduxe_terminateDeleted(int $serviceId, int $clientId, int $serverId, string $why): void
{
    try {
        if (!WhmcsStorage::hasLink($serviceId)) {
            return;
        }
        $serverId = WhmcsStorage::linkedServerId($serviceId) ?? $serverId;
        $server = $serverId > 0 ? WhmcsStorage::serverParams($serverId) : null;
        if ($server === null) {
            $answer = 'the WHMCS server holding its API token is gone';
        } else {
            $params = $server + ['serviceid' => $serviceId, 'userid' => $clientId];
            $answer = Module::hook($params, static fn (Module $m): string => $m->terminate($params));
        }
    } catch (\Throwable $e) {
        $answer = 'an unexpected error (' . get_class($e) . ')';
    }
    if ($answer !== 'success' && function_exists('logActivity')) {
        \logActivity('Clouduxe: WHMCS service ' . $serviceId . ' was ' . $why . ', but its Clouduxe service could not be terminated: ' . substr((string) $answer, 0, 400) . ' Terminate it in the Clouduxe panel, or it keeps renewing.');
    }
}

add_hook('ServiceDelete', 1, static function (array $vars): void {
    clouduxe_terminateDeleted((int) ($vars['serviceid'] ?? 0), (int) ($vars['userid'] ?? $vars['clientId'] ?? 0), 0, 'deleted');
});

add_hook('PreDeleteClient', 1, static function (array $vars): void {
    $clientId = (int) ($vars['userid'] ?? 0);
    if ($clientId <= 0) {
        return;
    }
    try {
        $services = WhmcsStorage::clientModuleServices($clientId);
    } catch (\Throwable $e) {
        return;
    }
    foreach ($services as $s) {
        clouduxe_terminateDeleted($s['id'], $clientId, $s['server'], 'deleted with its client');
    }
});

add_hook('ShoppingCartValidateUpgrade', 1, static function (array $vars): array {
    $serviceId = (int) ($vars['id'] ?? 0);
    $productId = (int) ($vars['pid'] ?? 0);
    try {
        $facts = WhmcsStorage::serviceFacts($serviceId);
        if ($facts === null || !$facts['clouduxe'] || $productId <= 0 || $productId === $facts['packageid']) {
            return [];
        }
        $target = WhmcsStorage::productOptions($productId);
        $server = WhmcsStorage::serverParams($facts['server']);
        if ($target === null || $server === null) {
            return [];
        }
        $params = $server + $target + ['serviceid' => $serviceId, 'userid' => $facts['userid']];
        $refusal = Module::hook($params, static fn (Module $m): ?string => $m->upgradeRefusal($params, Module::planId($params)), true);
    } catch (\Throwable $e) {
        $refusal = 'This change cannot be checked right now. Please try again later or contact support.';
    }
    return is_string($refusal) && $refusal !== '' ? [$refusal] : [];
});
