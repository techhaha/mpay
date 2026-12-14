<?php
declare(strict_types=1);

namespace app\service\payment\receipt;

/**
 * 锁内确定原单与渠道引用后生成的到账证据。插件只交付 PaymentConfirmation。
 * 范围和配置版本必须来自服务端上下文，不能直接反序列化匿名 HTTP 正文。
 * 格式与持久化边界由 ReceiptRecordValidator 和服务端配置入口核验；本对象不重复验证。
 * 只保存核对需要的字段及摘要，不携带凭证、完整报文或任意平台扩展数组。
 *
 * @internal 交易确认在生命周期事务内构造，数据库升级也按同一格式核实原摘要。
 */
final readonly class ReceiptEvent
{
    /**
     * @param string $eventKey 对应插件的事件引用；手机兼容编号包含通知 timestamp，重投需保留原字段才能同键去重。
     * @param int $orderAmount 插件报告的业务原价，锁内按关联业务单复核。
     * @param int $receivedAmount 来源合同定义的真实收款交易金额，整数分且大于零。
     * @param string $paidAt 已验证的付款时间；来源未提供时由插件使用本次接收时间。
     * @param string|null $platformTradeNo 真实平台交易号；没有时为 null，监听合成编号仅放在 eventKey。
     * @param string $channelOrderNo 已核对的最终订单引用，参与摘要和落库，不能冒充真实交易号。
     * @param string $pluginCode 服务端授权的插件编码，不能由平台正文指定。
     * @param string $pluginVersion 实际解析本次事件的已安装代码版本，供来源审计回溯。
     * @param string $configurationId PaymentPluginConf 的数据库 ID；configVersion 是该配置下的版本号。
     */
    public function __construct(
        public string $scopeKey,
        public int $configVersion,
        public string $payType,
        public string $eventKey,
        public int $receivedAmount,
        public string $paidAt,
        public ?string $platformTradeNo,
        public string $channelOrderNo,
        public string $pluginCode,
        public string $pluginVersion,
        public string $configurationId,
        public string $payNo,
        public int $orderAmount,
    ) {}

    /**
     * 固定来源引用白名单。config_revision_id 是 api_config_id 下的配置版本号（P1 config_version），
     * 不是通道快照行 ID；事件已定位到具体订单，来源配置版本单独保留供审计。
     *
     * @return array{plugin_code:string,plugin_version:string,api_config_id:string,config_revision_id:int}
     */
    public function sourceReference(): array
    {
        return [
            'plugin_code' => $this->pluginCode,
            'plugin_version' => $this->pluginVersion,
            'api_config_id' => $this->configurationId,
            'config_revision_id' => $this->configVersion,
        ];
    }

    /**
     * 内容摘要与稳定事件键分开保存；同键不同内容必须形成冲突，不能覆盖首次事实。
     * 时间可使用接收时间兜底，原文也可能随重投改变，均不参与消费摘要；首次付款时间仍不可覆盖。
     *
     */
    public function digest(): string
    {
        return hash(
            'sha256',
            json_encode(
                [
                    'version' => 4,
                    'plugin_code' => $this->pluginCode,
                    'event_key' => $this->eventKey,
                    'pay_type' => $this->payType,
                    'amount' => $this->receivedAmount,
                    'platform_trade_no' => $this->platformTradeNo,
                    'channel_order_no' => $this->channelOrderNo,
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
        );
    }
}
