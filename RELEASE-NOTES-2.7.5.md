# Loyalty Engage 2.7.5

Failed cart reservations now log the upstream status, SKU, sales channel and
filtered error details at ERROR level even when Enable Logging is off.
Repeated requests that reuse a stored rejection log a warning instead of
contacting Loyalty Engage again.

Direct Loyalty Engage cart requests now identify the customer using the
SHA256 hash of the trimmed, lowercased email address instead of sending
the email address in the URL. Product numbers (SKUs) and SRS Bridge
requests are unchanged.

The order export and cart expiry handlers now listen only to their own
scheduled tasks. The legacy order retry query returns at most 50 orders
per run, limited to today and the previous six calendar days (UTC).
Orders that cannot be exported count towards the configured retry limit
so they cannot block later batches. The delivery outbox still processes
older queued messages independently. Cart expiry remains a no-op.

On Shopware product pages, the native loyalty shop now uses the current
buy widget as well as the older 6.5 template. Eligible products show the
action for their reward type and the price in points. Feed membership is
checked asynchronously, without blocking the normal purchase form.

Update the existing plugin without uninstalling it. For Composer deployments,
rebuild storefront assets, refresh the plugin list, run the plugin update,
clear Shopware caches and restart long-running Messenger workers. Check for
pending legacy orders older than the retry window before upgrading.
