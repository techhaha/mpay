(function () {
    'use strict';
    MpayCashierPages.register('page', 'alipayTransfer', (host, order, params, context) => {
        const page = MpayCashierPages.qrcode(host, order, params, context);
        host.querySelector('.cashier-payment-tip p').textContent =
            '金额和备注已自动填写，请核对后付款';
        return page;
    });
})();
