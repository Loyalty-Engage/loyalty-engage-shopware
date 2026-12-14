// node tests/product-detail.cjs <node_modules> <vendor/autoload.php> [shopware-src]
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { JSDOM } = require(process.argv[2] + '/jsdom');
const html = execFileSync('php', ['-d', 'error_reporting=22527', __dirname + '/product-detail-smoke.php',
    process.argv[3], process.argv[4] || '', 'html'], { encoding: 'utf8' });
const source = fs.readFileSync(__dirname + '/../src/Resources/app/storefront/src/js/native-loyalty-shop.js', 'utf8')
    .replace(/^import .*$/m, 'class Plugin {}')
    .replace('export default class NativeLoyaltyShop', 'window.NativeLoyaltyShop = class NativeLoyaltyShop');
const flush = () => new Promise(resolve => setImmediate(resolve));

async function check(reward, loggedIn, availableCoins, expectedRoute) {
    const { window } = new JSDOM(html, { runScripts: 'outside-only' });
    const el = window.document.querySelector('[data-native-loyalty-shop]');
    const button = el.querySelector('[data-loyalty-redeem]');
    const posts = [];
    window.fetch = async (url, options) => {
        if (options.method === 'POST') {
            posts.push({ url, body: JSON.parse(options.body) });
            return { ok: true, json: async () => ({ success: true, message: 'OK' }) };
        }
        assert.equal(url, '/frontend.loyaltyshop.state?sku=MB-03');
        return { ok: true, json: async () => ({ enabled: true, loggedIn, availableCoins, reward }) };
    };
    window.eval(source);
    const plugin = new window.NativeLoyaltyShop();
    plugin.el = el;
    plugin.init();
    await flush();
    assert.equal(el.hidden, !reward);
    assert.equal(button.disabled, !expectedRoute);
    assert.equal(button.type, 'button');
    assert.equal(window.document.querySelectorAll('form .btn-buy').length, 1);
    button.click();
    button.click();
    await flush();
    assert.equal(posts.length, expectedRoute ? 1 : 0);
    if (expectedRoute) {
        assert.equal(el.querySelector('[data-action]:not([hidden])').dataset.action, reward.type);
        assert.equal(posts[0].url, '/frontend.loyaltyshop.' + expectedRoute);
        assert.equal(posts[0].body.sku, 'MB-03');
        assert.match(posts[0].body.requestId, /^[a-f0-9]{32}$/);
        assert.equal(button.disabled, true);
    }
    window.close();
}

(async () => {
    const physical = { type: 'physical', price: 50 };
    await check(physical, true, 50, 'cart.add');
    await check({ type: 'discount_code', price: 80 }, true, 100, 'discount.claim');
    await check(physical, true, 49);
    await check(physical, false, 50);
    await check(null, true, 100);
    console.log('Reward clicks, login, balance, missing SKU and duplicate prevention passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
