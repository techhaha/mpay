<?php
declare(strict_types=1);

namespace app\common\dto\payment;

use DateTimeImmutable;
use InvalidArgumentException;
use app\common\util\Money;
use app\common\validation\PaymentTypeCode;

/** 插件已认证并定位的单笔付款。原价与实收分开，raw 只包含本条证据。 */
final readonly class PaymentConfirmation
{
    /** 本次明确提供的渠道订单号。缺失时优先沿用原受理号。 */
    public ?string $channelOrderNo;

    public function __construct(
        public string $payNo,
        public string $payType,
        public int $orderAmount,
        public int $receivedAmount,
        public string $paidAt,
        ?string $channelOrderNo,
        public ?string $channelTradeNo,
        public ?string $eventKey,
        public array|string $raw,
    ) {
        Money::assertPositive($orderAmount);
        Money::assertPositive($receivedAmount);
        if (trim($payNo) === '' || strlen($payNo) > 64 || !PaymentTypeCode::valid($payType)) {
            throw new InvalidArgumentException('付款确认编号或支付方式无效');
        }
        $time = str_contains($paidAt, "\0") ? false : DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $paidAt);
        if (!$time || $time->format('Y-m-d H:i:s') !== $paidAt || $paidAt[0] === '0') {
            throw new InvalidArgumentException('付款时间格式无效');
        }
        $channelOrderNo = $channelOrderNo === '' ? null : $channelOrderNo;
        if ($channelOrderNo === null && $channelTradeNo === null) {
            throw new InvalidArgumentException('付款确认缺少渠道订单引用');
        }
        foreach ([$channelOrderNo, $channelTradeNo, $eventKey] as $reference) {
            if ($reference !== null &&
                (trim($reference) === '' || strlen($reference) > 128 || !mb_check_encoding($reference, 'UTF-8'))) {
                throw new InvalidArgumentException('付款确认的渠道编号或事件键无效');
            }
        }
        $this->channelOrderNo = $channelOrderNo;
    }

    /** 确认事务使用加锁后读取的原受理号。明确提供的编号仍须核对，两处都缺失才用真实交易号补缺。 */
    public function orderReference(?string $original): string
    {
        return $this->channelOrderNo ?? $original ?? $this->channelTradeNo;
    }
}
