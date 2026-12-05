<?php

namespace Paymenter\Extensions\Servers\Clouduxe;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Service;
use Clouduxe\BillingModules\Core\DeadlineGateway;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelAddress;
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
                'description' => 'Starts with cxk_live_ (or cxk_test_ for the sandbox). Needs exactly these scopes: services:read, services:write, services:lifecycle, services:destructive, orders:read, orders:write. Use a token of your Clouduxe account\'s owner: a password reset is emailed to the owner. Do not change the token while orders are being set up.',
            ],
            [
                'name' => 'confirm_panel_address',
                'label' => 'Confirm panel moved',
                'type' => 'text',
                'required' => false,
                'validation' => 'nullable|string|max:255',
                'description' => 'Leave empty. Changes on Clouduxe pause when this Paymenter runs at a new address (APP_URL). If you really moved Paymenter, enter its new address here, such as billing.example.com. Never on a copy or a test install: give a copy its own test token instead.',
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
        $plan['description'] = 'The Clouduxe plan to order. The plan sets the region. A select or radio configurable option with the environment variable "plan" overrides it per order, but only with a plan on the allowed plans list.';

        return [
            $plan,
            [
                'name' => 'image',
                'label' => 'Operating system',
                'type' => 'text',
                'default' => 'ubuntu-24.04',
                'validation' => 'nullable|regex:/^[A-Za-z0-9._-]{1,100}$/',
                'description' => 'The image id for new servers. A select or radio configurable option with the environment variable "os" overrides it, but only with an image on the allowed images list. Leave empty for a proxy.',
            ],
            [
                'name' => 'allowed_plans',
                'label' => 'Allowed plans',
                'type' => 'text',
                'validation' => 'nullable|regex:/^[A-Za-z0-9._,; -]{0,2000}$/',
                'description' => 'Plan ids a "plan" configurable option may pick, separated by commas. Leave empty when the product has no "plan" option: any other plan it sends is then refused.',
            ],
            [
                'name' => 'allowed_images',
                'label' => 'Allowed images',
                'type' => 'text',
                'validation' => 'nullable|regex:/^[A-Za-z0-9._,; -]{0,2000}$/',
                'description' => 'Image ids an "os" configurable option may pick, separated by commas. Leave empty when the product has no "os" option: any other image it sends is then refused.',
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
        [$options, $types] = $this->options($service);
        $checkout = array_intersect_key((array) $properties, array_flip([Provisioner::CHECKOUT_HOSTNAME, Provisioner::CHECKOUT_ORIGIN_IP, Provisioner::CHECKOUT_ORIGIN_PORT]));
        $this->run('create', $service, static fn (Provisioner $p): Outcome => $p->create((int) $service->id, (int) $service->user_id, $billing, (array) $settings, $options, $checkout, $types));
        return [];
    }

    /**
     * Paymenter marks the service Suspended before this job runs and runs it once, so a failure here must say plainly
     * that the server may still be running: the message shows under Failed jobs and in the application log.
     */
    public function suspendServer(Service $service, $settings, $properties)
    {
        try {
            $this->run('suspend', $service, static fn (Provisioner $p): Outcome => $p->suspend((int) $service->id, (int) $service->user_id));
        } catch (Exception $e) {
            throw new Exception(self::SUSPEND_FAILED . $e->getMessage(), 0, $e);
        }
    }

    public const SUSPEND_FAILED = 'Clouduxe: Paymenter shows this service as Suspended, but the server may still be running. Run Suspend server again once the cause is fixed. ';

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
        [$options, $types] = $this->options($service);
        $this->run('upgrade', $service, static fn (Provisioner $p): Outcome => $p->upgrade((int) $service->id, (int) $service->user_id, (array) $settings, $options, $types));
        return [];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Your customer's service page

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        try {
            $created = $service->created_at;
            $age = $created instanceof \DateTimeInterface ? max(0, time() - $created->getTimestamp()) : null;
            return $this->provisioner()->actions((int) $service->id, (int) $service->user_id, (array) $settings, $age);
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
            // Paymenter runs these hooks as queued jobs that stop after 120 seconds and are not retried (create), so
            // every lifecycle hook runs under smaller per-call limits and a deadline for new calls.
            $p = $this->provisioner(true);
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

    /**
     * Seconds after which a time-bound hook starts no new call. With a 15 second timeout, one retry and at most 5
     * seconds of Retry-After, the last call ends by about 95 seconds, well inside the job's 120.
     */
    private const CREATE_DEADLINE = 60;

    /** @param bool $timeBound for Paymenter's lifecycle jobs: smaller per-call limits and a deadline for new calls */
    private function provisioner(bool $timeBound = false): Provisioner
    {
        $storage = $this->storage ??= new PaymenterStorage();
        $token = (string) $this->config('api_key');
        $gateway = $timeBound
            ? new DeadlineGateway(SdkGateway::connect($token, null, ['timeout' => 15, 'maxRetries' => 1, 'maxRetryAfter' => 5]), self::CREATE_DEADLINE)
            : SdkGateway::connect($token);
        // Changes on Clouduxe pause while this Paymenter runs at another address (APP_URL) than the one recorded,
        // so a copy (staging, a restored backup) with the same token never acts on your live customers' servers.
        $confirm = (string) $this->config('confirm_panel_address');
        $guard = static function () use ($storage, $confirm): void {
            $current = PanelAddress::normalize((string) config('app.url'));
            if ($current !== '' && PanelAddress::normalize($confirm) === $current && PanelAddress::normalize($storage->panelAddress()) !== $current) {
                $storage->recordPanelAddress($current);
            }
            PanelAddress::guard($storage->panelAddress(), $current, static function (string $a) use ($storage): void {
                $storage->recordPanelAddress($a);
            }, 'enter ' . ($current !== '' ? $current : 'this address') . ' in the "Confirm panel moved" field of this Clouduxe server\'s settings in Paymenter.');
        };
        return new Provisioner(new ServiceManager($gateway, $storage, $guard), $storage, $storage->installId());
    }

    /**
     * The service's configurable options and their types, by environment variable. A select or radio option gives
     * the value an admin defined (its environment variable, or its name). Any other type is passed with its type and
     * a placeholder value, so an option named "plan" or "os" of that type is refused by the Provisioner instead of
     * ever choosing a plan or image your customer typed.
     *
     * @return array{0: array<string, string>, 1: array<string, string>} [values, types]
     */
    private function options(Service $service): array
    {
        $values = [];
        $types = [];
        foreach ($service->configs as $config) {
            $key = $config->configOption?->env_variable;
            if (!is_string($key) || $key === '') {
                continue;
            }
            $type = (string) ($config->configOption?->type ?? '');
            $types[$key] = $type;
            $values[$key] = in_array($type, Provisioner::SELECT_TYPES, true)
                ? (string) ($config->configValue?->env_variable ?? $config->configValue?->name ?? '')
                : 'not-a-select-option';
        }
        return [$values, $types];
    }
}
