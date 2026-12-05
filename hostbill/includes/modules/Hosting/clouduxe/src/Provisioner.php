<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill;

use Clouduxe\BillingModules\Core\BillingCycle;
use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Core\Hostname;
use Clouduxe\BillingModules\Core\ModuleException;
use Clouduxe\BillingModules\Core\OrderSpec;
use Clouduxe\BillingModules\Core\Outcome;
use Clouduxe\BillingModules\Core\PanelAddress;
use Clouduxe\BillingModules\Core\PanelRef;
use Clouduxe\BillingModules\Core\Redactor;
use Clouduxe\BillingModules\Core\ServiceManager;
use Clouduxe\BillingModules\Core\UsageView;

/**
 * The HostBill side of the module, without HostBill itself: turns an account's product options and HostBill's
 * calls into core calls. The clouduxe class (class.clouduxe.php) feeds it and turns its answers and
 * ModuleExceptions into HostBill's true/false, addInfo() and addError().
 *
 * Product options (vars):
 *  plan              the Clouduxe plan id; it carries the region (vps-nvme-4-mumbai). VPS and Dedicated only.
 *  image             the image id for new servers (ubuntu-24.04)
 *  cycle             one of CYCLE_LABELS: "1 month", "3 months", ... "36 months"
 *  hostname_domain   used when the account's domain is not a full name: srv<account id>.<domain>
 *
 * HostBill's public developer samples show the module only its own product options and per-account fields, and no
 * way to list the client's other accounts, so the module sells no proxies: a proxy's origin could not be checked to
 * be the same client's own server. It keeps no customer id either, and no state it keeps can ever hold an origin.
 */
final class Provisioner
{
    public const PANEL = 'hostbill';

    /** The product types the module orders. A proxy, or a type the module does not know, is refused. */
    public const TYPES = ['vps', 'dedicated'];

    public function __construct(
        private readonly ServiceManager $manager,
        private readonly Panel $panel,
        private readonly string $installId,
    ) {
    }

    public function ref(int $accountId): PanelRef
    {
        return new PanelRef(self::PANEL, $this->installId, (string) $accountId);
    }

    /**
     * The check ServiceManager runs before every change on Clouduxe: changes pause while the module runs at another
     * address than the one recorded, so a copy (staging, a restored backup) with the same token never acts on your
     * live customers' servers. Entering the new address in a product's "Confirm panel moved" option records it.
     *
     * HostBill's public samples give a module no URL of its HostBill, so the address is where the module runs:
     * PanelAddress::local (host name, the module's folder, and the machine id where there is one). It works the same
     * from the cron and from a page. An empty address pauses every change.
     *
     * @param \Closure(): string $currentAddress
     */
    public static function writeGuard(Panel $panel, \Closure $currentAddress, string $confirm): \Closure
    {
        return static function () use ($panel, $currentAddress, $confirm): void {
            $current = PanelAddress::normalize((string) $currentAddress());
            if ($current === '') {
                throw new ModuleException(
                    'Clouduxe: changes are paused because the module could not tell where it runs (no host name), so it cannot tell this HostBill from a copy.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cx_panel_moved',
                );
            }
            if (PanelAddress::normalize($confirm) === $current && PanelAddress::normalize($panel->panelAddress()) !== $current) {
                $panel->recordPanelAddress($current);
            }
            PanelAddress::guard($panel->panelAddress(), $current, static function (string $a) use ($panel): void {
                $panel->recordPanelAddress($a);
            }, 'enter ' . $current . ' in the "Confirm panel moved" option of a Clouduxe product in HostBill, and save it.');
        };
    }

    /**
     * Checks that the module was loaded for the account it believes, before anything is read or sent. The account id
     * comes from $this->account_details, which HostBill's own samples never show, so two facts must agree with it:
     *  - account_details' domain must equal the account's own domain field ($details), which the samples document;
     *  - after Create, the reference written into the account's hidden "clouduxe_reference" field must be this
     *    account's. A Create writes it; every later call refuses when it is missing or names another account.
     * Missing or mismatched values refuse: a wrong id would act on another account's server.
     *
     * @return string this account's reference, for Create to write into the hidden field
     * @throws ModuleException
     */
    public function checkAccount(int $accountId, mixed $accountDomain, mixed $detailsDomain, mixed $storedReference, bool $creating): string
    {
        self::requireAccount($accountId);
        $fromAccount = self::domain($accountDomain);
        $fromDetails = self::domain($detailsDomain);
        if ($fromAccount === '' || $fromDetails === '' || $fromAccount !== $fromDetails) {
            throw ModuleException::refused(
                'Clouduxe: nothing was sent. HostBill loaded the module for account ' . $accountId . ' with domain "' . $fromAccount . '", but the account\'s domain field holds "' . $fromDetails . '". The module acts only when the two agree, so it never acts on another account\'s server. Give the account a domain (its server\'s hostname), or contact Clouduxe support with your HostBill version.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'account_mismatch',
            );
        }
        $expected = $this->ref($accountId)->reference();
        $stored = is_scalar($storedReference) && $storedReference !== false ? trim((string) $storedReference) : '';
        if ($stored === $expected || ($creating && $stored === '')) {
            return $expected;
        }
        throw ModuleException::refused(
            $stored === ''
                ? 'Clouduxe: nothing was sent. This account has no Clouduxe reference yet, so the module cannot confirm it is acting on the right account. Run Create first: it finds a server already ordered for the account instead of ordering again.'
                : 'Clouduxe: nothing was sent. This account\'s stored Clouduxe reference is ' . $stored . ', but HostBill loaded the module as ' . $expected . '. The module never acts on another account\'s server: contact Clouduxe support with your HostBill version.',
            ErrorCatalog::CUSTOMER_GENERIC,
            $stored === '' ? 'account_unpinned' : 'account_mismatch',
        );
    }

