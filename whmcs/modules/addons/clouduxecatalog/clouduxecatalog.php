<?php

/**
 * The Clouduxe admin page for WHMCS (Addons, then Clouduxe): connect once with the token of your Clouduxe server, see
 * what Clouduxe sells at your cost, pick what to sell, set your own prices, and get the WHMCS products made for you.
 * Products made here are the same as products set up by hand with the provisioning module (modules/servers/clouduxe).
 *
 * WHMCS addon module API: developers.whmcs.com/addon-modules/ (configuration, activate, deactivate, admin area output).
 */

declare(strict_types=1);

use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Whmcs\WhmcsStorage;
use Clouduxe\BillingModules\WhmcsCatalog\AdminPage;
use Clouduxe\BillingModules\WhmcsCatalog\View;
use Clouduxe\BillingModules\WhmcsCatalog\WhmcsCatalogStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

function clouduxecatalog_config(): array
{
    return [
        'name' => 'Clouduxe',
        'description' => 'Set up Clouduxe products in a few clicks: see what Clouduxe sells at your cost, choose what to sell, set your prices, and keep margins in check.',
        'author' => 'Clouduxe',
        'language' => 'english',
        'version' => '1.0.0',
        'fields' => [],
    ];
}

function clouduxecatalog_activate(): array
{
    if (defined('CLOUDUXE_WHMCS_CATALOG_MISSING_SERVER')) {
        return ['status' => 'error', 'description' => 'The Clouduxe provisioning module (modules/servers/clouduxe) is missing. Upload the whole Clouduxe download, then activate again.'];
    }
    try {
        WhmcsCatalogStore::ensureTables();
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'The Clouduxe tables could not be made (' . get_class($e) . '). Check that the WHMCS database user may create tables.'];
    }
    // Each product's price changes are written in one transaction: say so plainly when the tables cannot roll back.
    $warning = View::engineWarning((new WhmcsCatalogStore())->nonTransactionalTables());
    return ['status' => 'success', 'description' => 'Clouduxe is ready. Open Addons, then Clouduxe.' . ($warning === '' ? '' : ' ' . $warning)];
}

/** Deactivating keeps the module's tables, so turning it on again still knows which products it made. */
function clouduxecatalog_deactivate(): array
{
    return ['status' => 'success', 'description' => 'Clouduxe is off. Its two tables (mod_clouduxe_catalog, mod_clouduxe_cache) are kept; drop them yourself if you remove the module for good.'];
}

/**
 * Called by WHMCS when the files are newer than the version it last recorded; $vars['version'] is that earlier version.
 * No release has changed the tables yet, so there is nothing to move. A later release adds its step here, under the
 * version it first ships in, so a host who skips releases still gets every step in order.
 */
function clouduxecatalog_upgrade(array $vars): void
{
    $from = is_string($vars['version'] ?? null) ? $vars['version'] : '0';
    if (version_compare($from, '1.0.0', '<')) {
        // Before 1.0.0 there was no release: activating makes the tables, nothing to change.
        return;
    }
}

function clouduxecatalog_output(array $vars): void
{
    if (defined('CLOUDUXE_WHMCS_CATALOG_MISSING_SERVER')) {
        echo '<div class="alert alert-danger">The Clouduxe provisioning module (modules/servers/clouduxe) is missing. Upload the whole Clouduxe download again.</div>';
        return;
    }
    $adminId = (int) ($_SESSION['adminid'] ?? 0);
    if (!defined('ADMINAREA') || $adminId <= 0) {
        echo '<div class="alert alert-danger">This page is for WHMCS admins only.</div>';
        return;
    }
    $whmcsToken = function_exists('generate_token') ? (string) generate_token('plain') : '';
    $page = new AdminPage(
        new WhmcsCatalogStore(),
        static function (int $serverId): \Clouduxe\BillingModules\Core\Gateway {
            $server = WhmcsStorage::serverParams($serverId);
            if ($server === null) {
                throw ModuleException::configuration('The API token of this Clouduxe server could not be read.');
            }
            return SdkGateway::connect($server['serverpassword']);
        },
        WhmcsStorage::formSecret(),
        session_status() === PHP_SESSION_ACTIVE ? (string) session_id() : '',
        $adminId,
        (string) ($vars['modulelink'] ?? 'addonmodules.php?module=clouduxecatalog'),
        $whmcsToken,
        static function (string $line): void {
            if (function_exists('logActivity')) {
                \logActivity(substr($line, 0, 500));
            }
        },
    );
    try {
        echo $page->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $_POST);
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            \logActivity('Clouduxe admin page: stopped with an unexpected error (' . get_class($e) . ').');
        }
        echo '<div class="alert alert-danger">The Clouduxe page stopped with an unexpected error (' . View::e(get_class($e)) . '). Anything saved before it stopped is kept: open Sync to check your products before you try again. If it repeats, check the WHMCS activity log.</div>';
    }
}
