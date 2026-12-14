<?php
declare(strict_types=1);

namespace app\common\interface;

use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\dto\payment\RefundRequest;
use app\common\dto\payment\RefundResult;
use app\exception\PaymentDefinitiveException;
use app\exception\PaymentUncertainException;
use app\exception\UnsupportedPaymentOperationException;
use think\Request;
use think\Response;

/** 只传标准订单信息。执行权、锁和最终确认由核心维护。 */
interface PaymentInterface extends PayPluginInterface
{
    /** 首次执行前按原配置声明是否必须绑定流水。只读取配置，不调用平台。 */
    public function requiresReceipt(): bool;

    /**
     * submitType 表示商户入口，device 表示付款环境。插件选择上游产品，控制器负责对外响应。
     * isRetry 表示原单再次准备，不能据此假定首次请求未到达上游。
     * 待付材料和成功证据二选一。预支付令牌放入插件私有数据，不作为真实交易号。
     * @throws PaymentDefinitiveException 渠道明确拒绝。
     * @throws PaymentUncertainException 创建结果未知，禁止盲目重发。
     */
    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult;

    /**
     * @param array<string,mixed> $order 服务提供的原订单参数。
     * @return array<string,mixed> 已核实的平台状态，不直接写订单。无查单能力时抛出不支持异常。
     */
    public function query(array $order): array;

    /**
     * @param array<string,mixed> $order 本地关闭仍由服务落库，不能据此声称静态二维码失效。
     * @return array<string,mixed>
     */
    public function close(array $order): array;

    /**
     * @throws UnsupportedPaymentOperationException 插件没有退款接口。
     * @throws PaymentDefinitiveException 平台明确拒绝退款。
     * @throws PaymentUncertainException 结果未知，保留额度并等待核查。
     */
    public function refund(RefundRequest $order): RefundResult;

    /**
     * HTTP 原始报文由插件验签，再按只读通道范围定位。采集匹配只允许使用本批候选。
     * 全批参与歧义检查，只交付本通道匹配项。每条原文独立，未匹配项不入库。
     * @param Request|array{records:list<array{record:array,consumed_pay_no:?string}>,orders:array<string,array>} $payload
     * @param array{channel_id:string,received_at:string,pay_no?:string} $context
     * @return list<PaymentConfirmation>|array{listening:bool,package_name:string,device_name:string,client:string}
     */
    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array;

    /** 收款结果均确认后，或已认证心跳/明确非入账无需确认时返回应答；内部采集不调用。 */
    public function notifySuccess(): string|Response;

    /** $message 仅接收可公开业务提示，不能传入 SQL、堆栈或秘密。 */
    public function notifyFail(string $message): string|Response;
}
