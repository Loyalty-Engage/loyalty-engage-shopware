import enGBSnippets from './snippet/en-GB.json';
import deDeSnippets from './snippet/de-DE.json';
import nlNLSnippets from './snippet/nl-NL.json';
import './module/loyalty-shop-cms';
import './module/personalizations';
import './module/channel-inheritance';

const { Locale } = Shopware;

Shopware.Component.extend('le-listing-category-select', 'sw-entity-single-select', {
    props: {
        criteria: {
            type: Object,
            default() {
                const { Criteria } = Shopware.Data;
                const criteria = new Criteria(1, 25);
                criteria.addFilter(Criteria.equals('active', true));
                criteria.addFilter(Criteria.equals('type', 'page'));
                criteria.addFilter(Criteria.multi('or', [
                    Criteria.equals('cmsPageId', null),
                    Criteria.equals('cmsPage.type', 'product_list'),
                ]));
                return criteria;
            },
        },
    },
});

Locale.extend('en-GB', enGBSnippets);
Locale.extend('de-DE', deDeSnippets);
Locale.extend('nl-NL', nlNLSnippets);
