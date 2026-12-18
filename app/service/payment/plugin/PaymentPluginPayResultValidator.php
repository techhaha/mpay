<?php
declare(strict_types=1);

namespace app\service\payment\plugin;

use JsonException;
use UnexpectedValueException;
use app\common\dto\payment\PaymentResult;
use app\common\validation\PaymentTypeCode;
use think\Validate;

/** 核对插件返回及收银台读取的公开付款材料。成功证据不经过展示转换。 */
final class PaymentPluginPayResultValidator
{
    /** @return array<string,mixed> 只交付标准展示字段，不能夹带配置或平台原文。 */
    public static function pending(PaymentResult $payment): array
    {
        if ($payment->presentation === null) {
            throw new UnexpectedValueException('缺少待付材料');
        }
        self::checkPage($payment->presentation);
        return $payment->presentation + [
            'pay_type' => $payment->payType,
            'pay_product' => $payment->product,
            'pay_action' => $payment->action,
        ];
    }

    /** 历史快照没有经过本次 DTO 构造，读取时须另外检查支付标识。 */
    public static function presentation(array $view): array
    {
        $identifier = ['require', 'string', 'regex' => PaymentResult::IDENTIFIER];
        $rules = [
            'pay_type' => ['require', 'string', 'regex' => PaymentTypeCode::PATTERN],
            'pay_product' => $identifier,
            'pay_action' => $identifier,
        ];
        if (!(new Validate())->rule($rules)->failException(false)->check($view)) {
            throw new UnexpectedValueException('支付展示标识无效');
        }
        self::checkPage(array_diff_key($view, $rules));
        return $view;
    }

    /** 插件自行选择公开字段，禁止夹带额外顶层数据。参数允许为空数组。 */
    private static function checkPage(array $view): void
    {
        $params = $view['pay_params'] ?? null;
        if (count($view) !== 2 || !is_string($view['pay_page'] ?? null) ||
            !preg_match(PaymentResult::IDENTIFIER, $view['pay_page']) ||
            !is_array($params) || ($params !== [] && array_is_list($params))) {
            throw new UnexpectedValueException('插件支付展示结构无效');
        }
        if ($view['pay_page'] === 'page' &&
            (!is_string($params['_page'] ?? null) || !preg_match(PaymentResult::IDENTIFIER, $params['_page']))) {
            throw new UnexpectedValueException('插件支付页面参数无效');
        }
        if (array_key_exists('_details', $params)) {
            self::details($params['_details']);
        }
        // 限制为纯 JSON，禁止对象序列化副作用；深度和大小由 JSON 编码器集中检查。
        self::assertJson($params);
        try {
            $json = json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE, 32);
        } catch (JsonException $error) {
            throw new UnexpectedValueException('插件支付页面参数不是有效 JSON', 0, $error);
        }
        if (strlen($json) > 65536) {
            throw new UnexpectedValueException('插件支付页面参数超过 64 KiB');
        }
    }

    /** 插件明确公开的下单信息，不能用作到账证据。仅接受有界的标签和纯文本。 */
    public static function details(mixed $details): array
    {
        if (!is_array($details) || count($details) > 16) {
            throw new UnexpectedValueException('付款附加信息须为最多 16 个文本字段');
        }
        foreach ($details as $label => $value) {
            if (!is_string($label) || trim($label) === '' || strlen($label) > 96 ||
                !is_string($value) || strlen($value) > 1024 || !mb_check_encoding([$label, $value], 'UTF-8')) {
                throw new UnexpectedValueException('付款附加信息须为有效的文本标签和值');
            }
        }
        return $details;
    }

    /** 在遍历对象/资源前拒绝；先限制深度，也能停止循环引用的数组。 */
    private static function assertJson(mixed $value, int $depth = 0): void
    {
        if ($depth > 32 || is_object($value) || is_resource($value)) {
            throw new UnexpectedValueException('插件支付页面参数必须是有界纯 JSON');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::assertJson($item, $depth + 1);
            }
        }
    }
}
