<?php

declare(strict_types=1);

namespace Clouduxe\BillingModules\Hostbill\Tests;

use Clouduxe\BillingModules\Core\ErrorCatalog;
use Clouduxe\BillingModules\Hostbill\HostbillStorage;
use Clouduxe\BillingModules\Hostbill\Provisioner;
use PHPUnit\Framework\TestCase;

/**
 * The entry class (class.clouduxe.php) over a stub HostingModule and an in-memory database. Only calls that end before
 * anything is sent run here: every one of them must be refused by the module's own checks, with no API call.
 */
final class EntryClassTest extends TestCase
{
    private const ACCOUNT = 9031;
    private const DOMAIN = 'node1.acme.example';

    private SqlitePdo $pdo;
    private string $errorLog = '';

    public static function setUpBeforeClass(): void
    {
        // If a check here ever regressed and a call reached the SDK, its curl request goes to a closed local port,
        // never to the API.
        putenv('https_proxy=http://127.0.0.1:9');
        putenv('HTTPS_PROXY=http://127.0.0.1:9');
        putenv('no_proxy=');
        putenv('NO_PROXY=');
        require_once __DIR__ . '/stubs/HostingModule.php';
        require_once dirname(__DIR__) . '/includes/modules/Hosting/clouduxe/class.clouduxe.php';
    }

    protected function setUp(): void
    {
        $this->pdo = new SqlitePdo();
        // HostbillRuntime logs failures with error_log(): keep them out of the test output.
        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLog);
    }

    private function tables(): void
    {
        HostbillStorage::connect($this->pdo, true)->installId();
        $this->pdo->creates = [];
    }

    /** @param array<string, mixed> $details the account's fields: domain (option3) and the reference (option4) */
    private function module(string $accountDomain = self::DOMAIN, array $details = []): \clouduxe
    {
        $m = new \clouduxe();
        $m->db = $this->pdo;
        $m->account_details = ['id' => (string) self::ACCOUNT, 'domain' => $accountDomain];
        $m->connect(['password' => 'cxk_test_abc123']);
        $domain = $details['domain'] ?? self::DOMAIN;
        \Closure::bind(function () use ($details, $domain): void {
            $this->details['option3']['value'] = $domain;
            $this->details['option4']['value'] = $details['reference'] ?? false;
            $this->options['option1']['value'] = 'vps-nvme-4-mumbai';
        }, $m, \clouduxe::class)();
        return $m;
    }

    private static function field(\clouduxe $m, string $array, string $option): mixed
    {
        return \Closure::bind(fn () => $this->{$array}[$option], $m, \clouduxe::class)();
    }

    public function testWithoutTablesALifecycleCallMakesNoneAndIsRefused(): void
    {
        foreach (['Create', 'Suspend', 'Terminate'] as $call) {
            $m = $this->module();
            $this->assertFalse($m->{$call}());
            $this->assertStringContainsString('Run Test Connection', $m->errors[0]);
        }
        $this->assertSame([], $this->pdo->creates, 'a lifecycle call never runs CREATE TABLE');
    }

    public function testTestConnectionMakesNoTablesInsideAnOpenTransaction(): void
    {
        $this->pdo->beginTransaction();
        $m = $this->module();
        $this->assertFalse($m->testConnection());
        $this->assertSame([], $this->pdo->creates, 'CREATE TABLE would commit HostBill\'s transaction');
        $this->assertTrue($this->pdo->inTransaction());
    }

    public function testCallsForAnAccountWhoseDomainsDisagreeAreRefused(): void
    {
        $this->tables();
        foreach (['Suspend', 'Unsuspend', 'Terminate', 'ChangePackage', 'Create'] as $call) {
            $m = $this->module('other.acme.example');
            $this->assertFalse($m->{$call}(), $call);
            $this->assertStringContainsString('nothing was sent', $m->errors[0]);
            $this->assertFalse(self::field($m, 'details', 'option4')['value'], 'no reference is written');
        }
    }

    public function testLaterCallsWithoutTheReferenceOrWithAnotherAreRefused(): void
    {
        $this->tables();
        foreach (['Suspend', 'Unsuspend', 'Terminate', 'ChangePackage'] as $call) {
            $m = $this->module(self::DOMAIN, ['reference' => false]);
            $this->assertFalse($m->{$call}(), $call);
            $this->assertStringContainsString('no Clouduxe reference yet', $m->errors[0]);

            $m = $this->module(self::DOMAIN, ['reference' => 'hostbill:000000000000:9031']);
            $this->assertFalse($m->{$call}(), $call);
            $this->assertStringContainsString('never acts on another account', $m->errors[0]);
        }
        // Create with another account's reference is refused, and the field is left as it was.
        $m = $this->module(self::DOMAIN, ['reference' => 'hostbill:000000000000:9031']);
        $this->assertFalse($m->Create());
        $this->assertSame('hostbill:000000000000:9031', self::field($m, 'details', 'option4')['value']);
    }

    public function testAPasswordChangeShowsOnlyTheNeutralMessageOnEveryPath(): void
    {
        $this->tables();
        $installId = HostbillStorage::connect($this->pdo)->installId();
        foreach ([
            $this->module(self::DOMAIN, ['reference' => 'hostbill:' . $installId . ':' . self::ACCOUNT]),
            $this->module('other.acme.example'),
            $this->module(self::DOMAIN, ['reference' => false]),
        ] as $m) {
            $this->assertFalse($m->ChangePassword('n3w-Passw0rd'));
            $this->assertSame([Provisioner::PASSWORD_NOT_APPLIED], $m->errors);
            $this->assertStringNotContainsStringIgnoringCase('clouduxe', $m->errors[0]);
        }
        // Without tables (or with any other fault) it is the same text.
        $this->pdo = new SqlitePdo();
        $m = $this->module();
        $this->assertFalse($m->ChangePassword('x'));
        $this->assertSame([Provisioner::PASSWORD_NOT_APPLIED], $m->errors);
    }

    public function testTheWidgetShowsNothingForAnAccountItCannotConfirm(): void
    {
        $this->tables();
        foreach ([$this->module('other.acme.example', ['reference' => false]), $this->module(self::DOMAIN, ['reference' => 'hostbill:000000000000:9031'])] as $m) {
            $view = $m->cxCustomerView();
            $this->assertFalse($view['ready']);
            $this->assertSame(ErrorCatalog::CUSTOMER_GENERIC, $view['message']);
        }
    }

    public function testTheCycleOptionOffersWordsNotNumbers(): void
    {
        $m = new \clouduxe();
        $cycle = self::field($m, 'options', 'option3');
        $this->assertSame(Provisioner::CYCLE_LABELS, $cycle['default']);
        $this->assertSame('1 month', $cycle['value']);
        $this->assertSame(1, Provisioner::cycle(['cycle' => $cycle['value']]));
        $this->assertSame('hidden', self::field($m, 'details', 'option4')['type']);
    }
}
