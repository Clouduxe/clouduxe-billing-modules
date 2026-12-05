<?php

/**
 * Clouduxe server plugin for Clientexec: sells Clouduxe VPS, Dedicated servers and DDoS-protected proxies, ordered on
 * your Clouduxe account and paid from your Clouduxe wallet credit.
 *
 * Built on the Clientexec plugin developer kit (github.com/clientexec/plugin-dev-kit, reference/server/create.md):
 * a ServerPlugin with do<Action>($args) methods, per-package fields in package_vars_values, a client area panel
 * (publicPanels) whose one action (publicPanelActions) Clientexec routes through its panelaction endpoint, and an
 * admin panel (adminPanels). The logic lives in src/Provisioner.php, tested without Clientexec.
 */

use Clouduxe\BillingModules\Clientexec\ClientexecRuntime;
use Clouduxe\BillingModules\Clientexec\ClientexecStorage;
use Clouduxe\BillingModules\Clientexec\Provisioner;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ServiceManager;

require_once 'modules/admin/models/ServerPlugin.php';
require_once __DIR__ . '/bootstrap.php';

class PluginClouduxe extends ServerPlugin
{
    public $features = [
        'packageName' => false,
        'testConnection' => true,
        'showNameservers' => false,
        'directlink' => false,
        'admindirectlink' => false,
        'publicView' => false,
        'upgrades' => true,
        'filterClientActionsByStatus' => true,
        'publicPanels' => ['cxserver' => 'Server'],
        'publicPanelActions' => ['cxserver' => ['cxaction']],
        'adminPanels' => ['cxdetails' => 'Clouduxe'],
    ];

    public $icons = ['cxserver' => 'fa fa-server'];

    private const TOKEN = 'plugin_clouduxe_API_Token';
    private const ORIGIN_IP_FIELD = 'plugin_clouduxe_Origin_IP_Custom_Field';
    private const ORIGIN_PORT_FIELD = 'plugin_clouduxe_Origin_Port_Custom_Field';

