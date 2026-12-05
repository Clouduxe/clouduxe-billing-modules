<?php

/**
 * Clouduxe provisioning module for WHMCS: sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your
 * customers. Each WHMCS function below is a thin call into Clouduxe\BillingModules\Whmcs\Module.
 *
 * WHMCS module API: developers.whmcs.com/provisioning-modules/ (supported functions, config options, loader functions,
 * custom functions, client area output, admin services tab, usage update, module logging, meta data parameters).
 */

declare(strict_types=1);

use Clouduxe\BillingModules\Whmcs\Module;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

function clouduxe_MetaData(): array
{
    return [
        'DisplayName' => 'Clouduxe',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
    ];
}

function clouduxe_ConfigOptions(): array
{
    return [
        'Plan' => [
            'Type' => 'text',
            'Size' => '40',
            'Loader' => 'clouduxe_PlanLoader',
            'SimpleMode' => true,
            'Description' => 'The Clouduxe plan to order. The plan sets the region. A configurable option named "Plan" overrides it per order.',
        ],
        'Operating system' => [
            'Type' => 'text',
            'Size' => '30',
            'Default' => 'ubuntu-24.04',
            'SimpleMode' => true,
            'Description' => 'The image id for new servers, from the plan\'s list of images. A configurable option named "Operating System" overrides it. Leave empty for a proxy.',
        ],
        'Billing cycle' => [
            'Type' => 'dropdown',
            'Options' => [
                'match' => 'Match the service\'s billing cycle',
                '1' => '1 month',
                '3' => '3 months',
                '6' => '6 months',
                '12' => '12 months',
                '24' => '24 months',
                '36' => '36 months',
            ],
            'Default' => 'match',
            'SimpleMode' => true,
            'Description' => 'How long each Clouduxe period is, paid from your Clouduxe wallet.',
        ],
        'Hostname domain' => [
            'Type' => 'text',
            'Size' => '30',
            'SimpleMode' => true,
            'Description' => 'Used when the customer\'s hostname is not a full name such as server1.example.com: the server gets srv<service id>.<this domain>.',
        ],
        'Proxy profile' => [
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'DDoS-protected proxy products only: the protection profile. Leave empty for a VPS or Dedicated server.',
        ],
        'Proxy ports' => [
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'Proxy products only: the ports to protect, such as tcp:25565, udp:27015-27030 (at most 15).',
        ],
        'Customer reinstall and password reset' => [
            'Type' => 'yesno',
            'Description' => 'Let customers reinstall the OS and reset the root password from the client area. A reset password is emailed by Clouduxe to your Clouduxe account\'s owner address, never shown in WHMCS.',
        ],
        'SSH key ids for reinstall' => [
            'Type' => 'text',
            'Size' => '60',
            'Description' => 'Up to 10 key ids from your Clouduxe SSH key library, separated by commas, installed for root on every reinstall. Reinstall (admin and customer) is off while this is empty: a reinstall without a key sets a password this module never reads. Needs a token made by the account owner.',
        ],
    ];
}

/** Fills the Plan setting's dropdown with the plans your Clouduxe account can order. */
function clouduxe_PlanLoader(array $params): array
{
    // WHMCS shows a loader's exception message to the admin (developers.whmcs.com/provisioning-modules/loader-functions).
    try {
        $result = Module::hook($params, static fn (Module $m): array => $m->planLoader());
    } catch (\Clouduxe\BillingModules\Core\ModuleException $e) {
        throw new \Exception($e->getMessage());
    } catch (\Throwable $e) {
        throw new \Exception('Clouduxe: the plans could not be loaded. Check the server\'s API token with Test Connection.');
    }
    if (is_string($result)) {
        throw new \Exception($result);
    }
    return $result;
}

function clouduxe_TestConnection(array $params): array
{
    $result = Module::hook($params, static fn (Module $m): array => $m->testConnection());
    return is_array($result) ? $result : ['success' => false, 'error' => (string) $result];
}

