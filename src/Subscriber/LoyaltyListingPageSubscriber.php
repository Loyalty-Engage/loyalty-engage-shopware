<?php declare(strict_types=1);

namespace LoyaltyEngage\Subscriber;

use LoyaltyEngage\Service\LoyaltyProductCatalog;
use LoyaltyEngage\Service\LoyaltyShopConfig;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Navigation\NavigationPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class LoyaltyListingPageSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly LoyaltyShopConfig $config, private readonly LoyaltyProductCatalog $catalog) {}

    public static function getSubscribedEvents(): array
    {
        return [NavigationPageLoadedEvent::class => 'onPage'];
    }

    public function onPage(NavigationPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $channel = $context->getSalesChannelId();
        $page = $event->getPage();
        if (!$this->config->enabled($channel) || !$page->getNavigationId()
            || $page->getNavigationId() !== $this->config->get('shopListingCategoryId', $channel)) {
            return;
        }
        $slot = $page->getCmsPage()?->getFirstElementOfType('product-listing');
        if (!$slot) { return; }
        $query = $event->getRequest()->query;
        $slot->addExtension('leCategoryShop', new ArrayStruct([
            'listing' => $this->catalog->listing($context, max(1, $query->getInt('lePage', 1)), $query->get('leSort', 'name')),
            'pointsName' => $this->config->get('shopPointsName', $channel, 'Punten'),
        ]));
    }
}
