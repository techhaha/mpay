(function () {
    'use strict';
    /** 付款链接只用于生成二维码；展示及复制与其他二维码页面保持一致。 */
    MpayCashierPages.register('page', 'dynamicReceipt', (host, order, params, context) => {
        if (typeof params.payment_url !== 'string' || !params.payment_url)
            throw new Error('付款链接无效，请联系商户。');
        const url = new URL(params.payment_url);
        if (!['http:', 'https:'].includes(url.protocol))
            throw new Error('付款链接无效，请联系商户。');
        const page = MpayCashierPages.qrcode(
            host,
            order,
            { qrcode_content: params.payment_url, instruction: 'scan' },
            context,
        );
        host.querySelector('.cashier-payment-tip p').textContent = '金额已自动填写，请核对后付款';
        return page;
    });
})();
