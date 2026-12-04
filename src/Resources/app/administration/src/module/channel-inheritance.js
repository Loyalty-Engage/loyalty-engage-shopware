import template from './channel-inheritance.html.twig';

const fields = new Set([
    'LoyaltyEngage.config.tenantId',
    'LoyaltyEngage.config.bearerToken',
    'LoyaltyEngage.config.shopProductSource',
    'LoyaltyEngage.config.shopSelectedProductIds',
]);

Shopware.Component.override('sw-system-config', {
    methods: {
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
