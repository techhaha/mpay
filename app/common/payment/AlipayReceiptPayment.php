<?php

declare(strict_types=1);

namespace app\common\payment;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use app\common\base\BasePayment;
use app\common\constant\ApiResponseConstant;
use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\interface\PaymentInterface;
use app\common\interface\PaymentOrderInterface;
use app\common\util\Clock;
use app\common\util\Money;
use app\common\validation\SmsForwarderValidator;
use app\exception\BusinessException;
use app\exception\ReceiptMessageException;
use app\exception\UnsupportedPaymentOperationException;
use think\Request;
use think\Response;

/** 支付宝手机监听：本类集中配置、通知模板及字段转换，标准订单处理复用服务调用链。 */
final class AlipayReceiptPayment extends BasePayment implements PaymentInterface
{
    /** @var array<string,mixed> 随代码交付的元信息和配置字段列表，不含实际账号秘密。 */
    protected array $paymentInfo = [
        'code' => 'alipay_receipt',
        'name' => '支付宝手机收款监听',
        'version' => '1.0.0',
        'pay_types' => ['alipay'],
        'config_schema' => [
            [
                'type' => 'select',
                'field' => 'receipt_match_mode',
                'title' => '匹配方式',
                'options' => [
                    ['value' => 'amount', 'label' => '按金额识别'],
                    ['value' => 'remark', 'label' => '按备注识别'],
                ],
                'validate' => [0 => 'require', 'in' => ['amount', 'remark']],
                'value' => 'amount',
            ],
            [
                'type' => 'number',
                'field' => 'receipt_valid_seconds',
                'title' => '付款有效期（秒）',
                'validate' => [0 => 'require', 'between' => [1, 86400]],
                'value' => 300,
            ],
            [
                'type' => 'number',
                'field' => 'amount_offset_max',
                'title' => '金额偏移上限（分）',
                'validate' => [0 => 'require', 'between' => [0, 99]],
                'value' => 99,
                'visible_when' => ['field' => 'receipt_match_mode', 'value' => 'amount'],
                'help' => '用于区分本通道内的待付订单；0 表示不增加金额。',
            ],
            [
                'type' => 'textarea',
                'field' => 'receipt_qrcode_content',
                'title' => '收款码内容',
                'value' => '',
                'validate' => [
                    0 => 'string',
                    'regex' => '/^[\s\S]{0,2331}$/D',
                    'requireWithout' => 'receipt_qrcode_image',
                ],
                'help' => '填写二维码解码后的文本，或上传收款码图片。',
            ],
            [
                'type' => 'upload',
                'field' => 'receipt_qrcode_image',
                'title' => '收款码图片',
                'value' => '',
                'help' => '支持 PNG、JPEG、WebP 图片，最大 2 MiB。',
                'validate' => [
                    0 => 'string',
                    'regex' => '/^(?:[1-9][0-9]{0,19})?$/D',
                    'requireWithout' => 'receipt_qrcode_content',
                ],
            ],
            [
                'type' => 'input',
                'field' => 'sms_forwarder_secret',
                'title' => '通知密钥',
                'validate' => [0 => 'require', 1 => 'string', 'length' => [6, 32]],
                'secret' => true,
                'help' => '6～32 个字符，建议使用 16～32 位随机文本；与通知工具填写相同的值。',
            ],
            [
                'type' => 'number',
                'field' => 'sms_forwarder_time_tolerance',
                'title' => '通知时间容差（秒）',
                'validate' => [0 => 'require', 'between' => [5, 30]],
                'value' => 30,
                'help' =>
                    '通知请求时间与服务器接收时间允许的最大偏差，默认 30 秒；请保持设备自动校时，不影响付款有效期。',
            ],
        ],
    ];

    public function __construct(
        private readonly Clock $clock,
        private readonly SmsForwarderValidator $notificationValidator,
    ) {}

    public function requiresReceipt(): bool
    {
        return true;
    }

    /** 按当前通道准备识别值并生成静态码材料；事务提交后返回 pending，不推进交易成功。 */
    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult
    {
        $meta = $this->prepareReceipt($order, $access);
        return PaymentResult::pending(
            $order->payNo,
            $order->payType,
            'alipay_qrcode',
            'display_qrcode',
            [
                'pay_page' => 'page',
                'pay_params' => [
                    '_page' => 'receiptQrcode',
                    'qrcode_content' => $this->getConfig('receipt_qrcode_content') ?: null,
                    'qrcode_image_url' => $order->assets['receipt_qrcode_image'] ?? null,
                    'instruction' => $meta['match_mode'] === 'remark' ? 'manual_remark' : 'scan',
                    'remark' => $meta['remark'],
                ],
            ],
        );
    }

