<?php
declare(strict_types=1);

namespace app\service\payment\plugin;

use UnexpectedValueException;
use app\common\dto\payment\PaymentConfirmation;
use app\service\payment\receipt\ReceiptRecordValidator;

/**
 * 单笔属性由 PaymentConfirmation 保证。整批通过后才允许第一笔进入确认事务。
 */
final class PaymentPluginNotifyResultValidator
{
    public function __construct(private readonly ReceiptRecordValidator $records) {}

    /**
     * @param list<PaymentConfirmation> $results
     * @return array<string,string> 按支付单号索引的单条原文。只编码一次，原对象直接传给确认服务。
     */
    public function validateBatch(array $results, ?string $payNo = null): array
    {
        if (!array_is_list($results) || count($results) > 200) {
            throw new UnexpectedValueException('插件通知必须返回最多 200 项的结果列表');
        }
        $texts = [];
        $events = [];
        $trades = [];
        foreach ($results as $result) {
            if (!$result instanceof PaymentConfirmation) {
                throw new UnexpectedValueException('插件通知结果必须是 PaymentConfirmation');
            }
            $event = $result->eventKey;
            $trade = $result->channelTradeNo;
            if (
                ($payNo !== null && $result->payNo !== $payNo) ||
                isset($texts[$result->payNo]) ||
                ($event !== null && isset($events[$event])) ||
                ($trade !== null && isset($trades[$trade]))
            ) {
                throw new UnexpectedValueException(
                    '插件通知返回重复订单、重复流水或入口以外的订单',
                );
            }
            $texts[$result->payNo] = $this->records->rawText($result->raw);
            if ($event !== null) {
                $events[$event] = true;
            }
            if ($trade !== null) {
                $trades[$trade] = true;
            }
        }
        return $texts;
    }
}
