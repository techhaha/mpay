<?php
declare(strict_types=1);

namespace app\service\payment\order;

use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use UnexpectedValueException;
use app\common\base\BaseService;
use app\common\constant\ApiResponseConstant;
use app\common\constant\NotifyConstant;
use app\common\constant\PaymentResultCode as Result;
use app\common\constant\TradeConstant;
use app\common\dto\payment\PaymentConfirmation;
use app\common\util\Clock;
use app\exception\BusinessException;
use app\model\payment\BizOrder;
use app\model\payment\PayOrder;
use app\repository\payment\notify\NotifyTaskRepository;
use app\repository\payment\receipt\ReceiptScopeRepository;
use app\repository\payment\trade\BizOrderRepository;
use app\repository\payment\trade\PayCallbackLogRepository;
use app\repository\payment\trade\PayOrderOperationLogRepository;
use app\repository\payment\trade\PayOrderRepository;
use app\repository\system\AdminUserRepository;
use app\service\payment\notify\NotifyService;
use app\service\payment\receipt\ChannelNotifyContext;
use app\service\payment\receipt\ReceiptEvent;
use think\db\exception\PDOException as DatabaseException;

/**
 * 交易状态推进的统一事务入口；可信确认、业务同步、流水消费和通知责任一起提交。
 * 网络请求必须由调用方在事务之外执行。本类不接收客户端声称的 success 状态。
 */
final class PayOrderLifecycleService extends BaseService
{
    public function __construct(
        private readonly BizOrderRepository $bizOrders,
        private readonly PayOrderRepository $payOrders,
        private readonly ReceiptScopeRepository $scopes,
        private readonly NotifyService $notifications,
        private readonly NotifyTaskRepository $tasks,
        private readonly PayCallbackLogRepository $logs,
        private readonly AdminUserRepository $admins,
        private readonly PayOrderOperationLogRepository $operations,
        private readonly Clock $clock,
    ) {}

    /**
     * 人工确认与自动确认共用相同业务/通知不变量，但证据来自已复核密码的管理员判断。
     * 人工确认保留管理员核实的实收、时间与交易号，后续仅同一真实交易可以补充事件凭证。
     *
     * @throws BusinessException 旧会话、证据冲突、金额不足或时间不合理，不能覆盖原成功事实。
     */
    public function confirmManual(
        string $payNo,
        AdminActionContext $actor,
        ManualReceiptEvidence $evidence,
        DateTimeImmutable $now,
        bool $notifyMerchant = true,
    ): PayOrder {
        $target =
            $this->payOrders->find($payNo) ??
            throw new BusinessException('支付单不存在', ApiResponseConstant::NOT_FOUND);
        $operation = function () use (
            $target,
            $payNo,
            $actor,
            $evidence,
            $now,
            $notifyMerchant,
        ): PayOrder {
            $this->assertAdmin($actor);
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($payNo);
            $this->assertOrderLink($biz, $pay);
            $this->scopes->lock($pay['receipt_scope_key']);
            $time = $now->format('Y-m-d H:i:s');
            $proof = $evidence->toArray() + ['notify_merchant' => $notifyMerchant];
            $before = (int) $pay['status'];
            // 此前只有锁定的当前读；范围锁串行化其他确认，首次一致性读取能看到已提交的原交易消费。
            if (
                $evidence->platformTradeNo !== null &&
                $this->payOrders->hasSuccessfulTrade(
                    $pay['plugin_code'],
                    $evidence->platformTradeNo,
                    $payNo,
                )
            ) {
                throw new BusinessException(
                    '该真实交易号已用于其他成功订单',
                    ApiResponseConstant::CONFLICT,
                );
            }
            if (
                $evidence->receivedAmount < (int) $biz['order_amount'] ||
                $proof['paid_at'] < $pay['created_at'] ||
                $proof['paid_at'] > $time
            ) {
                throw new BusinessException(
                    '核实金额不足或付款时间不在合理范围',
                    ApiResponseConstant::VALIDATION_FAILED,
                );
            }
            if (!$this->matchesTradeNo($pay, $evidence->platformTradeNo)) {
                throw new BusinessException(
                    '人工证据与已有真实渠道引用冲突',
                    ApiResponseConstant::CONFLICT,
                );
            }
            if ($before === TradeConstant::ORDER_STATUS_SUCCESS) {
                if (
                    (int) $pay->receivedAmount() !== $evidence->receivedAmount ||
                    $pay['paid_at'] !== $proof['paid_at'] ||
                    $pay['channel_trade_no'] !== $evidence->platformTradeNo
                ) {
                    throw new BusinessException(
                        '订单已成功，不能覆盖原收款事实',
                        ApiResponseConstant::CONFLICT,
                    );
                }
                // 重复确认只核对原责任，不按本次勾选值改变已提交的通知安排。
                $this->assertNotification($biz, $pay);
                $this->operations->record(
                    $payNo,
                    $actor->adminId,
                    $actor->requestId,
                    $actor->reason,
                    'manual_confirmation_replayed',
                    $before,
                    $before,
                    $proof,
                );
                return $pay;
            }
            if (
                !in_array(
                    $before,
                    [
                        TradeConstant::ORDER_STATUS_CREATED,
                        TradeConstant::ORDER_STATUS_PAYING,
                        TradeConstant::ORDER_STATUS_FAILED,
                        TradeConstant::ORDER_STATUS_CLOSED,
                        TradeConstant::ORDER_STATUS_TIMEOUT,
                    ],
                    true,
                )
            ) {
                throw new RuntimeException('未知支付状态');
            }
            $changes = [
                'status' => TradeConstant::ORDER_STATUS_SUCCESS,
                'confirmation_source' => TradeConstant::CONFIRMATION_MANUAL,
                'paid_at' => $proof['paid_at'],
                'channel_trade_no' => $evidence->platformTradeNo,
                'received_amount' => $evidence->receivedAmount,
            ];
            $this->payOrders->saveLifecycle($payNo, $before, $changes, $time);
            $this->bizOrders->saveLifecycle(
                $biz['biz_no'],
                (int) $biz['status'],
                [
                    'status' => TradeConstant::ORDER_STATUS_SUCCESS,
                    'paid_at' => $proof['paid_at'],
                ],
                $time,
            );
            $confirmedBiz =
                $this->bizOrders->find($biz['biz_no']) ??
                throw new RuntimeException('确认业务单不可读取');
            $confirmedPay =
                $this->payOrders->find($payNo) ?? throw new RuntimeException('确认支付单不可读取');
            $this->notifications->createPaySuccess(
                $confirmedBiz,
                $confirmedPay,
                $time,
                $notifyMerchant,
            );
            $this->operations->record(
                $payNo,
                $actor->adminId,
                $actor->requestId,
                $actor->reason,
                'manual_receipt_confirmed',
                $before,
                TradeConstant::ORDER_STATUS_SUCCESS,
                $proof,
            );
            return $confirmedPay;
        };
        return $this->confirmTransaction($target, null, $evidence->platformTradeNo, $operation);
    }