    /** 插件在核心提供的通道锁内分配识别值，重入只使用原单快照。 */
    private function prepareReceipt(PaymentRequest $order, PaymentOrderInterface $access): array
    {
        $prepared = $access->prepare(function (iterable $pending, DateTimeImmutable $now) use ($order): array {
            $expiresAt = min(
                $order->expireAt,
                $now
                    ->modify('+' . $this->getConfig('receipt_valid_seconds', 300) . ' seconds')
                    ->format('Y-m-d H:i:s'),
            );
            $original = $order->orderAmount;
            $mode = $this->getConfig('receipt_match_mode', 'amount');
            if (!in_array($mode, ['amount', 'remark'], true)) {
                throw new BusinessException(
                    '收款匹配方式无效',
                    ApiResponseConstant::VALIDATION_FAILED,
                );
            }
            $amounts = [];
            $amountMode = [];
            $remarks = [];
            foreach ($pending as $other) {
                // 同通道其他实现只公开占用金额，不能解释其私有字段。
                $meta = $this->receiptMeta($other);
                $amounts[$other['pay_amount']] = true;
                if ($meta === null || $meta['match_mode'] === 'amount') {
                    $amountMode[$other['pay_amount']] = true;
                } else {
                    $remarks[$meta['remark']] = true;
                }
            }
            $amount = $original;
            $remark = null;
            if ($mode === 'remark') {
                // 切换模式后仍尊重旧单：金额识别单不能与新备注单同额产生歧义。
                if (isset($amountMode[$original])) {
                    throw new BusinessException(
                        '该金额仍有待付款的金额识别订单，请稍后重试',
                        ApiResponseConstant::CONFLICT,
                    );
                }
                $start = random_int(1000, 9999);
                for ($offset = 0; $offset < 9000; $offset++) {
                    $candidate = (string) (1000 + (($start - 1000 + $offset) % 9000));
                    if (!isset($remarks[$candidate])) {
                        $remark = $candidate;
                        break;
                    }
                }
                if ($remark === null) {
                    throw new BusinessException(
                        '当前通道付款备注已用尽',
                        ApiResponseConstant::SERVICE_UNAVAILABLE,
                    );
                }
            } else {
                $upper = min(
                    Money::MAX_CENTS,
                    $original + (int) $this->getConfig('amount_offset_max', 99),
                );
                while ($amount <= $upper && isset($amounts[$amount])) {
                    $amount++;
                }
                if ($amount > $upper) {
                    throw new BusinessException(
                        '当前通道识别金额已用尽',
                        ApiResponseConstant::SERVICE_UNAVAILABLE,
                    );
                }
            }
            return [
                'pay_amount' => $amount,
                'expire_at' => $expiresAt,
                'plugin_data' => ['match_mode' => $mode, 'remark' => $remark],
            ];
        });
        return $this->receiptMeta([
            'order_amount' => $order->orderAmount,
            'pay_amount' => $prepared['pay_amount'],
            'plugin_data' => $prepared['plugin_data'],
        ]) ?? throw new RuntimeException('收款准备快照缺失');
    }

    /** 金额取标准快照，识别方式及备注由插件解释。 */
    private function receiptMeta(array $pay): ?array
    {
        if ($pay['plugin_data'] === []) {
            return null;
        }
        $meta = [
            'order_amount' => $pay['order_amount'],
            'pay_amount' => $pay['pay_amount'],
        ] + $pay['plugin_data'];
        if (
            !in_array($meta['match_mode'] ?? null, ['amount', 'remark'], true) ||
            !array_key_exists('remark', $meta) ||
            ($meta['match_mode'] === 'remark' &&
                (!is_string($meta['remark']) ||
                    !preg_match('/^[0-9]{4}$/D', $meta['remark']) ||
                    $meta['pay_amount'] !== $meta['order_amount'])) ||
            ($meta['match_mode'] === 'amount' && $meta['remark'] !== null)
        ) {
            throw new RuntimeException('收款准备快照不完整');
        }
        return $meta;
    }

    /** 交付已认证、已匹配的一条证据，最终由核心确认到账。 */
    private function receiptResult(
        array $pay,
        array $record,
        array $raw,
        string $receivedAt,
    ): PaymentConfirmation {
        return new PaymentConfirmation(
            payNo: $pay['pay_no'],
            orderAmount: $pay['order_amount'],
            channelOrderNo: $record['trade_no'] ?? ($pay['channel_order_no'] ?? $record['event_key']),
            channelTradeNo: $record['trade_no'],
            payType: $record['pay_type'],
            receivedAmount: $record['amount'],
            paidAt: $record['paid_at'] ?? ($pay['paid_at'] ?? $receivedAt),
            eventKey: $record['event_key'],
            raw: $raw,
        );
    }

    /**
     * 手机通知按当前通道的识别值定位，只有一个待付候选时才选择；重复流水返回原订单。
     *
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     */
    private function locateReceipt(array $record, PaymentOrderInterface $access, string $receivedAt): array
    {
        $known = $access->successfulForEvent($record['event_key']);
        if ($known !== null) {
            return $known;
        }
        $candidates = [];
        foreach (
            $access->receiptCandidates(
                $record['amount'],
                $record['paid_at'] ?? $receivedAt,
            )
            as $pay
        ) {
            $meta = $this->receiptMeta($pay);
            if (
                $meta !== null &&
                $meta['pay_amount'] === $record['amount'] &&
                ($meta['match_mode'] === 'amount' || $meta['remark'] === $record['remark'])
            ) {
                $candidates[] = $pay;
                if (count($candidates) > 1) {
                    break;
                }
            }
        }
        if (count($candidates) !== 1) {
            throw new BusinessException(
                '收款消息未定位到唯一支付单',
                ApiResponseConstant::CONFLICT,
            );
        }
        return $candidates[0];
    }

