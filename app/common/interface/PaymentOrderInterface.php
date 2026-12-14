<?php
declare(strict_types=1);

namespace app\common\interface;

use DateTimeImmutable;

/** 仅作用于本次派发。HTTP 回调只读，采集匹配只使用本批快照。 */
interface PaymentOrderInterface
{
    /**
     * 只在首次准备时执行本地分配，原单重试复用原结果。锁内不可联网或保存外部副作用。
     * 本地关闭但付款窗口未结束的已准备订单继续占用。占用项包含 order_amount、pay_amount、plugin_data。仅当前插件的私有数据可见。
     * @param callable(iterable, DateTimeImmutable):array{pay_amount:int,expire_at:string,plugin_data:array} $allocate
     * @return array{pay_amount:int,expire_at:string,plugin_data:array}
     */
    public function prepare(callable $allocate): array;

    /** 替换本次已准备订单的插件私有进度，不能借此修改金额、期限或支付状态。 */
    public function savePluginData(array $data): void;

    /**
     * 只读同通道、同插件候选，可指定消息精度区间。与主动采集共用两个可空的编号字段。
     * channel_order_no 和 expected_trade_no 用于核对，不得替代本次通知的真实交易号。
     */
    public function receiptCandidates(int $amount, string $paidAt, ?string $paidUntil = null): iterable;

    /** 重报先按原事件查找，不重新分配给其他订单。 */
    public function successfulForEvent(string $eventKey): ?array;
}
