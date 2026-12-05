<?php

/**
 * Loads the Clouduxe admin page's classes (src/) on top of the provisioning module's own loader, which brings the
 * shared core and the Clouduxe PHP SDK from modules/servers/clouduxe/lib/. Both folders ship in the same download, so
 * there is one copy of the core and the SDK and the two can never drift apart.
 */

declare(strict_types=1);

if (!defined('CLOUDUXE_WHMCS_CATALOG_BOOTSTRAPPED')) {
    $cxServerBootstrap = __DIR__ . '/../../servers/clouduxe/bootstrap.php';
    if (!is_file($cxServerBootstrap)) {
        // Shown by clouduxecatalog_output() and refused by the hooks: the addon needs the provisioning module next to it.
        define('CLOUDUXE_WHMCS_CATALOG_MISSING_SERVER', true);
        return;
    }
    define('CLOUDUXE_WHMCS_CATALOG_BOOTSTRAPPED', true);
    require_once $cxServerBootstrap;
    unset($cxServerBootstrap);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Clouduxe\\BillingModules\\WhmcsCatalog\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
