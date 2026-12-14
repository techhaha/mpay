<?php
declare(strict_types=1);

namespace app\common\base;

use app\common\dto\payment\RefundRequest;
use app\common\dto\payment\RefundResult;
use app\common\interface\PayPluginInterface;
use app\exception\UnsupportedPaymentOperationException;
use think\Response;

/** 复用元信息、配置和可选动作的默认拒绝。平台交互、识别及应答协议由插件实现。 */
abstract class BasePayment implements PayPluginInterface
{
    /** @var array<string,mixed> 插件类声明的元信息，不保存运行时状态。 */
    protected array $paymentInfo = [];

    /** @var array<string,mixed> 本次实例的配置，不向页面或日志输出。 */
    protected array $configuration = [];

    public function init(array $config): void
    {
        $this->configuration = $config;
    }

    protected function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->configuration[$key] ?? $default;
    }

    public function getCode(): string
    {
        return $this->paymentInfo['code'];
    }

    public function getName(): string
    {
        return $this->paymentInfo['name'];
    }

    public function getVersion(): string
    {
        return $this->paymentInfo['version'];
    }

    public function getDescription(): string
    {
        return $this->paymentInfo['description'] ?? '';
    }

    public function getEnabledPayTypes(): array
    {
        return $this->paymentInfo['pay_types'];
    }

    public function getConfigSchema(): array
    {
        return $this->paymentInfo['config_schema'];
    }

    /** 未接入平台查单时不能用本地付款材料推断上游状态。 */
    public function query(array $order): array
    {
        throw new UnsupportedPaymentOperationException();
    }

    public function close(array $order): array
    {
        throw new UnsupportedPaymentOperationException();
    }

    public function refund(RefundRequest $order): RefundResult
    {
        throw new UnsupportedPaymentOperationException();
    }

    /** 仅接收 HTTP 通知的插件需要实现平台应答。 */
    public function notifySuccess(): string|Response
    {
        throw new UnsupportedPaymentOperationException();
    }

    public function notifyFail(string $message): string|Response
    {
        throw new UnsupportedPaymentOperationException();
    }
}
