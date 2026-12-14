<?php declare(strict_types=1);

use LoyaltyEngage\Scheduled\CartExpiryTask;
use LoyaltyEngage\Scheduled\CartExpiryTaskHandler;
use LoyaltyEngage\Scheduled\OrderPlaceTask;
use LoyaltyEngage\Scheduled\OrderPlaceTaskHandler;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\DependencyInjection\MessengerPass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;

$loader = require $argv[1];
$loader->addPsr4('LoyaltyEngage\\', __DIR__ . '/../src/');
if (isset($argv[2])) {
    $loader->addPsr4('Shopware\\Core\\', $argv[2]);
}

function checkTask(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

$container = new ContainerBuilder();
$container->register('bus', MessageBus::class)->addTag('messenger.bus');
$services = simplexml_load_file(__DIR__ . '/../src/Resources/config/services.xml');
$services->registerXPathNamespace('di', 'http://symfony.com/schema/dic/services');
$instances = [];
foreach ($services->xpath('//di:service[di:tag[@name="messenger.message_handler"]]') as $service) {
    $class = (string) $service['id'];
    if (!is_subclass_of($class, \Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler::class)) {
        continue;
    }
    $definition = $container->register($class, $class)->setSynthetic(true)->setPublic(true);
    foreach ($service->tag as $tag) {
        $attributes = (array) $tag->attributes();
        $options = $attributes['@attributes'];
        unset($options['name']);
        $definition->addTag((string) $tag['name'], $options);
    }
    $instances[$class] = (new ReflectionClass($class))->newInstanceWithoutConstructor();
}
(new MessengerPass())->process($container);
$container->getDefinition('bus.messenger.handlers_locator')->setPublic(true);
$container->compile();
foreach ($instances as $class => $instance) {
    $container->set($class, $instance);
}
$locator = $container->get('bus.messenger.handlers_locator');
$unrelated = new class extends ScheduledTask {
    public static function getTaskName(): string { return 'other.task'; }
    public static function getDefaultInterval(): int { return 300; }
};
foreach ([[new OrderPlaceTask(), OrderPlaceTaskHandler::class], [new CartExpiryTask(), CartExpiryTaskHandler::class], [$unrelated, null]] as [$task, $expected]) {
    $handlers = iterator_to_array($locator->getHandlers(new Envelope($task)), false);
    checkTask(count($handlers) === ($expected ? 1 : 0), 'Unexpected handlers for ' . $task::getTaskName());
    if ($expected) {
        checkTask($handlers[0]->getName() === $expected . '::__invoke', 'Wrong handler for ' . $task::getTaskName());
    }
}

$criteria = (new ReflectionMethod(OrderPlaceTaskHandler::class, 'recentOrders'))
    ->invoke(null, 5, new DateTimeImmutable('2026-01-03T00:00:00Z'));
checkTask($criteria->getLimit() === 50 && $criteria->getTotalCountMode() === Criteria::TOTAL_COUNT_MODE_NONE, 'Unbounded order query');
foreach ($criteria->getFilters() as $filter) {
    $filters[$filter->getField()] = $filter;
}
checkTask($filters['orderDate']->getParameters() === ['gte' => '2025-12-28', 'lte' => '2026-01-03'], 'Wrong calendar range');
checkTask($filters['customFields.loyalty_order_place']->getValue() === false, 'Completed orders included');
checkTask($filters['customFields.loyalty_order_place_retrieve']->getParameter('lt') === 5, 'Retry limit ignored');
checkTask(array_map(fn ($sort) => $sort->getField(), $criteria->getSorting()) === ['orderDate', 'id'], 'Unstable ordering');
echo "Scheduled task routing and order criteria passed\n";
