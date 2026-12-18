/** 二维码仅包含地址，复制金额不含单位。付款结果和跳转由公共收银台处理。 */
(function () {
    'use strict';
    MpayCashierPages.register('page', 'usdtTrc20', (host, order, params, context) => {
        const { receive_address: address, usdt_amount: amount, usdt_cny_rate: rate } = params;
        if (typeof address !== 'string' || !/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(address) ||
            typeof amount !== 'string' || !/^\d+\.\d{3}$/.test(amount) || typeof rate !== 'string') {
            throw new Error('USDT 付款信息无效，请联系商户。');
        }
        host.innerHTML =
            '<div class="cashier-usdt"><div class="cashier-amount"><span>应付数量</span>' +
            '<strong><b data-amount></b> <span class="cashier-currency">USDT</span></strong>' +
            '<button type="button" class="layui-btn layui-btn-sm layui-btn-primary" data-copy="amount">复制金额</button>' +
            '<p class="cashier-hint" data-rate></p></div>' +
            '<div class="cashier-usdt-network">TRON 主网 · TRC20</div>' +
            '<div class="cashier-qr"><img alt="TRC20 收款地址二维码"></div>' +
            '<div class="cashier-usdt-address"><span>收款地址</span><code></code>' +
            '<button type="button" class="layui-btn layui-btn-sm layui-btn-primary" data-copy="address">复制地址</button></div>' +
            '<div class="cashier-receipt-guide"><div class="cashier-payment-tip"><span>转账前请核对</span>' +
            '<p>仅限 TRC20 网络。请一次转账，扣除手续费后到账数量须与上方完全一致。</p></div>' +
            '<div class="cashier-countdown"><span>剩余时间</span><strong></strong></div></div></div>';
        host.querySelector('[data-amount]').textContent = amount;
        host.querySelector('[data-rate]').textContent = '订单金额 ¥' + order.amount + ' · 1 USDT = ¥' + rate;
        host.querySelector('code').textContent = address;
        const qr = qrcode(0, 'M');
        qr.addData(address, 'Byte');
        qr.make();
        host.querySelector('img').src = qr.createDataURL(8, 32);
        let disposed = false;
        const active = () => !disposed && context.remaining() > 0;
        const copy = async (event) => {
            const button = event.target.closest('[data-copy]');
            if (!button || !active()) return;
            const copied = await MpayClipboard.writeText(button.dataset.copy === 'amount' ? amount : address);
            if (active()) layui.layer.msg(copied ? '已复制' : '请长按或选中文字手动复制');
        };
        host.addEventListener('click', copy);
        return {
            hideAmount: true,
            tick(seconds, text) {
                host.querySelector('.cashier-countdown strong').textContent = text;
            },
            destroy() {
                disposed = true;
                host.removeEventListener('click', copy);
                host.replaceChildren();
            },
        };
    });
})();
