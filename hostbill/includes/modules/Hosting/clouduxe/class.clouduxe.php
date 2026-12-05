<?php

/**
 * Clouduxe provisioning module for HostBill: sells Clouduxe VPS and Dedicated servers, ordered on your Clouduxe
 * account and paid from your Clouduxe wallet credit.
 *
 * Built on HostBill's public developer samples (the HostBill OOP dev kit, github.com/tallship/oop_devkit:
 * includes/modules/Hosting/simpleexample and advancedexample): a HostingModule with connect(), testConnection(),
 * Create(), Suspend(), Unsuspend(), Terminate(), ChangePassword() and ChangePackage(), each answering true or false
 * and reporting through addInfo() and addError(); product options in $options, with a "loadable" plan list; and a
 * client area widget (widgets/clouduxe). The logic lives in src/Provisioner.php, tested without HostBill.
 */

use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\SdkGateway;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Hostbill\HostbillRuntime;
use Clouduxe\BillingModules\Hostbill\HostbillStorage;
use Clouduxe\BillingModules\Hostbill\Provisioner;

require_once __DIR__ . '/bootstrap.php';

class clouduxe extends HostingModule
{
    protected $description = 'Clouduxe VPS and Dedicated servers, paid from your Clouduxe wallet credit. Preview.';

    protected $options = [
        'option1' => [
            'name' => 'Plan',
            'value' => false,
            'type' => 'loadable',
            'default' => 'getPlans',
        ],
        'option2' => [
            'name' => 'Operating system (image id, such as ubuntu-24.04)',
            'value' => false,
            'type' => 'input',
            'default' => '',
        ],
        'option3' => [
            'name' => 'Clouduxe billing cycle (months)',
            'value' => '1',
            'type' => 'select',
            'default' => ['1', '3', '6', '12', '24', '36'],
        ],
        'option4' => [
            'name' => 'Hostname domain (account 123 becomes srv123.this-domain)',
            'value' => false,
            'type' => 'input',
            'default' => '',
        ],
        'option5' => [
            'name' => 'Confirm panel moved (leave empty)',
            'value' => false,
            'type' => 'input',
            'default' => '',
        ],
    ];

    protected $details = [
        'option1' => [
            'name' => 'username',
            'value' => false,
            'type' => 'hidden',
            'default' => false,
        ],
        'option2' => [
            'name' => 'password',
            'value' => false,
            'type' => 'hidden',
            'default' => false,
        ],
        'option3' => [
            'name' => 'domain',
            'value' => false,
            'type' => 'input',
            'default' => false,
        ],
    ];

    protected $serverFields = [
        'hostname' => false,
        'ip' => false,
        'maxaccounts' => false,
        'status_url' => false,
        'field1' => false,
        'field2' => false,
        'username' => false,
        'password' => true,
        'hash' => false,
        'ssl' => false,
        'nameservers' => false,
    ];

    protected $serverFieldsDescription = [
        'password' => 'Clouduxe API token',
    ];

    private string $cxToken = '';
    private ?Provisioner $cxProvisioner = null;

    /** HostBill calls this first, with the app's settings: the API token is its Password field. */
    public function connect($connect)
    {
        $this->cxToken = is_array($connect) && is_scalar($connect['password'] ?? null) ? trim((string) $connect['password']) : '';
        $this->cxProvisioner = null;
    }

    public function testConnection()
    {
        return $this->attempt('test_connection', static fn (Provisioner $p): Outcome => $p->testConnection(), false);
    }

    public function Create()
    {
        return $this->attempt('create', fn (Provisioner $p, int $id): Outcome => $p->create($id, $this->cxVars(), $this->cxDomain()));
    }

    public function Suspend()
    {
        return $this->attempt('suspend', static fn (Provisioner $p, int $id): Outcome => $p->suspend($id));
    }

    public function Unsuspend()
    {
        return $this->attempt('unsuspend', static fn (Provisioner $p, int $id): Outcome => $p->unsuspend($id));
    }

    public function Terminate()
    {
        return $this->attempt('terminate', static fn (Provisioner $p, int $id): Outcome => $p->terminate($id));
    }

