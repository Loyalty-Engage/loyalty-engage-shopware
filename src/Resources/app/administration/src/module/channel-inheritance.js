import template from './channel-inheritance.html.twig';

const fields = new Set([
    'LoyaltyEngage.config.tenantId',
    'LoyaltyEngage.config.bearerToken',
    'LoyaltyEngage.config.shopProductSource',
    'LoyaltyEngage.config.shopSelectedProductIds',
]);

Shopware.Component.override('sw-system-config', {
    computed: {
        leListingCategoryCriteria() {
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
    methods: {
        getElementBind(element, ...args) {
            const bind = this.$super('getElementBind', element, ...args);
            // The native category picker still renders without this optional search filter.
            if (element.name === 'LoyaltyEngage.config.shopListingCategoryId') {
                bind.config.criteria = this.leListingCategoryCriteria;
            }
            return bind;
        },
        getInheritedValue(element) {
            const value = this.$super('getInheritedValue', element);
            return element.name === 'LoyaltyEngage.config.shopSelectedProductIds' ? (value || []) : value;
        },
        getInheritWrapperBind(element) {
            const bind = this.$super('getInheritWrapperBind', element);
            return fields.has(element.name) ? { ...bind, leChannelField: element.name } : bind;
        },
    },
});

Shopware.Component.override('sw-inherit-wrapper', {
    template,
    props: { leChannelField: { type: String, default: '' } },
    methods: {
        toggleLeChannelValue() {
            if (!this.isInherited) {
                this.restoreInheritance();
            } else if (this.leChannelField === 'LoyaltyEngage.config.shopSelectedProductIds') {
                this.removeInheritance([...(this.inheritedValue || [])]);
            } else if (this.leChannelField === 'LoyaltyEngage.config.shopProductSource') {
                this.removeInheritance(this.inheritedValue || 'shopware');
            } else {
                // Never copy a global credential into a sales-channel override.
                this.removeInheritance('');
            }
        },
    },
});
