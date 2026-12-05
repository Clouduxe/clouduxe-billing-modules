<?php

/**
 * Clouduxe provisioning module for Blesta: sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your
 * customers. The methods below follow Blesta's Module contract and hand the work to
 * Clouduxe\BillingModules\Blesta\Provisioner, which holds the logic and is tested without Blesta.
 *
 * Blesta module contract: the Module base class (components/modules/module.php), github.com/blesta/extension-dev-kit
 * (reference/modules/create.md) and Blesta's own modules on github.com/blesta.
 */

use Clouduxe\BillingModules\Blesta\BlestaRuntime;
use Clouduxe\BillingModules\Blesta\BlestaStorage;
use Clouduxe\BillingModules\Blesta\Provisioner;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\FormToken;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OptionChoice;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\SshKeys;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php';

class Clouduxe extends Module
{
    private const CYCLES = ['match', '1', '3', '6', '12', '24', '36'];

    private ?BlestaStorage $storage = null;

    public function __construct()
    {
        $this->loadConfig(__DIR__ . DS . 'config.json');
        Loader::loadComponents($this, ['Input']);
        Language::loadLang('clouduxe', null, __DIR__ . DS . 'language' . DS);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Install

    public function install()
    {
        try {
            $this->storage()->createTables();
            $this->storage()->installId();
        } catch (\Throwable $e) {
            $this->Input->setErrors(['clouduxe' => ['install' => Language::_('Clouduxe.!error.install', true)]]);
        }
    }

    public function upgrade($current_version)
    {
        // Creating the tables is safe to repeat, so every upgrade makes sure they are there.
        try {
            $this->storage()->createTables();
        } catch (\Throwable $e) {
            $this->Input->setErrors(['clouduxe' => ['install' => Language::_('Clouduxe.!error.install', true)]]);
        }
    }

    /**
     * The tables are kept: they hold the links between Blesta services and Clouduxe services, and your Clouduxe
     * servers keep running after the module is removed. Drop clouduxe_services and clouduxe_settings yourself when
     * you no longer need them.
     */
    public function uninstall($module_id, $last_instance)
    {
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Module rows: one row per Clouduxe API token

    public function manageModule($module, array &$vars)
    {
        $this->view = $this->makeView('manage');
        $this->view->set('module', $module);
        return $this->view->fetch();
    }

    public function manageAddRow(array &$vars)
    {
        $this->view = $this->makeView('add_row');
        $this->view->set('module', $this->thisModule());
        // The token is never sent back into the form.
        $this->view->set('vars', (object) ['account_name' => $vars['account_name'] ?? null]);
        return $this->view->fetch();
    }

    public function manageEditRow($module_row, array &$vars)
    {
        $this->view = $this->makeView('edit_row');
        $this->view->set('module', $this->thisModule());
        $name = empty($vars) ? ($module_row->meta->account_name ?? null) : ($vars['account_name'] ?? null);
        $this->view->set('vars', (object) ['account_name' => $name]);
        return $this->view->fetch();
    }

    public function addModuleRow(array &$vars)
    {
        return $this->rowMeta($vars, null);
    }

    public function editModuleRow($module_row, array &$vars)
    {
        // An empty token field keeps the saved token.
        if (trim((string) ($vars['api_key'] ?? '')) === '') {
            $vars['api_key'] = (string) ($module_row->meta->api_key ?? '');
        }
        return $this->rowMeta($vars, $module_row);
    }

    /** Checks the name and the token (format, then a live check of its scopes) and returns the row's meta. */
    private function rowMeta(array &$vars, $module_row)
    {
        $name = trim((string) ($vars['account_name'] ?? ''));
        $token = trim((string) ($vars['api_key'] ?? ''));
        if ($name === '') {
            $this->Input->setErrors(['account_name' => ['empty' => Language::_('Clouduxe.!error.account_name.empty', true)]]);
            return;
        }
        try {
            $this->provisionerFor($token)->testConnection();
        } catch (ModuleException $e) {
            $this->Input->setErrors(['api_key' => ['valid' => $e->getMessage()]]);
            return;
        } catch (\Throwable $e) {
            $this->Input->setErrors(['api_key' => ['valid' => Language::_('Clouduxe.!error.api_key.check', true)]]);
            return;
        }
        return [
            ['key' => 'account_name', 'value' => $name, 'encrypted' => 0],
            // Blesta stores row meta marked encrypted => 1 encrypted, and decrypts it for the module only.
            ['key' => 'api_key', 'value' => $token, 'encrypted' => 1],
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Packages

    public function getPackageFields($vars = null)
    {
        Loader::loadHelpers($this, ['Html']);
        $fields = new ModuleFields();
        $meta = (array) ($vars->meta ?? []);

        // Plans come from the token the package uses: its own module row, or the first one while none is picked.
        $choices = [];
        $row = null;
        $chosenRow = (int) ($vars->module_row ?? 0);
        foreach ((array) $this->getModuleRows() as $r) {
            if ($row === null || (int) ($r->id ?? 0) === $chosenRow) {
                $row = $r;
            }
        }
        if ($row !== null) {
            try {
                $choices = $this->provisioner($row)->planChoices();
            } catch (\Throwable $e) {
                $choices = [];
            }
        }
        $plan = $fields->label(Language::_('Clouduxe.package.plan', true), 'clouduxe_plan');
        if ($choices !== []) {
            $current = (string) ($meta['plan'] ?? '');
            if ($current !== '' && !isset($choices[$current])) {
                $choices = [$current => $current] + $choices;
            }
            $plan->attach($fields->fieldSelect('meta[plan]', $choices, $meta['plan'] ?? null, ['id' => 'clouduxe_plan', 'class' => 'form-select']));
        } else {
            $plan->attach($fields->fieldText('meta[plan]', $meta['plan'] ?? null, ['id' => 'clouduxe_plan', 'class' => 'form-control']));
        }
        $plan->attach($fields->tooltip(Language::_('Clouduxe.package.plan.tooltip', true)));
        $fields->setField($plan);

        $this->textField($fields, 'image', 'Clouduxe.package.image', $meta['image'] ?? 'ubuntu-24.04');
        $this->textField($fields, 'allowed_plans', 'Clouduxe.package.allowed_plans', $meta['allowed_plans'] ?? null);
        $this->textField($fields, 'allowed_images', 'Clouduxe.package.allowed_images', $meta['allowed_images'] ?? null);

        $cycle = $fields->label(Language::_('Clouduxe.package.cycle', true), 'clouduxe_cycle');
        $cycleOptions = ['match' => Language::_('Clouduxe.package.cycle.match', true)];
        foreach (OrderSpec::CYCLES as $m) {
            $cycleOptions[(string) $m] = Language::_('Clouduxe.package.cycle.months', true, $m);
        }
        $cycle->attach($fields->fieldSelect('meta[cycle]', $cycleOptions, $meta['cycle'] ?? 'match', ['id' => 'clouduxe_cycle', 'class' => 'form-select']));
        $cycle->attach($fields->tooltip(Language::_('Clouduxe.package.cycle.tooltip', true)));
        $fields->setField($cycle);

        $this->textField($fields, 'hostname_domain', 'Clouduxe.package.hostname_domain', $meta['hostname_domain'] ?? null);
        $this->textField($fields, 'proxy_profile', 'Clouduxe.package.proxy_profile', $meta['proxy_profile'] ?? null);
        $this->textField($fields, 'proxy_ports', 'Clouduxe.package.proxy_ports', $meta['proxy_ports'] ?? null);

        $rebuild = $fields->label(Language::_('Clouduxe.package.customer_rebuild', true), 'clouduxe_customer_rebuild');
        $rebuild->attach($fields->fieldCheckbox('meta[customer_rebuild]', 'true', ($meta['customer_rebuild'] ?? 'false') === 'true', ['id' => 'clouduxe_customer_rebuild', 'class' => 'form-check-input']));
        $rebuild->attach($fields->tooltip(Language::_('Clouduxe.package.customer_rebuild.tooltip', true)));
        $fields->setField($rebuild);

        $this->textField($fields, 'ssh_key_ids', 'Clouduxe.package.ssh_key_ids', $meta['ssh_key_ids'] ?? null);

        return $fields;
    }

    public function addPackage(array $vars = null)
    {
        $meta = (array) (($vars ?? [])['meta'] ?? []);
        $clean = [
            'plan' => trim((string) ($meta['plan'] ?? '')),
            'image' => trim((string) ($meta['image'] ?? '')),
            'cycle' => trim((string) ($meta['cycle'] ?? 'match')),
            'hostname_domain' => strtolower(trim((string) ($meta['hostname_domain'] ?? ''))),
            'proxy_profile' => trim((string) ($meta['proxy_profile'] ?? '')),
            'proxy_ports' => trim((string) ($meta['proxy_ports'] ?? '')),
            'customer_rebuild' => ($meta['customer_rebuild'] ?? 'false') === 'true' ? 'true' : 'false',
            'allowed_plans' => implode(', ', OptionChoice::list((string) ($meta['allowed_plans'] ?? ''))),
            'allowed_images' => implode(', ', OptionChoice::list((string) ($meta['allowed_images'] ?? ''))),
            'ssh_key_ids' => '',
        ];
        $errors = [];
        foreach (['allowed_plans', 'allowed_images'] as $list) {
            foreach (OptionChoice::list($clean[$list]) as $id) {
                if (preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $id) !== 1) {
                    $errors['meta[' . $list . ']'] = ['valid' => Language::_('Clouduxe.!error.meta[' . $list . '].valid', true)];
                }
            }
        }
        try {
            $clean['ssh_key_ids'] = implode(', ', SshKeys::parse((string) ($meta['ssh_key_ids'] ?? '')));
        } catch (ModuleException $e) {
            $errors['meta[ssh_key_ids]'] = ['valid' => $e->getMessage()];
        }
        if (preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $clean['plan']) !== 1) {
            $errors['meta[plan]'] = ['valid' => Language::_('Clouduxe.!error.meta[plan].valid', true)];
        }
        if ($clean['image'] !== '' && preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $clean['image']) !== 1) {
            $errors['meta[image]'] = ['valid' => Language::_('Clouduxe.!error.meta[image].valid', true)];
        }
        if (!in_array($clean['cycle'], self::CYCLES, true)) {
            $errors['meta[cycle]'] = ['valid' => Language::_('Clouduxe.!error.meta[cycle].valid', true)];
        }
        if ($clean['hostname_domain'] !== '' && !Hostname::isValid('srv1.' . $clean['hostname_domain'])) {
            $errors['meta[hostname_domain]'] = ['valid' => Language::_('Clouduxe.!error.meta[hostname_domain].valid', true)];
        }
        if ($clean['proxy_profile'] !== '') {
            if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $clean['proxy_profile']) !== 1) {
                $errors['meta[proxy_profile]'] = ['valid' => Language::_('Clouduxe.!error.meta[proxy_profile].valid', true)];
            }
            try {
                OrderSpec::parsePorts($clean['proxy_ports']);
            } catch (ModuleException $e) {
                $errors['meta[proxy_ports]'] = ['valid' => $e->getMessage()];
            }
        }
        if ($errors !== []) {
            $this->Input->setErrors($errors);
            return;
        }
        $out = [];
        foreach ($clean as $key => $value) {
            $out[] = ['key' => $key, 'value' => $value, 'encrypted' => 0];
        }
        return $out;
    }

    public function editPackage($package, array $vars = null)
    {
        return $this->addPackage($vars);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Order and service forms

    public function getClientAddFields($package, $vars = null)
    {
        return $this->serviceFields($package, $vars);
    }

    public function getAdminAddFields($package, $vars = null)
    {
        return $this->serviceFields($package, $vars);
    }

    public function getAdminEditFields($package, $vars = null)
    {
        return new ModuleFields();
    }

    public function validateService($package, array $vars = null)
    {
        $vars = (array) $vars;
        $meta = $this->meta($package);
        if (Provisioner::isProxy($meta)) {
            $ip = trim((string) ($vars[Provisioner::FIELD_ORIGIN_IP] ?? ''));
            $port = trim((string) ($vars[Provisioner::FIELD_ORIGIN_PORT] ?? ''));
            $errors = [];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                $errors[Provisioner::FIELD_ORIGIN_IP] = ['valid' => Language::_('Clouduxe.!error.origin_ip.valid', true)];
            }
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                $errors[Provisioner::FIELD_ORIGIN_PORT] = ['valid' => Language::_('Clouduxe.!error.origin_port.valid', true)];
            }
            if ($errors !== []) {
                $this->Input->setErrors($errors);
                return false;
            }
            return true;
        }
        $entered = trim((string) ($vars[Provisioner::FIELD_HOSTNAME] ?? ''));
        try {
            Hostname::choose($entered, '1', (string) ($meta['hostname_domain'] ?? ''));
        } catch (ModuleException $e) {
            $this->Input->setErrors([Provisioner::FIELD_HOSTNAME => ['valid' => Language::_('Clouduxe.!error.hostname.valid', true)]]);
            return false;
        }
        return true;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /**
     * Blesta calls this when a service is added (as pending: nothing is ordered yet) and when a pending service is
     * activated (the paid order's automation task, or an admin): that is when the server is ordered.
     */
    public function addService($package, array $vars = null, $parent_package = null, $parent_service = null, $status = 'pending')
    {
        $vars = $this->withStoredFields((array) $vars);
        if (!$this->validateService($package, $vars)) {
            return;
        }
        if (($vars['use_module'] ?? 'false') === 'true') {
            $meta = $this->meta($package);
            $pricing = $this->pricing($package);
            $types = $this->storedOptionTypes((int) ($vars['service_id'] ?? 0));
            $done = $this->run('create', (int) ($vars['service_id'] ?? 0), static fn (Provisioner $p): Outcome => $p->create($vars, $meta, $pricing, $types));
            if ($done === null) {
                return;
            }
        }
        return Provisioner::fields($vars);
    }

    /**
     * A change of configurable options comes here: a "plan" option changed in this edit becomes a plan change. Any
     * other edit sends nothing to Clouduxe.
     */
    public function editService($package, $service, array $vars = null, $parent_package = null, $parent_service = null)
    {
        $vars = (array) $vars;
        if (($vars['use_module'] ?? 'false') !== 'true' || !is_array($vars['configoptions'] ?? null)) {
            return null;
        }
        $new = $vars['configoptions'];
        $old = $this->serviceOptions($service);
        $types = $this->optionTypes($service);
        $meta = $this->meta($package);
        [$id, $client] = $this->ids($service);
        $this->run('edit', $id, static function (Provisioner $p) use ($id, $client, $meta, $new, $old, $types): Outcome {
            return $p->edit($id, $client, $meta, $new, $old, $types) ?? new Outcome('No change on Clouduxe.', '');
        });
        return null;
    }

    public function suspendService($package, $service, $parent_package = null, $parent_service = null)
    {
        [$id, $client] = $this->ids($service);
        $this->run('suspend', $id, static fn (Provisioner $p): Outcome => $p->suspend($id, $client));
        return null;
    }

    public function unsuspendService($package, $service, $parent_package = null, $parent_service = null)
    {
        [$id, $client] = $this->ids($service);
        $this->run('unsuspend', $id, static fn (Provisioner $p): Outcome => $p->unsuspend($id, $client));
        return null;
    }

    /** Cancelling a service in Blesta terminates it on Clouduxe: the server and its data are deleted. */
    public function cancelService($package, $service, $parent_package = null, $parent_service = null)
    {
        [$id, $client] = $this->ids($service);
        $this->run('cancel', $id, static fn (Provisioner $p): Outcome => $p->cancel($id, $client));
        return null;
    }

    public function changeServicePackage($package_from, $package_to, $service, $parent_package = null, $parent_service = null)
    {
        [$id, $client] = $this->ids($service);
        $metaTo = $this->meta($package_to);
        $options = $this->serviceOptions($service);
        $types = $this->optionTypes($service);
        $this->run('change_package', $id, static fn (Provisioner $p): Outcome => $p->changePackage($id, $client, $metaTo, $options, $types));
        return null;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Service pages and tabs

    public function getAdminServiceInfo($service, $package)
    {
        return $this->infoView('admin_service_info', $service, $package, false);
    }

    public function getClientServiceInfo($service, $package)
    {
        return $this->infoView('client_service_info', $service, $package, true);
    }

    public function getAdminTabs($package)
    {
        return ['tabActions' => Language::_('Clouduxe.tab_actions', true)];
    }

    public function getClientTabs($package)
    {
        return ['tabClientActions' => ['name' => Language::_('Clouduxe.tab_client_actions', true), 'icon' => 'fas fa-server']];
    }

    public function tabActions($package, $service, array $get = null, array $post = null, array $files = null)
    {
        [$id, $client] = $this->ids($service);
        $meta = $this->meta($package);
        $name = (string) (($post ?? [])['action'] ?? '');
        if ($name !== '') {
            if (!$this->formTokenValid($id, $post)) {
                $this->Input->setErrors(['action' => ['valid' => Language::_('Clouduxe.!error.form_token', true)]]);
            } elseif ($name === 'confirm_address') {
                $this->confirmAddress();
            } elseif (in_array($name, Provisioner::ADMIN_ACTIONS, true)) {
                $done = $this->run('admin:' . $name, $id, static fn (Provisioner $p): Outcome => $p->adminAction($id, $client, $meta, $name));
                if ($done !== null) {
                    $this->setMessage('success', $done->adminMessage);
                }
            } else {
                $this->Input->setErrors(['action' => ['valid' => Language::_('Clouduxe.!error.action.valid', true)]]);
            }
        }
        return $this->tabView('tab_actions', $service, $package, false);
    }

    public function tabClientActions($package, $service, array $get = null, array $post = null, array $files = null)
    {
        [$id, $client] = $this->ids($service);
        $meta = $this->meta($package);
        $name = (string) (($post ?? [])['action'] ?? '');
        if ($name !== '') {
            if (!$this->formTokenValid($id, $post)) {
                $this->Input->setErrors(['action' => ['valid' => Language::_('Clouduxe.!error.form_token.client', true)]]);
            } elseif (in_array($name, Provisioner::CLIENT_ACTIONS, true)) {
                $image = is_string($post['image'] ?? null) ? trim($post['image']) : '';
                $done = $this->run('client:' . $name, $id, static fn (Provisioner $p): Outcome => $p->clientAction($id, $client, $meta, $name, $image), true);
                if ($done !== null && $done->customerMessage !== '') {
                    $this->setMessage('success', $done->customerMessage);
                }
            } else {
                $this->Input->setErrors(['action' => ['valid' => ErrorCatalog::CUSTOMER_GENERIC]]);
            }
        }
        return $this->tabView('tab_client_actions', $service, $package, true);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Internals

    private function storage(): BlestaStorage
    {
        if ($this->storage === null) {
            Loader::loadComponents($this, ['Record']);
            $module = $this->getModule();
            $this->storage = new BlestaStorage(static fn (): object => new Record(), (int) ($module->id ?? 0));
        }
        return $this->storage;
    }

    /** The provisioner for a module row (the service's own row when none is given). */
    private function provisioner($row = null): Provisioner
    {
        $row = $row ?: $this->getModuleRow();
        if (!$row) {
            throw ModuleException::configuration(Language::_('Clouduxe.!error.module_row.missing', true));
        }
        return $this->provisionerFor((string) ($row->meta->api_key ?? ''));
    }

    private function provisionerFor(#[\SensitiveParameter] string $token): Provisioner
    {
        $gateway = SdkGateway::connect($token);
        $storage = $this->storage();
        $runtime = new BlestaRuntime($storage, function (string $url, string $data, string $direction, bool $success): void {
            $this->log($url, $data, $direction, $success);
        });
        // Changes on Clouduxe pause while this Blesta runs at another address than the one the module recorded.
        $guard = static function () use ($storage): void {
            PanelAddress::guard($storage->panelAddress(), self::companyAddress(), static function (string $a) use ($storage): void {
                $storage->recordPanelAddress($a);
            }, Language::_('Clouduxe.confirm_address.how', true));
        };
        return new Provisioner(new ServiceManager($gateway, $storage, $guard), $runtime, $storage->installId());
    }

    /** The company's hostname as Blesta knows it, or an empty string. */
    private static function companyAddress(): string
    {
        $company = Configure::get('Blesta.company');
        return is_object($company) && is_string($company->hostname ?? null) ? $company->hostname : '';
    }

    /** "This Blesta moved": records the current address, so changes on Clouduxe run again. Never on a copy. */
    private function confirmAddress(): void
    {
        $now = PanelAddress::normalize(self::companyAddress());
        if ($now === '') {
            $this->Input->setErrors(['action' => ['valid' => Language::_('Clouduxe.!error.confirm_address', true)]]);
            return;
        }
        $this->storage()->recordPanelAddress($now);
        $this->setMessage('success', Language::_('Clouduxe.confirm_address.done', true, $now));
    }

    /** The module's own form token for a service's tab, bound to the visitor's session. */
    private function formToken(int $serviceId): string
    {
        try {
            return FormToken::make($this->storage()->formSecret(), (string) session_id(), 'blesta:' . $serviceId);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function formTokenValid(int $serviceId, ?array $post): bool
    {
        try {
            return FormToken::verify($this->storage()->formSecret(), (string) session_id(), 'blesta:' . $serviceId, ($post ?? [])[FormToken::FIELD] ?? null);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Runs one action and turns a failure into Blesta Input errors (which stop Blesta's own change). Answers the
     * outcome, or null when it failed. Your customer only ever sees the customer message.
     *
     * @param \Closure(Provisioner): Outcome $fn
     */
    private function run(string $action, int $serviceId, \Closure $fn, bool $customer = false): ?Outcome
    {
        try {
            $p = $this->provisioner();
        } catch (ModuleException $e) {
            $this->Input->setErrors(['clouduxe' => ['error' => $customer ? $e->customerMessage : $e->getMessage()]]);
            return null;
        } catch (\Throwable $e) {
            $this->Input->setErrors(['clouduxe' => ['error' => $customer ? ErrorCatalog::CUSTOMER_GENERIC : Language::_('Clouduxe.!error.boot', true)]]);
            return null;
        }
        try {
            $outcome = $fn($p);
            $p->log($action, $serviceId, 'OK: ' . $outcome->adminMessage, true);
            return $outcome;
        } catch (ModuleException $e) {
            $p->log($action, $serviceId, $e->getMessage(), false);
            $this->Input->setErrors(['clouduxe' => ['error' => $customer ? $e->customerMessage : $e->getMessage()]]);
        } catch (\Throwable $e) {
            $p->log($action, $serviceId, 'Unexpected ' . get_class($e), false);
            $this->Input->setErrors(['clouduxe' => ['error' => $customer ? ErrorCatalog::CUSTOMER_GENERIC : Language::_('Clouduxe.!error.unexpected', true)]]);
        }
        return null;
    }

    private function serviceFields($package, $vars)
    {
        $fields = new ModuleFields();
        $meta = $this->meta($package);
        if (Provisioner::isProxy($meta)) {
            $this->serviceText($fields, Provisioner::FIELD_ORIGIN_IP, 'Clouduxe.service.origin_ip', $vars->{Provisioner::FIELD_ORIGIN_IP} ?? null);
            $this->serviceText($fields, Provisioner::FIELD_ORIGIN_PORT, 'Clouduxe.service.origin_port', $vars->{Provisioner::FIELD_ORIGIN_PORT} ?? null);
        } else {
            $this->serviceText($fields, Provisioner::FIELD_HOSTNAME, 'Clouduxe.service.hostname', $vars->{Provisioner::FIELD_HOSTNAME} ?? null);
        }
        return $fields;
    }

    private function serviceText(ModuleFields $fields, string $key, string $lang, $value): void
    {
        $label = $fields->label(Language::_($lang, true), $key);
        $label->attach($fields->fieldText($key, is_scalar($value) ? (string) $value : null, ['id' => $key, 'class' => 'form-control']));
        $label->attach($fields->tooltip(Language::_($lang . '.tooltip', true)));
        $fields->setField($label);
    }

    private function textField(ModuleFields $fields, string $key, string $lang, $value): void
    {
        $label = $fields->label(Language::_($lang, true), 'clouduxe_' . $key);
        $label->attach($fields->fieldText('meta[' . $key . ']', is_scalar($value) ? (string) $value : null, ['id' => 'clouduxe_' . $key, 'class' => 'form-control']));
        $label->attach($fields->tooltip(Language::_($lang . '.tooltip', true)));
        $fields->setField($label);
    }

    private function infoView(string $template, $service, $package, bool $customer): string
    {
        try {
            [$id, $client] = $this->ids($service);
            $data = $this->provisioner()->view($id, $client, $this->meta($package), $customer, false);
        } catch (ModuleException $e) {
            $data = ['ready' => false, 'message' => $customer ? $e->customerMessage : $e->getMessage(), 'fields' => []];
        } catch (\Throwable $e) {
            $data = ['ready' => false, 'message' => $customer ? ErrorCatalog::CUSTOMER_GENERIC : Language::_('Clouduxe.!error.unexpected', true), 'fields' => []];
        }
        $this->view = $this->makeView($template);
        $this->view->set('cx', $data);
        return $this->view->fetch();
    }

    private function tabView(string $template, $service, $package, bool $customer): string
    {
        $data = ['ready' => false, 'message' => null, 'status' => '', 'fields' => [], 'canPower' => false, 'canReinstall' => false, 'canResetPassword' => false, 'images' => [], 'usage' => null];
        [$id, $client] = $this->ids($service);
        try {
            $data = $this->provisioner()->view($id, $client, $this->meta($package), $customer, true);
        } catch (ModuleException $e) {
            $data['message'] = $customer ? $e->customerMessage : $e->getMessage();
        } catch (\Throwable $e) {
            $data['message'] = $customer ? ErrorCatalog::CUSTOMER_GENERIC : Language::_('Clouduxe.!error.unexpected', true);
        }
        $data['formToken'] = $this->formToken($id);
        $this->view = $this->makeView($template);
        $this->view->set('cx', $data);
        return $this->view->fetch();
    }

    private function makeView(string $template): View
    {
        $view = new View($template, 'default');
        $view->base_uri = $this->base_uri;
        $view->setDefaultView('components' . DS . 'modules' . DS . 'clouduxe' . DS);
        Loader::loadHelpers($view, ['Form', 'Html', 'Widget']);
        return $view;
    }

    private function thisModule(): object
    {
        Loader::loadModels($this, ['ModuleManager']);
        $found = $this->ModuleManager->getByClass('clouduxe', Configure::get('Blesta.company_id'));
        return (object) ($found[0] ?? []);
    }

    /**
     * On activation, fills in the order form fields (hostname, origin) the service already has when $vars lack them.
     * Blesta's paid-order task passes them, an admin's activation form may not.
     */
    private function withStoredFields(array $vars): array
    {
        $serviceId = (int) ($vars['service_id'] ?? 0);
        $missing = array_filter(Provisioner::FIELDS, static fn (string $k): bool => !array_key_exists($k, $vars));
        if ($serviceId < 1 || $missing === []) {
            return $vars;
        }
        Loader::loadModels($this, ['Services']);
        $service = $this->Services->get($serviceId);
        if (!$service) {
            return $vars;
        }
        $stored = $this->serviceFieldsToObject((array) ($service->fields ?? []));
        foreach ($missing as $key) {
            if (isset($stored->{$key})) {
                $vars[$key] = $stored->{$key};
            }
        }
        return $vars;
    }

    /** @return array{int, int} the Blesta service id and client id */
    private function ids($service): array
    {
        return [(int) ($service->id ?? 0), (int) ($service->client_id ?? 0)];
    }

    /** @return array<string, mixed> */
    private function meta($package): array
    {
        return (array) ($package->meta ?? []);
    }

    /** @return list<array{id: mixed, term: mixed, period: mixed}> */
    private function pricing($package): array
    {
        $out = [];
        foreach ((array) ($package->pricing ?? []) as $p) {
            $out[] = ['id' => $p->id ?? null, 'term' => $p->term ?? null, 'period' => $p->period ?? null];
        }
        return $out;
    }

    /** @return array<string, string> the service's configurable options: option name => option type */
    private function optionTypes($service): array
    {
        $out = [];
        foreach ((array) ($service->options ?? []) as $o) {
            if (isset($o->option_name)) {
                $out[(string) $o->option_name] = (string) ($o->option_type ?? '');
            }
        }
        return $out;
    }

    /** @return array<string, string> the stored service's option types, for an activation (whose $vars carry none) */
    private function storedOptionTypes(int $serviceId): array
    {
        if ($serviceId < 1) {
            return [];
        }
        Loader::loadModels($this, ['Services']);
        $service = $this->Services->get($serviceId);
        return $service ? $this->optionTypes($service) : [];
    }

    /** @return array<string, string> the service's configurable options, by option name */
    private function serviceOptions($service): array
    {
        $out = [];
        foreach ((array) ($service->options ?? []) as $o) {
            if (isset($o->option_name)) {
                // As Blesta itself rebuilds them: the selected value, or the quantity for a quantity option.
                $out[(string) $o->option_name] = (string) (($o->option_type ?? '') === 'quantity' ? ($o->qty ?? '') : ($o->value ?? ''));
            }
        }
        return $out;
    }
}
