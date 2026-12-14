<?php
declare(strict_types=1);

namespace app\common\payment;

use InvalidArgumentException;
use app\common\base\BasePayment;
use app\common\constant\ApiResponseConstant;
use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\dto\payment\RefundRequest;
use app\common\dto\payment\RefundResult;
use app\common\interface\PaymentInterface;
use app\common\interface\PaymentOrderInterface;
use app\common\sdk\epay\EpayV1Client;
use app\common\sdk\epay\EpayV1Signer;
use app\common\util\Clock;
use app\common\util\HttpTargetPolicy;
use app\common\util\Money;
use app\exception\BusinessException;
use app\exception\PaymentDefinitiveException;
use app\exception\PaymentUncertainException;
use app\exception\ReceiptMessageException;
use app\exception\UnsupportedPaymentOperationException;
use think\Request;
use think\Response;
use think\Validate;

/** 通过易支付 V1 对接第三方平台；只处理 API 和签名通知，不参加手机监听或账单采集。 */
final class EpayV1Payment extends BasePayment implements PaymentInterface
{
    protected array $paymentInfo = [
        'code' => 'epay_v1',
        'name' => '易支付 V1',
        'version' => '1.0.0',
        'pay_types' => ['alipay', 'wxpay'],
        'description' =>
            '填写第三方易支付 V1 平台的网关、商户 PID 和 KEY。默认使用 submit.php 页面支付，也可选择 mapi.php 接口下单。平台须能访问本系统回调地址。退款需先在第三方商户后台开启接口退款。',
        'config_schema' => [
            [
                'type' => 'input',
                'field' => 'gateway',
                'title' => '第三方网关地址',
                'validate' => [0 => 'require', 1 => 'url', 'max' => 2048],
                'placeholder' => 'https://pay.example.com/',
                'help' =>
                    '填写站点根地址或安装子目录，不填写 submit.php、mapi.php、api.php 或查询参数。',
            ],
            [
                'type' => 'input',
                'field' => 'pid',
                'title' => '第三方商户 PID',
                'validate' => [0 => 'require', 'regex' => '/^[1-9][0-9]{0,19}$/D'],
            ],
            [
                'type' => 'input',
                'field' => 'key',
                'title' => '第三方商户 KEY',
                'validate' => [0 => 'require', 1 => 'string', 'max' => 256],
                'secret' => true,
            ],
            [
                'type' => 'select',
                'field' => 'pay_method',
                'title' => '下单方式',
                'options' => [
                    ['value' => 'submit', 'label' => '页面支付（submit.php）'],
                    ['value' => 'mapi', 'label' => 'API 下单（mapi.php）'],
                ],
                'validate' => [0 => 'require', 'in' => ['submit', 'mapi']],
                'value' => 'submit',
                'help' =>
                    '默认进入第三方收银台付款；选择 mapi 时，由本站请求第三方接口取得付款信息。',
            ],
        ],
    ];

    public function __construct(
        private readonly EpayV1Client $client,
        private readonly EpayV1Signer $signer,
        private readonly Clock $clock,
    ) {}

