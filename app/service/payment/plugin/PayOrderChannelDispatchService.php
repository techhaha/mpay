<?php
declare(strict_types=1);

namespace app\service\payment\plugin;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use app\common\constant\PaymentResultCode as Result;
use app\common\constant\TradeConstant;
use app\common\dto\payment\PaymentRequest;
use app\common\util\Clock;
use app\common\util\Money;
use app\common\util\SafeLogger;
use app\common\validation\PluginConfigValidator;
use app\exception\PaymentDefinitiveException;
use app\exception\PaymentUncertainException;
use app\model\payment\PayOrder;
use app\repository\payment\config\PaymentChannelRepository;
use app\repository\payment\trade\BizOrderRepository;
use app\repository\payment\trade\PayOrderRepository;
use app\service\file\FileAssetService;
use app\service\payment\config\PaymentChannelRevisionService;
use app\service\payment\order\PayOrderLifecycleService;
use app\service\payment\receipt\ChannelNotifyContext;
use app\service\payment\receipt\PayOrderCallbackService;
use think\Config;

/**
 * 按支付单冻结版本装配原插件，在持久执行标记之后、数据库事务之外调用 pay。
 * 只保存标准公开材料；可信成功事实进入统一回调编排，不由插件直接改成功状态。
 */
final class PayOrderChannelDispatchService
{
    public function __construct(
        private readonly PayOrderRepository $payOrders,
        private readonly BizOrderRepository $business,
        private readonly PaymentChannelRepository $channels,
        private readonly PaymentChannelRevisionService $revisions,
        private readonly PaymentPluginFactoryService $plugins,
        private readonly PayOrderLifecycleService $lifecycle,
        private readonly PayOrderCallbackService $callbacks,
        private readonly FileAssetService $files,
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly SafeLogger $logger,
    ) {}

