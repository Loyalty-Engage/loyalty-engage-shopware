// Local test using the real admin batch-save API, storefront pages and feed.
const assert = require('node:assert/strict');
const { randomUUID, randomBytes } = require('node:crypto');
const origin = process.env.SHOPWARE_QA_ORIGIN;
const channel = process.argv[2];
assert.ok(['http://shopware.test:8081', 'http://localhost:8082'].includes(origin));
assert.match(channel, /^[0-9a-f]{32}$/);
assert.equal(process.argv[3], '--confirm-local');
assert.ok(process.env.SHOPWARE_QA_PASSWORD);
const uuid = () => randomUUID().replaceAll('-', '');
const prefix = 'LoyaltyEngage.config.';
const feedToken = randomBytes(32).toString('hex');
let token;
async function api(path, method = 'GET', body) {
    const res = await fetch(origin + path, { method, redirect: 'error', signal: AbortSignal.timeout(30000),
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token && { Authorization: 'Bearer ' + token }) },
        body: body === undefined ? undefined : JSON.stringify(body) });
    assert.ok(res.ok, method + ' ' + path + ': ' + res.status);
    const text = await res.text();
    return text ? JSON.parse(text) : null;
}
const save = (settings) => api('/api/_action/system-config/batch', 'POST', { [channel]: settings });
const skus = (html) => Array.from(html.matchAll(/data-loyalty-redeem\s+data-sku="([^"]+)"/g), m => m[1]);
async function localGet(path) {
    let url = new URL(path, origin);
    for (let i = 0; i < 4; i++) {
        assert.equal(url.origin, origin);
        const res = await fetch(url, {redirect: 'manual', signal: AbortSignal.timeout(30000)});
        if (![301, 302, 307, 308].includes(res.status)) return res;
        url = new URL(res.headers.get('location'), url);
    }
    throw new Error('Too many local redirects');
}
async function run() {
    token = (await api('/api/oauth/token', 'POST', {grant_type: 'password', client_id: 'administration',
        username: 'admin', password: process.env.SHOPWARE_QA_PASSWORD, scopes: 'write'})).access_token;
    const sc = (await api('/api/sales-channel/' + channel)).data;
    const fields = sc.attributes ?? sc;
    const tax = (await api('/api/search/tax', 'POST', {limit: 1})).data[0];
    const layout = (await api('/api/search/cms-page', 'POST', {limit: 1, filter: [{type: 'equals', field: 'type', value: 'product_list'}]})).data[0];
    assert.ok(layout, 'A category listing layout is installed');
    const settings = await api('/api/_action/system-config?inherit=false&domain=LoyaltyEngage.config&salesChannelId=' + channel);
    const productId = uuid(), categoryId = uuid(), sku = 'LE-QA-' + productId;
    const overrides = Object.fromEntries(Object.entries({shopEnabled: true, shopProductSource: 'shopware_selection',
        shopSelectedProductIds: [productId], shopListingCategoryId: categoryId, shopFeedToken: feedToken,
        shopTiersEnabled: false}).map(([k,v]) => [prefix + k, v]));
    const original = Object.fromEntries(Object.keys(overrides).map(k => [k, settings[k] ?? null]));
    const fixtures = [];
    try {
        await api('/api/category', 'POST', {id: categoryId, parentId: fields.navigationCategoryId,
            name: 'Assortment QA ' + categoryId, active: true, type: 'page', cmsPageId: layout.id});
        fixtures.unshift('/api/category/' + categoryId);
        await api('/api/product', 'POST', {id: productId, productNumber: sku, name: 'Assortment QA item',
            stock: 5, active: true, taxId: tax.id, price: [{currencyId: fields.currencyId, net: 10, gross: 10, linked: false}],
            visibilities: [{salesChannelId: channel, visibility: 30}],
            customFields: {le_shop_enabled: false, le_shop_coin_price: 25, le_shop_type: 'physical'}});
        fixtures.unshift('/api/product/' + productId);
        await save(overrides);
        assert.equal((await localGet('/loyaltyshop/feed.ndjson')).status, 403, 'Feed rejects missing token');
        for (const expected of [[sku], []]) {
            if (!expected.length) await save({[prefix + 'shopSelectedProductIds']: []});
            for (const path of ['/loyaltyshop', '/navigation/' + categoryId]) {
                const res = await localGet(path);
                assert.equal(res.status, 200, path);
                const html = await res.text();
                assert.ok(html.includes('data-native-loyalty-shop'), 'Loyalty listing rendered at ' + path);
                assert.deepEqual(skus(html), expected, 'Correct reward cards at ' + path);
            }
            const feed = await localGet('/loyaltyshop/feed.ndjson?token=' + feedToken);
            assert.equal(feed.status, 200);
            assert.match(feed.headers.get('content-type'), /ndjson/);
            const text = (await feed.text()).trim();
            const ids = text ? text.split(/\r?\n/).map(line => JSON.parse(line).id) : [];
            assert.deepEqual([...new Set(ids)], expected);
        }
        console.log('PASS category PLP, standalone shop, protected NDJSON and empty selection over HTTP');
    } finally {
        try { await save(original); } finally {
            for (const path of fixtures) await api(path, 'DELETE');
        }
    }
}
run().catch(error => { console.error(error.message); process.exitCode = 1; });