    public function requiresReceipt(): bool
    {
        return false;
    }

    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult
    {
        $method = $this->getConfig('pay_method');
        if (!in_array($method, ['submit', 'mapi'], true)) {
            throw new PaymentDefinitiveException('第三方下单方式无效');
        }
        // 首次 mapi 可能已在上游建单。再次准备只查原单，不能用重复下单的拒绝覆盖原结果。
        if ($method === 'mapi' && $order->isRetry) {
            return $this->recoverPayment($order);
        }
        $parameters = [
            'pid' => $this->configuration['pid'],
            'type' => $order->payType,
            'out_trade_no' => $order->payNo,
            'notify_url' => $order->notifyUrl,
            // 回到本地收银台继续查询；浏览器回跳不确认成功，也不绕过原商户通知责任。
            'return_url' => $order->returnUrl,
            // 建单入口已按协议截断并冻结商品名；转发时使用原单值。
            'name' => $order->subject,
            'money' => Money::format($order->orderAmount),
            'sign_type' => 'MD5',
        ];
        if ($method === 'submit') {
            $parameters['sign'] = $this->signer->sign($parameters, $this->configuration['key']);
            // 只生成原单的浏览器链接；没有上游受理号时不使用本地号占位。
            $url =
                EpayV1Client::gateway($this->configuration['gateway']) .
                'submit.php?' .
                http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
            return $this->pendingResult($order, 'submit', null, [
                'pay_page' => 'jump',
                'pay_params' => ['url' => $url],
            ]);
        }
        $parameters['clientip'] = $order->clientIp;
        $parameters['device'] = $order->device;
        $parameters['sign'] = $this->signer->sign($parameters, $this->configuration['key']);
        $data = $this->client->request($this->configuration['gateway'], 'mapi.php', $parameters);
        if ($data['code'] !== 1) {
            throw new PaymentDefinitiveException($this->responseError($data));
        }
        if (!$this->reference($data['trade_no'] ?? null)) {
            throw new PaymentUncertainException('第三方下单响应缺少平台订单号');
        }
        $materials = array_filter(
            [
                'payurl' => $data['payurl'] ?? null,
                'qrcode' => $data['qrcode'] ?? null,
                'urlscheme' => $data['urlscheme'] ?? null,
            ],
            static fn(mixed $value): bool => $value !== null && $value !== '',
        );
        // 上游可以同时返回多种材料；沿用 V2 优先顺序，仅消费并校验首个非空材料。
        if ($materials === [] || !is_string(reset($materials))) {
            throw new PaymentUncertainException('第三方下单响应的付款材料无效');
        }
        $kind = array_key_first($materials);
        $value = $materials[$kind];
        if ($kind === 'qrcode') {
            if (strlen($value) > 2331 || !mb_check_encoding($value, 'UTF-8')) {
                throw new PaymentUncertainException('第三方返回的二维码内容超限或编码无效');
            }
            $presentation = [
                'pay_page' => 'page',
                'pay_params' => ['_page' => 'receiptQrcode', 'qrcode_content' => $value],
            ];
        } else {
            try {
                if ($kind === 'payurl') {
                    HttpTargetPolicy::uri($value, HttpTargetPolicy::MAX_REQUEST_URL_LENGTH);
                } elseif (
                    strlen($value) > 16384 ||
                    preg_match('/[\x00-\x20\x7f]/', $value) ||
                    !in_array(
                        parse_url($value, PHP_URL_SCHEME),
                        ['alipay', 'alipays', 'weixin'],
                        true,
                    )
                ) {
                    throw new InvalidArgumentException('唤起地址无效');
                }
            } catch (BusinessException | InvalidArgumentException) {
                throw new PaymentUncertainException('第三方返回的付款地址无效');
            }
            $presentation = ['pay_page' => 'jump', 'pay_params' => ['url' => $value]];
        }
        return $this->pendingResult($order, 'mapi', $data['trade_no'], $presentation);
    }

    /**
     * 两种准备方式共用标准 pending 结果；仅上游实际返回订单号时记录，材料不代表已付款。
     *
     * @param array{pay_page:string,pay_params:array<string,mixed>} $presentation 公开付款材料。
     */
    private function pendingResult(
        PaymentRequest $order,
        string $action,
        ?string $channelOrderNo,
        array $presentation,
    ): PaymentResult {
        return PaymentResult::pending(
            $order->payNo, $order->payType, 'epay_v1', $action, $presentation, $channelOrderNo,
        );
    }