    /**
     * 重复调用复用已有材料或等待原执行；未完成的准备可在执行租约到期后由普通请求重新发起。
     * 未预期异常在记录不确定状态后原样抛出，不能吞掉程序故障后报告正常付款材料。
     *
     * @return PayOrder 持久状态，仅供内部映射；调用者不能直接序列化完整模型。
     */
    public function dispatch(string $payNo, DateTimeImmutable $now, string $requestId): PayOrder
    {
        $pay = $this->payOrders->find($payNo) ?? throw new RuntimeException('支付单不存在');
        if (
            !in_array(
                (int) $pay['status'],
                [TradeConstant::ORDER_STATUS_CREATED, TradeConstant::ORDER_STATUS_PAYING],
                true,
            )
        ) {
            return $pay;
        }
        $time = $now->format('Y-m-d H:i:s');
        if ($pay['expire_at'] <= $time) {
            $this->lifecycle->expire($pay['biz_no']);
            return $this->payOrders->find($payNo) ??
                throw new RuntimeException('到期后的支付单不可读取');
        }
        $execution = $pay['ext_json']['execution'] ?? null;
        if (
            is_array($execution) &&
            (($execution['phase'] ?? null) === 'presented' ||
                (is_string($execution['lease_until'] ?? null) && $execution['lease_until'] > $time))
        ) {
            // 已展示或原执行仍在处理中时直接复用，避免刷新依赖重新读取配置或重读二维码文件。
            return $pay;
        }
        $definition = $this->plugins->definition($pay['plugin_code']);
        // 材料和配置加载失败发生在认领之前，不制造“已调用外部平台”的错误事实。
        $biz = $pay->bizOrder;
        if ($biz === null || $biz['active_pay_no'] !== $payNo) {
            throw new RuntimeException('支付单的业务关联失效');
        }
        $snapshot = $this->revisions->forOrder($pay);
        $payType = $pay['ext_json']['pay_type'] ?? null;
        $orderAmount = (int) $biz['order_amount'];
        Money::assertPaymentAmounts($orderAmount, (int) $pay['pay_amount']);
        if (!is_string($payType) || !in_array($payType, $definition->payTypes, true)) {
            throw new RuntimeException('插件实现与原订单来源合同不一致');
        }
        // 只解析当前条件下使用的上传材料，不修改保存配置；回调和退款不依赖图片文件。
        $assets = [];
        foreach ($definition->configSchema as $field) {
            if (
                $field['type'] === 'upload' &&
                PluginConfigValidator::isVisible($field, $snapshot['configuration'])
            ) {
                $asset = $snapshot['configuration'][$field['field']] ?? '';
                if (!is_string($asset)) {
                    throw new RuntimeException('插件上传材料字段必须为字符串');
                }
                $assets[$field['field']] = $this->files->publicImagePath(
                    $asset === '' ? null : $asset,
                );
            }
        }
        $plugin = $this->plugins->initialize($pay['plugin_code'], $snapshot['configuration']);
        // 通用对接参数由服务从原业务单生成；插件不需要为取商品名或回跳凭证查询业务表。
        $notifyUrl = (string) url('/api/pay/' . $payNo . '/notify')
            ->suffix(false)
            ->domain(true)
            ->root('');
        // 本站身份在路径中，第三方追加的协议 query 不覆盖业务号或访问凭证。
        $returnUrl = (string) url('cashier.pay', [
            'biz_no' => $biz['biz_no'],
            'token' => $biz['ext_json']['cashier_token'],
        ])
            ->suffix(false)
            ->domain(true)
            ->root('');
        $lease = $this->config->get('payment.execution_lease_seconds', 30);
        if (!is_int($lease)) {
            throw new RuntimeException('执行认领期限必须为整数秒');
        }
        // 保留执行认领，串行化普通请求；中断后仍使用原支付单、配置及付款窗口重新准备。
        $claim = $this->lifecycle->beginExecution(
            $payNo,
            $lease,
            $requestId,
            $pay['requires_receipt'] === null ? $plugin->requiresReceipt() : (bool) $pay['requires_receipt'],
        );
        if (!$claim['execute']) {
            return $claim['pay'];
        }
        $token = $claim['token'];
        try {
            // 生命周期的认领事务已经提交；任何 SDK 网络请求均发生在此边界之外。
            $order = new PaymentRequest(
                payNo: $payNo,
                bizNo: $pay['biz_no'],
                channelId: $pay['channel_id'],
                payType: $payType,
                orderAmount: $orderAmount,
                subject: $biz['subject'],
                expireAt: $claim['pay']['expire_at'],
                notifyUrl: $notifyUrl,
                returnUrl: $returnUrl,
                clientIp: $biz['client_ip'],
                device: $pay['ext_json']['device'] ?? 'pc',
                submitType: $biz['ext_json']['submit_type'] ?? '',
                assets: $assets,
                pluginData: $claim['pay']['plugin_json'] ?? [],
                isRetry: $claim['retry'],
            );
            $access = new PaymentOrderService(
                $this->payOrders, $order->channelId, $pay['plugin_code'], $order, $token,
                $this->business, $this->channels, $this->clock,
            );
            $result = $plugin->pay($order, $access);
            if ($result->payNo !== $payNo || $result->payType !== $payType) {
                throw new UnexpectedValueException('插件结果与当前支付单或支付方式不一致');
            }
            if ($result->confirmation !== null) {
                // 原文校验和确认属于本次执行。被拒绝的证据不能据此将原交易判为失败。
                $callback = new ChannelNotifyContext(
                    $pay['channel_id'],
                    $snapshot['channel']['api_config_id'],
                    $snapshot['config_version'],
                    $pay['plugin_code'],
                    $snapshot['plugin_version'],
                    $pay['receipt_scope_key'],
                    $payType,
                    $snapshot['configuration'],
                    $this->clock->now(),
                    $payNo,
                );
                $accepted = $this->callbacks->acceptPluginResult(
                    $result->confirmation, $callback, $requestId, $claim['pay'],
                );
                if (!$accepted['matched']) {
                    throw new PaymentUncertainException('插件付款证据未通过原订单核对');
                }
                return $this->payOrders->find($payNo) ?? throw new RuntimeException('确认后支付单不可读取');
            }
            $presentation = PaymentPluginPayResultValidator::pending($result);
        } catch (PaymentDefinitiveException | PaymentUncertainException $exception) {
            // 仅 pay() 尚未返回结果时的明确拒绝可以推进失败。
            $rejected = !isset($result) && $exception instanceof PaymentDefinitiveException;
            // 插件/SDK 先脱敏，日志复用既有截断；这里只记录本次调用诊断，最终状态仍由生命周期核对。
            $this->logger->record(
                'payment.execution_error',
                [
                    'pay_no' => $payNo,
                    'channel_id' => $pay['channel_id'],
                    'plugin_code' => $pay['plugin_code'],
                    'trace_no' => $requestId,
                    'reason_code' => $rejected
                        ? Result::EXECUTION_REJECTED
                        : Result::EXECUTION_UNCERTAIN,
                    'error_message' => $exception->getMessage(),
                ],
                'warning',
            );
            return $this->lifecycle->finishExecution(
                $payNo,
                $token,
                $rejected ? 'rejected' : 'uncertain',
                null,
                $requestId,
            );
        } catch (Throwable $exception) {
            $this->lifecycle->finishExecution($payNo, $token, 'uncertain', null, $requestId);
            throw $exception;
        }
        return $this->lifecycle->finishExecution(
            $payNo,
            $token,
            'presented',
            $presentation,
            $requestId,
            $result->channelOrderNo,
            $result->channelTradeNo,
        );
    }
}
