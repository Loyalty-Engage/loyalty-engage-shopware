<?php declare(strict_types=1);

namespace LoyaltyEngage\Scheduled;

use LoyaltyEngage\Service\LoyaltyEngageApiService;
use LoyaltyEngage\Service\DeliveryOutbox;
use LoyaltyEngage\Message\FreeProductPurchaseMessage;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Psr\Log\LoggerInterface;

class OrderPlaceTaskHandler extends ScheduledTaskHandler
{
    private const BATCH_SIZE = 50;

    /**
     * @var EntityRepository
     */
    private $orderRepository;

    /**
     * @var LoyaltyEngageApiService
     */
    private $loyaltyEngageApiService;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param EntityRepository $scheduledTaskRepository
     * @param EntityRepository $orderRepository
     * @param LoyaltyEngageApiService $loyaltyEngageApiService
     * @param LoggerInterface $logger
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        EntityRepository $orderRepository,
        LoyaltyEngageApiService $loyaltyEngageApiService,
        LoggerInterface $logger,
        private readonly DeliveryOutbox $outbox
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
        $this->orderRepository = $orderRepository;
        $this->loyaltyEngageApiService = $loyaltyEngageApiService;
        $this->logger = $logger;
    }

    /**
     * {@inheritdoc}
     */
    public static function getHandledMessages(): iterable
    {
        return [OrderPlaceTask::class];
    }

    private static function recentOrders(int $attemptLimit, \DateTimeImmutable $today): Criteria
    {
        // Shopware indexes order_date, unlike the legacy JSON retry flags.
        $criteria = new Criteria();
        $criteria->addFilter(new RangeFilter('orderDate', [
            RangeFilter::GTE => $today->modify('-6 days')->format('Y-m-d'),
            RangeFilter::LTE => $today->format('Y-m-d'),
        ]));
        $criteria->setLimit(self::BATCH_SIZE);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_NONE);
        $criteria->addSorting(new FieldSorting('orderDate'), new FieldSorting('id'));
        $criteria->addFilter(new EqualsFilter('customFields.loyalty_order_place', false));
        $criteria->addFilter(new RangeFilter('customFields.loyalty_order_place_retrieve', [
            RangeFilter::LT => $attemptLimit,
        ]));
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('orderCustomer');

        return $criteria;
    }

    public function run(): void
    {
        // Outbox deliveries have their own schedule and are not limited by order age.
        $this->outbox->retryDue();
        $attemptLimit = $this->loyaltyEngageApiService->getLoyaltyOrderRetrieveLimit();
        if ($attemptLimit < 1) {
            return;
        }
        $context = Context::createDefaultContext();
        $criteria = self::recentOrders($attemptLimit, new \DateTimeImmutable('today', new \DateTimeZone('UTC')));
        $orders = $this->orderRepository->search($criteria, $context);

        foreach ($orders->getEntities() as $order) {
            /** @var OrderEntity $order */
            $orderCustomer = $order->getOrderCustomer();
            if (!$orderCustomer || !$orderCustomer->getEmail()) {
                $this->logger->warning('LoyaltyEngage: Skipping order without customer/email in OrderPlaceTaskHandler', [
                    'orderId' => $order->getId()
                ]);
                $this->recordAttempt($order, false, $context);
                continue;
            }

            $email = $orderCustomer->getEmail();
            $orderNumber = $order->getOrderNumber();

            // Prepare order data
            $products = [];
            foreach ($order->getLineItems() as $lineItem) {
                // Skip non-product line items
                if ($lineItem->getType() !== 'product') {
                    continue;
                }

                $payload = $lineItem->getPayload() ?? [];
                if (($payload['loyaltyFreeProduct'] ?? false) !== true || empty($payload['productNumber'])) {
                    continue;
                }

                $products[] = [
                    'sku' => $payload['productNumber'],
                    'quantity' => (int) $lineItem->getQuantity()
                ];
            }

            // Place order
            if ($products === []) {
                $this->recordAttempt($order, false, $context);
                continue;
            }
            $response = $this->outbox->dispatch(new FreeProductPurchaseMessage($email, $orderNumber, $products, $order->getSalesChannelId()));
            $this->recordAttempt($order, (bool) $response, $context);
        }
    }

    private function recordAttempt(OrderEntity $order, bool $success, Context $context): void
    {
        // Invalid orders must not permanently occupy the first batch.
        $fields = $order->getCustomFields() ?? [];
        if ($success) {
            $fields['loyalty_order_place'] = true;
        } else {
            $fields['loyalty_order_place_retrieve'] = (int) ($fields['loyalty_order_place_retrieve'] ?? 0) + 1;
        }
        $this->orderRepository->update([['id' => $order->getId(), 'customFields' => $fields]], $context);
    }
}
