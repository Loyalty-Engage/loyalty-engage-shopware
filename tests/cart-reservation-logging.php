<?php declare(strict_types=1);

use LoyaltyEngage\Service\LoyaltyEngageApiService;
use Psr\Log\AbstractLogger;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

$loader = require $argv[1];
$loader->addPsr4('LoyaltyEngage\\', ($argv[2] ?? dirname(__DIR__)) . '/src/');

function verify(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$config = new class extends SystemConfigService {
    public bool $debug = false;
    public function __construct() {}
    public function get(string $key, ?string $salesChannelId = null) {
        return match ($key) {
            'LoyaltyEngage.config.loggerEnable' => $this->debug,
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

foreach ([
    [400, '{"error":"MAX_PRODUCTS_IN_CART","message":"Cart limit exceeded.","email":"qa@example.test"}', ['error' => 'MAX_PRODUCTS_IN_CART', 'message' => 'Cart limit exceeded.']],
    [401, '{"error":{"code":"INVALID_CREDENTIALS","message":"Basic private-secret"}}', ['code' => 'INVALID_CREDENTIALS']],
    [404, '{"errors":[{"code":"PRODUCT_NOT_FOUND","detail":"qa@example.test"}]}', ['code' => 'PRODUCT_NOT_FOUND']],
    [429, '{"code":429,"message":"Too many requests"}', ['code' => '429', 'message' => 'Too many requests']],
    [502, '<html>private-secret</html>', ['format' => 'html']],
    [503, '', ['format' => 'empty']],
    [400, '{"message":"qa@example.test","error":"private-secret"}', ['format' => 'json_without_safe_error_fields']],
    [400, 'not json', ['format' => 'non_json']],
    [400, str_repeat('x', 65537), ['format' => 'oversized']],
    [0, '', null],
    [200, '{"availableCoins":900,"email":"qa@example.test"}', null],
] as [$status, $body, $expected]) {
    foreach ([false, true] as $debug) {
        $config->debug = $debug;
        $logger->entries = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use ($status, $body) {
            verify($method === 'POST' && str_ends_with($url, '/cart/add'), 'Unexpected endpoint');
            verify(json_decode($options['body'], true) === ['sku' => '24-MB03', 'quantity' => 1], 'Payload changed');
            if (!$status) { throw new TransportException('Timeout: qa@example.test private-secret'); }
            return new MockResponse($body, ['http_code' => $status]);
        });
        $api = new LoyaltyEngageApiService($config, $http, $logger);
        verify($api->addToCart('qa@example.test', '24-MB03', 'channel') === $status, 'Unexpected status');
        $logs = json_encode($logger->entries, JSON_THROW_ON_ERROR);
        verify(!preg_match('/qa@|qa%40|private-secret|availableCoins|https:|<html>|' . hash('sha256', 'qa@example.test') . '/', $logs), 'Sensitive log');
        verify(count($logger->entries) === ($debug ? 2 : (int) ($status !== 200)), 'Unexpected log count');
        if ($status === 200) { continue; }
        [$level, $message, $context] = end($logger->entries);
        verify($level === 'error' && $message === 'LoyaltyEngage: Add to Cart Error', 'Error missing');
        verify($context['sku'] === '24-MB03' && $context['salesChannelId'] === 'channel', 'Missing context');
        verify($context['response_code'] === ($status ?: null), 'Missing upstream status');
        verify($status ? $context['response_body'] === $expected : $context['exceptionType'] === TransportException::class, 'Wrong details for ' . $status);
    }
}
// An already rejected request must not call the API a second time.
$db = new class extends Doctrine\DBAL\Connection {
    public function __construct() {}
    public function fetchOne(string $query, array $params = [], array $types = []): mixed {
        if (str_contains($query, 'GET_LOCK')) { return 1; }
        return '{"success":false,"message":"previous rejection"}';
    }
    public function executeQuery(string $sql, array $params = [], $types = [], $qcp = null): Doctrine\DBAL\Result {
        verify(str_contains($sql, 'RELEASE_LOCK'), 'Unexpected write on replay');
        return (new ReflectionClass(Doctrine\DBAL\Result::class))->newInstanceWithoutConstructor();
    }
};
$channel = new class extends Shopware\Core\System\SalesChannel\SalesChannelContext {
    public function __construct() {}
    public function getSalesChannelId(): string { return 'channel'; }
    public function getCustomer(): ?Shopware\Core\Checkout\Customer\CustomerEntity {
        $customer = new Shopware\Core\Checkout\Customer\CustomerEntity();
        $customer->setId(str_repeat('b', 32));
        $customer->setGuest(false);
        return $customer;
    }
};
$stub = static fn (string $class) => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$service = new LoyaltyEngage\Service\ManagedRewardService(
    $stub(LoyaltyEngage\Service\LoyaltyProductCatalog::class),
    $stub(LoyaltyEngage\Service\LoyaltyShopEligibility::class),
    $stub(LoyaltyEngage\Service\LoyaltyShopService::class),
    $stub(LoyaltyEngageApiService::class),
    $stub(Shopware\Core\Checkout\Cart\SalesChannel\CartService::class),
    $db, $logger, $stub(LoyaltyEngage\Service\RewardAuthorization::class)
);
$logger->entries = [];
$result = $service->redeem('24-MB03', 'physical', str_repeat('a', 32), $channel);
verify($result === ['success' => false, 'message' => 'previous rejection'], 'Stored result changed');
verify(count($logger->entries) === 1 && str_contains($logger->entries[0][1], 'cached rejection'), 'Replay not identified');
echo "Cart reservation diagnostics passed with debug off and on, including cached rejection\n";
