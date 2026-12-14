<?php
declare(strict_types=1);

namespace app\repository\ops;

use app\common\constant\TradeConstant;
use app\model\payment\BizOrder;
use app\model\payment\NotifyTask;
use app\model\payment\PayOrder;
use RuntimeException;
use think\db\Query;

/** 工作台聚合读取；按业务、支付和通知各自身份计数，不联表重复累加金额，不负责统计解释。 */
final class PaymentStatisticsRepository
{
    public function __construct(
        private readonly BizOrder $orders,
        private readonly PayOrder $payments,
        private readonly NotifyTask $notifications,
    ) {}

    /**
     * 金额使用 ORM 的固定聚合字段表达式；ThinkORM 4 sum() 返回 float，此处保留 MySQL DECIMAL 整数文本。
     * SQL 表达式是代码常量，日期通过 where 绑定；不接受外部字段、表达式或排序。
     *
     * @return array{created:array<int|string,int>,business:array,payments:array,confirmed_orders:int,notifications:array<int|string,int>}
     */
    public function day(string $from, string $until, ?string $appId = null): array
    {
        $createdQuery = $this->orders
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until);
        // 单应用下也先限定日期；避免优化器按应用扫描全部历史后再分组。
        $createdQuery->force($appId === null ? 'idx_biz_admin_created' : 'idx_biz_app_created');
        if ($appId !== null) {
            $createdQuery->where('app_id', $appId);
        }
        $created = $createdQuery->group('status')->column('COUNT(*)', 'status');
        $businessQuery = $this->orders
            ->where('status', TradeConstant::ORDER_STATUS_SUCCESS)
            ->where('paid_at', '>=', $from)
            ->where('paid_at', '<', $until);
        $businessQuery->force($appId === null ? 'idx_biz_paid' : 'idx_biz_app_paid');
        if ($appId !== null) {
            $businessQuery->where('app_id', $appId);
        }
        $business = $businessQuery
            ->fieldRaw('COUNT(*) AS records, COALESCE(SUM(order_amount), 0) AS amount')
            ->find();
        // 一笔支付只关联一张业务单。差额按有符号十进制计算，不从应付或实收倒推原价。
        $original = 'CAST(b.order_amount AS DECIMAL(20,0))';
        $received = 'CAST(p.received_amount AS DECIMAL(20,0))';
        $payable = 'CAST(p.pay_amount AS DECIMAL(20,0))';
        $paymentQuery = $this->payments->alias('p')
            ->join('ma_biz_order b', 'b.biz_no=p.biz_no')
            ->where('p.status', TradeConstant::ORDER_STATUS_SUCCESS)
            ->force('idx_pay_paid')
            ->where('p.paid_at', '>=', $from)
            ->where('p.paid_at', '<', $until);
        if ($appId !== null) {
            $paymentQuery->where('b.app_id', $appId);
        }
        $payments = $paymentQuery
            ->fieldRaw(
                "COUNT(*) AS records, COUNT($received) AS with_amount, COALESCE(SUM($original), 0) AS sum_business_cents,
                COALESCE(SUM($received), 0) AS sum_received_cents, COALESCE(SUM($received - $original), 0) AS sum_difference_cents,
                COALESCE(SUM($payable - $original), 0) AS sum_offset_cents",
            )
            ->find();
        if ($business === null || $payments === null) {
            throw new RuntimeException('统计结果未返回完整聚合行');
        }
        $notificationQuery = $this->notifications->group('status');
        $this->limitToApp($notificationQuery, $appId);
        return [
            'created' => array_map('intval', $created),
            'business' => $business->getData(),
            'payments' => $payments->getData(),
            'confirmed_orders' => (int) $business['records'],
            'notifications' => array_map(
                'intval',
                $notificationQuery->column('COUNT(*)', 'status'),
            ),
        ];
    }

    /** 通知通过业务单归属筛选；不根据商品名称区分统计。 */
    private function limitToApp(Query $query, ?string $appId): void
    {
        // 全部应用无需归属子查询；业务写入已保证支付/通知所属订单存在。
        if ($appId === null) {
            return;
        }
        // 从本次日期/状态范围逐条核对所属应用，不先展开该应用的全部历史业务单。
        $table = $query->getTable();
        $query->whereExists(static function (Query $orders) use ($appId, $table): void {
            $orders
                ->table('ma_biz_order')
                ->alias('stats_biz')
                ->fieldRaw('1')
                ->whereColumn('stats_biz.biz_no', $table . '.biz_no')
                ->where('stats_biz.app_id', $appId);
        });
    }
}
