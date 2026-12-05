<?php

/**
 * Loads the plugin's classes: its own (src/), the shared core (lib/core/) and the Clouduxe PHP SDK (lib/sdk/). The
 * build script (bin/bundle.sh) copies core and SDK into lib/, so the folder drops into Clientexec with no composer
 * step.
 */

declare(strict_types=1);

if (!defined('CLOUDUXE_CLIENTEXEC_BOOTSTRAPPED')) {
    define('CLOUDUXE_CLIENTEXEC_BOOTSTRAPPED', true);

    spl_autoload_register(static function (string $class): void {
        // Longest prefix first: the SDK's Clouduxe\ would otherwise claim the plugin's own namespaces.
        static $map = null;
        $map ??= [
            'Clouduxe\\BillingModules\\Clientexec\\' => __DIR__ . '/src/',
            'Clouduxe\\BillingModules\\Core\\' => __DIR__ . '/lib/core/',
            'Clouduxe\\' => __DIR__ . '/lib/sdk/',
        ];
        foreach ($map as $prefix => $dir) {
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                continue;
            }
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    });
}
