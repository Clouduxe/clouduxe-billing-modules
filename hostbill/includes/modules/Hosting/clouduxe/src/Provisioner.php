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
 *  cycle             1, 3, 6, 12, 24 or 36 months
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
     * The address the module compares: the server's host name and the module's own folder. HostBill's public samples
     * give a module no URL of the HostBill install, and this works the same from the cron and from a page.
     */
    public static function localAddress(string $moduleDir): string
    {
        return strtolower((string) php_uname('n')) . ':' . $moduleDir;
    }

    /**
     * The check ServiceManager runs before every change on Clouduxe: changes pause while the module runs at another
     * address than the one recorded, so a copy (staging, a restored backup) with the same token never acts on your
     * live customers' servers. Entering the new address in a product's "Confirm panel moved" option records it.
     *
     * @param \Closure(): string $currentAddress
     */
    public static function writeGuard(Panel $panel, \Closure $currentAddress, string $confirm): \Closure
    {
        return static function () use ($panel, $currentAddress, $confirm): void {
            $current = PanelAddress::normalize((string) $currentAddress());
            if ($current !== '' && PanelAddress::normalize($confirm) === $current && PanelAddress::normalize($panel->panelAddress()) !== $current) {
                $panel->recordPanelAddress($current);
            }
            PanelAddress::guard($panel->panelAddress(), $current, static function (string $a) use ($panel): void {
                $panel->recordPanelAddress($a);
            }, 'enter ' . ($current !== '' ? $current : 'this address') . ' in the "Confirm panel moved" option of a Clouduxe product in HostBill, and save it.');
        };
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

    /** HostBill's ChangePassword: never sent. Root passwords are only ever emailed by Clouduxe. */
    public function changePassword(int $accountId): never
    {
        self::requireAccount($accountId);
        throw ModuleException::refused(
            'Clouduxe: the new password was not sent to the server. Root passwords are never set or shown in HostBill: use the Clouduxe panel\'s password reset, and Clouduxe emails a new password to your Clouduxe account\'s owner address.',
            ErrorCatalog::CUSTOMER_GENERIC,
            'cx_password_not_sent',
        );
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

    /** The product's fixed Clouduxe cycle. HostBill's public samples hand a module no billing cycle to match. */
    public static function cycle(array $vars): int
    {
        $setting = strtolower(trim(is_scalar($vars['cycle'] ?? null) ? (string) $vars['cycle'] : ''));
        if ($setting === '' || $setting === '0' || $setting === 'match') {
            throw ModuleException::refused('Set the Clouduxe billing cycle in the product\'s module options: 1, 3, 6, 12, 24 or 36 months.', ErrorCatalog::CUSTOMER_GENERIC, 'cycle_unavailable');
        }
        return BillingCycle::resolve($setting, null);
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
