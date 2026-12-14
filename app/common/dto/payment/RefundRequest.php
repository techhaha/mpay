<?php
declare(strict_types=1);

namespace app\common\dto\payment;

use InvalidArgumentException;
use app\common\util\Money;

/** 按原通道版本发起退款。refundAmount 为本次申请金额（分）。 */
final readonly class RefundRequest
{
    public function __construct(
        public string $refundNo,
        public string $payNo,
        public string $channelId,
        public int $refundAmount,
        public ?string $channelOrderNo,
        public ?string $channelTradeNo,
        public array $pluginData,
    ) {
        Money::assertPositive($refundAmount);
        if (trim($refundNo) === '' || strlen($refundNo) > 20 || trim($payNo) === '' || strlen($payNo) > 64) {
            throw new InvalidArgumentException('退款编号或原支付单号无效');
        }
        if (!preg_match('/^[1-9][0-9]*$/D', $channelId)) {
            throw new InvalidArgumentException('退款通道编号无效');
        }
    }
}
