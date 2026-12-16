<?php declare(strict_types=1);

// php tests/managed-reward-diagnostics.php /path/to/shopware/vendor/autoload.php [plugin-root]
// In-memory SQLite and mocked HTTP only. No Shopware database or customer records.
use Doctrine\DBAL\DriverManager;
use LoyaltyEngage\Controller\Storefront\LoyaltyShopController;
use LoyaltyEngage\Service\{LoyaltyEngageApiService,LoyaltyProductCatalog,LoyaltyShopConfig,LoyaltyShopEligibility,LoyaltyShopService,ManagedRewardService,RewardAuthorization};
use Psr\Log\AbstractLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

$loader = require $argv[1];
$loader->addPsr4('LoyaltyEngage\\', ($argv[2] ?? dirname(__DIR__)) . '/src/', true);
function check(bool $ok, string $reason): void {
    if (!$ok) { throw new RuntimeException($reason); }
}
$config = new class extends SystemConfigService {
    public function __construct() {}
    public function get(string $key, ?string $salesChannelId = null) {
        return match ($key) {
            'LoyaltyEngage.config.shopEnabled' => true,
            'LoyaltyEngage.config.tenantId' => 'client',
            'LoyaltyEngage.config.bearerToken' => 'private-secret',
            default => null,
        };
    }
};
$logger = new class extends AbstractLogger {
    public array $entries = [];
    public function log($level, string|Stringable $message, array $context = []): void {
        $this->entries[] = [$level, (string) $message, $context];
    }
};
$context = new class extends SalesChannelContext {
    public function __construct() {}
    public function getSalesChannelId(): string { return 'channel'; }
    public function getToken(): string { return 'private-cart-token'; }
    public function getCustomer(): ?CustomerEntity {
        $customer = new CustomerEntity();
        $customer->setId(str_repeat('b', 32));
        $customer->setGuest(false);
        $customer->setEmail('qa@example.test');
        return $customer;
    }
};
$cartService = new class extends CartService {
    public string $mode = 'missing';
    public ?LineItem $submitted = null;
    public function __construct() {}
    public function getCart(string $token, SalesChannelContext $context, bool $caching = true, bool $taxed = false): Cart {
        return new Cart($token);
    }
    public function add(Cart $cart, LineItem|array $items, SalesChannelContext $context): Cart {
        $this->submitted = $items;
        if ($this->mode === 'throw') { throw new RuntimeException('qa@example.test private-secret'); }
        if ($this->mode === 'success') { $cart->add($items); }
        elseif ($this->mode === 'different_id') {
            $items->setId(str_repeat('d', 32));
            $cart->add($items);
        } else {
            $cart->addErrors(new GenericCartError('private-cart-token', 'product-out-of-stock', ['name' => 'qa@example.test'], 20, true, false, true));
        }
        return $cart;
    }
};
$catalog = new class extends LoyaltyProductCatalog {
    public function __construct() {}
    public function find(string $sku, SalesChannelContext $context): ?ProductEntity {
        if (strtolower($sku) !== 'reward-1') { return null; }
        $p = new ProductEntity();
        $p->setId(str_repeat('a', 32));
        $p->setProductNumber('REWARD-1');
        $p->setParentId(null);
        $p->setChildCount(0);
        $p->setStock(4);
        $p->setAvailableStock(3);
        $p->setIsCloseout(true);
        $p->setPurchaseSteps(1);
        $p->setMinPurchase(1);
        $p->setMaxPurchase(4);
        return $p;
    }
    public function findByProductIdForDiagnostics(string $id, SalesChannelContext $context): ?ProductEntity {
        return $id === str_repeat('a', 32) ? $this->find('REWARD-1', $context) : null;
    }
    public function fields(ProductEntity $product, ?string $channel = null): array { return ['le_shop_type' => 'physical']; }
};
$eligibility = new class extends LoyaltyShopEligibility {
    public ?string $error = null;
    public function __construct() {}
    public function cartError(Cart $cart, SalesChannelContext $context, bool $adding = false): ?string { return $this->error; }
    public function productError(ProductEntity $product, SalesChannelContext $context): ?string { return null; }
};
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$pdo = $db->getNativeConnection();
$fn = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
$pdo->$fn('GET_LOCK', static fn () => 1, 2);
$pdo->$fn('RELEASE_LOCK', static fn () => 1, 1);
$db->executeStatement('CREATE TABLE le_reward_request(id TEXT PRIMARY KEY, response TEXT, active INTEGER DEFAULT 0, created_at TEXT)');
$authorization = new RewardAuthorization('private-secret', $db);
$legacy = (new ReflectionClass(LoyaltyShopService::class))->newInstanceWithoutConstructor();
$requests = [];
$reserve = [200, '{"reservedCoins":75,"availableCoins":225}'];
$release = [200, '{"refundedCoins":75,"availableCoins":300}'];
$http = new MockHttpClient(static function ($method, $url, $options) use (&$requests, &$reserve, &$release) {
    $requests[] = [$method, basename($url), json_decode($options['body'], true)];
    [$code, $body] = $method === 'POST' ? $reserve : $release;
    if (!$code) { throw new TransportException('private-secret qa@example.test'); }
    return new MockResponse($body, ['http_code' => $code]);
});
$api = new LoyaltyEngageApiService($config, $http, $logger);
$service = new ManagedRewardService($catalog, $eligibility, $legacy, $api, $cartService, $db, $logger, $authorization);
$controller = new LoyaltyShopController($legacy, new LoyaltyShopConfig($config), $service, $logger);
$call = static function (string $sku = 'REWARD-1', ?string $id = null, int $status = 400) use ($controller, $context, $logger, &$requests) {
    $requests = [];
    $logger->entries = [];
    $id ??= bin2hex(random_bytes(16));
    $body = json_encode(['sku' => $sku, 'requestId' => $id]);
    $response = $controller->addToCart(Request::create('/loyaltyshop/cart/add', 'POST', [], [], [], [], $body), $context);
    $last = end($logger->entries)[2] ?? [];
    check($response->getStatusCode() === $status, 'Unexpected HTTP status');
    if ($status === 400) {
        check(($last['traceId'] ?? '') !== '' && $last['traceId'] === $response->headers->get('X-Loyalty-Trace'), 'No trace for rejected request');
        check(!str_contains($response->getContent(), 'reservedCoins'), 'Diagnostics in storefront body');
    }
    $logs = json_encode($logger->entries, JSON_THROW_ON_ERROR);
    check(!preg_match('/qa@|private-secret|private-cart-token|availableCoins|https:|'.str_repeat('b', 32).'|'.hash('sha256','qa@example.test').'/', $logs), 'Sensitive log');
    if (strlen($id) >= 16) { check(!str_contains($logs, $id), 'Request key leaked'); }
    return $last;
};
check($call('')['reason'] === 'sku_missing' && !$requests, 'Empty SKU');
check($call('REWARD-1', 'invalid')['reason'] === 'invalid_request_id' && !$requests, 'Invalid request');
$wrong = $call(str_repeat('f', 32));
check($wrong['reason'] === 'sku_not_in_channel_catalog' && $wrong['skuLooksLikeUuid'] && !$requests, 'UUID supplied as SKU');
$mistake = $call(str_repeat('a', 32));
check($mistake['reason'] === 'product_uuid_instead_of_sku' && $mistake['productNumber'] === 'REWARD-1' && !$requests, 'Resolve UUID for diagnosis only');
$eligibility->error = 'Bestelbedrag te laag.';
check($call()['reason'] === 'cart_ineligible' && !$requests, 'No reservation on rule rejection');
$eligibility->error = null;
$id = bin2hex(random_bytes(16));
$log = $call('REWARD-1', $id);
check($log['stage'] === 'reward_line_missing' && $log['rollback'] === 'confirmed' && $log['balanceRestored'] === true, 'Expected confirmed rollback');
check($log['reservedCoins'] === 75 && $log['refundedCoins'] === 75 && !$log['reviewRequired'], 'Expected matching amounts');
check($log['afterAdd']['cartErrors'][0]['key'] === 'product-out-of-stock' && $log['beforeAdd']['errorCount'] === 0, 'Missing cart error');
check($log['stock'] === 4 && $log['productNumber'] === 'REWARD-1' && $log['skuMatchesProductNumber'], 'Product metadata');
check($log['referencedId'] === str_repeat('a',32) && $log['lineItemId'] !== $log['referencedId'], 'Referenced ID must be the Shopware UUID');
$body = ['sku'=>'REWARD-1','quantity'=>1];
check($requests === [['POST','add',$body],['DELETE','remove',$body]], 'Both remote operations must use the same SKU');
check((int) $db->fetchOne('SELECT SUM(active) FROM le_reward_request') === 0, 'Local authorization still active');
$again = $call('REWARD-1', $id);
check($again['reason'] === 'previous_request_unresolved' && $again['requestRef'] === $log['requestRef'] && !$requests, 'Replay should not charge or release again');
check(!$call('reward-1')['skuMatchesProductNumber'], 'Case mismatch not captured');
$cartService->mode = 'different_id';
check($call()['afterAdd']['matchingRewardLines'] === 1, 'Re-keyed line invisible');
$cartService->mode = 'throw';
check($call()['stage'] === 'shopware_add', 'Thrown exception stage');
$cartService->mode = 'missing';
foreach ([
    [200, '{"refundedCoins":12,"availableCoins":237}', 'amount_mismatch'],
    [200, '{"refundedCoins":75,"availableCoins":299}', 'balance_mismatch'],
    [200, '{"refundedCoins":75}', 'amount_matched'],
    [200, '{"success":false,"refundedCoins":75,"availableCoins":300}', 'unverified'],
    [204, '', 'unverified'],
    [200, 'not json', 'unverified'],
    [400, '{"error":"INSUFFICIENT_QUANTITY_IN_CART","email":"qa@example.test"}', 'rejected'],
    [500, 'private-secret', 'unknown'],
    [0, '', 'unknown'],
] as [$code,$content,$state]) {
    $release = [$code, $content];
    $event = $call();
    check($event['rollback'] === $state && $event['reviewRequired'] && count($requests) === 2, 'Unexpected compensation status: '.$state);
}
$reserve = [400, '{"error":"INVALID_SKU"}'];
check($call()['reservation'] === 'rejected' && count($requests) === 1, 'No rollback after refused reservation');
$reserve = [0, ''];
check($call()['reservation'] === 'unknown' && count($requests) === 1, 'Do not blindly refund an unknown reservation');
$reserve = [200, '{"reservedCoins":75,"availableCoins":225}'];
$db->executeStatement("CREATE TRIGGER reject_revoke BEFORE UPDATE OF active ON le_reward_request WHEN NEW.active = 0 BEGIN SELECT RAISE(FAIL, 'private-secret'); END");
$failedRevoke = $call();
check($failedRevoke['localRevoke'] === 'failed' && $failedRevoke['reviewRequired'] && count($requests) === 1, 'No false refund on failed local revocation');
$db->executeStatement('DROP TRIGGER reject_revoke');
$cartService->mode = 'success';
$call('REWARD-1', null, 200);
check(count($requests) === 1 && $cartService->submitted->getReferencedId() === str_repeat('a',32), 'Success must not trigger rollback');
echo "Managed reward diagnostics passed\n";
