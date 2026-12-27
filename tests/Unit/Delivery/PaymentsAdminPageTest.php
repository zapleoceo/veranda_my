<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Controllers\Admin\PaymentsAdminController;
use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Infrastructure\SepayAccounts;
use App\Delivery\Infrastructure\SepayAccountsUnavailable;
use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\OnlineOrder\Domain\PaymentAccount;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;

/** /admin/payments: SePay is really asked, the test QR is signed, failures say which one. */
final class PaymentsAdminPageTest extends TestCase
{
    private array $env = [];

    protected function setUp(): void { $this->env = $_ENV; }
    protected function tearDown(): void { $_ENV = $this->env; }

    public function test_the_real_container_wires_every_dependency(): void
    {
        $_ENV['TELEGRAM_BOT_TOKEN'] = 'test-token';
        $db = $this->createStub(Database::class);
        // The real one creates its table on construction.
        $orders = $this->createStub(GuestOrderRepositoryInterface::class);
        $c = (new ContainerBuilder())
            ->addDefinitions(require dirname(__DIR__, 3) . '/src/Bootstrap/container.php')
            ->addDefinitions([Database::class => fn() => $db, GuestOrderRepositoryInterface::class => fn() => $orders])
            ->build();

        $page = $c->get(PaymentsAdminController::class);

        // PHP-DI skips optional parameters: one of them here breaks the page silently.
        foreach ((new \ReflectionMethod($page, '__construct'))->getParameters() as $p) {
            $this->assertFalse($p->isOptional(), '$' . $p->getName() . ' would never be injected');
        }
        $qr = (new \ReflectionProperty($page, 'qrUrls'))->getValue($page);
        $this->assertStringContainsString('&s=', $qr->qrPath(10000, 'VR0'), 'unsigned QR is a 404');
    }

    public function test_accounts_and_their_vas_are_listed(): void
    {
        $_ENV['SEPAY_API_TOKEN'] = 't';
        $list = $this->sepay(
            ['bankaccounts' => [
                ['id' => '1', 'account_number' => '111', 'bank_short_name' => 'BIDV', 'bank_bin' => '970418', 'account_holder_name' => 'Test Holder', 'active' => '1'],
                ['id' => '2', 'account_number' => '222', 'active' => '0'],
            ]],
            ['transactions' => [['account_number' => '111', 'sub_account' => 'VATEST1']]],
        )->list();

        $this->assertCount(1, $list);
        $this->assertSame(['1', '111', 'TEST HOLDER', ['VATEST1']], [$list[0]['id'], $list[0]['number'], $list[0]['holder'], $list[0]['vas']]);
    }

    public function test_missing_token_and_silent_sepay_are_told_apart(): void
    {
        $_ENV['SEPAY_API_TOKEN'] = '';
        $noToken = $this->problem($this->sepay(null, null));
        $_ENV['SEPAY_API_TOKEN'] = 't';
        $silent = $this->problem($this->sepay(null, null));
        $refused = $this->problem($this->sepay(['status' => 401, 'error' => 'Unauthorized'], null));

        $this->assertStringContainsString('SEPAY_API_TOKEN', $noToken);
        $this->assertStringContainsString('SePay не ответил', $silent);
        $this->assertStringNotContainsString('SEPAY_API_TOKEN', $silent);
        $this->assertSame($silent, $refused);
    }

    public function test_page_shows_the_reason_and_the_given_qr(): void
    {
        $html = $this->render([], 'Причина <1>');
        $this->assertStringContainsString('Причина &lt;1&gt;', $html);
        $this->assertStringContainsString('src="/order/qr.png?am=10000&amp;tn=VR0&amp;s=abc"', $html);
    }

    public function test_a_va_without_recent_transfers_is_kept_and_no_account_is_preselected(): void
    {
        $account = ['id' => '1', 'bank' => 'BIDV', 'bin' => '970418', 'number' => '111', 'holder' => 'TEST', 'label' => '', 'vas' => []];
        $html = $this->render([$account], '');
        $this->assertStringContainsString('<option value="" selected>', $html);
        $this->assertStringContainsString('name="va" list="vaList" value="VATEST1"', $html);

        $html = $this->render([['vas' => ['VATEST1']] + $account], '');
        $this->assertStringNotContainsString('<option value="" selected>', $html);
        $this->assertStringContainsString('name="va" list="vaList" value="VATEST1"', $html);
    }

    private function render(array $sepayAccounts, string $sepayProblem): string
    {
        $account = new PaymentAccount('970418', 'VATEST1', 'TEST');
        $origin = 'db';
        $change = null;
        $form = ['bin' => '970418', 'acc' => 'VATEST1', 'name' => 'TEST'];
        $csrf = 'x';
        $qrPreview = '/order/qr.png?am=10000&tn=VR0&s=abc';
        $staff = ['enabled' => false, 'chat' => '', 'thread' => null, 'title' => '', 'input' => ''];
        $delivery = null;
        $deliveryCash = false;
        ob_start();
        require dirname(__DIR__, 3) . '/src/Views/admin/payments.php';
        return (string)ob_get_clean();
    }

    private function problem(SepayAccounts $sepay): string
    {
        try { $sepay->list(); } catch (SepayAccountsUnavailable $e) { return $e->getMessage(); }
        $this->fail('SepayAccountsUnavailable expected');
    }

    private function sepay(?array $accounts, ?array $transactions): SepayAccounts
    {
        return new SepayAccounts(new class($accounts, $transactions) extends HttpClient {
            public function __construct(private readonly ?array $accounts, private readonly ?array $transactions) { parent::__construct(); }
            public function getJsonWithHeaders(string $url, array $params, array $headers): array|null
            {
                return str_contains($url, 'bankaccounts') ? $this->accounts : $this->transactions;
            }
        });
    }
}