    /** 静态码没有上游订单可撤销；结果仅供服务结束本地等待。 */
    public function close(array $order): array
    {
        return [
            'status' => 'closed',
            'pay_no' => $order['pay_no'],
            'close_semantics' => 'local_only',
        ];
    }

    /** 监听工具按纯文本 200 判断成功；仅由服务在交易确认完成后调用。 */
    public function notifySuccess(): string|Response
    {
        return '200';
    }

    /** 业务失败由正文 400 和公开原因表达；字符串应答交由框架输出。 */
    public function notifyFail(string $message): string|Response
    {
        return '400：' . mb_strcut($message, 0, 4000, 'UTF-8');
    }

    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array
    {
        if (!($payload instanceof Request) || $access === null) {
            throw new UnsupportedPaymentOperationException();
        }
        $record = $this->receipt($payload, $context['channel_id']);
        if (array_key_exists('listening', $record)) {
            return $record;
        }
        return [
            $this->receiptResult(
                $this->locateReceipt($record, $access, $context['received_at']),
                $record,
                $payload->post(),
                $context['received_at'],
            ),
        ];
    }

    /**
     * 保持标题/正文选择和 SF 监听编号；通知发送时间仅用于认证和事件键，不当作平台付款时间。
     * SmsForwarder HMAC 不覆盖正文，平台验收仍需核对发送工具和所用通知模板。
     *
     * @return array<string,mixed> 金额为整数分；手机消息没有付款时间，由 notify 统一使用接收时间。
     * @throws ReceiptMessageException 来源、格式或金额无效；原始参数错误只在金额解析处归类。
     */
    private function receipt(Request $request, string $channelId): array
    {
        $message = $this->notificationValidator->validateInput(
            $request->post(),
            $this->getConfig('sms_forwarder_secret'),
            ['com.eg.android.AlipayGphone'],
            $this->clock->now(),
            $this->getConfig('sms_forwarder_time_tolerance'),
        );
        try {
            $content = json_decode($message['content'], true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ReceiptMessageException('invalid_message');
        }
        if (!is_array($content)) {
            throw new ReceiptMessageException('invalid_message');
        }
        $heartbeat = $this->notificationValidator->heartbeat($content, $message['from']);
        if ($heartbeat !== null) {
            return $heartbeat;
        }
        if (!is_string($content['title'] ?? null) || !is_string($content['msg'] ?? null)) {
            throw new ReceiptMessageException('invalid_message');
        }
        $text = $content['title'] === '收款通知' ? $content['msg'] : $content['title'];
        if (
            !preg_match(
                '/(?:成功收款|收款到账|收款|到账|付款)\s*[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|$)/u',
                $text,
                $amount,
                PREG_OFFSET_CAPTURE,
            )
        ) {
            throw new ReceiptMessageException('unsupported_message');
        }
        // 收支判断绑定本次金额的前缀；不因收款后的备注或营销说明出现“退款”而拒绝。
        $prefix = substr($text, 0, $amount[0][1]);
        if (
            (str_contains($amount[0][0], '到账') &&
                preg_match(
                    '/(?:退款|退回|退还|提现|转出|支出)(?:款项|金额|通知|已|成功|完成|[\s:：，,])*$/u',
                    $prefix,
                )) ||
            (str_starts_with($amount[0][0], '付款') &&
                preg_match(
                    '/(?:你|您)(?:已经|已)?(?:向|给)[^:：，,。；;\r\n]*$|(?:你|您)(?:已经|已)$/u',
                    $prefix,
                ))
        ) {
            throw new ReceiptMessageException('unsupported_message');
        }
        $remark = preg_match(
            '/(?:备注|留言|附言|付款备注|收款备注)[:：\s]*([0-9]{4})/u',
            $text,
            $code,
        )
            ? $code[1]
            : null;
        $reference =
            'SF' .
            substr(
                hash(
                    'sha256',
                    $channelId .
                        '|' .
                        $message['from'] .
                        '|' .
                        $message['timestamp'] .
                        '|' .
                        $message['content'],
                ),
                0,
                30,
            );
        try {
            $cents = Money::parse($amount[1][0]);
        } catch (InvalidArgumentException) {
            // 外部消息金额不合法属于通知拒绝，保留金额上限校验。
            throw new ReceiptMessageException('invalid_message');
        }
        return [
            'pay_type' => 'alipay',
            'event_key' => $reference,
            // 手机消息没有支付宝交易号；合成编号仅用于事件去重。
            'trade_no' => null,
            'amount' => $cents,
            'paid_at' => null,
            'remark' => $remark,
        ];
    }
}
