<?php
declare(strict_types=1);

namespace app\service\payment\receipt;

use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;
use app\common\base\BaseService;
use app\common\constant\ApiResponseConstant;
use app\common\constant\PaymentResultCode as Result;
use app\common\constant\TradeConstant;
use app\common\dto\payment\PaymentConfirmation;
use app\common\interface\PaymentInterface;
use app\common\interface\ReceiptCollectorInterface;
use app\common\util\Clock;
use app\common\util\SafeLogger;
use app\exception\BusinessException;
use app\exception\ReceiptCollectionException;
use app\exception\ReceiptMessageException;
use app\exception\UnsupportedPaymentOperationException;
use app\model\payment\PayOrder;
use app\repository\payment\config\PaymentCatalogRepository;
use app\repository\payment\config\PaymentChannelRepository;
use app\repository\payment\config\PaymentPluginConfRepository;
use app\repository\payment\trade\PayCallbackLogRepository;
use app\repository\payment\trade\PayOrderRepository;
use app\service\payment\config\PaymentChannelRevisionService;
use app\service\payment\order\PayOrderLifecycleService;
use app\service\payment\plugin\PaymentOrderService;
use app\service\payment\plugin\PaymentPluginFactoryService;
use app\service\payment\plugin\PaymentPluginNotifyResultValidator;
use app\service\system\runtime\RuntimeStatusService;
use think\Request;
use think\Response;
use think\db\exception\DbException;

/**
 * 消息/采集入口共用的回调编排：插件定位及解析 → 服务校验 → 生命周期提交订单及通知责任。
 * 有 event_key 的结果核对并绑定真实流水；普通平台订单确认不制造流水。原文仅由插件 raw 提供。
 * 来源验签由平台适配器完成，不能把本服务的方法暴露成匿名内部到账接口。
 */
final class PayOrderCallbackService extends BaseService
{
    public function __construct(
        private readonly PayOrderLifecycleService $lifecycle,
        private readonly PaymentChannelRepository $channels,
        private readonly PaymentPluginConfRepository $configurations,
        private readonly PaymentCatalogRepository $catalog,
        private readonly ReceiptScopeService $scopeAccess,
        private readonly PaymentPluginFactoryService $plugins,
        private readonly PayCallbackLogRepository $callbackLogs,
        private readonly Clock $clock,
        private readonly PayOrderRepository $orders,
        private readonly ReceiptRecordValidator $records,
        private readonly PaymentPluginNotifyResultValidator $results,
        private readonly SafeLogger $logger,
        private readonly PaymentChannelRevisionService $revisions,
        private readonly RuntimeStatusService $runtime,
    ) {}

