<?php declare(strict_types=1);

$loader = require $argv[1];
$loader->addPsr4('LoyaltyEngage\\', dirname(__DIR__) . '/src/');
use LoyaltyEngage\Service\LoyaltyShopConfig;
use LoyaltyEngage\Service\LoyaltyProductCatalog;
use LoyaltyEngage\Subscriber\LoyaltyListingPageSubscriber;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Storefront\Page\Navigation\NavigationPage;
use Shopware\Storefront\Page\Navigation\NavigationPageLoadedEvent;
use Symfony\Component\HttpFoundation\Request;

$schema = simplexml_load_file(dirname(__DIR__) . '/src/Resources/config/config.xml');
$field = $schema->xpath('//component[name="shopListingCategoryId"]');
if (count($field) !== 1 || (string) $field[0]['name'] !== 'sw-entity-single-select' || (string) $field[0]->entity !== 'category') {
    throw new RuntimeException('Category setting must render without a plugin administration bundle');
}

$config = new class extends LoyaltyShopConfig {
    public function __construct() {}
    public function enabled(string $salesChannelId): bool { return $salesChannelId === 'harper'; }
    public function get(string $name, string $salesChannelId, $default = null) { return $name === 'shopListingCategoryId' ? 'petpunten' : 'Punten'; }
};
$catalog = new class extends LoyaltyProductCatalog {
    public function __construct() {}
    public function listing(SalesChannelContext $context, int $page = 1, string $sort = 'name', ?string $categoryId = null): array {
        return ['page' => $page, 'sort' => $sort];
    }
};
$subscriber = new LoyaltyListingPageSubscriber($config, $catalog);
foreach ([['harper', 'petpunten', true], ['harper', 'anders', false], ['stone', 'petpunten', false]] as [$channel, $category, $expected]) {
    $context = new class($channel) extends SalesChannelContext {
        public function __construct(private string $channel) {}
        public function getSalesChannelId(): string { return $this->channel; }
    };
    $cms = new class extends CmsPageEntity {
        public CmsSlotEntity $slot;
        public function getFirstElementOfType(string $type): ?CmsSlotEntity { return $type === 'product-listing' ? $this->slot : null; }
    };
    $cms->slot = new CmsSlotEntity();
    $page = new NavigationPage();
    $page->setNavigationId($category);
    $page->setCmsPage($cms);
    $subscriber->onPage(new NavigationPageLoadedEvent($page, $context, Request::create('/petpunten?leSort=points&lePage=2')));
    $shop = $cms->slot->getExtension('leCategoryShop');
    if (($shop !== null) !== $expected || ($shop && $shop->get('listing') !== ['page' => 2, 'sort' => 'points'])) {
        throw new RuntimeException('Unexpected category selection: ' . $channel . '/' . $category);
    }
}
echo "Category listing selection and scope passed.\n";