    /**
     * 本地关闭和原因审计一起提交；关闭时间在管理员、业务、支付及范围锁取得后读取。
     * 成功不能关闭，重复关闭保留原时间，原二维码不因本地状态失去收款能力。
     */
    public function closeLocally(string $payNo, AdminActionContext $actor): PayOrder
    {
        $target =
            $this->payOrders->find($payNo) ??
            throw new BusinessException('支付单不存在', ApiResponseConstant::NOT_FOUND);
        return $this->transaction(function () use ($target, $payNo, $actor): PayOrder {
            $this->assertAdmin($actor);
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($payNo);
            $this->assertOrderLink($biz, $pay);
            $before = (int) $pay['status'];
            if ($before === TradeConstant::ORDER_STATUS_CLOSED) {
                $this->operations->record(
                    $payNo,
                    $actor->adminId,
                    $actor->requestId,
                    $actor->reason,
                    'local_close_replayed',
                    $before,
                    $before,
                    ['close_semantics' => 'local_only'],
                );
                return $pay;
            }
            if (
                !in_array(
                    $before,
                    [TradeConstant::ORDER_STATUS_CREATED, TradeConstant::ORDER_STATUS_PAYING],
                    true,
                )
            ) {
                throw new BusinessException(
                    '当前订单状态不能本地关闭',
                    ApiResponseConstant::CONFLICT,
                );
            }
            $this->scopes->lock($pay['receipt_scope_key']);
            $time = $this->clock->now()->format('Y-m-d H:i:s');
            $this->payOrders->saveLifecycle(
                $payNo,
                $before,
                ['status' => TradeConstant::ORDER_STATUS_CLOSED, 'closed_at' => $time],
                $time,
            );
            $this->bizOrders->saveLifecycle(
                $biz['biz_no'],
                (int) $biz['status'],
                ['status' => TradeConstant::ORDER_STATUS_CLOSED, 'closed_at' => $time],
                $time,
            );
            $this->operations->record(
                $payNo,
                $actor->adminId,
                $actor->requestId,
                $actor->reason,
                'local_close',
                $before,
                TradeConstant::ORDER_STATUS_CLOSED,
                ['close_semantics' => 'local_only'],
            );
            return $this->payOrders->find($payNo) ??
                throw new RuntimeException('关闭后的支付单不可读取');
        });
    }

    /** 管理员锁位于业务单之前；无需读取全局 Session，已撤销的上下文在事务内再次拒绝。 */
    private function assertAdmin(AdminActionContext $actor): void
    {
        $admin = $this->admins->lock($actor->adminId);
        if (
            $admin === null ||
            (int) $admin['status'] !== 1 ||
            (int) $admin['session_version'] !== $actor->sessionVersion
        ) {
            throw new BusinessException('管理员会话已失效', ApiResponseConstant::UNAUTHENTICATED);
        }
    }

