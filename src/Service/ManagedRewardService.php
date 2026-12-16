<?php declare(strict_types=1);

namespace LoyaltyEngage\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

class ManagedRewardService
{
    public function __construct(
        private readonly LoyaltyProductCatalog $catalog,
        private readonly LoyaltyShopEligibility $eligibility,
        private readonly LoyaltyShopService $legacyShop,
        private readonly LoyaltyEngageApiService $api,
        private readonly CartService $carts,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly RewardAuthorization $authorization
    ) {}

    public function redeem(string $sku, string $type, string $requestId, SalesChannelContext $context, ?RewardCartDiagnostics $trace = null): array
    {
        $trace ??= new RewardCartDiagnostics($sku, $context->getSalesChannelId());
        $trace->context['flow'] = $type === 'physical' ? 'managed' : 'discount';
        $customer = $context->getCustomer();
        if (!$customer || $customer->getGuest()) { return $this->reject($trace, 'not_logged_in', 'Log in om punten in te wisselen.'); }
        if ($sku === '') { return $this->reject($trace, 'sku_missing', 'Deze loyaltybeloning is niet beschikbaar.'); }
        if (!preg_match('/^[a-zA-Z0-9_-]{16,64}$/D', $requestId)) { return $this->reject($trace, 'invalid_request_id', 'Ongeldige aanvraagcode. Vernieuw de pagina.'); }
        $scope = hash('sha256', $context->getSalesChannelId() . $customer->getId());
        $key = hash('sha256', $scope . $requestId);
        $trace->context['requestRef'] = substr(hash('sha256', $key), 0, 16);
        $lock = 'le-reward-' . substr($scope, 0, 48);
        if ((int) $this->connection->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $lock]) !== 1) {
            return $this->reject($trace, 'lock_busy', 'Een andere puntenaanvraag wordt verwerkt. Probeer zo opnieuw.');
        }
        $stage = 'request_lookup';
        $reserved = false;
        try {
            $previous = $this->connection->fetchOne('SELECT response FROM le_reward_request WHERE id = :id', ['id' => $key]);
            if ($previous !== false) {
                if (!$previous) {
                    return $this->reject($trace, 'previous_request_unresolved', 'Deze aanvraag is al gestart. Controleer de verwerking voordat u opnieuw probeert.');
                }
                $result = json_decode($previous, true, 512, JSON_THROW_ON_ERROR);
                if ($type === 'physical' && ($result['success'] ?? null) === false) {
                    $this->logger->error('LoyaltyEngage: Add to Cart cached rejection (no API request)', $trace->context + ['reason' => 'cached_rejection']);
                }
                return $result;
            }
            $stage = 'catalog_lookup';
            $product = $this->catalog->find($sku, $context);
            if (!$product) {
                $reason = 'sku_not_in_channel_catalog';
                if ($type === 'physical' && $trace->context['skuLooksLikeUuid']) {
                    try {
                        $candidate = $this->catalog->findByProductIdForDiagnostics(strtolower(str_replace('-', '', $sku)), $context);
                        if ($candidate !== null) {
                            $trace->product($candidate);
                            $reason = 'product_uuid_instead_of_sku';
                        }
                    } catch (\Throwable) {
                        $trace->context['uuidLookupFailed'] = true;
                    }
                }
                return $this->reject($trace, $reason, 'Deze loyaltybeloning is niet beschikbaar.');
            }
            if ($type === 'physical') { $trace->product($product); }
            $fields = $this->catalog->fields($product, $context->getSalesChannelId());
            if (($fields['le_shop_type'] ?? 'physical') !== $type) { return $this->reject($trace, 'type_mismatch', 'Ongeldig beloningstype.'); }
            if ($type === 'discount_code' && !empty($fields['le_shop_discount_currency'])
                && $fields['le_shop_discount_currency'] !== $context->getCurrency()->getIsoCode()) {
                return $this->error('Deze kortingsbeloning is niet beschikbaar in de gekozen valuta.');
            }
            $stage = 'load_cart';
            $cart = $this->carts->getCart($context->getToken(), $context);
            $stage = 'eligibility';
            $reason = $this->eligibility->cartError($cart, $context, $type === 'physical');
            if ($reason) { return $this->reject($trace, 'cart_ineligible', $reason, true); }
            $reason = $this->eligibility->productError($product, $context);
            if ($reason) { return $this->reject($trace, 'product_ineligible', $reason, true); }
            $id = substr(hash('sha256', 'le-reward-' . $sku), 0, 32);
            if ($type === 'physical' && $cart->has($id)) { return $this->reject($trace, 'already_in_cart', 'Deze beloning staat al in uw winkelwagen.'); }

            $stage = 'request_record';
            $this->connection->insert('le_reward_request', ['id' => $key, 'response' => null, 'created_at' => date('Y-m-d H:i:s')]);
            if ($type === 'discount_code') {
                $discountType = $fields['le_shop_discount_type'] ?? 'absolute';
                if (!in_array($discountType, ['absolute', 'percentage'], true)
                    || !is_numeric($fields['le_shop_discount_value'] ?? null) || (float) $fields['le_shop_discount_value'] <= 0
                    || ($discountType === 'percentage' && (float) $fields['le_shop_discount_value'] > 100)) {
                    $result = $this->error('Configureer eerst een geldige kortingswaarde bij het beloningsproduct.');
                } else {
                    // The browser cannot choose the discount amount or type.
                    $result = $this->legacyShop->claimDiscountCodeProduct($customer->getEmail(), $sku, (float) $fields['le_shop_discount_value'], $context, $discountType, true);
                }
            } else {
                $stage = 'reserve';
                $status = $this->api->reserveCartItem($customer->getEmail(), $sku, $context->getSalesChannelId(), $trace);
                if ($status !== 200) {
                    $trace->context['reviewRequired'] = $trace->context['reservation'] === 'unknown';
                    $result = $this->reject($trace, 'reservation_not_accepted', 'Loyalty Engage kon deze beloning niet reserveren. Controleer uw punten en probeer later opnieuw.');
                } else {
                    $reserved = true;
                    $stage = 'prepare_line';
                    $item = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $product->getId(), 1);
                    $item->setStackable(false);
                    $item->setRemovable(true);
                    $item->setPayloadValue('loyaltyFreeProduct', true);
                    $item->setPayloadValue('leManagedReward', true);
                    $item->setPayloadValue('productNumber', $sku);
                    $item->setPayloadValue('leRewardRequestKey', $key);
                    $item->setPayloadValue('leRewardAuthorization', $this->authorization->sign($item, $context));
                    $this->connection->update('le_reward_request', ['active' => 1], ['id' => $key]);
                    $trace->context['lineItemId'] = $id;
                    $trace->context['referencedId'] = $item->getReferencedId();
                    $trace->cart($cart, 'beforeAdd', $product->getId(), $key);
                    $stage = 'shopware_add';
                    $cart = $this->carts->add($cart, $item, $context);
                    if (!$cart->has($id)) {
                        $stage = 'reward_line_missing';
                        throw new \RuntimeException('Shopware did not add the reserved reward.');
                    }
                    $reserved = false;
                    $result = ['success' => true, 'message' => 'De beloning is toegevoegd aan uw winkelwagen.'];
                }
            }
            $stage = 'save_response';
            $this->connection->update('le_reward_request', ['response' => json_encode($result, JSON_THROW_ON_ERROR)], ['id' => $key]);
            return $result;
        } catch (\Throwable $exception) {
            $trace->context['stage'] = $stage;
            $trace->context['exceptionType'] = get_class($exception);
            if ($reserved) {
                $trace->cart($cart, 'afterAdd', $product->getId(), $key);
                $this->compensate($trace, $key, $customer->getEmail(), $sku, $context->getSalesChannelId());
            }
            $trace->context['reviewRequired'] ??= in_array($trace->context['reservation'], ['accepted', 'unknown'], true);
            $this->logger->error('Loyalty shop: reward request failed', $trace->context + [
                'error' => $stage === 'reward_line_missing' ? 'Shopware did not add the reserved reward.' : $stage,
            ]);
            return $this->error($exception instanceof LoyaltyFeedUnavailable ? $exception->getMessage() : 'De aanvraag kon niet worden afgerond. Controleer uw beloningen voordat u opnieuw probeert.');
        } finally {
            $this->connection->executeQuery('SELECT RELEASE_LOCK(:name)', ['name' => $lock]);
        }
    }

    private function reject(RewardCartDiagnostics $trace, string $reason, string $message, bool $eligibility = false): array
    {
        if ($trace->context['flow'] === 'managed') {
            $details = ['reason' => $reason];
            // Only our own eligibility rules have fixed, non-personal messages.
            if ($eligibility) { $details['rule'] = $message; }
            $this->logger->error('Loyalty shop: reward request rejected', $trace->context + $details);
        }
        return $this->error($message);
    }

    private function compensate(RewardCartDiagnostics $trace, string $key, string $email, string $sku, string $channel): void
    {
        try {
            $this->authorization->revoke($key);
            $trace->context['localRevoke'] = 'completed';
        } catch (\Throwable $e) {
            $trace->context['localRevoke'] = 'failed';
            $trace->context['revokeException'] = get_class($e);
            $trace->context['reviewRequired'] = true;
            return; // As before, never release externally while the local authorization may still be active.
        }
        // No retries: DELETE is scoped to the SKU, not a unique reservation ID.
        try {
            $this->api->releaseCartItem($email, $sku, 1, $channel, $trace);
        } catch (\Throwable $e) {
            $trace->rollback(null);
            $trace->context['rollbackException'] = get_class($e);
        }
        $trace->context['reviewRequired'] = $trace->context['rollback'] !== 'confirmed'
            || $trace->context['localRevoke'] !== 'completed';
        $this->logger->log($trace->context['reviewRequired'] ? 'error' : 'warning',
            'Loyalty shop: compensating failed cart add', $trace->context + ['status' => $trace->context['rollbackHttp']]);
    }

    private function error(string $message): array { return ['success' => false, 'message' => $message]; }
}