    /**
     * 通道消息入口只接收原始报文和路由选择器；账号、配置和范围全部从服务器读取。
     * 插件一次完成验签、解析和定位，服务核对归属后提交匹配；协议 ACK 本身不代表订单成功。
     *
     * @return string|Response 插件协议应答原样交给控制器；不拆解或重新构造响应。
     * @throws BusinessException 未知通道或插件装配前的入口错误；插件装配后的业务拒绝由 notifyFail 应答。
     */
    public function receiveChannel(
        string $identifier,
        Request $request,
        string $requestId,
    ): string|Response {
        if (!preg_match('/^[a-f0-9]{32}$/D', $requestId)) {
            throw new InvalidArgumentException('回调请求编号无效');
        }
        if (
            !preg_match('/^(?:[1-9][0-9]{0,19}|P[0-9]{19})$/D', $identifier) ||
            strlen($request->getInput()) + strlen($request->url()) > 65536
        ) {
            throw new BusinessException('来源入口参数无效', ApiResponseConstant::BAD_REQUEST);
        }
        // 定位来源后才开始记录回调。支付号使用原单快照，不依赖当前通道。
        // 读取订单、等待配置锁之前固定接收时间，供定位、心跳和回调记录共用。
        $receivedAt = $this->clock->now();
        $pay = str_starts_with($identifier, 'P')
            ? $this->orders->find($identifier) ??
                throw new BusinessException('来源支付单不存在', ApiResponseConstant::NOT_FOUND)
            : null;
        $channel =
            $pay === null
                ? $this->channels->find($identifier) ??
                    throw new BusinessException('来源通道不存在', ApiResponseConstant::NOT_FOUND)
                : null;
        $channelId = $pay === null ? $identifier : $pay['channel_id'];
        $notification = [
            'request_id' => $requestId,
            'channel_id' => $channelId,
            'plugin_code' => $pay === null ? $channel['plugin_code'] : $pay['plugin_code'],
            'pay_no' => $pay === null ? null : $pay['pay_no'],
            'received_at' => $receivedAt->format('Y-m-d H:i:s'),
        ];
        $plugin = null;
        try {
            $context =
                $pay === null
                    ? $this->channelContext($channelId, $channel['api_config_id'], $receivedAt)
                    : $this->orderContext($pay, $receivedAt);
            $plugin = $this->plugins->initialize($context->pluginCode, $context->configuration);
            $input = [
                'channel_id' => $channelId,
                'received_at' => $context->receivedAt->format('Y-m-d H:i:s'),
            ];
            if ($context->payNo !== null) {
                $input['pay_no'] = $context->payNo;
            }
            $results = $plugin->notify(
                $request,
                $input,
                new PaymentOrderService($this->orders, $channelId, $context->pluginCode),
            );
            if (array_key_exists('listening', $results)) {
                if (!is_bool($results['listening'])) {
                    throw new UnexpectedValueException('监听状态必须为布尔值');
                }
                if ($context->payNo !== null) {
                    throw new BusinessException(
                        '监听心跳请使用通道通知地址',
                        ApiResponseConstant::BAD_REQUEST,
                    );
                }
                $this->runtime->recordListener(
                    [
                        'plugin_code' => $context->pluginCode,
                        'api_config_id' => $context->configurationId,
                        'config_version' => $context->configurationVersion,
                        'config_created_at' => $context->configurationCreatedAt,
                    ],
                    $context->receivedAt->getTimestamp(),
                    $results,
                );
                return $plugin->notifySuccess();
            }
            $texts = $this->results->validateBatch($results, $context->payNo);
        } catch (DbException | PDOException | UnsupportedPaymentOperationException $error) {
            throw $error;
        } catch (Throwable $error) {
            // 未通过入口认证的请求不写业务表，仍按插件协议应答。
            if ($error instanceof ReceiptMessageException && $error->isUnauthenticated()) {
                $this->logger->callbackRejected($notification, $error->reasonCode);
            } else {
                $this->recordFailure($notification, $error);
            }
            return $this->failureReply($plugin, $error);
        }
        if ($results === []) {
            $this->recordDiagnostic(
                $notification,
                Result::CALLBACK_IGNORED,
                Result::CHANNEL_IGNORED,
            );
        }
        $failure = null;
        foreach ($results as $result) {
            try {
                $accepted = $this->confirmResult(
                    $result,
                    $context,
                    $this->notification($context, $requestId, $texts[$result->payNo]),
                    $pay,
                );
                if (!$accepted['matched']) {
                    throw new BusinessException(
                        '通知未匹配到符合收款条件的订单',
                        ApiResponseConstant::CONFLICT,
                    );
                }
            } catch (DbException | PDOException $error) {
                if ($failure !== null && !($failure instanceof BusinessException)) {
                    $this->logger->exception($failure);
                }
                throw $error;
            } catch (BusinessException $error) {
                // 同批有程序故障时优先上抛，避免被前一笔业务拒绝掩盖。
                $failure ??= $error;
            } catch (Throwable $error) {
                if ($failure === null || $failure instanceof BusinessException) {
                    $failure = $error;
                } else {
                    $this->logger->exception($error);
                }
            }
        }
        if ($failure !== null) {
            return $this->failureReply($plugin, $failure);
        }
        return $plugin->notifySuccess();
    }

