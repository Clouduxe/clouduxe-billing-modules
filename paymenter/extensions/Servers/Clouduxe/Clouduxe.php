<?php

namespace Paymenter\Extensions\Servers\Clouduxe;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Service;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Paymenter\PaymenterStorage;
use Clouduxe\BillingModules\Paymenter\Provisioner;
use Exception;
use Illuminate\Support\Facades\Session;

require_once __DIR__ . '/bootstrap.php';

/**
 * Clouduxe server extension for Paymenter: sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your
 * customers. The hooks follow Paymenter's server extension contract (docs: development/extensions/server.md and
 * configuration.md in github.com/Paymenter/Docs) and hand the work to Clouduxe\BillingModules\Paymenter\Provisioner,
 * which holds the logic and is tested without Laravel.
 *
 * A failed lifecycle hook throws an Exception carrying the admin message: Paymenter records the failed job, or shows
 * the message when an admin triggers the action. Your customer only ever sees customer-safe text.
 */
#[ExtensionMeta(
    name: 'Clouduxe',
    description: 'Sell Clouduxe VPS, Dedicated servers and DDoS-protected proxies to your customers.',
    version: '1.0.0',
    author: 'Clouduxe',
    url: 'https://clouduxe.com',
)]
class Clouduxe extends Server
{
    private ?PaymenterStorage $storage = null;

