<?php
declare(strict_types=1);

namespace app\common\dto\payment;

use DateTimeImmutable;
use InvalidArgumentException;
use app\common\util\Money;
use app\common\validation\PaymentTypeCode;

/** 单次下单的只读输入。orderAmount 为原价（分），pluginData 只含本插件在原单保存的数据。 */
final readonly class PaymentRequest
{
    public function __construct(
        public string $payNo,
        public string $bizNo,
        public string $channelId,
        public string $payType,
        public int $orderAmount,
        public string $subject,
        public string $expireAt,
        public string $notifyUrl,
        public string $returnUrl,
        public ?string $clientIp,
        public string $device,
        // 首次下单入口 page/api，与付款设备和插件选择的上游接口相互独立。
        public string $submitType,
        public array $assets,
        public array $pluginData,
        // 原支付单再次准备。插件据此选择查单或复用材料，不接触执行令牌。
        public bool $isRetry,
    ) {
        Money::assertPositive($orderAmount);
        if (trim($payNo) === '' || strlen($payNo) > 64 || trim($bizNo) === '' || strlen($bizNo) > 64 ||
            !preg_match('/^[1-9][0-9]*$/D', $channelId) || !PaymentTypeCode::valid($payType)) {
            throw new InvalidArgumentException('下单编号、通道或支付方式无效');
        }
        if (!in_array($submitType, ['page', 'api'], true)) {
            throw new InvalidArgumentException('原订单缺少有效提交来源');
        }
        $expires = str_contains($expireAt, "\0") ? false : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $expireAt);
        if (!$expires || $expires->format('Y-m-d H:i:s') !== $expireAt || $expireAt[0] === '0') {
            throw new InvalidArgumentException('付款截止时间格式无效');
        }
    }
}