    /**
     * 本次单页响应整体匹配，先批量查询已消费事件，防止旧流水被分给新订单。
     * 校验全部结果的来源后逐笔提交；任何已提交结果由数据库唯一约束防重，不依赖缓存。
     * @param array<string,array> $channels 本次查询实际覆盖的通道版本。
     * @param array<string,array> $orders 服务读取的原单快照，不接受插件新增候选。
     * @param list<array> $records 最多 200 条归一化流水。
     * @return int 本批经生命周期确认的笔数，供监听进程汇总运行状态。
     */
    public function receiveCollected(
        ReceiptCollectorInterface $plugin,
        array $channels,
        array $orders,
        array $records,
        string $requestId,
    ): int {
        $receivedAt = $this->clock->now();
        $received = $receivedAt->format('Y-m-d H:i:s');
        $pluginCode = $plugin->getCode();
        $channelIds = array_unique(array_column($channels, 'channel_id'));
        $batchNotification = [
            'channel_id' => count($channelIds) === 1 ? reset($channelIds) : null,
            'plugin_code' => $pluginCode,
            'pay_no' => null,
            'request_id' => $requestId,
            'received_at' => $received,
        ];
        try {
            if (!array_is_list($records) || count($records) > 200) {
                throw new UnexpectedValueException('采集批次数量无效');
            }
            if ($records === []) {
                return 0;
            }
            [$batch, $manual] = $this->prepareCollectedBatch($pluginCode, $orders, $records);
            $results = $this->matchCollectedBatch(
                $pluginCode,
                $channels,
                $orders,
                array_values($batch),
                $received,
            );
            $texts = $this->validateCollectedResults($results, $batch, $manual, $received);
        } catch (DbException | PDOException $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->recordFailure($batchNotification, $error);
            throw $error;
        }
        $matched = 0;
        foreach ($results as $result) {
            $pay = $orders[$result->payNo];
            $channel = $channels[$pay['channel_revision_id']];
            $context = new ChannelNotifyContext(
                $channel['channel_id'],
                $channel['api_config_id'],
                $channel['config_version'],
                $pluginCode,
                $plugin->getVersion(),
                $channel['receipt_scope_key'],
                $pay['pay_type'],
                $channel['configuration'],
                $receivedAt,
            );
            try {
                $matched += (int) $this->confirmResult(
                    $result,
                    $context,
                    $this->notification($context, $requestId, $texts[$result->payNo]),
                )['matched'];
            } catch (DbException | PDOException $error) {
                throw $error;
            } catch (Throwable $error) {
                // 单笔拒绝已由确认入口记录，普通故障在此报告后继续下一笔。
                if (!($error instanceof BusinessException)) {
                    $this->logger->exception($error);
                }
            }
        }
        return $matched;
    }

    /**
     * 按事件键整理本批流水，批量读取已消费的事件和交易号。
     * 仅在核心保留人工补证的归属，插件收到的仍是完整的流水列表。
     *
     * @return array{array<int|string,array{record:array,consumed_pay_no:?string}>,array<int|string,string>}
     */
    private function prepareCollectedBatch(string $pluginCode, array $orders, array $records): array
    {
        $evidence = [];
        $trades = [];
        foreach ($records as $raw) {
            $record = $this->records->validateRecord($raw);
            $key = $record['event_key'];
            if (
                isset($evidence[$key]) &&
                $evidence[$key]['payload_digest'] !== $record['payload_digest']
            ) {
                throw new ReceiptCollectionException('protocol_error');
            }
            $evidence[$key] = $record;
            if ($record['trade_no'] !== null) {
                $trades[] = $record['trade_no'];
            }
        }
        $events = [];
        $usedTrades = [];
        // 已确认事件不可换绑。人工确认只有交易号时，允许同批原单按真实交易号补证。
        $manual = [];
        $consumed = $this->orders->consumedReceipts(
            $pluginCode,
            array_map('strval', array_keys($evidence)),
            $trades,
        );
        foreach ($consumed as $row) {
            if ($row['event_key'] !== null) {
                $events[$row['event_key']] = $row['pay_no'];
            }
            $trade = $row['channel_trade_no'];
            if ($trade === null) {
                continue;
            }
            if (
                $row['event_key'] === null &&
                (int) $row['confirmation_source'] === TradeConstant::CONFIRMATION_MANUAL &&
                isset($orders[$row['pay_no']])
            ) {
                $manual[$trade] = $row['pay_no'];
            } else {
                $usedTrades[$trade] = $row['pay_no'];
            }
        }
        $batch = [];
        foreach ($evidence as $key => $record) {
            $batch[$key] = [
                'record' => $record,
                'consumed_pay_no' => $events[$key] ?? $usedTrades[$record['trade_no'] ?? ''] ?? null,
            ];
        }
        return [$batch, $manual];
    }

