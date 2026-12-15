<?php
declare(strict_types=1);

namespace app\model\payment;

use app\common\base\BaseModel;

/**
 * 业务单的一次具体支付执行；pay_amount 是用户应付金额，确认后不再改变。
 * 提示额、实收、插件私有数据与公开付款材料分列，核心上下文不传给插件。
 * 数据库固定 attempt_no=1 并约束 biz_no/attempt_no 唯一；该模型不自行确认支付成功。
 *
 * @property string $pay_no 易支付 trade_no 的内部来源。
 * @property string $biz_no
 * @property-read int $attempt_no 数据库生成的固定值 1。
 * @property int $pay_amount 本次应付金额，分，含插件分配的偏移。
 * @property string $channel_revision_id
 * @property int|null $received_amount 经核实的实收金额，分。
 * @property string|null $event_key 已绑定的唯一事件。
 * @property string|null $receipt_digest 稳定收款事实摘要。
 */
final class PayOrder extends BaseModel
{
    protected function getOptions(): array
    {
        return [
            'table' => 'ma_pay_order',
            'schema' => [
                'id' => 'string',
                'pay_no' => 'string',
                'biz_no' => 'string',
                'trace_no' => 'string',
                'attempt_no' => 'int',
                'poll_group_id' => 'string',
                'route_mode' => 'int',
                'channel_id' => 'string',
                'channel_revision_id' => 'string',
                'pay_type_id' => 'string',
                'plugin_code' => 'string',
                'pay_amount' => 'int',
                'receipt_scope_key' => 'string',
                'event_key' => 'string',
                'receipt_digest' => 'string',
                'confirmation_source' => 'int',
                'status' => 'int',
                'channel_order_no' => 'string',
                'channel_trade_no' => 'string',
                'request_at' => 'string',
                'expire_at' => 'string',
                'paid_at' => 'string',
                'closed_at' => 'string',
                'failed_at' => 'string',
                'timeout_at' => 'string',
                'received_amount' => 'int',
                'requires_receipt' => 'int',
                'plugin_json' => 'json',
                'presentation_json' => 'json',
                'ext_json' => 'json',
                'created_at' => 'string',
                'updated_at' => 'string',
            ],
        ];
    }

    public function bizOrder(): \think\model\relation\BelongsTo
    {
        return $this->belongsTo(BizOrder::class, 'biz_no', 'biz_no');
    }

    /** 本支付单创建时固定的历史版本，不跟随通道的 current_revision_id 变化。 */
    public function channelRevision(): \think\model\relation\BelongsTo
    {
        return $this->belongsTo(PaymentChannelRevision::class, 'channel_revision_id', 'id');
    }

    /** 未确认时不能用原价或提示额推断实收。 */
    public function receivedAmount(): ?int
    {
        return $this['received_amount'] === null ? null : (int) $this['received_amount'];
    }
}
