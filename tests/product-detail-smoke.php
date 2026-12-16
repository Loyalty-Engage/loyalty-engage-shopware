<?php declare(strict_types=1);

use LoyaltyEngage\Controller\Storefront\LoyaltyCatalogController;
use LoyaltyEngage\Service\LoyaltyFeedUnavailable;
use LoyaltyEngage\Service\LoyaltyProductCatalog;
use LoyaltyEngage\Service\LoyaltyProductFeed;
use LoyaltyEngage\Service\LoyaltyShopConfig;
use LoyaltyEngage\Subscriber\LoyaltyListingPageSubscriber;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\GenericPageLoader;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\HttpFoundation\Request;

$loader = require $argv[1];
$loader->addPsr4('LoyaltyEngage\\', __DIR__ . '/../src/');
if (!empty($argv[2])) {
    $loader->addPsr4('Shopware\\Core\\', $argv[2] . '/Core');
    $loader->addPsr4('Shopware\\Storefront\\', $argv[2] . '/Storefront');
}
function detailCheck(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
$config = new class extends LoyaltyShopConfig {
    public array $settings = ['shopEnabled' => true];
    public function __construct() {}
    public function get(string $name, string $salesChannelId, $default = null) { return $this->settings[$name] ?? $default; }
};
$context = new class extends SalesChannelContext {
    public function __construct() {}
    public function getSalesChannelId(): string { return 'nl'; }
    public function getCustomer(): ?CustomerEntity { return null; }
};
$repo = (new ReflectionClass(EntityRepository::class))->newInstanceWithoutConstructor();
$catalog = new class($repo, $repo, $config, new Psr\Log\NullLogger()) extends LoyaltyProductCatalog {
    public int $calls = 0;
    public bool $failed = false;
    public function feedProducts(string $channel): array {
        ++$this->calls;
        if ($this->failed) { throw new LoyaltyFeedUnavailable(); }
        return ['MB-03' => ['type' => 'discount_code', 'coin_price' => 80, 'private' => 'no']];
    }
};
$subscriber = new LoyaltyListingPageSubscriber($config, $catalog);
$product = new SalesChannelProductEntity();
$product->setId(str_repeat('a', 32));
$product->setName('Test');
$product->setProductNumber('MB-03');
$product->setAvailable(true);
$product->setChildCount(0);
$product->setCalculatedMaxPurchase(10);
$load = function () use ($product, $context, $subscriber): ProductPage {
    $page = new ProductPage();
    $page->setProduct($product);
    $subscriber->onProductPage(new ProductPageLoadedEvent($page, $context, Request::create('/test')));
    return $page;
};
detailCheck(!$load()->hasExtension('leDetailReward'), 'Non-reward visible');
$product->setCustomFields(['le_shop_enabled' => true, 'le_shop_coin_price' => 50]);
$physical = $load();
detailCheck($physical->getExtension('leDetailReward')->get('price') === 50, 'Wrong price');
$config->settings['shopProductSource'] = 'shopware_selection';
detailCheck(!$load()->hasExtension('leDetailReward'), 'Empty selection ignored');
$config->settings['shopSelectedProductIds'] = [$product->getId()];
$product->setCustomFields(['le_shop_type' => 'discount_code', 'le_shop_coin_price' => 100]);
$voucher = $load();
detailCheck($voucher->getExtension('leDetailReward')->get('type') === 'discount_code', 'Selection ignored');
$config->settings['shopProductSource'] = 'loyalty_feed';
$feed = $load();
detailCheck($feed->getExtension('leDetailReward')->get('fromFeed') && !$catalog->calls, 'Blocking feed read');
$product->setAvailable(false);
detailCheck(!$load()->hasExtension('leDetailReward'), 'Unavailable product visible');
$product->setAvailable(true);
$controller = new LoyaltyCatalogController($catalog, $config,
    (new ReflectionClass(GenericPageLoader::class))->newInstanceWithoutConstructor(),
    (new ReflectionClass(LoyaltyProductFeed::class))->newInstanceWithoutConstructor());
$state = function (string $query) use ($controller, $context): array {
    $response = $controller->state($context, Request::create('/loyaltyshop/state' . $query));
    detailCheck($response->headers->hasCacheControlDirective('no-store'), 'Cacheable response');
    return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
};
detailCheck(!isset($state('')['reward']) && !$catalog->calls, 'Listing triggers extra lookup');
detailCheck($state('?sku=MB-03')['reward'] === ['type' => 'discount_code', 'price' => 80], 'Wrong feed reward');
detailCheck(!isset($state('?sku=UNKNOWN')['reward']), 'Unknown SKU');
$catalog->failed = true;
detailCheck(!isset($state('?sku=MB-03')['reward']), 'Feed failure');
$config->settings['shopEnabled'] = false;
detailCheck(!$load()->hasExtension('leDetailReward') && !$state('?sku=MB-03')['enabled'] && $catalog->calls === 3, 'Disabled channel');

// Render the installed Shopware form, replacing only Shopware-specific Twig syntax.
function detailPath($route, $args = []) { return '/' . $route . ($args ? '?' . http_build_query($args) : ''); }
function detailEnabled() { return true; }
function detailBreadcrumb() { return []; }
function detailText($value) { return $value; }
$views = dirname((new ReflectionClass(ProductPage::class))->getFileName(), 3) . '/Resources/views/storefront/';
foreach (['page/product-detail', 'component/buy-widget'] as $directory) {
    $path = $directory . '/buy-widget-form.html.twig';
    if (!is_file($views . $path)) { continue; }
    $plugin = __DIR__ . '/../src/Resources/views/storefront/';
    $templates = [
        '@Storefront/storefront/' . $path => preg_replace('/{% sw_icon .*?%}/', '', file_get_contents($views . $path)),
        'form' => file_get_contents($plugin . $path),
        '@LoyaltyEngage/storefront/component/loyalty-shop/detail-action.html.twig' => file_get_contents($plugin . 'component/loyalty-shop/detail-action.html.twig'),
    ];
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(str_replace(['sw_extends', 'sw_include'], ['extends', 'include'], $templates)));
    if (version_compare(Twig\Environment::VERSION, '3.20', '<')) {
        $twig->addExtension(new Shopware\Core\Framework\Adapter\Twig\Extension\PhpSyntaxExtension());
    }
    $twig->addFunction(new Twig\TwigFunction('path', 'detailPath'));
    $twig->addFunction(new Twig\TwigFunction('config', 'detailEnabled'));
    $twig->addFunction(new Twig\TwigFunction('sw_breadcrumb_full', 'detailBreadcrumb'));
    foreach (['trans', 'sw_sanitize'] as $filter) {
        $twig->addFilter(new Twig\TwigFilter($filter, 'detailText'));
    }
    $data = ['available' => true, 'childCount' => 0, 'calculatedMaxPurchase' => 10, 'id' => $product->getId(), 'productNumber' => 'MB-03'];
    $render = fn ($page, $item) => $twig->render('form', ['page' => ['extensions' => $page->getExtensions(), 'product' => $data], 'product' => $item]);
    foreach ([$physical, $voucher, $feed] as $page) {
        $html = $render($page, $data);
        detailCheck(substr_count($html, 'btn-buy"') === 1 && substr_count($html, 'data-loyalty-redeem') === 1, 'Expected one regular and one reward action: ' . $path);
        detailCheck(str_contains($html, 'data-sku="MB-03"') && !str_contains($html, 'data-discount="0.1"'), 'Unsafe action');
    }
    detailCheck(!str_contains($render(new ProductPage(), $data), 'data-loyalty-redeem'), 'Reward visible without membership');
    if ($directory === 'component/buy-widget') {
        detailCheck(!str_contains($render($physical, ['id' => 'other'] + $data), 'data-loyalty-redeem'), 'Other buy widget affected');
    }
    detailCheck(str_contains($html, 'hidden data-feed-reward') && str_contains($html, '?sku=MB-03'), 'Missing feed lookup');
}
detailCheck(isset($html), 'No Shopware form found');
echo isset($argv[3]) ? $html : "Product page, channel, feed state and buy widget passed\n";
