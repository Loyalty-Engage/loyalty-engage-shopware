# Loyalty Engage 2.7.6

## Investigating a rejected physical reward

Open the failed POST /loyaltyshop/cart/add in the browser's Network panel. Copy
the X-Loyalty-Trace response header and search the Shopware application log for
the corresponding traceId. The plugin logs application-level 400 rejections at
ERROR even with debug logging off. A proxy or framework failure before the
controller runs will have no trace header.

- Check reason or stage first. A blocked request, invalid request ID, rule
  rejection, unavailable SKU or duplicate can fail before the API call.
  A replay has its own traceId. A shared requestRef links attempts that used
  the same managed request ID for a customer and channel. A previous unresolved
  attempt may have released its points already. Check the original event.
- The storefront submits the Shopware productNumber as sku. Loyalty Engage
  reserves one unit of that SKU. Shopware expects the product UUID in
  referencedId. The separate lineItemId identifies the reward line.
  product_uuid_instead_of_sku means a failed SKU lookup matched an eligible
  product ID in the same channel. This lookup never adds a different product.
  skuLooksLikeUuid alone is only a hint. Check skuMatchesProductNumber for
  case differences.
- For reward_line_missing, compare beforeAdd and afterAdd. Check cartErrors
  for Shopware message keys, stock and order restrictions. An existing paid
  line can match the product. A matchingRewardLines count above zero after a
  missing line suggests the same request was kept under a different line ID.
  A third-party processor can remove an item without leaving an error.
- The event "Loyalty shop: reward request failed" includes the compensation
  outcome on managed failures. The legacy widget is marked separately and
  does not have the managed rollback. No automatic retries were added.

## Checking a reversal

The add response supplies reservedCoins and the remove response supplies
refundedCoins. The plugin compares the two available balances in memory.
Only the result of that comparison is logged.

| rollback | Meaning |
| --- | --- |
| confirmed | Both point amounts match and availability increased by that amount. |
| amount_matched | Amounts match, but at least one available balance is missing. |
| amount_mismatch | The API reported a different refunded amount. |
| balance_mismatch | Amounts match but the balance movement differs. Check for concurrent account activity. |
| unverified | Missing or invalid amount evidence, including HTTP 204. |
| rejected | The release returned a 4xx response. |
| unknown | No definitive response, for example a timeout or server error. |
| not_attempted | No release was sent on this attempt. Check reservation, stage and localRevoke. |

If reviewRequired is true, reconcile the original reservation in Loyalty Engage
before retrying or making a manual adjustment. Removal is keyed by SKU and
quantity. A second DELETE could remove a different unit. An API confirmation
describes the reported point movement at that moment. It does not verify a
later profile sync or independently audit the ledger.

No database migration or storefront rebuild is required when installing the
matching ZIP. Update the plugin and clear the Shopware cache to refresh the
controller service definition.
