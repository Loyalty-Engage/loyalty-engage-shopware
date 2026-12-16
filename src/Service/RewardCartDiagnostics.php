<?php declare(strict_types=1);

namespace LoyaltyEngage\Service;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Content\Product\ProductEntity;

/** One redemption attempt. Never store this object on a shared service. */
final class RewardCartDiagnostics
{
    public readonly string $traceId;
    public array $context;
    private ?int $reserved = null;
    private ?int $availableAfterAdd = null;

    public function __construct(string $sku, string $salesChannelId)
    {
        $this->traceId = bin2hex(random_bytes(8));
        $this->context = [
            'traceId' => $this->traceId,
            'salesChannelId' => $salesChannelId,
            'sku' => self::sku($sku),
            'skuLooksLikeUuid' => (bool) preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/iD', $sku),
            'reservation' => 'not_attempted',
            'rollback' => 'not_attempted',
        ];
    }

    private static function sku(string $value): string
    {
        return preg_match('/^[a-zA-Z0-9_-]{1,255}$/D', $value) ? $value : '[invalid]';
    }

    public function product(ProductEntity $product): void
    {
        try {
            $number = $product->getProductNumber();
            $this->context += [
                'productNumber' => self::sku($number),
                'skuMatchesProductNumber' => $number === $this->context['sku'],
                'productId' => $product->getId(),
                'parentId' => $product->getParentId(),
                'stock' => $product->getStock(),
                'availableStock' => $product->getAvailableStock(),
                'closeout' => $product->getIsCloseout(),
                'minPurchase' => $product->getMinPurchase(),
                'maxPurchase' => $product->getMaxPurchase(),
                'purchaseSteps' => $product->getPurchaseSteps(),
                'childCount' => $product->getChildCount(),
            ];
        } catch (\Throwable) {
            $this->context['productDetailsIncomplete'] = true;
        }
    }

    /** Compare before and after without logging the customer's other products or cart parameters. */
    public function cart(Cart $cart, string $phase, string $productId, string $requestKey): void
    {
        try {
            $sameProduct = $sameRequest = 0;
            foreach ($cart->getLineItems()->getFlat() as $line) {
                if ($line->getReferencedId() === $productId) { ++$sameProduct; }
                if ($line->getPayloadValue('leRewardRequestKey') === $requestKey) { ++$sameRequest; }
            }
            $errors = [];
            foreach ($cart->getErrors() as $error) {
                if (count($errors) === 10) { break; }
                $key = $error->getMessageKey();
                $errors[] = [
                    'type' => (new \ReflectionClass($error))->getShortName(),
                    'key' => preg_match('/^[a-zA-Z0-9_.-]{1,96}$/D', $key) ? $key : '[filtered]',
                    'level' => $error->getLevel(), 'blocksOrder' => $error->blockOrder(),
                ];
            }
            $this->context[$phase] = [
                'matchingProductLines' => $sameProduct, 'matchingRewardLines' => $sameRequest,
                'errorCount' => count($cart->getErrors()), 'cartErrors' => $errors,
            ];
        } catch (\Throwable) {
            // Diagnostics must never turn a valid cart change into a refund.
            $this->context[$phase] = ['unavailable' => true];
        }
    }

    private static function number(array $body, string $key): ?int
    {
        $value = $body[$key] ?? null;
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function body(string $content): array
    {
        $data = strlen($content) <= 65536 ? json_decode($content, true, 16) : null;
        return is_array($data) && ($data['success'] ?? true) === true && !isset($data['error']) ? $data : [];
    }

    public function reservation(?int $status, string $content): void
    {
        $this->context['reservationHttp'] = $status;
        $this->context['reservation'] = match (true) {
            $status === 200 => 'accepted',
            $status >= 400 && $status < 500 => 'rejected',
            default => 'unknown',
        };
        if ($status !== 200) { return; }
        $data = self::body($content);
        $this->reserved = self::number($data, 'reservedCoins');
        $this->availableAfterAdd = self::number($data, 'availableCoins');
        $this->context['reservedCoins'] = $this->reserved;
    }

    public function rollback(?int $status, string $content = ''): void
    {
        $data = $status === 200 ? self::body($content) : [];
        $refunded = self::number($data, 'refundedCoins');
        $after = self::number($data, 'availableCoins');
        $balanceRestored = $after !== null && $this->availableAfterAdd !== null && $this->reserved !== null
            ? ($after - $this->availableAfterAdd === $this->reserved) : null;
        $this->context['rollbackHttp'] = $status;
        $this->context['refundedCoins'] = $refunded;
        $this->context['balanceRestored'] = $balanceRestored;
        $this->context['rollback'] = match (true) {
            $status >= 400 && $status < 500 => 'rejected',
            !in_array($status, [200, 204], true) => 'unknown',
            $refunded === null || $this->reserved === null => 'unverified',
            $refunded !== $this->reserved => 'amount_mismatch',
            $balanceRestored === false => 'balance_mismatch',
            $balanceRestored === null => 'amount_matched',
            default => 'confirmed',
        };
    }
}