    public function getVariables()
    {
        return [
            'Name' => [
                'type' => 'hidden',
                'description' => 'Used by CE to show plugin',
                'value' => 'Clouduxe',
            ],
            'Description' => [
                'type' => 'hidden',
                'description' => lang('Description viewable by admin in server settings'),
                'value' => lang('Clouduxe VPS, Dedicated servers and DDoS-protected proxies, paid from your Clouduxe wallet credit. Preview.'),
            ],
            'API Token' => [
                'type' => 'password',
                'description' => lang('A Clouduxe API token with exactly the scopes the guide lists. Clientexec stores it encrypted when "Domain Passwords are Encrypted" is on.'),
                'value' => '',
                'encryptable' => true,
            ],
            'Origin IP Custom Field' => [
                'type' => 'text',
                'description' => lang('Proxies only: the name of the package custom field where your customer enters the IP address of the server to protect.'),
                'value' => '',
            ],
            'Origin Port Custom Field' => [
                'type' => 'text',
                'description' => lang('Proxies only: the name of the package custom field where your customer enters the port of the server to protect.'),
                'value' => '',
            ],
            'Actions' => [
                'type' => 'hidden',
                'description' => lang('Current actions that are active for this plugin per server'),
                'value' => 'Create,Delete,Suspend,UnSuspend,Boot,Restart,Shutdown,PowerOff,Reinstall,ResetPassword,ConfirmMoved',
            ],
            'Registered Actions For Customer' => [
                'type' => 'hidden',
                'description' => lang('Current actions that are active for this plugin per server for customers'),
                'value' => '',
            ],
            'package_vars' => [
                'type' => 'hidden',
                'description' => lang('Whether package settings are set'),
                'value' => '0',
            ],
            'package_vars_values' => [
                'type' => 'hidden',
                'description' => lang('Package settings'),
                'value' => [
                    'plan' => [
                        'type' => 'dropdown',
                        'multiple' => false,
                        'getValues' => 'getPlans',
                        'label' => lang('Plan'),
                        'description' => lang('The Clouduxe plan. It sets the region.'),
                        'value' => '',
                    ],
                    'image' => [
                        'type' => 'text',
                        'label' => lang('Operating system'),
                        'description' => lang('The image id new servers get, such as ubuntu-24.04. Leave empty for a proxy.'),
                        'value' => '',
                    ],
                    'cycle' => [
                        'type' => 'dropdown',
                        'multiple' => false,
                        'getValues' => 'getCycles',
                        'label' => lang('Clouduxe billing cycle'),
                        'description' => lang('The period ordered on Clouduxe.'),
                        'value' => '1',
                    ],
                    'hostname_domain' => [
                        'type' => 'text',
                        'label' => lang('Hostname domain'),
                        'description' => lang('Used when the package domain is not a full hostname: package 123 becomes srv123.this-domain.'),
                        'value' => '',
                    ],
                    'proxy_profile' => [
                        'type' => 'text',
                        'label' => lang('Proxy profile'),
                        'description' => lang('Proxies only: the protection profile, such as game. Setting it makes the package a proxy.'),
                        'value' => '',
                    ],
                    'proxy_ports' => [
                        'type' => 'text',
                        'label' => lang('Proxy ports'),
                        'description' => lang('Proxies only: such as tcp:25565, udp:27015-27030 (at most 15 ranges).'),
                        'value' => '',
                    ],
                    'customer_rebuild' => [
                        'type' => 'check',
                        'label' => lang('Customer password reset and reinstall'),
                        'description' => lang('Shows your customer Reset root password, and Reinstall when SSH key ids are set.'),
                        'value' => '0',
                    ],
                    'ssh_key_ids' => [
                        'type' => 'text',
                        'label' => lang('SSH key ids for reinstall'),
                        'description' => lang('Ids from your Clouduxe SSH key library, separated by commas. Reinstall is off without them.'),
                        'value' => '',
                    ],
                ],
            ],
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    public function doCreate($args)
    {
        return $this->run('create', $args, function (Provisioner $p, array $params, $userPackage): string {
            [$ip, $port] = $this->origin($userPackage, $params);
            return $p->create(self::packageId($params), self::customerId($params), self::vars($params), (string) ($params['package']['domain_name'] ?? ''), $ip, $port)->adminMessage;
        });
    }

    public function doSuspend($args)
    {
        return $this->run('suspend', $args, static fn (Provisioner $p, array $params): string => $p->suspend(self::packageId($params), self::customerId($params))->adminMessage);
    }

    public function doUnSuspend($args)
    {
        return $this->run('unsuspend', $args, static fn (Provisioner $p, array $params): string => $p->unsuspend(self::packageId($params), self::customerId($params))->adminMessage);
    }

    public function doDelete($args)
    {
        return $this->run('delete', $args, static fn (Provisioner $p, array $params): string => $p->delete(self::packageId($params), self::customerId($params))->adminMessage);
    }

    public function doUpdate($args)
    {
        return $this->run('update', $args, static function (Provisioner $p, array $params): string {
            $changes = is_array($params['changes'] ?? null) ? $params['changes'] : [];
            $outcome = $p->update(self::packageId($params), self::customerId($params), self::vars($params), $changes, is_scalar($params['package']['name_on_server'] ?? null) ? (string) $params['package']['name_on_server'] : '');
            return $outcome === null ? 'Clouduxe: nothing in this change is sent to Clouduxe.' : $outcome->adminMessage;
        }, $args);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Admin actions

    public function doBoot($args)
    {
        return $this->adminAction('Boot', $args);
    }

    public function doRestart($args)
    {
        return $this->adminAction('Restart', $args);
    }

    public function doShutdown($args)
    {
        return $this->adminAction('Shutdown', $args);
    }

    public function doPowerOff($args)
    {
        return $this->adminAction('PowerOff', $args);
    }

    public function doReinstall($args)
    {
        return $this->adminAction('Reinstall', $args);
    }

    public function doResetPassword($args)
    {
        return $this->adminAction('ResetPassword', $args);
    }

    public function doConfirmMoved($args)
    {
        return $this->run('confirm_moved', $args, static fn (Provisioner $p): string => $p->confirmMoved(self::address())->adminMessage);
    }

    public function getAvailableActions($userPackage)
    {
        try {
            $params = $this->buildParams($userPackage);
            return $this->provisioner($params)->availableActions(self::packageId($params), self::customerId($params), self::vars($params), self::address());
        } catch (\Throwable $e) {
            self::logLine('actions', (int) $userPackage->getId(), $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
            return parent::getAvailableActions($userPackage);
        }
    }

    public function testConnection($args)
    {
        try {
            $outcome = $this->provisioner($args)->testConnection();
            self::logLine('test_connection', 0, $outcome->adminMessage, true);
        } catch (ModuleException $e) {
            self::logLine('test_connection', 0, $e->getMessage(), false);
            throw new CE_Exception(Redactor::maskTokens($e->getMessage()));
        }
    }

    /** The plan dropdown on a package: Clientexec calls it with the server id. */
    public function getPlans($serverId)
    {
        $out = [0 => lang('-- Select plan --')];
        try {
            $server = new Server($serverId);
            $p = $this->provisioner(['server' => ['variables' => $server->getAllServerPluginVariables($this->user, 'clouduxe')]]);
            foreach ($p->planChoices() as $id => $label) {
                $out[$id] = $label;
            }
        } catch (\Throwable $e) {
            self::logLine('plans', 0, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
        }
        return $out;
    }

    public function getCycles($serverId)
    {
        return ['1' => '1 month', '3' => '3 months', '6' => '6 months', '12' => '12 months', '24' => '24 months', '36' => '36 months'];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Panels

    /** The client area's Server tab. Clientexec checks the package is the client's and active; so does this. */
    public function cxserver($userPackage, $view)
    {
        if ((int) $userPackage->getCustomerId() !== (int) $this->user->getId()) {
            throw new CE_Exception($this->user->lang(Provisioner::NOT_YOURS));
        }
        $packageId = (int) $userPackage->getId();
        $data = ['ready' => false, 'message' => ErrorCatalog::CUSTOMER_GENERIC, 'status' => '', 'fields' => [], 'canPower' => false, 'canReinstall' => false, 'canResetPassword' => false, 'images' => [], 'usage' => null];
        $token = '';
        try {
            $params = $this->buildParams($userPackage);
            $data = $this->provisioner($params)->view($packageId, self::customerId($params), self::vars($params), true);
            $token = Provisioner::formToken($packageId, self::session(), (new ClientexecStorage())->formSecret());
        } catch (\Throwable $e) {
            self::logLine('details', $packageId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
        }
        $view->addScriptPath(__DIR__ . '/views/');
        $view->packageId = $packageId;
        $view->cxToken = $token;
        $view->cx = $data;
        return $view->render('cxserver.phtml');
    }

    /**
     * The Server tab's one action, posted to Clientexec's panelaction endpoint. Clientexec has already checked the
     * package is the client's, active and on this plugin; the Provisioner checks the owner again and this session's
     * form token before anything is sent.
     */
    public function cxaction(UserPackage $userPackage, array $request): array
    {
        $packageId = (int) $userPackage->getId();
        try {
            $params = $this->buildParams($userPackage);
            $p = $this->provisioner($params);
            $outcome = $p->customerAction($packageId, (int) $userPackage->getCustomerId(), (int) $this->user->getId(), self::vars($params), $request, self::session(), (new ClientexecStorage())->formSecret());
            $p->log('customer_action', $packageId, $outcome->adminMessage, true);
            // The core's customer texts are passed as they are: lang() formats with vsprintf, and a "%" in a text
            // would break it.
            return ['message' => $outcome->customerMessage];
        } catch (ModuleException $e) {
            self::logLine('customer_action', $packageId, $e->getMessage(), false);
            throw new CE_Exception($e->customerMessage);
        } catch (\Throwable $e) {
            self::logLine('customer_action', $packageId, 'Unexpected ' . get_class($e), false);
            throw new CE_Exception(ErrorCatalog::CUSTOMER_GENERIC);
        }
    }

    /** The admin's Clouduxe tab on the package. It only shows: changes run through the plugin's actions. */
    public function cxdetails($userPackage, $view)
    {
        $packageId = (int) $userPackage->getId();
        try {
            $params = $this->buildParams($userPackage);
            $data = $this->provisioner($params)->view($packageId, self::customerId($params), self::vars($params), false);
        } catch (\Throwable $e) {
            $message = $e instanceof ModuleException ? $e->getMessage() : 'Clouduxe: the service details could not be read. See the Clientexec log.';
            self::logLine('details', $packageId, $message, false);
            $data = ['ready' => false, 'message' => Redactor::maskTokens($message), 'status' => '', 'fields' => [], 'usage' => null];
        }
        $view->addScriptPath(__DIR__ . '/views/');
        $view->cx = $data;
        return $view->render('cxdetails.phtml');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Plumbing

    private function adminAction(string $action, $args): string
    {
        return $this->run(strtolower($action), $args, static fn (Provisioner $p, array $params): string => $p->adminAction(self::packageId($params), self::customerId($params), self::vars($params), $action)->adminMessage);
    }

    /**
     * Loads the package, runs $fn and logs the outcome. A ModuleException becomes a CE_Exception with its admin text,
     * which never holds the token or customer details.
     *
     * @param \Closure(Provisioner, array, mixed): string $fn
     */
    private function run(string $action, $args, \Closure $fn, array $extra = []): string
    {
        $packageId = (int) ($args['userPackageId'] ?? 0);
        try {
            $userPackage = new UserPackage($packageId);
            $params = $this->buildParams($userPackage, $extra);
            $p = $this->provisioner($params);
            $message = $fn($p, $params, $userPackage);
            $p->log($action, $packageId, $message, true);
            return $message;
        } catch (ModuleException $e) {
            self::logLine($action, $packageId, $e->getMessage(), false);
            throw new CE_Exception(Redactor::maskTokens($e->getMessage()));
        } catch (CE_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            self::logLine($action, $packageId, 'Unexpected ' . get_class($e), false);
            throw new CE_Exception('Clouduxe: the action failed unexpectedly. See the Clientexec log.');
        }
    }

    private function provisioner(array $params): Provisioner
    {
        $token = trim((string) ($params['server']['variables'][self::TOKEN] ?? ''));
        if ($token === '') {
            throw ModuleException::configuration('Clouduxe: paste a Clouduxe API token in this server\'s settings.');
        }
        $storage = new ClientexecStorage();
        $runtime = new ClientexecRuntime($storage);
        $guard = Provisioner::writeGuard($runtime, static fn (): string => self::address());
        return new Provisioner(new ServiceManager(SdkGateway::connect($token), $storage, $guard), $runtime, $storage->installId());
    }

    /** @return array{0: string, 1: string} the origin IP and port your customer entered, for a proxy */
    private function origin($userPackage, array $params): array
    {
        $out = [];
        foreach ([self::ORIGIN_IP_FIELD, self::ORIGIN_PORT_FIELD] as $setting) {
            $field = trim((string) ($params['server']['variables'][$setting] ?? ''));
            $value = $field === '' ? '' : $userPackage->getCustomField($field, CUSTOM_FIELDS_FOR_PACKAGE);
            $out[] = is_scalar($value) ? trim((string) $value) : '';
        }
        return [$out[0], $out[1]];
    }

    private static function packageId(array $params): int
    {
        return (int) ($params['package']['id'] ?? 0);
    }

    private static function customerId(array $params): int
    {
        return (int) ($params['customer']['id'] ?? 0);
    }

    private static function vars(array $params): array
    {
        return is_array($params['package']['variables'] ?? null) ? $params['package']['variables'] : [];
    }

    /** Clientexec's URL setting, plus where this copy of the plugin runs (see Provisioner::address). */
    private static function address(): string
    {
        return Provisioner::address((string) CE_Lib::getSoftwareURL(), PanelAddress::local(__DIR__));
    }

    /** What the form token is bound to: this login session. Empty outside a session, and then every token is refused. */
    private static function session(): string
    {
        $id = session_id();
        if (is_string($id) && $id !== '') {
            return $id;
        }
        return (string) CE_Lib::getSessionHash();
    }

    private static function logLine(string $action, int $packageId, string $message, bool $success): void
    {
        try {
            CE_Lib::log($success ? 4 : 1, 'plugin_clouduxe::' . $action . ' package ' . $packageId . ': ' . Redactor::maskTokens($message));
        } catch (\Throwable) {
            // A log write that fails must not hide the action's own outcome.
        }
    }
}