    /**
     * 在调用插件前保存执行身份和等待状态；重复请求在租约内复用，不能并发重调 pay。
     * 中断后由普通请求在租约到期后重新准备；沿用原支付单、配置和付款窗口。
     *
     * @param int $leaseSeconds 执行认领期限（秒），独立于付款有效期。
     * @param bool $requiresReceipt 首次认领写入，后续沿用该笔订单已冻结的确认要求。
     * @return array{execute:bool,token:?string,pay:PayOrder,retry?:bool} execute=false 时 token 为 null，不授予调用权。
     */
    public function beginExecution(
        string $payNo,
        int $leaseSeconds,
        string $requestId,
        bool $requiresReceipt,
    ): array {
        if ($leaseSeconds < 5 || $leaseSeconds > 300) {
            throw new InvalidArgumentException('支付执行认领期限越界');
        }
        $target = $this->payOrders->find($payNo) ?? throw new RuntimeException('支付单不存在');
        return $this->transaction(function () use (
            $target,
            $payNo,
            $leaseSeconds,
            $requestId,
            $requiresReceipt,
        ): array {
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($payNo);
            $this->assertOrderLink($biz, $pay);
            // 在认领事务内按取锁后的时间处理到期，不另开一次前置到期事务。
            $now = $this->clock->now();
            if ($this->expireWaiting($biz, $now, $pay)) {
                return [
                    'execute' => false,
                    'token' => null,
                    'pay' =>
                        $this->payOrders->find($payNo) ??
                        throw new RuntimeException('到期支付单不可读取'),
                ];
            }
            $before = (int) $pay['status'];
            if (
                !in_array(
                    $before,
                    [TradeConstant::ORDER_STATUS_CREATED, TradeConstant::ORDER_STATUS_PAYING],
                    true,
                )
            ) {
                return ['execute' => false, 'token' => null, 'pay' => $pay];
            }
            $time = $now->format('Y-m-d H:i:s');
            $extension = $pay['ext_json'] ?? [];
            $execution = $extension['execution'] ?? null;
            if ($execution !== null) {
                if (!is_array($execution) || !is_string($execution['lease_until'] ?? null)) {
                    throw new RuntimeException('原支付执行记录无效');
                }
                if (
                    ($execution['phase'] ?? null) === 'presented' ||
                    $execution['lease_until'] > $time
                ) {
                    return ['execute' => false, 'token' => null, 'pay' => $pay];
                }
                if (!in_array($execution['phase'] ?? null, ['claimed', 'uncertain'], true)) {
                    throw new RuntimeException('未知支付执行阶段');
                }
            } elseif (
                $pay['request_at'] !== null ||
                $before !== TradeConstant::ORDER_STATUS_CREATED
            ) {
                throw new RuntimeException('已有支付执行缺少原认领上下文');
            }
            // 重入使用首次冻结的要求。缺失时不能把旧执行降级为普通平台确认。
            if ($pay['request_at'] !== null && $pay['requires_receipt'] === null) {
                throw new RuntimeException('原支付单缺少确认要求');
            }
            $token = bin2hex(random_bytes(16));
            $extension['execution'] = [
                'token' => $token,
                'phase' => 'claimed',
                'lease_until' => $now
                    ->modify('+' . $leaseSeconds . ' seconds')
                    ->format('Y-m-d H:i:s'),
            ];
            // 首次 request_at 不因重新准备而移动；可信到账仍按首次执行及原付款窗口核对。
            $this->payOrders->saveLifecycle(
                $payNo,
                $before,
                [
                    'status' => TradeConstant::ORDER_STATUS_PAYING,
                    'request_at' => $pay['request_at'] ?? $time,
                    'requires_receipt' => $pay['requires_receipt'] ?? (int) $requiresReceipt,
                    'ext_json' => json_encode(
                        $extension,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                    ),
                ],
                $time,
            );
            if ((int) $biz['status'] === TradeConstant::ORDER_STATUS_CREATED) {
                $this->bizOrders->saveLifecycle(
                    $biz['biz_no'],
                    (int) $biz['status'],
                    ['status' => TradeConstant::ORDER_STATUS_PAYING],
                    $time,
                );
            }
            $this->operations->recordExecution(
                $payNo,
                $requestId,
                $token,
                Result::EXECUTION_CLAIMED,
                $before,
                TradeConstant::ORDER_STATUS_PAYING,
            );
            return [
                'execute' => true,
                'retry' => $execution !== null,
                'token' => $token,
                'pay' =>
                    $this->payOrders->find($payNo) ??
                    throw new RuntimeException('认领后的支付单不可读取'),
            ];
        });
    }

