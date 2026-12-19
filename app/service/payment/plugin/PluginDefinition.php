<?php
declare(strict_types=1);

namespace app\service\payment\plugin;

use app\common\interface\PaymentInterface;
use app\common\validation\PaymentTypeCode;
use app\common\validation\PluginConfigSchema;
use LogicException;

/** 已安装代码的元信息；版本用于展示和记录，不承担运行准入或多版本代码选择。 */
final readonly class PluginDefinition
{
    /**
     * @param list<string> $payTypes
     * @param list<array<string,mixed>> $configSchema 插件声明的后台字段列表。
     */
    public function __construct(
        public string $code,
        public string $version,
        public string $name,
        public array $payTypes,
        public array $configSchema,
        public string $className,
        public string $description = '',
    ) {
        if (
            !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ||
            !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,31}$/D', $version) ||
            $name === '' ||
            !array_is_list($payTypes) ||
            $payTypes === [] ||
            count(array_filter($payTypes, [PaymentTypeCode::class, 'valid'])) !== count($payTypes)
        ) {
            throw new LogicException('插件元信息无效');
        }
        if (!mb_check_encoding($description, 'UTF-8') || strlen($description) > 8192) {
            throw new LogicException('插件说明须为最多 8 KiB 的 UTF-8 纯文本');
        }
        PluginConfigSchema::validate($configSchema);
    }

    public static function fromPlugin(PaymentInterface $plugin): self
    {
        return new self(
            $plugin->getCode(),
            $plugin->getVersion(),
            $plugin->getName(),
            $plugin->getEnabledPayTypes(),
            $plugin->getConfigSchema(),
            $plugin::class,
            $plugin->getDescription(),
        );
    }

    /** 目录同步只使用代码声明，不覆盖启停状态或修订号。 */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'version' => $this->version,
            'pay_types' => $this->payTypes,
            'class_name' => $this->className,
            'config_schema' => $this->configSchema,
            'description' => $this->description,
        ];
    }
}
