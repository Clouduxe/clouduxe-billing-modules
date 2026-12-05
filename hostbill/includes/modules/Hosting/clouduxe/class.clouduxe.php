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
use Clouduxe\BillingModules\Core\PanelAddress;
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
            'name' => 'Clouduxe billing cycle',
            'value' => '1 month',
            'type' => 'select',
            'default' => Provisioner::CYCLE_LABELS,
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
        // Written by Create, and checked by every later call (see Provisioner::checkAccount).
        'option4' => [
            'name' => 'clouduxe_reference',
            'value' => false,
            'type' => 'hidden',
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

    /** The only call that may make the module's tables (see HostbillStorage::connect). */
    public function testConnection()
    {
        return $this->attempt('test_connection', static fn (Provisioner $p): Outcome => $p->testConnection(), false, false, null, true);
    }

    /** Writes this account's reference into its hidden field before ordering: every later call checks it. */
    public function Create()
    {
        return $this->attempt('create', function (Provisioner $p, int $id, string $reference): Outcome {
            $this->details['option4']['value'] = $reference;
            return $p->create($id, $this->cxVars(), $this->cxDomain());
        }, true, true);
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

    /**
     * A new password is never sent, and the password is not kept. A client may be able to trigger this, so whatever
     * the reason, HostBill shows only Provisioner::PASSWORD_NOT_APPLIED, which names no supplier; the detail is logged.
     */
    public function ChangePassword($newpassword)
    {
        return $this->attempt('change_password', static fn (Provisioner $p, int $id): Outcome => $p->changePassword($id), true, false, Provisioner::PASSWORD_NOT_APPLIED);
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
            return $this->cxProvisioner()->customerView($this->cxAccountId(), $this->cxAccountDomain(), $this->details['option3']['value'] ?? null, $this->details['option4']['value'] ?? null, $this->cxVars());
        } catch (\Throwable) {
            return ['ready' => false, 'message' => ErrorCatalog::CUSTOMER_GENERIC, 'status' => '', 'fields' => [], 'usage' => null];
        }
    }

    /**
     * Runs one call and reports it the way HostBill expects: true with addInfo(), or false with addError(). The
     * messages never hold the token or client details.
     *
     * With an account, the module first checks it was loaded for that account (Provisioner::checkAccount): the
     * domains must agree, and the reference Create wrote into the hidden field must be this account's. Otherwise
     * nothing is read or sent.
     *
     * @param \Closure(Provisioner, int, string): Outcome $fn gets the account's reference as its third argument
     * @param ?string $publicError    for a call a client may trigger: the only text HostBill shows when it fails
     * @param bool    $mayCreateTables only for Test Connection (see HostbillStorage::connect)
     */
    private function attempt(string $action, \Closure $fn, bool $needsAccount = true, bool $creating = false, ?string $publicError = null, bool $mayCreateTables = false): bool
    {
        $accountId = $this->cxAccountId();
        try {
            $reference = '';
            if ($needsAccount) {
                Provisioner::requireAccount($accountId);
            }
            $p = $this->cxProvisioner($mayCreateTables);
            if ($needsAccount) {
                $reference = $p->checkAccount($accountId, $this->cxAccountDomain(), $this->details['option3']['value'] ?? null, $this->details['option4']['value'] ?? null, $creating);
            }
            $outcome = $fn($p, $accountId, $reference);
            $this->addInfo(Redactor::maskTokens($outcome->adminMessage));
            return true;
        } catch (\Throwable $e) {
            $message = self::cxMessage($e);
            if ($this->cxProvisioner !== null) {
                $this->cxProvisioner->log($action, $accountId, $message, false);
            }
            $this->addError($publicError ?? $message);
            return false;
        }
    }

    /**
     * Built once per connect(); Test Connection builds its own, as the only one allowed to make the tables. The
     * storage comes first: without HostBill's PDO connection nothing is sent.
     */
    private function cxProvisioner(bool $mayCreateTables = false): Provisioner
    {
        if ($this->cxProvisioner !== null && !$mayCreateTables) {
            return $this->cxProvisioner;
        }
        $storage = HostbillStorage::connect(isset($this->db) ? $this->db : null, $mayCreateTables);
        if ($this->cxToken === '') {
            throw ModuleException::configuration('Clouduxe: paste a Clouduxe API token in the Password field of this app (Settings, Apps).');
        }
        $runtime = new HostbillRuntime($storage);
        $guard = Provisioner::writeGuard($runtime, static fn (): string => PanelAddress::local(__DIR__), self::cxScalar($this->options['option5']['value'] ?? ''));
        return $this->cxProvisioner = new Provisioner(new ServiceManager(SdkGateway::connect($this->cxToken), $storage, $guard), $runtime, $storage->installId());
    }

    /** The domain HostBill loaded the module with, checked against the account's own domain field. */
    private function cxAccountDomain(): mixed
    {
        $details = isset($this->account_details) && is_array($this->account_details) ? $this->account_details : [];
        return $details['domain'] ?? null;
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
