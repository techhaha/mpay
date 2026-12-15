<?php
declare(strict_types=1);

namespace app\common\dto\payment;

use InvalidArgumentException;
use app\common\util\Money;

/** 退款结果必须对应本次申请。结果未知不能自动重发。 */
final readonly class RefundResult
{
    public function __construct(
        public string $refundNo,
        public string $payNo,
        public int $refundAmount,
        public string $status,
        public ?string $channelRefundNo = null,
    ) {
        Money::assertPositive($refundAmount);
        if (trim($refundNo) === '' || strlen($refundNo) > 20 || trim($payNo) === '' || strlen($payNo) > 64) {
            throw new InvalidArgumentException('退款编号或原支付单号无效');
        }
        if (!in_array($status, ['success', 'pending', 'unknown', 'failed'], true)) {
            throw new InvalidArgumentException('退款结果状态无效');
        }
        if ($channelRefundNo !== null &&
            (trim($channelRefundNo) === '' || strlen($channelRefundNo) > 128 || !mb_check_encoding($channelRefundNo, 'UTF-8'))) {
            throw new InvalidArgumentException('平台退款编号无效');
        }
    }
}