    /**
     * 每个通道调用一次插件，传入全批候选检查跨通道歧义，只接受本通道的匹配项。
     *
     * @param list<array{record:array,consumed_pay_no:?string}> $batch
     * @return list<PaymentConfirmation>
     */
    private function matchCollectedBatch(
        string $pluginCode,
        array $channels,
        array $orders,
        array $batch,
        string $received,
    ): array {
        $results = [];
        $notifiedChannels = [];
        foreach ($channels as $channel) {
            if (isset($notifiedChannels[$channel['channel_id']])) {
                continue;
            }
            $notifiedChannels[$channel['channel_id']] = true;
            $instance = $this->plugins->initialize($pluginCode, $channel['configuration']);
            // 候选直接复用本轮调度快照，不能按流水时间扩大到调度范围以外的旧单。
            // 全部候选供插件检查跨通道歧义；context 仅定位当前通道，不传其他通道配置。
            $items = $instance->notify(
                ['records' => $batch, 'orders' => $orders],
                [
                    'channel_id' => $channel['channel_id'],
                    'received_at' => $received,
                ],
                null,
            );
            if (!array_is_list($items) || count($items) + count($results) > count($batch)) {
                throw new UnexpectedValueException('插件批量匹配结果无效');
            }
            foreach ($items as $item) {
                if (!$item instanceof PaymentConfirmation) {
                    throw new UnexpectedValueException('采集匹配结果必须是 PaymentConfirmation');
                }
                $pay = $orders[$item->payNo] ?? null;
                if (
                    ($pay['channel_id'] ?? null) !== $channel['channel_id'] ||
                    !isset($channels[$pay['channel_revision_id']])
                ) {
                    throw new UnexpectedValueException('采集通知返回当前通道以外的订单');
                }
                $results[] = $item;
            }
        }
        return $results;
    }

    /**
     * 合并各通道结果后统一查重并逐项核对原始证据，全部通过后才能开始第一笔确认。
     *
     * @param list<PaymentConfirmation> $results
     * @param array<int|string,array{record:array,consumed_pay_no:?string}> $batch
     * @param array<int|string,string> $manual 本批允许补证的交易号及其原支付单号
     * @return array<string,string> 以支付单号索引的原文
     */
    private function validateCollectedResults(
        array $results,
        array $batch,
        array $manual,
        string $received,
    ): array {
        $texts = $this->results->validateBatch($results);
        foreach ($results as $result) {
            if ($result->eventKey === null) {
                throw new UnexpectedValueException('采集匹配结果必须包含本批真实流水');
            }
            $item = $batch[$result->eventKey] ?? null;
            $record = $item['record'] ?? null;
            $trade = $result->channelTradeNo;
            if (
                $record === null ||
                $item['consumed_pay_no'] !== null ||
                ($trade !== null && isset($manual[$trade]) && $manual[$trade] !== $result->payNo) ||
                $result->payType !== $record['pay_type'] ||
                $result->receivedAmount !== $record['amount'] ||
                $result->paidAt !== ($record['paid_at'] ?? $received) ||
                $trade !== $record['trade_no'] ||
                $result->raw !== $record['raw']
            ) {
                throw new UnexpectedValueException('插件返回批次外证据、已消费流水或重复订单');
            }
        }
        return $texts;
    }

    /**
     * @internal 付款派发直接交付单笔成功证据。已认领的支付单可复用，仍须核对原文、归属和锁内交易事实。
     * @return array{pay_no:?string,matched:bool,reason:string}
     */
    public function acceptPluginResult(
        PaymentConfirmation $result,
        ChannelNotifyContext $context,
        string $requestId,
        ?PayOrder $pay = null,
    ): array {
        return $this->confirmResult(
            $result,
            $context,
            $this->notification($context, $requestId, $this->records->rawText($result->raw)),
            $pay,
        );
    }

