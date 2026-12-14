<?php
declare(strict_types=1);

namespace app\common\dto\payment;

use InvalidArgumentException;
use app\common\validation\PaymentTypeCode;

/** 下单只能交付待付材料或一条付款证据。明确拒绝、未知结果沿用插件异常。 */
final readonly class PaymentResult
{
    public const IDENTIFIER = '/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D';

    private function __construct(
        public string $payNo,
        public string $payType,
        public ?PaymentConfirmation $confirmation,
        public ?string $product = null,
        public ?string $action = null,
        public ?array $presentation = null,
        public ?string $channelOrderNo = null,
        public ?string $channelTradeNo = null,
    ) {}

    /**
     * presentation 只含公开的 pay_page 和 pay_params。
     * channelOrderNo 为平台订单引用。channelTradeNo 仅接受上游已明确的稳定交易号，
     * 待付阶段只作核对依据，临时预支付编号由插件保存在私有数据中。
     */
    public static function pending(
        string $payNo,
        string $payType,
        string $product,
        string $action,
        array $presentation,
        ?string $channelOrderNo = null,
        ?string $channelTradeNo = null,
    ): self {
        if (trim($payNo) === '' || strlen($payNo) > 64 || !PaymentTypeCode::valid($payType) ||
            !preg_match(self::IDENTIFIER, $product) || !preg_match(self::IDENTIFIER, $action)) {
            throw new InvalidArgumentException('待付订单或产品动作标识无效');
        }
        // 此时尚未确认，不能把预先取得的流水号固化为平台订单号。
        $channelOrderNo = $channelOrderNo === '' ? null : $channelOrderNo;
        foreach ([$channelOrderNo, $channelTradeNo] as $reference) {
            if ($reference !== null &&
                (trim($reference) === '' || strlen($reference) > 128 || !mb_check_encoding($reference, 'UTF-8'))) {
                throw new InvalidArgumentException('待付渠道编号无效');
            }
        }
        return new self(
            $payNo, $payType, null, $product, $action, $presentation, $channelOrderNo, $channelTradeNo,
        );
    }

    public static function success(PaymentConfirmation $confirmation): self
    {
        return new self($confirmation->payNo, $confirmation->payType, $confirmation);
    }
}