    /** HostBill loads the new product's options before it calls this. */
    public function ChangePackage()
    {
        return $this->attempt('change_package', fn (Provisioner $p, int $id): Outcome => $p->changePackage($id, $this->cxVars()));
    }

    /** A new password is never sent: the call fails with the reason, and the password is not kept. */
    public function ChangePassword($newpassword)
    {
        return $this->attempt('change_password', static fn (Provisioner $p, int $id): Outcome => $p->changePassword($id));
    }

    /** The product's plan list, as a "loadable" option: [[id, label], ...], or false with an error. */
    public function getPlans()
    {
        try {
            return $this->cxProvisioner()->planList();
        } catch (\Throwable $e) {
            $this->addError(self::cxMessage($e));
            return false;
        }
    }

    /** What the client area widget shows. Never throws. */
    public function cxCustomerView(): array
    {
        try {
            return $this->cxProvisioner()->view($this->cxAccountId(), $this->cxVars());
        } catch (\Throwable) {
            return ['ready' => false, 'message' => ErrorCatalog::CUSTOMER_GENERIC, 'status' => '', 'fields' => [], 'usage' => null];
        }
    }

    /**
     * Runs one call and reports it the way HostBill expects: true with addInfo(), or false with addError(). The
     * messages never hold the token or client details.
     *
     * @param \Closure(Provisioner, int): Outcome $fn
     */
    private function attempt(string $action, \Closure $fn, bool $needsAccount = true): bool
    {
        $accountId = $this->cxAccountId();
        try {
            if ($needsAccount) {
                Provisioner::requireAccount($accountId);
            }
            $p = $this->cxProvisioner();
            $outcome = $fn($p, $accountId);
            $this->addInfo(Redactor::maskTokens($outcome->adminMessage));
            return true;
        } catch (\Throwable $e) {
            $message = self::cxMessage($e);
            if ($this->cxProvisioner !== null) {
                $this->cxProvisioner->log($action, $accountId, $message, false);
            }
            $this->addError($message);
            return false;
        }
    }

    /** Built once per connect(). The storage comes first: without HostBill's PDO connection nothing is sent. */
    private function cxProvisioner(): Provisioner
    {
        if ($this->cxProvisioner !== null) {
            return $this->cxProvisioner;
        }
        $storage = HostbillStorage::connect(isset($this->db) ? $this->db : null);
        if ($this->cxToken === '') {
            throw ModuleException::configuration('Clouduxe: paste a Clouduxe API token in the Password field of this app (Settings, Apps).');
        }
        $runtime = new HostbillRuntime($storage);
        $guard = Provisioner::writeGuard($runtime, static fn (): string => Provisioner::localAddress(__DIR__), self::cxScalar($this->options['option5']['value'] ?? ''));
        return $this->cxProvisioner = new Provisioner(new ServiceManager(SdkGateway::connect($this->cxToken), $storage, $guard), $runtime, $storage->installId());
    }

    /** The account id HostBill loaded the module for; 0 when it gave none, and then every call is refused. */
    private function cxAccountId(): int
    {
        $details = isset($this->account_details) && is_array($this->account_details) ? $this->account_details : [];
        $id = $details['id'] ?? null;
        return (is_int($id) || (is_string($id) && ctype_digit($id))) ? (int) $id : 0;
    }

    /** @return array<string, string> the product options the Provisioner reads */
    private function cxVars(): array
    {
        return [
            'plan' => self::cxScalar($this->options['option1']['value'] ?? ''),
            'image' => self::cxScalar($this->options['option2']['value'] ?? ''),
            'cycle' => self::cxScalar($this->options['option3']['value'] ?? ''),
            'hostname_domain' => self::cxScalar($this->options['option4']['value'] ?? ''),
        ];
    }

    private function cxDomain(): string
    {
        return self::cxScalar($this->details['option3']['value'] ?? '');
    }

    private static function cxScalar(mixed $v): string
    {
        return is_scalar($v) && $v !== false ? trim((string) $v) : '';
    }

    private static function cxMessage(\Throwable $e): string
    {
        return $e instanceof ModuleException ? Redactor::maskTokens($e->getMessage()) : 'Clouduxe: the action failed unexpectedly (' . get_class($e) . ').';
    }
}