    // ---------------------------------------------------------------------------------------------------------------
    // Server settings: the API token

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'API token',
                'type' => 'password',
                'required' => true,
                // Paymenter stores settings marked encrypted with Laravel's encrypter.
                'encrypted' => true,
                'description' => 'Starts with cxk_live_ (or cxk_test_ for the sandbox). Needs exactly these scopes: services:read, services:write, services:lifecycle, services:destructive, orders:read, orders:write.',
            ],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $this->provisioner()->testConnection();
            return true;
        } catch (ModuleException $e) {
            return $e->getMessage();
        } catch (\Throwable $e) {
            return 'The API token could not be checked with Clouduxe. Try again in a minute.';
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Product settings and checkout

    public function getProductConfig($values = []): array
    {
        $choices = [];
        try {
            $choices = $this->provisioner()->planChoices();
        } catch (\Throwable $e) {
            $choices = [];
        }
        $plan = $choices !== []
            ? ['name' => 'plan', 'label' => 'Plan', 'type' => 'select', 'required' => true, 'options' => $choices]
            : ['name' => 'plan', 'label' => 'Plan', 'type' => 'text', 'required' => true, 'validation' => 'regex:/^[A-Za-z0-9._-]{1,100}$/'];
        $plan['description'] = 'The Clouduxe plan to order. The plan sets the region. A select configurable option with the environment variable "plan" overrides it per order.';

        return [
            $plan,
            [
                'name' => 'image',
                'label' => 'Operating system',
                'type' => 'text',
                'default' => 'ubuntu-24.04',
                'validation' => 'nullable|regex:/^[A-Za-z0-9._-]{1,100}$/',
                'description' => 'The image id for new servers. A select configurable option with the environment variable "os" overrides it. Leave empty for a proxy.',
            ],
            [
                'name' => 'cycle',
                'label' => 'Billing cycle',
                'type' => 'select',
                'required' => true,
                'default' => 'match',
                'options' => [
                    'match' => 'Match the plan\'s billing period',
                    '1' => '1 month',
                    '3' => '3 months',
                    '6' => '6 months',
                    '12' => '12 months',
                    '24' => '24 months',
                    '36' => '36 months',
                ],
                'description' => 'How long each Clouduxe period is, paid from your Clouduxe wallet credit.',
            ],
            [
                'name' => 'hostname_domain',
                'label' => 'Hostname domain',
                'type' => 'text',
                'validation' => 'nullable|regex:/^[a-z0-9.-]{1,200}$/i',
                'description' => 'Used when your customer enters no full hostname: service 123 gets srv123 followed by this domain.',
            ],
            [
                'name' => 'proxy_profile',
                'label' => 'Proxy profile',
                'type' => 'text',
                'validation' => 'nullable|regex:/^[A-Za-z0-9._-]{1,64}$/',
                'description' => 'DDoS-protected proxy products only: the protection profile. Leave empty for a VPS or Dedicated server.',
            ],
            [
                'name' => 'proxy_ports',
                'label' => 'Proxy ports',
                'type' => 'text',
                'description' => 'Proxy products only: the ports to protect, such as tcp:25565, udp:27015-27030 (at most 15).',
            ],
            [
                'name' => 'customer_rebuild',
                'label' => 'Customer password reset',
                'type' => 'checkbox',
                'description' => 'Let customers reset the root password. Clouduxe emails it to your Clouduxe account\'s owner address; it is never shown in Paymenter.',
            ],
        ];
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        $settings = is_array($settings) && $settings !== [] ? $settings : ExtensionHelper::settingsToArray($product->settings);
        if (Provisioner::isProxy($settings)) {
            return [
                [
                    'name' => Provisioner::CHECKOUT_ORIGIN_IP,
                    'label' => 'Origin IP',
                    'type' => 'text',
                    'required' => true,
                    'placeholder' => '203.0.113.10',
                    'description' => 'The IPv4 address of your server with us that the proxy protects.',
                    'validation' => ['required', 'ipv4'],
                ],
                [
                    'name' => Provisioner::CHECKOUT_ORIGIN_PORT,
                    'label' => 'Origin port',
                    'type' => 'number',
                    'required' => true,
                    'description' => 'The port on that server that traffic goes to.',
                    'validation' => ['required', 'integer', 'between:1,65535'],
                ],
            ];
        }
        return [
            [
                'name' => Provisioner::CHECKOUT_HOSTNAME,
                'label' => 'Hostname',
                'type' => 'text',
                'required' => trim((string) ($settings['hostname_domain'] ?? '')) === '',
                'placeholder' => 'server1.example.com',
                'validation' => ['nullable', 'string', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/i'],
            ],
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /**
     * Orders the server. Answers once the order is paid or held for review: the server is then built, and its address
     * shows on the service page when it is ready. Returns no password: none is ever read.
     */
    public function createServer(Service $service, $settings, $properties)
    {
        $billing = ['period' => $service->plan?->billing_period, 'unit' => $service->plan?->billing_unit, 'type' => $service->plan?->type];
        $options = $this->selectOptions($service);
        $checkout = array_intersect_key((array) $properties, array_flip([Provisioner::CHECKOUT_HOSTNAME, Provisioner::CHECKOUT_ORIGIN_IP, Provisioner::CHECKOUT_ORIGIN_PORT]));
        $this->run('create', $service, static fn (Provisioner $p): Outcome => $p->create((int) $service->id, (int) $service->user_id, $billing, (array) $settings, $options, $checkout));
        return [];
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        $this->run('suspend', $service, static fn (Provisioner $p): Outcome => $p->suspend((int) $service->id, (int) $service->user_id));
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        $this->run('unsuspend', $service, static fn (Provisioner $p): Outcome => $p->unsuspend((int) $service->id, (int) $service->user_id));
    }

    /** Terminates the service at once on Clouduxe: the server and its data are deleted. */
    public function terminateServer(Service $service, $settings, $properties)
    {
        $this->run('terminate', $service, static fn (Provisioner $p): Outcome => $p->terminate((int) $service->id, (int) $service->user_id));
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        $options = $this->selectOptions($service);
        $this->run('upgrade', $service, static fn (Provisioner $p): Outcome => $p->upgrade((int) $service->id, (int) $service->user_id, (array) $settings, $options));
        return [];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Your customer's service page

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        try {
            return $this->provisioner()->actions((int) $service->id, (int) $service->user_id, (array) $settings);
        } catch (\Throwable $e) {
            return [['type' => 'text', 'label' => 'Status', 'text' => 'Details are not available right now. Please try again later.']];
        }
    }

    public function cxRestart(Service $service, $settings = [], $properties = []): string
    {
        return $this->customer($service, (array) $settings, 'restart');
    }

    public function cxBoot(Service $service, $settings = [], $properties = []): string
    {
        return $this->customer($service, (array) $settings, 'boot');
    }

    public function cxShutdown(Service $service, $settings = [], $properties = []): string
    {
        return $this->customer($service, (array) $settings, 'shutdown');
    }

    public function cxPoweroff(Service $service, $settings = [], $properties = []): string
    {
        return $this->customer($service, (array) $settings, 'poweroff');
    }

    public function cxResetPassword(Service $service, $settings = [], $properties = []): string
    {
        return $this->customer($service, (array) $settings, 'reset_password');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Internals

    /**
     * Runs your customer's button: on success the service page reloads with a notice, on failure a customer-safe
     * message is shown (Paymenter shows a DisplayException's message as an error notice).
     */
    private function customer(Service $service, array $settings, string $name): string
    {
        try {
            $p = $this->provisioner();
        } catch (\Throwable $e) {
            throw new DisplayException(ErrorCatalog::CUSTOMER_GENERIC);
        }
        try {
            $outcome = $p->customerAction((int) $service->id, (int) $service->user_id, $settings, $name);
            $p->log('customer:' . $name, (int) $service->id, 'OK: ' . $outcome->adminMessage, true);
        } catch (ModuleException $e) {
            $p->log('customer:' . $name, (int) $service->id, $e->getMessage(), false);
            throw new DisplayException($e->customerMessage);
        } catch (\Throwable $e) {
            $p->log('customer:' . $name, (int) $service->id, 'Unexpected ' . get_class($e), false);
            throw new DisplayException(ErrorCatalog::CUSTOMER_GENERIC);
        }
        Session::put('notification', ['message' => $outcome->customerMessage !== '' ? $outcome->customerMessage : 'Done.', 'type' => 'success']);
        return route('services.show', $service->id);
    }

    /**
     * Runs a lifecycle hook. A failure throws an Exception with the admin message, which stops Paymenter's step.
     *
     * @param \Closure(Provisioner): Outcome $fn
     */
    private function run(string $action, Service $service, \Closure $fn): Outcome
    {
        try {
            $p = $this->provisioner();
        } catch (ModuleException $e) {
            throw new Exception($e->getMessage());
        } catch (\Throwable $e) {
            throw new Exception('Clouduxe: the extension could not start. Check that its files are complete.');
        }
        try {
            $outcome = $fn($p);
        } catch (ModuleException $e) {
            $p->log($action, (int) $service->id, $e->getMessage(), false);
            throw new Exception($e->getMessage());
        } catch (\Throwable $e) {
            $p->log($action, (int) $service->id, 'Unexpected ' . get_class($e), false);
            throw new Exception('Clouduxe: an unexpected error (' . get_class($e) . '). See the application log.');
        }
        $p->log($action, (int) $service->id, 'OK: ' . $outcome->adminMessage, true);
        return $outcome;
    }

    private function provisioner(): Provisioner
    {
        $this->storage ??= new PaymenterStorage();
        $gateway = SdkGateway::connect((string) $this->config('api_key'));
        return new Provisioner(new ServiceManager($gateway, $this->storage), $this->storage, $this->storage->installId());
    }

    /**
     * The service's select-type configurable options, by environment variable: what an admin defined. Text-type
     * options are left out, so your customer can never type a plan or image of their own.
     *
     * @return array<string, string>
     */
    private function selectOptions(Service $service): array
    {
        $out = [];
        foreach ($service->configs as $config) {
            $key = $config->configOption?->env_variable;
            if (is_string($key) && $key !== '') {
                $out[$key] = (string) ($config->configValue?->env_variable ?? $config->configValue?->name ?? '');
            }
        }
        return $out;
    }
}
