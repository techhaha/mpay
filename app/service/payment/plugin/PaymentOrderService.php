<?php
declare(strict_types=1);

namespace app\service\payment\plugin;

use app\common\constant\TradeConstant;
use app\common\dto\payment\PaymentRequest;
use app\common\interface\PaymentOrderInterface;
use app\common\util\Clock;
use app\common\util\Money;
use app\exception\PaymentUncertainException;
use app\model\payment\PayOrder;
use app\repository\payment\config\PaymentChannelRepository;
use app\repository\payment\trade\BizOrderRepository;
use app\repository\payment\trade\PayOrderRepository;
use DateTimeImmutable;
use LogicException;
use think\facade\Db;
use UnexpectedValueException;

/** 每次调用单独绑定订单或回调通道。只授权本地操作，平台请求在锁外完成。 */
final readonly class PaymentOrderService implements PaymentOrderInterface
{
    public function __construct(
        private PayOrderRepository $orders,
        private string $channelId,
        private string $pluginCode,
        private ?PaymentRequest $request = null,
        private ?string $token = null,
        private ?BizOrderRepository $business = null,
        private ?PaymentChannelRepository $channels = null,
        private ?Clock $clock = null,
    ) {}

    public function prepare(callable $allocate): array
    {
        return $this->write(function (PayOrder $pay, DateTimeImmutable $now) use ($allocate): array {
            // NULL 表示尚未提交准备事务，空数组也是已保存的私有快照。
            if ($pay['plugin_json'] !== null) {
                Money::assertPaymentAmounts($this->request->orderAmount, (int) $pay['pay_amount']);
                return [
                    'pay_amount' => (int) $pay['pay_amount'],
                    'expire_at' => $pay['expire_at'],
                    'plugin_data' => $pay['plugin_json'],
                ];
            }
            $time = $now->format('Y-m-d H:i:s');
            if ((int) $pay['pay_amount'] !== $this->request->orderAmount) {
                throw new PaymentUncertainException('原单应付金额与准备进度不一致，不能重新分配');
            }
            $result = $allocate($this->pending($pay['pay_no'], $time), $now);
            $amount = $result['pay_amount'] ?? null;
            $expires = $result['expire_at'] ?? null;
            $data = $result['plugin_data'] ?? null;
            $date = is_string($expires)
                ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $expires)
                : false;
            if (
                !is_int($amount) ||
                !$date || $date->format('Y-m-d H:i:s') !== $expires ||
                $expires <= $time || $expires > $pay['expire_at'] ||
                !is_array($data)
            ) {
                throw new UnexpectedValueException('插件付款金额、有效期或私有数据无效');
            }
            Money::assertPaymentAmounts($this->request->orderAmount, $amount);
            $this->orders->savePreparation($pay['pay_no'], $amount, $data, $expires, $time);
            $this->business->shortenExpiry($pay['biz_no'], $expires);
            return ['pay_amount' => $amount, 'expire_at' => $expires, 'plugin_data' => $data];
        });
    }

    public function savePluginData(array $data): void
    {
        $this->write(function (PayOrder $pay, DateTimeImmutable $now) use ($data): void {
            if ($pay['plugin_json'] === null) {
                throw new LogicException('尚未准备本单付款数据');
            }
            $this->orders->savePluginData($pay['pay_no'], $data, $now->format('Y-m-d H:i:s'));
        });
    }

    /** 锁顺序与原单准备一致。网络调用期间可能已确认、关闭或重新认领，写入前必须重新读取。 */
    private function write(callable $operation): mixed
    {
        $request = $this->request;
        if (!$request || !$this->token || !$this->business || !$this->channels || !$this->clock) {
            throw new LogicException('回调不能修改付款准备数据');
        }
        return Db::transaction(function () use ($request, $operation) {
            $biz = $this->business->lock($request->bizNo);
            $pay = $this->orders->lock($request->payNo);
            $this->channels->lock($this->channelId);
            $now = $this->clock->now();
            $time = $now->format('Y-m-d H:i:s');
            $execution = $pay['ext_json']['execution'] ?? [];
            if (
                $biz['active_pay_no'] !== $request->payNo ||
                $pay['biz_no'] !== $request->bizNo || $pay['channel_id'] !== $this->channelId ||
                $pay['plugin_code'] !== $this->pluginCode || (int) $biz['order_amount'] !== $request->orderAmount ||
                (int) $pay['status'] !== TradeConstant::ORDER_STATUS_PAYING ||
                (int) $biz['status'] !== TradeConstant::ORDER_STATUS_PAYING ||
                $pay['expire_at'] <= $time || ($execution['phase'] ?? '') !== 'claimed' ||
                ($execution['token'] ?? null) !== $this->token || ($execution['lease_until'] ?? '') <= $time
            ) {
                throw new PaymentUncertainException('原付款执行已失去执行权，保留创建事实待核对');
            }
            return $operation($pay, $now);
        });
    }

    /** 跨应用和版本共享通道占用，其他插件的私有数据不外传。 */
    private function pending(string $payNo, string $time): iterable
    {
        foreach ($this->orders->channelPending($this->channelId, $payNo, $time) as $row) {
            Money::assertPaymentAmounts((int) $row['order_amount'], (int) $row['pay_amount']);
            yield [
                'order_amount' => (int) $row['order_amount'],
                'pay_amount' => (int) $row['pay_amount'],
                'plugin_data' => $row['plugin_code'] === $this->pluginCode ? ($row['plugin_json'] ?? []) : [],
            ];
        }
    }

    public function receiptCandidates(int $amount, string $paidAt, ?string $paidUntil = null): iterable
    {
        if ($this->request !== null) {
            throw new LogicException('只允许回调查询历史候选');
        }
        foreach ($this->orders->receiptCandidates(
            $this->channelId, $this->pluginCode, $amount, $paidAt, $paidUntil,
        ) as $pay) {
            yield $this->candidate($pay);
        }
    }

    public function successfulForEvent(string $eventKey): ?array
    {
        if ($this->request !== null) {
            throw new LogicException('只允许回调查询历史事件');
        }
        $pay = $this->orders->successfulForEvent($this->channelId, $this->pluginCode, $eventKey);
        return $pay ? $this->candidate($pay) : null;
    }

    private function candidate(PayOrder $pay): array
    {
        Money::assertPaymentAmounts((int) $pay['order_amount'], (int) $pay['pay_amount']);
        return [
            'pay_no' => $pay['pay_no'],
            'request_at' => $pay['request_at'],
            'expire_at' => $pay['expire_at'],
            'paid_at' => $pay['paid_at'],
            'channel_order_no' => $pay['channel_order_no'],
            'expected_trade_no' => $pay['expected_trade_no'],
            'order_amount' => (int) $pay['order_amount'],
            'pay_amount' => (int) $pay['pay_amount'],
            'plugin_data' => $pay['plugin_json'] ?? [],
        ];
    }
}