    /**
     * 插件调用结束后的短事务回写，原 token 不符或支付已终态时只记审计，不覆盖新执行或成功。
     * uncertain 保持 PAYING；rejected 仅由派发边界捕获确定拒绝后传入，异常文案不进入快照。
     *
     * @param string $outcome presented/uncertain/rejected 三种已分类的执行结果。
     * @param string|null $channelOrderNo 已通过 PaymentResult 校验的平台订单号。
     * @param string|null $channelTradeNo 可选稳定交易号，确认时必须由到账证据再次提供。
     * @param array{pay_page:string,pay_type:string,pay_product:string,pay_action:string,pay_params:array<string,mixed>}|null $presentation 派发入口已完成通用结构校验；只有 presented 允许并要求公开材料。
     * @return PayOrder 当前持久状态；不能直接用插件结果构造 HTTP 支付成功。
     */
    public function finishExecution(
        string $payNo,
        string $token,
        string $outcome,
        ?array $presentation,
        string $requestId,
        ?string $channelOrderNo = null,
        ?string $channelTradeNo = null,
    ): PayOrder {
        if (
            !in_array($outcome, ['presented', 'uncertain', 'rejected'], true) ||
            ($outcome === 'presented') !== ($presentation !== null) ||
            ($outcome !== 'presented' && ($channelOrderNo !== null || $channelTradeNo !== null))
        ) {
            throw new InvalidArgumentException('支付执行回写合同不一致');
        }
        $target = $this->payOrders->find($payNo) ?? throw new RuntimeException('支付单不存在');
        return $this->transaction(function () use (
            $target,
            $payNo,
            $token,
            $outcome,
            $presentation,
            $requestId,
            $channelOrderNo,
            $channelTradeNo,
        ): PayOrder {
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($payNo);
            $this->assertOrderLink($biz, $pay);
            $now = $this->clock->now();
            if ($this->expireWaiting($biz, $now, $pay)) {
                $pay =
                    $this->payOrders->find($payNo) ??
                    throw new RuntimeException('到期支付单不可读取');
            }
            $before = (int) $pay['status'];
            $extension = $pay['ext_json'] ?? [];
            $execution = $extension['execution'] ?? [];
            if (
                !is_string($execution['token'] ?? null) ||
                !hash_equals($execution['token'], $token)
            ) {
                $this->operations->recordExecution(
                    $payNo,
                    $requestId,
                    $token,
                    Result::STALE_EXECUTION_RESULT,
                    $before,
                    $before,
                );
                return $pay;
            }
            if (
                $before !== TradeConstant::ORDER_STATUS_PAYING ||
                ($execution['phase'] ?? null) !== 'claimed'
            ) {
                $this->operations->recordExecution(
                    $payNo,
                    $requestId,
                    $token,
                    Result::EXECUTION_RESULT_NOT_APPLICABLE,
                    $before,
                    $before,
                );
                return $pay;
            }
            $time = $now->format('Y-m-d H:i:s');
            if (
                !is_string($execution['lease_until'] ?? null) ||
                $execution['lease_until'] <= $time
            ) {
                $this->operations->recordExecution(
                    $payNo,
                    $requestId,
                    $token,
                    Result::EXPIRED_EXECUTION_RESULT,
                    $before,
                    $before,
                );
                return $pay;
            }
            $extension['execution']['phase'] = $outcome;
            // 待付引用不占用真实流水唯一索引，也不作为已收款证据返回给商户。
            if ($channelTradeNo !== null) {
                $extension['execution']['expected_trade_no'] = $channelTradeNo;
            }
            $changes = [
                'ext_json' => json_encode($extension, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];
            if ($presentation !== null) {
                $changes['presentation_json'] = json_encode(
                    $presentation,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                );
            }
            if ($channelOrderNo !== null) {
                if (
                    $pay['channel_order_no'] !== null &&
                    $pay['channel_order_no'] !== $channelOrderNo
                ) {
                    throw new UnexpectedValueException('插件重放返回了不同的平台订单');
                }
                $changes['channel_order_no'] = $channelOrderNo;
            }
            if ($outcome === 'rejected') {
                $this->scopes->lock($pay['receipt_scope_key']);
                $changes += ['status' => TradeConstant::ORDER_STATUS_FAILED, 'failed_at' => $time];
                $this->bizOrders->saveLifecycle(
                    $biz['biz_no'],
                    (int) $biz['status'],
                    ['status' => TradeConstant::ORDER_STATUS_FAILED, 'failed_at' => $time],
                    $time,
                );
            }
            $this->payOrders->saveLifecycle($payNo, $before, $changes, $time);
            $this->operations->recordExecution(
                $payNo,
                $requestId,
                $token,
                match ($outcome) {
                    'presented' => Result::EXECUTION_PRESENTED,
                    'uncertain' => Result::EXECUTION_UNCERTAIN,
                    'rejected' => Result::EXECUTION_REJECTED,
                },
                $before,
                (int) ($changes['status'] ?? $before),
            );
            return $this->payOrders->find($payNo) ??
                throw new RuntimeException('执行回写后的支付单不可读取');
        });
    }

    /**
     * 插件定位后按 Biz → Pay → Scope 取锁。其他订单只做普通读取，由唯一键处理跨范围竞争。
     * 事件身份、双单成功、回调历史和通知责任一起提交，未匹配的流水不入库。
     * 保留通知上下文中的接收时间，锁内确定最终渠道订单号并读取状态更新时间。
     * @param PayOrder $target 回调入口已读取的目标，仅用于定位锁；交易事实仍取锁内的新读数。
     * @return array{pay_no:?string,matched:bool,reason:string}
     */
    public function confirmReceipt(
        PayOrder $target,
        PaymentConfirmation $result,
        ChannelNotifyContext $context,
        array $notification,
    ): array {
        $ignore = static fn(string $reason): array => [
            'pay_no' => null,
            'matched' => false,
            'reason' => $reason,
        ];
        if ($result->eventKey === null || $target['pay_no'] !== $result->payNo) {
            throw new InvalidArgumentException('到账证据与目标支付单不一致');
        }
        $received = $context->receivedAt->format('Y-m-d H:i:s');
        // 来源认证由入口和插件完成；最终确认仍必须具有合理时间及事务内的金额、归属证据。
        if ($result->paidAt > $received) {
            return $ignore('insufficient_receipt_evidence');
        }
        $operation = function () use (
            $result,
            $context,
            $received,
            $notification,
            $target,
            $ignore,
        ): array {
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($target['pay_no']);
            $scope = $this->scopes->lock($pay['receipt_scope_key']);
            $this->assertOrderLink($biz, $pay);
            $payNo = $pay['pay_no'];
            $time = $this->clock->now()->format('Y-m-d H:i:s');
            if (
                $pay['channel_id'] !== $context->channelId ||
                $pay['receipt_scope_key'] !== $context->scopeKey ||
                $scope['pay_type_id'] !== $pay['pay_type_id'] ||
                $scope['api_config_id'] !== $context->configurationId ||
                ($pay['ext_json']['pay_type'] ?? null) !== $result->payType ||
                $pay['plugin_code'] !== $context->pluginCode
            ) {
                return $ignore('receipt_context_mismatch');
            }
            // 受理号可能刚由下单请求写入。每次事务（含重试）都以锁内原单补缺，摘要和写入共用同一编号。
            $event = new ReceiptEvent(
                $context->scopeKey,
                $context->configurationVersion,
                $result->payType,
                $result->eventKey,
                $result->receivedAmount,
                $result->paidAt,
                $result->channelTradeNo,
                $result->orderReference($pay['channel_order_no']),
                $context->pluginCode,
                $context->pluginVersion,
                $context->configurationId,
                $payNo,
                $result->orderAmount,
            );
            if (
                ($pay['channel_order_no'] !== null && $pay['channel_order_no'] !== $event->channelOrderNo) ||
                !$this->matchesTradeNo($pay, $event->platformTradeNo)
            ) {
                return $ignore('channel_reference_conflict');
            }
            if ($event->orderAmount !== (int) $biz['order_amount']) {
                return $ignore('receipt_value_mismatch');
            }
            // 本单重报先核对稳定摘要。事件键改变时，仅同一非空真实交易号可证明是同一笔。
            $before = (int) $pay['status'];
            $confirmed = $before === TradeConstant::ORDER_STATUS_SUCCESS;
            $digest = $event->digest();
            if ($pay['event_key'] === $event->eventKey) {
                if (!hash_equals($pay['receipt_digest'], $digest) ||
                    $pay->receivedAmount() !== $event->receivedAmount ||
                    $pay['channel_trade_no'] !== $event->platformTradeNo) {
                    return $ignore('event_content_conflict');
                }
                $this->assertNotification($biz, $pay);
                return $this->recordReceipt($pay, Result::CONFIRMATION_REPLAYED, $notification);
            }
            // 取范围锁后再读已提交归属；绝不反向锁住另一张支付单。
            foreach ($this->payOrders->consumedReceipts(
                $event->pluginCode,
                [$event->eventKey],
                $event->platformTradeNo === null ? [] : [$event->platformTradeNo],
            ) as $owner) {
                if ($owner['pay_no'] !== $payNo) {
                    return $ignore('platform_trade_already_consumed');
                }
            }
            if ($confirmed) {
                if ($event->platformTradeNo === null ||
                    $pay['channel_trade_no'] !== $event->platformTradeNo ||
                    $pay->receivedAmount() !== $event->receivedAmount) {
                    return $ignore('additional_receipt');
                }
                $this->assertNotification($biz, $pay);
                if ($pay['event_key'] !== null) {
                    return $this->recordReceipt($pay, Result::CONFIRMATION_REPLAYED, $notification);
                }
                if ((int) $pay['confirmation_source'] !== TradeConstant::CONFIRMATION_MANUAL) {
                    return $ignore('additional_receipt');
                }
                $reason = Result::MANUAL_EVIDENCE_SUPPLEMENTED;
            } else {
                if ($event->receivedAmount !== (int) $pay['pay_amount']) {
                    return $ignore('receipt_value_mismatch');
                }
                if (!in_array($before, [
                    TradeConstant::ORDER_STATUS_CREATED,
                    TradeConstant::ORDER_STATUS_PAYING,
                    TradeConstant::ORDER_STATUS_CLOSED,
                    TradeConstant::ORDER_STATUS_TIMEOUT,
                ], true)) {
                    return $ignore('receipt_after_definitive_failure');
                }
                if ($pay['request_at'] === null || $pay['requires_receipt'] === null) {
                    return $ignore('execution_not_started');
                }
                // 付款窗口由插件按来源精度核对，迟到送达不能延长原窗口。
                $late = in_array($before, [
                    TradeConstant::ORDER_STATUS_CLOSED, TradeConstant::ORDER_STATUS_TIMEOUT,
                ], true) || $received > $pay['expire_at'];
                $reason = $late ? Result::LATE_DELIVERY_CONFIRMED : Result::RECEIPT_CONFIRMED;
            }

            $ext = $pay['ext_json'];
            $ext['receipt'] = [
                'received_at' => $received,
                'reason_code' => $reason,
                'source_reference' => $event->sourceReference(),
            ];
            if ($confirmed && $pay['paid_at'] !== $event->paidAt) {
                $ext['receipt']['source_paid_at'] = $event->paidAt;
            }
            $changes = [
                'event_key' => $event->eventKey,
                'receipt_digest' => $digest,
                'channel_order_no' => $event->channelOrderNo,
                'ext_json' => json_encode($ext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];
            if (!$confirmed) {
                $changes += [
                    'status' => TradeConstant::ORDER_STATUS_SUCCESS,
                    'confirmation_source' => TradeConstant::CONFIRMATION_RECEIPT,
                    'channel_trade_no' => $event->platformTradeNo,
                    'received_amount' => $event->receivedAmount,
                    'paid_at' => $event->paidAt,
                ];
            }
            $this->payOrders->saveLifecycle($payNo, $before, $changes, $time);
            $saved = $this->payOrders->find($payNo) ?? throw new RuntimeException('支付单不可读取');
            if (!$confirmed) {
                $this->bizOrders->saveLifecycle(
                    $biz['biz_no'],
                    (int) $biz['status'],
                    ['status' => TradeConstant::ORDER_STATUS_SUCCESS, 'paid_at' => $event->paidAt],
                    $time,
                );
                $confirmedBiz = $this->bizOrders->find($biz['biz_no']) ??
                    throw new RuntimeException('成功业务单不可读取');
                $this->notifications->createPaySuccess($confirmedBiz, $saved, $time);
            }
            return $this->recordReceipt($saved, $reason, $notification, $before);
        };
        return $this->confirmTransaction($target, $result->eventKey, $result->channelTradeNo, $operation);
    }

    /**
     * 已验签的平台订单确认；入口完成标准字段检查，锁内重新核对原单及配置归属。
     * 不生成到账流水，不以平台受理/浏览器回跳代替成功；重复通知只核验原通知责任。
     *
     * @return array{pay_no:string,matched:true,reason:string}
     */
    public function confirmPayment(
        PayOrder $target,
        PaymentConfirmation $result,
        ChannelNotifyContext $context,
        array $notification,
    ): array {
        $operation = function () use (
            $target,
            $result,
            $context,
            $notification,
        ): array {
            $biz = $this->bizOrders->lock($target['biz_no']);
            $pay = $this->payOrders->lock($target['pay_no']);
            $scope = $this->scopes->lock($pay['receipt_scope_key']);
            $this->assertOrderLink($biz, $pay);
            $revision = $pay->channelRevision;
            $channelOrderNo = $result->orderReference($pay['channel_order_no']);
            $before = (int) $pay['status'];
            if (
                $pay['pay_no'] !== $result->payNo ||
                ($context->payNo !== null && $pay['pay_no'] !== $context->payNo) ||
                $pay['channel_id'] !== $context->channelId ||
                $pay['plugin_code'] !== $context->pluginCode ||
                $pay['receipt_scope_key'] !== $context->scopeKey ||
                $scope['pay_type_id'] !== $pay['pay_type_id'] ||
                $scope['api_config_id'] !== $context->configurationId ||
                $revision === null ||
                $revision['api_config_id'] !== $context->configurationId ||
                (int) $revision['config_version'] !== $context->configurationVersion ||
                ($pay['ext_json']['pay_type'] ?? null) !== $result->payType ||
                $context->payType !== $result->payType ||
                $result->orderAmount !== (int) $biz['order_amount'] ||
                $result->receivedAmount !== $result->orderAmount ||
                // 只允许原单明确接受无流水确认，回调不能降级交易证据。
                $pay['requires_receipt'] !== 0 ||
                $result->eventKey !== null ||
                $pay['event_key'] !== null ||
                !$this->matchesTradeNo($pay, $result->channelTradeNo) ||
                ($pay['channel_order_no'] !== null &&
                    $pay['channel_order_no'] !== $channelOrderNo)
            ) {
                throw new BusinessException(
                    '平台通知与订单金额或归属不一致',
                    ApiResponseConstant::FORBIDDEN,
                );
            }
            // 有真实交易号时，跨支付单核对其唯一性。
            if (
                $result->channelTradeNo !== null &&
                $this->payOrders->hasSuccessfulTrade(
                    $pay['plugin_code'],
                    $result->channelTradeNo,
                    $pay['pay_no'],
                )
            ) {
                throw new BusinessException(
                    '该真实交易号已用于其他成功订单',
                    ApiResponseConstant::CONFLICT,
                );
            }
            $time = $this->clock->now()->format('Y-m-d H:i:s');
            if ($before === TradeConstant::ORDER_STATUS_SUCCESS) {
                if (
                    $pay['channel_order_no'] !== $channelOrderNo ||
                    $pay['channel_trade_no'] !== $result->channelTradeNo ||
                    $pay->receivedAmount() !== $result->receivedAmount
                ) {
                    throw new BusinessException(
                        '重复通知与已确认交易不一致',
                        ApiResponseConstant::CONFLICT,
                    );
                }
                $this->assertNotification($biz, $pay);
                $reason = Result::CONFIRMATION_REPLAYED;
            } else {
                if (
                    !in_array(
                        $before,
                        [
                            TradeConstant::ORDER_STATUS_CREATED,
                            TradeConstant::ORDER_STATUS_PAYING,
                            TradeConstant::ORDER_STATUS_CLOSED,
                            TradeConstant::ORDER_STATUS_TIMEOUT,
                        ],
                        true,
                    ) ||
                    $pay['request_at'] === null ||
                    (int) $pay['pay_amount'] !== $result->orderAmount
                ) {
                    throw new BusinessException(
                        '当前订单不能接受平台成功确认',
                        ApiResponseConstant::CONFLICT,
                    );
                }
                // 插件须返回时间；来源缺失时使用本次接收时间，重报保留首次确认时间。
                // 本地关闭/超时不证明上游未支付，验签成功的原单仍可确认。
                $paidAt = $result->paidAt;
                if (
                    $paidAt < $pay['created_at'] ||
                    $paidAt > $context->receivedAt->format('Y-m-d H:i:s')
                ) {
                    throw new BusinessException(
                        '平台付款时间不在合理范围',
                        ApiResponseConstant::CONFLICT,
                    );
                }
                $this->payOrders->saveLifecycle(
                    $pay['pay_no'],
                    $before,
                    [
                        'status' => TradeConstant::ORDER_STATUS_SUCCESS,
                        'confirmation_source' => TradeConstant::CONFIRMATION_RECEIPT,
                        'channel_order_no' => $channelOrderNo,
                        'channel_trade_no' => $result->channelTradeNo,
                        'paid_at' => $paidAt,
                        'received_amount' => $result->receivedAmount,
                    ],
                    $time,
                );
                $this->bizOrders->saveLifecycle(
                    $biz['biz_no'],
                    (int) $biz['status'],
                    [
                        'status' => TradeConstant::ORDER_STATUS_SUCCESS,
                        'paid_at' => $paidAt,
                    ],
                    $time,
                );
                $confirmedBiz =
                    $this->bizOrders->find($biz['biz_no']) ??
                    throw new RuntimeException('成功业务单不可读取');
                $confirmedPay =
                    $this->payOrders->find($pay['pay_no']) ??
                    throw new RuntimeException('成功支付单不可读取');
                $this->notifications->createPaySuccess($confirmedBiz, $confirmedPay, $time);
                $reason = Result::RECEIPT_CONFIRMED;
            }
            $this->logs->record(
                [
                    'channel_id' => $context->channelId,
                    'plugin_code' => $context->pluginCode,
                    'pay_no' => $pay['pay_no'],
                    'event_key' => null,
                    'amount' => $result->receivedAmount,
                    'paid_at' =>
                        $before === TradeConstant::ORDER_STATUS_SUCCESS ? $pay['paid_at'] : $paidAt,
                    'result_status' =>
                        $reason === Result::CONFIRMATION_REPLAYED
                            ? Result::CALLBACK_REPLAYED
                            : Result::CALLBACK_CONFIRMED,
                    'result_code' => $reason,
                    'summary' => ['before_status' => $before],
                ] + $notification,
            );
            return [
                'pay_no' => $pay['pay_no'],
                'matched' => true,
                'reason' => $reason,
            ];
        };
        return $this->confirmTransaction($target, null, $result->channelTradeNo, $operation);
    }

    /**
     * 到期扫描只结束本地等待；成功及其他终态不降级，未建立支付单的业务需求也能到期。
     * 仍保留原付款窗口和准备快照，可信窗口内的迟到事件可随后补正确认。
     *
     * @return bool 本次是否实际推进了 TIMEOUT。
     */
    public function expire(string $bizNo): bool
    {
        return $this->transaction(function () use ($bizNo): bool {
            $biz = $this->bizOrders->lock($bizNo);
            return $this->expireWaiting($biz, $this->clock->now());
        });
    }

    /**
     * 调用方已在本事务锁定 BizOrder；认领/回写和定时扫描共用到期转换，不在事务中嵌套 expire。
     * 传入的支付单须在本事务中刚加锁并通过 assertOrderLink，期间没有修改；复用该模型，不重复读锁。
     * 独立到期入口未传支付单时，仍按业务→支付→范围锁顺序读取并核验。
     *
     * @param PayOrder|null $lockedPay 同一事务内已锁定并核验的支付单；不得传入扫描或上轮读取的模型。
     */
    private function expireWaiting(
        BizOrder $biz,
        DateTimeImmutable $now,
        ?PayOrder $lockedPay = null,
    ): bool {
        $time = $now->format('Y-m-d H:i:s');
        if (
            !in_array(
                (int) $biz['status'],
                [TradeConstant::ORDER_STATUS_CREATED, TradeConstant::ORDER_STATUS_PAYING],
                true,
            ) ||
            $biz['expire_at'] > $time
        ) {
            return false;
        }
        if ($biz['active_pay_no'] !== null) {
            $pay = $lockedPay;
            if ($pay === null) {
                $pay = $this->payOrders->lock($biz['active_pay_no']);
                $this->assertOrderLink($biz, $pay);
            }
            $this->scopes->lock($pay['receipt_scope_key']);
            $this->payOrders->saveLifecycle(
                $pay['pay_no'],
                (int) $pay['status'],
                ['status' => TradeConstant::ORDER_STATUS_TIMEOUT, 'timeout_at' => $time],
                $time,
            );
        }
        $this->bizOrders->saveLifecycle(
            $biz['biz_no'],
            (int) $biz['status'],
            ['status' => TradeConstant::ORDER_STATUS_TIMEOUT, 'timeout_at' => $time],
            $time,
        );
        return true;
    }

    /** 锁内核对建单时的稳定交易引用。未确认时不能拿预留编号代替到账证据。 */
    private function matchesTradeNo(PayOrder $pay, ?string $tradeNo): bool
    {
        $expected = $pay['channel_trade_no'] ?? $pay['ext_json']['execution']['expected_trade_no'] ?? null;
        return $expected === null || $expected === $tradeNo;
    }

    /** 统一关联不变量，不能仅凭 pay_no 属于某张表就推进另一个业务需求。 */
    private function assertOrderLink(BizOrder $biz, PayOrder $pay): void
    {
        if (
            $pay['biz_no'] !== $biz['biz_no'] ||
            $biz['active_pay_no'] !== $pay['pay_no'] ||
            (int) $biz['attempt_count'] !== 1 ||
            (int) $pay['pay_amount'] < (int) $biz['order_amount'] ||
            ($pay['event_key'] === null) !== ($pay['receipt_digest'] === null) ||
            ($pay['event_key'] !== null && (int) $pay['status'] !== TradeConstant::ORDER_STATUS_SUCCESS) ||
            (int) $biz['status'] !== (int) $pay['status']
        ) {
            throw new RuntimeException('业务单与唯一支付尝试不一致');
        }
    }

    /** 幂等不等于忽略缺失责任；旧成功必须已经具有对应的原通知，不能现场换密钥重造。 */
    private function assertNotification(BizOrder $biz, PayOrder $pay): void
    {
        $task = $this->tasks->lockByEvent(NotifyConstant::EVENT_PAY_SUCCESS, $pay['pay_no']);
        if ($biz['notify_url'] === null) {
            if ($task !== null) {
                throw new RuntimeException('未提供通知地址的订单不应存在通知任务');
            }
            return;
        }
        if (
            $task === null ||
            $task['biz_no'] !== $biz['biz_no'] ||
            $task['pay_no'] !== $pay['pay_no'] ||
            $task['credential_version_id'] !== $biz['credential_version_id']
        ) {
            throw new RuntimeException('已成功订单的原通知责任缺失或不一致');
        }
    }

    /** 回调原文属于本次投递，重报沿用首次绑定的事件、金额和来源付款时间。 */
    private function recordReceipt(
        PayOrder $pay,
        string $reason,
        array $notification,
        ?int $before = null,
    ): array {
        $receipt = $pay['ext_json']['receipt'] ?? [];
        if (!isset($receipt['received_at']) || $pay['receipt_digest'] === null || $pay->receivedAmount() === null) {
            throw new RuntimeException('已绑定的到账证据不完整');
        }
        $this->logs->record([
            'pay_no' => $pay['pay_no'],
            'event_key' => $pay['event_key'],
            'amount' => $pay->receivedAmount(),
            'paid_at' => $receipt['source_paid_at'] ?? $pay['paid_at'],
            'result_status' => $reason === Result::CONFIRMATION_REPLAYED
                ? Result::CALLBACK_REPLAYED
                : Result::CALLBACK_CONFIRMED,
            'result_code' => $reason,
            'summary' => $before === null ? [] : ['before_status' => $before],
        ] + $notification);
        return ['pay_no' => $pay['pay_no'], 'matched' => true, 'reason' => $reason];
    }

    /**
     * 仅处理收款身份的唯一冲突。事务已回滚，按已提交的归属判断，不吞其他数据库错误。
     * 同单重报只重新进入锁内幂等核对，闭包内没有平台请求。
     * @template T
     * @param callable():T $operation
     * @return T
     */
    private function confirmTransaction(
        PayOrder $target,
        ?string $eventKey,
        ?string $tradeNo,
        callable $operation,
    ): mixed {
        try {
            return $this->transactionRetry($operation);
        } catch (DatabaseException|PDOException $error) {
            $info = $error instanceof DatabaseException
                ? $error->getData()['PDO Error Info'] ?? []
                : $error->errorInfo;
            $driver = (int) ($info['Driver Error Code'] ?? $info[1] ?? 0);
            $message = (string) ($info['Driver Error Message'] ?? $info[2] ?? '');
            if ($driver !== 1062 ||
                !preg_match('/for key [\'\x60](?:[^\'\x60]+\.)?uk_pay_plugin_(event|trade)[\'\x60]\s*$/iD', $message)) {
                throw $error;
            }
            $owners = $this->payOrders->consumedReceipts(
                $target['plugin_code'],
                $eventKey === null ? [] : [$eventKey],
                $tradeNo === null ? [] : [$tradeNo],
            );
            if ($owners === []) {
                throw $error;
            }
            foreach ($owners as $owner) {
                if ($owner['pay_no'] !== $target['pay_no']) {
                    throw new BusinessException('收款凭证已用于其他订单', ApiResponseConstant::CONFLICT);
                }
            }
            return $this->transaction($operation);
        }
    }
}