    private function recoverPayment(PaymentRequest $order): PaymentResult
    {
        try {
            $result = $this->query([
                'pay_no' => $order->payNo,
                'pay_type' => $order->payType,
                'order_amount' => $order->orderAmount,
            ]);
        } catch (BusinessException) {
            throw new PaymentUncertainException('第三方查单未能核实原付款，保留原单');
        }
        if ($result['status'] !== 'success') {
            throw new PaymentUncertainException('上游订单尚未支付，等待原单确认');
        }
        return PaymentResult::success(new PaymentConfirmation(
            payNo: $result['pay_no'],
            payType: $result['pay_type'],
            orderAmount: $result['order_amount'],
            receivedAmount: $result['received_amount'],
            paidAt: $result['paid_at'],
            channelOrderNo: $result['chan_order_no'],
            channelTradeNo: null,
            eventKey: null,
            raw: $result['raw'],
        ));
    }

    /** 按本地支付号查原平台订单；查询失败只表示状态未知，不作为付款被拒绝的证据。 */
    public function query(array $order): array
    {
        $data = $this->client->request(
            $this->configuration['gateway'],
            'api.php',
            [
                'act' => 'order',
                'pid' => $this->configuration['pid'],
                'key' => $this->configuration['key'],
                'out_trade_no' => $order['pay_no'],
            ],
            true,
        );
        if ($data['code'] !== 1) {
            throw new PaymentUncertainException($this->responseError($data));
        }
        if (
            ($data['out_trade_no'] ?? null) !== $order['pay_no'] ||
            (string) ($data['pid'] ?? '') !== $this->configuration['pid'] ||
            !in_array($data['status'] ?? null, [0, 1, '0', '1'], true)
        ) {
            throw new PaymentUncertainException('第三方查询响应的订单身份或状态无效');
        }
        $amount = $this->validatedAmount($data);
        if ($data['type'] !== $order['pay_type'] || $amount !== $order['order_amount']) {
            throw new PaymentUncertainException('第三方查询响应与原订单金额或方式不一致');
        }
        $paid = (int) $data['status'] === 1;
        $paidAt = $this->clock->now()->format('Y-m-d H:i:s');
        if ($paid && isset($data['endtime']) && $data['endtime'] !== '') {
            if (
                !(new Validate())
                    ->rule(['endtime' => ['require', 'dateFormat' => 'Y-m-d H:i:s']])
                    ->check($data)
            ) {
                throw new PaymentUncertainException('第三方查询响应的付款时间无效');
            }
            $paidAt = $data['endtime'];
        }
        return [
            'status' => $paid ? 'success' : 'pending',
            'pay_no' => $data['out_trade_no'],
            'pay_type' => $data['type'],
            'order_amount' => $amount,
            'received_amount' => $paid ? $amount : null,
            'paid_at' => $paid ? $paidAt : null,
            'chan_order_no' => $data['trade_no'],
            'chan_trade_no' => null,
            'event_key' => null,
            // 查单只保留证明支付所需的响应字段，避免附带账号资料或其他扩展。
            'raw' => array_intersect_key($data, array_flip([
                'code', 'pid', 'trade_no', 'out_trade_no', 'type', 'money', 'status', 'endtime',
            ])),
        ];
    }

    /**
     * 按 V1 将 act 放在 URL、凭证及退款参数放在 POST 表单。
     * 平台未提供退款请求幂等号；公共退款认领保留，网络未知时不得自动再次调用。
     */
    public function refund(RefundRequest $order): RefundResult
    {
        $data = $this->client->request($this->configuration['gateway'], 'api.php?act=refund', [
            'pid' => $this->configuration['pid'],
            'key' => $this->configuration['key'],
            'out_trade_no' => $order->payNo,
            'money' => Money::format($order->refundAmount),
        ]);
        // V1 成功码仍为 0。MPAY 的非成功响应可额外说明处理中或未知，不能释放这部分额度。
        $status = $data['code'] === 0 ? 'success' : match ($data['refund_status'] ?? null) {
            0, '0' => 'pending',
            3, '3' => 'unknown',
            default => throw new PaymentDefinitiveException($this->responseError($data)),
        };
        // 上游编号是可选引用。保留字符串前导零，JSON 整数转成十进制文本。
        $number = $data['refund_no'] ?? null;
        if (is_int($number)) {
            $number = (string) $number;
        }
        if (is_string($number) && trim($number) === '') {
            $number = null;
        }
        if ($number !== null && !is_string($number)) {
            throw new PaymentUncertainException('第三方退款编号格式无效');
        }
        return new RefundResult($order->refundNo, $order->payNo, $order->refundAmount, $status, $number);
    }