function clouduxe_CreateAccount(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->create($params));
}

function clouduxe_SuspendAccount(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->suspend($params));
}

function clouduxe_UnsuspendAccount(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->unsuspend($params));
}

function clouduxe_TerminateAccount(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->terminate($params));
}

function clouduxe_ChangePackage(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->changePackage($params));
}

function clouduxe_ClientArea(array $params): array
{
    $error = ['templatefile' => 'templates/error', 'vars' => ['cx' => ['message' => 'Service details are not available right now. Please try again later.']]];
    $result = Module::hook($params, static fn (Module $m): array => $m->clientArea($params), true, $error);
    return is_array($result) ? $result : $error;
}

function clouduxe_AdminServicesTabFields(array $params): array
{
    $result = Module::hook($params, static fn (Module $m): array => $m->adminTabFields($params));
    return is_array($result) ? $result : ['Clouduxe' => htmlspecialchars((string) $result, ENT_QUOTES, 'UTF-8')];
}

function clouduxe_UsageUpdate(array $params): void
{
    Module::hook($params, static function (Module $m) use ($params): string {
        $m->usageUpdate($params);
        return 'success';
    });
}

function clouduxe_AdminCustomButtonArray(): array
{
    return [
        'Boot' => 'adminBoot',
        'Restart' => 'adminRestart',
        'Shut down' => 'adminShutdown',
        'Power off' => 'adminPoweroff',
        'Reinstall (same OS)' => 'adminReinstall',
        'Reset root password (emailed to you)' => 'adminResetPassword',
        'Refresh details' => 'adminRefresh',
        'Confirm panel moved (never on a copy)' => 'adminConfirmAddress',
    ];
}

/**
 * Invoked only from the client area template's POST forms, each carrying the module's own form token. There are no
 * WHMCS-generated custom buttons: those are plain links that could not carry the token.
 */
function clouduxe_ClientAreaAllowedFunctions(): array
{
    return ['clientRestart', 'clientBoot', 'clientShutdown', 'clientPoweroff', 'clientReinstall', 'clientResetPassword'];
}

/** The posted form token, for the module's own check. */
function clouduxe_postedToken(): ?string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return null;
    }
    $t = $_POST[\Clouduxe\BillingModules\Core\FormToken::FIELD] ?? null;
    return is_string($t) ? substr($t, 0, 128) : null;
}

function clouduxe_adminBoot(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'boot'));
}

function clouduxe_adminRestart(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'restart'));
}

function clouduxe_adminShutdown(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'shutdown'));
}

function clouduxe_adminPoweroff(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'poweroff'));
}

function clouduxe_adminReinstall(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'reinstall'));
}

function clouduxe_adminResetPassword(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'resetPassword'));
}

function clouduxe_adminRefresh(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'refresh'));
}

function clouduxe_adminConfirmAddress(array $params): string
{
    return Module::hook($params, static fn (Module $m): string => $m->adminAction($params, 'confirmAddress'));
}

function clouduxe_clientRestart(array $params): string
{
    $token = clouduxe_postedToken();
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'restart', $token), true);
}

function clouduxe_clientBoot(array $params): string
{
    $token = clouduxe_postedToken();
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'boot', $token), true);
}

function clouduxe_clientShutdown(array $params): string
{
    $token = clouduxe_postedToken();
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'shutdown', $token), true);
}

function clouduxe_clientPoweroff(array $params): string
{
    $token = clouduxe_postedToken();
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'poweroff', $token), true);
}

function clouduxe_clientReinstall(array $params): string
{
    $token = clouduxe_postedToken();
    $image = isset($_POST['cx_image']) && is_string($_POST['cx_image']) ? substr(trim($_POST['cx_image']), 0, 100) : '';
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'reinstall', $token, $image), true);
}

function clouduxe_clientResetPassword(array $params): string
{
    $token = clouduxe_postedToken();
    return Module::hook($params, static fn (Module $m): string => $m->clientAction($params, 'resetPassword', $token), true);
}