    /**
     * 消费已经验证的结果；批次先全部验证后逐笔确认，避免再次计算相同流水摘要。
     * 归属、金额、事务和幂等处理与单条通知共用，不减少交易核对条件。
     * @return array{pay_no:?string,matched:bool,reason:string}
     */
    private function confirmResult(
        PaymentConfirmation $result,
        ChannelNotifyContext $context,
        array $notification,
        ?PayOrder $pay = null,
    ): array {
        try {
            // 支付号入口和直接确认复用已读原单。这里只用于定位，最终交易事实仍在锁内读取。
            $pay ??= $this->orders->find($result->payNo) ??
                throw new BusinessException('通知支付单不存在', ApiResponseConstant::NOT_FOUND);
            if (
                $pay['pay_no'] !== $result->payNo ||
                ($context->payNo !== null && $pay['pay_no'] !== $context->payNo)
            ) {
                throw new BusinessException(
                    '通知与入口支付单不一致',
                    ApiResponseConstant::FORBIDDEN,
                );
            }
            if (
                $pay['channel_id'] === $context->channelId &&
                $pay['plugin_code'] === $context->pluginCode
            ) {
                $notification['pay_no'] = $pay['pay_no'];
            }
            if ($result->eventKey === null) {
                return $this->lifecycle->confirmPayment(
                    $pay,
                    $result,
                    $context,
                    $notification,
                );
            }
            $revision = $pay->channelRevision;
            // 此处只核对入口授权。金额、历史实收和事件归属以生命周期锁内读取为准。
            if (
                $revision === null ||
                $revision['api_config_id'] !== $context->configurationId ||
                $pay['channel_id'] !== $context->channelId ||
                $pay['receipt_scope_key'] !== $context->scopeKey ||
                $context->payType !== $result->payType ||
                $pay['plugin_code'] !== $context->pluginCode
            ) {
                throw new BusinessException(
                    '插件通知与订单归属不一致',
                    ApiResponseConstant::FORBIDDEN,
                );
            }
            $accepted = $this->lifecycle->confirmReceipt($pay, $result, $context, $notification);
            if (!$accepted['matched']) {
                $this->recordDiagnostic(
                    $notification,
                    Result::CALLBACK_REJECTED,
                    $accepted['reason'],
                );
                $this->logConfirmationRejection($notification, $accepted['reason']);
            }
            return $accepted;
        } catch (DbException | PDOException $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->recordFailure($notification, $error);
            if ($error instanceof BusinessException) {
                $this->logConfirmationRejection($notification, 'business_rejected');
            }
            throw $error;
        }
    }

    /** 确认事务结束后只记已核对的关联号和原因，不记录候选流水。 */
    private function logConfirmationRejection(array $notification, string $reason): void
    {
        $this->logger->record('receipt.confirmation_rejected', [
            'pay_no' => $notification['pay_no'],
            'channel_id' => $notification['channel_id'],
            'plugin_code' => $notification['plugin_code'],
            'trace_no' => $notification['request_id'],
            'reason_code' => $reason,
        ], 'warning');
    }

    /** 按原支付单快照装配通知；账号换 KEY、停用或通道换插件不改变旧单验签身份。 */
    private function orderContext(PayOrder $pay, DateTimeImmutable $receivedAt): ChannelNotifyContext
    {
        $snapshot = $this->revisions->forOrder($pay);
        $channel = $snapshot['channel'];
        $payType = $pay['ext_json']['pay_type'] ?? null;
        if (!is_string($payType) || $payType !== $this->catalog->typeCode($pay['pay_type_id'])) {
            throw new RuntimeException('原支付单的通知配置快照不一致');
        }
        return new ChannelNotifyContext(
            $pay['channel_id'],
            $channel['api_config_id'],
            $snapshot['config_version'],
            $pay['plugin_code'],
            $snapshot['plugin_version'],
            $pay['receipt_scope_key'],
            $payType,
            $snapshot['configuration'],
            $receivedAt,
            $pay['pay_no'],
        );
    }