    private static function domain(mixed $v): string
    {
        return is_string($v) ? strtolower(rtrim(trim($v), '.')) : '';
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lifecycle

    /** Orders the server for an account HostBill is creating. */
    public function create(int $accountId, array $vars, string $domain): Outcome
    {
        self::requireAccount($accountId);
        return $this->manager->create($this->ref($accountId), fn (): OrderSpec => $this->spec($accountId, $vars, $domain));
    }

    public function suspend(int $accountId): Outcome
    {
        self::requireAccount($accountId);
        return $this->manager->suspend($this->ref($accountId));
    }

    /** No own services are passed: the module sells no proxies, and a proxy found here is refused, never resumed. */
    public function unsuspend(int $accountId): Outcome
    {
        self::requireAccount($accountId);
        return $this->manager->unsuspend($this->ref($accountId), []);
    }

    public function terminate(int $accountId): Outcome
    {
        self::requireAccount($accountId);
        return $this->manager->terminate($this->ref($accountId));
    }

    /**
     * A package change: the new product's plan. HostBill loads the new product's options before it calls the module,
     * so a change Clouduxe refuses ends with the message to move the account back.
     */
    public function changePackage(int $accountId, array $vars): Outcome
    {
        self::requireAccount($accountId);
        return $this->manager->changePlan($this->ref($accountId), self::planId($vars), []);
    }

    /** What HostBill shows for a password change, to whoever made it: it names no supplier. */
    public const PASSWORD_NOT_APPLIED = 'The new password was not applied to the server. Please ask support for a root password reset.';

    /** HostBill's ChangePassword: never sent. A client may trigger it, so its text names no supplier. */
    public function changePassword(int $accountId): never
    {
        self::requireAccount($accountId);
        throw ModuleException::refused(self::PASSWORD_NOT_APPLIED, self::PASSWORD_NOT_APPLIED, 'cx_password_not_sent');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Views

    /**
     * What your customer's Server widget shows. Read only, and never throws: a failed read becomes a message. Every
     * value is plain text; the template escapes it.
     *
     * @return array{ready: bool, message: ?string, status: string, fields: array<string, string>, usage: ?array<string, ?string>}
     */
    public function view(int $accountId, array $vars): array
    {
        $out = ['ready' => false, 'message' => null, 'status' => 'Not set up yet', 'fields' => [], 'usage' => null];
        if ($accountId < 1) {
            $out['message'] = ErrorCatalog::CUSTOMER_GENERIC;
            return $out;
        }
        $ref = $this->ref($accountId);
        try {
            $view = $this->manager->details($ref);
        } catch (ModuleException $e) {
            $this->log('details', $accountId, $e->getMessage(), false);
            $out['message'] = $e->customerMessage;
            return $out;
        } catch (\Throwable $e) {
            $this->log('details', $accountId, 'Unexpected ' . get_class($e), false);
            $out['message'] = ErrorCatalog::CUSTOMER_GENERIC;
            return $out;
        }
        if ($view === null) {
            $out['message'] = 'Your server is being set up.';
            return $out;
        }
        $out['ready'] = true;
        $out['status'] = $view->statusLabel();
        $out['fields'] = $view->customerFields();
        try {
            if ($view->hasServer && $view->isActive()) {
                $usage = $this->manager->usage($ref);
                if ($usage !== null) {
                    $out['usage'] = [
                        'used' => UsageView::human($usage->totalBytes()),
                        'allowance' => $usage->allowanceBytes === null ? 'Unmetered' : UsageView::human($usage->allowanceBytes),
                        'periodEnd' => $usage->periodEnd,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $this->log('details', $accountId, $e instanceof ModuleException ? $e->getMessage() : 'Unexpected ' . get_class($e), false);
        }
        return $out;
    }

    /**
     * The widget's view, only once checkAccount() agrees the module was loaded for this account: otherwise a
     * message, and nothing is read.
     */
    public function customerView(int $accountId, mixed $accountDomain, mixed $detailsDomain, mixed $storedReference, array $vars): array
    {
        try {
            $this->checkAccount($accountId, $accountDomain, $detailsDomain, $storedReference, false);
        } catch (ModuleException $e) {
            $this->log('details', $accountId, $e->getMessage(), false);
            return ['ready' => false, 'message' => ErrorCatalog::CUSTOMER_GENERIC, 'status' => 'Not set up yet', 'fields' => [], 'usage' => null];
        }
        return $this->view($accountId, $vars);
    }

    public function testConnection(): Outcome
    {
        return $this->manager->testConnection();
    }

    /**
     * The product's plan list, as HostBill's "loadable" option wants it: [[id, label], ...]. VPS and Dedicated plans
     * only.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function planList(): array
    {
        $out = [];
        foreach (self::TYPES as $type) {
            foreach ($this->manager->planChoices($type) as $id => $label) {
                $out[] = [(string) $id, $label];
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Mapping HostBill data

    public static function planId(array $vars): string
    {
        return trim(is_scalar($vars['plan'] ?? null) ? (string) $vars['plan'] : '');
    }

    public static function imageId(array $vars): ?string
    {
        $image = trim(is_scalar($vars['image'] ?? null) ? (string) $vars['image'] : '');
        return $image === '' ? null : $image;
    }

    /** The labels of the cycle option. They are words, so a stored label can never be mistaken for a list index. */
    public const CYCLE_LABELS = ['1 month', '3 months', '6 months', '12 months', '24 months', '36 months'];

    /**
     * The product's fixed Clouduxe cycle. HostBill's public samples hand a module no billing cycle to match.
     *
     * The samples compare a select option's value with its label, so the option holds "12 months". If a HostBill
     * stored the list index instead (a bare number), it is refused, never read as months: index 3 would order 12.
     */
    public static function cycle(array $vars): int
    {
        $setting = strtolower(trim(is_scalar($vars['cycle'] ?? null) ? (string) $vars['cycle'] : ''));
        if (preg_match('/\A(\d+) months?\z/', $setting, $m) !== 1 || !in_array($setting, self::CYCLE_LABELS, true)) {
            throw ModuleException::refused(
                'The Clouduxe billing cycle option holds "' . preg_replace('/[^a-z0-9 ]/', '', $setting) . '", not one of ' . implode(', ', self::CYCLE_LABELS) . '. Pick one in the product\'s module options and save; if it was already picked, contact Clouduxe support with your HostBill version.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'cycle_unavailable',
            );
        }
        return BillingCycle::resolve($m[1], null);
    }

    /** The order, built only when one is really placed. A plan that is not a VPS or Dedicated plan is refused first. */
    public function spec(int $accountId, array $vars, string $domain): OrderSpec
    {
        $plan = self::planId($vars);
        $cycle = self::cycle($vars);
        if ($plan !== '') {
            $type = $this->manager->planType($plan);
            if (!in_array($type, self::TYPES, true)) {
                throw ModuleException::refused(
                    'Refused: plan ' . $plan . ' is a ' . ($type ?? 'unknown') . ' plan. The HostBill module orders VPS and Dedicated plans only: HostBill gives a module no way to check that a proxy\'s origin is the same client\'s own server.',
                    ErrorCatalog::CUSTOMER_GENERIC,
                    'cx_plan_type_unsupported',
                );
            }
        }
        return new OrderSpec(
            planId: $plan,
            billingCycleMonths: $cycle,
            hostname: Hostname::choose(trim($domain), (string) $accountId, is_scalar($vars['hostname_domain'] ?? null) ? (string) $vars['hostname_domain'] : ''),
            imageId: self::imageId($vars),
            label: 'HostBill account ' . $accountId,
        );
    }

    /** Logs the facts of a call, never HostBill's account or client data. */
    public function log(string $action, int $accountId, string $message, bool $success): void
    {
        $this->panel->log($action, $accountId, Redactor::maskTokens($message), $success);
    }

    /**
     * Every Clouduxe order and idempotency key is tied to the HostBill account id. Without a real one, every account
     * would share one reference, and one client's Create could take over another's server, so the call is refused
     * before anything is read or sent.
     */
    public static function requireAccount(int $accountId): void
    {
        if ($accountId < 1) {
            throw ModuleException::refused(
                'Clouduxe: HostBill did not give this account\'s id to the module, so nothing was sent. Every Clouduxe order is tied to the account id; without it, two accounts could share one server.',
                ErrorCatalog::CUSTOMER_GENERIC,
                'account_id_missing',
            );
        }
    }
}