    /** GET 使用实际 URL 的 query，避开伪静态注入参数；POST 只读表单，不合并两种输入。 */
    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array
    {
        if (!($payload instanceof Request)) {
            throw new UnsupportedPaymentOperationException();
        }
        $request = $payload;
        if ($request->isGet()) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
        } elseif ($request->isPost()) {
            $parameters = $request->post();
        } else {
            throw new ReceiptMessageException('invalid_envelope');
        }
        foreach ($parameters as $value) {
            if (!is_string($value)) {
                throw new ReceiptMessageException('invalid_envelope');
            }
        }
        if (!$this->signer->verify($parameters, $this->configuration['key'])) {
            throw new ReceiptMessageException('authentication_failed');
        }
        if (
            ($parameters['pid'] ?? null) !== $this->configuration['pid'] ||
            ($parameters['trade_status'] ?? null) !== 'TRADE_SUCCESS' ||
            (isset($context['pay_no']) &&
                ($parameters['out_trade_no'] ?? null) !== $context['pay_no'])
        ) {
            throw new BusinessException(
                '第三方通知的商户、订单或支付状态不一致',
                ApiResponseConstant::FORBIDDEN,
            );
        }
        // 平台受理订单号不冒充真实交易流水号，协议无付款时间时取本次接收时间。
        $amount = $this->validatedAmount($parameters);
        return [new PaymentConfirmation(
            payNo: $parameters['out_trade_no'],
            orderAmount: $amount,
            receivedAmount: $amount,
            payType: $parameters['type'],
            channelOrderNo: $parameters['trade_no'],
            channelTradeNo: null,
            paidAt: $context['received_at'],
            eventKey: null,
            raw: $parameters,
        )];
    }

    /** 平台要求原样纯文本，避免 Accept: application/json 把 success 编码为带引号的 JSON。 */
    public function notifySuccess(): Response
    {
        return response('success', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function notifyFail(string $message): Response
    {
        return response('fail', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** 查单与回调共用平台字段核验，待付查单不会生成支付成功证据。 */
    private function validatedAmount(array $data): int
    {
        $valid = (new Validate())
            ->rule([
                'out_trade_no' => ['require', 'string', 'regex' => '/^P[0-9]{19}$/D'],
                'type' => ['require', 'string', 'in' => $this->getEnabledPayTypes()],
                'money' => ['require', 'string'],
            ])
            ->check($data);
        if (!$valid || !$this->reference($data['trade_no'] ?? null)) {
            throw new BusinessException('第三方订单字段无效', ApiResponseConstant::BAD_REQUEST);
        }
        try {
            $amount = Money::parse($data['money']);
        } catch (InvalidArgumentException) {
            throw new BusinessException('第三方订单金额格式无效', ApiResponseConstant::BAD_REQUEST);
        }
        if ($amount < 1) {
            throw new BusinessException(
                '第三方订单金额必须大于零',
                ApiResponseConstant::BAD_REQUEST,
            );
        }
        return $amount;
    }

    private function reference(mixed $value): bool
    {
        return is_string($value) &&
            $value !== '' &&
            strlen($value) <= 128 &&
            mb_check_encoding($value, 'UTF-8') &&
            !preg_match('/[\x00-\x20\x7f]/', $value);
    }

    /** 共用平台错误的脱敏和长度限制；异常类别由当前动作决定。 */
    private function responseError(array $data): string
    {
        $message = is_string($data['msg'] ?? null) ? $data['msg'] : '请求未成功';
        $message = str_replace($this->configuration['key'], '[已隐藏]', $message);
        return '第三方平台：' . mb_strcut($message, 0, 512, 'UTF-8');
    }
}