    /**
     * 配置 → 通道 → 插件 → 范围的短事务生成授权快照；停用新单通道不改已有收款来源事实。
     * 配置开关限制新业务单，不阻断已有测试/业务单的到账；当前配置归属、版本及插件验签仍须通过。
     */
    private function channelContext(
        string $channelId,
        string $configurationId,
        DateTimeImmutable $receivedAt,
    ): ChannelNotifyContext {
        return $this->transaction(function () use (
            $channelId,
            $configurationId,
            $receivedAt,
        ): ChannelNotifyContext {
            $configuration = $this->configurations->lock($configurationId);
            $channel = $this->channels->lock($channelId);
            if (
                $channel['api_config_id'] !== $configurationId ||
                $channel['plugin_code'] !== $configuration['plugin_code']
            ) {
                throw new BusinessException('来源配置不可用', ApiResponseConstant::FORBIDDEN);
            }
            $revision =
                $this->configurations->revision(
                    $configurationId,
                    (int) $configuration['config_version'],
                    true,
                ) ?? throw new RuntimeException('来源配置版本缺失');
            $definition = $this->plugins->definition($configuration['plugin_code']);
            if ($revision['config_json'] !== $configuration['config_json']) {
                throw new RuntimeException('账号配置正文不一致');
            }
            $authorized = $this->scopeAccess->current($configuration, true);
            $scope = $authorized[$channel['receipt_scope_key']] ?? null;
            if ($scope === null) {
                throw new BusinessException(
                    '该来源没有当前收款范围授权',
                    ApiResponseConstant::FORBIDDEN,
                );
            }
            $payType = $this->catalog->typeCode($scope['pay_type_id']);
            if (!in_array($payType, $definition->payTypes, true)) {
                throw new BusinessException(
                    '该来源没有当前收款范围授权',
                    ApiResponseConstant::FORBIDDEN,
                );
            }
            return new ChannelNotifyContext(
                $channelId,
                $configurationId,
                (int) $configuration['config_version'],
                $definition->code,
                $definition->version,
                $channel['receipt_scope_key'],
                $payType,
                $configuration['config_json'],
                $receivedAt,
                configurationCreatedAt: $configuration['created_at'],
            );
        });
    }

    /** 复用结果校验时编码的匹配项原文；不重建报文，也不读取整个 HTTP/采集批次代替它。 */
    private function notification(
        ChannelNotifyContext $context,
        string $requestId,
        string $text,
    ): array {
        return [
            'channel_id' => $context->channelId,
            'plugin_code' => $context->pluginCode,
            'pay_no' => $context->payNo,
            'request_id' => $requestId,
            'received_at' => $context->receivedAt->format('Y-m-d H:i:s'),
            'payload_digest' => hash('sha256', $text),
            'payload_text' => $text,
        ];
    }

    private function recordFailure(array $notification, Throwable $error): void
    {
        $business = $error instanceof BusinessException;
        $this->recordDiagnostic(
            $notification,
            $business ? Result::CALLBACK_REJECTED : Result::CALLBACK_FAULT,
            $business ? Result::CHANNEL_REJECTED : Result::CHANNEL_FAULT,
            $business ? $error->getMessage() : '处理异常，请通过请求编号查询技术日志',
        );
    }

    /** 失败事务已回滚后写一次元数据；未匹配的金额、时间和正文由仓储统一拒绝保存。 */
    private function recordDiagnostic(
        array $notification,
        int $status,
        string $reason,
        ?string $message = null,
    ): void {
        $this->transaction(
            fn() => $this->callbackLogs->record(
                [
                    'result_status' => $status,
                    'result_code' => $reason,
                    'message' => $message,
                ] + $notification,
            ),
        );
    }

    private function failureReply(?PaymentInterface $plugin, Throwable $error): string|Response
    {
        if (
            $plugin !== null &&
            $error instanceof BusinessException &&
            !($error instanceof UnsupportedPaymentOperationException)
        ) {
            return $plugin->notifyFail($error->getMessage());
        }
        throw $error;
    }
}
