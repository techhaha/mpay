<?php
declare(strict_types=1);

namespace app\service\system\config;

use app\common\util\HttpClient;
use app\exception\ReceiptCollectionException;
use InvalidArgumentException;

/** Web 请求或一轮采集共用一次读取，通知按实际发送次数读取。 */
class ProxyConfigService
{
    /** 主动采集插件在自己的配置声明中引入这两个字段。 */
    public const FIELDS = [
        [
            'type' => 'switch',
            'field' => 'proxy_enabled',
            'title' => '自定义代理',
            'value' => false,
            'validate' => ['boolean'],
            'help' => '开启后仅本插件的平台请求使用此代理，关闭时跟随全局。',
        ],
        [
            'type' => 'input',
            'field' => 'proxy_url',
            'title' => '代理地址',
            'value' => '',
            'secret' => true,
            'visible_when' => ['field' => 'proxy_enabled', 'value' => true],
            'placeholder' => 'http://用户名:密码@主机:端口',
            'validate' => ['require', 'url', 'max' => 2048, 'regex' => HttpClient::PROXY_PATTERN],
            'help' => '支持 HTTP、HTTPS、SOCKS5、SOCKS5H。无需认证时可省略用户名和密码。',
        ],
    ];

    private ?string $snapshot = null;

    public function __construct(private readonly SystemConfigService $settings) {}

    public function beginRound(): void
    {
        $this->snapshot = null;
    }

    public function global(bool $fresh = false): string
    {
        if ($fresh || $this->snapshot === null) {
            $values = $this->settings->values('proxy');
            $this->snapshot = $values['proxy_enabled'] === 1 ? $values['proxy_url'] : '';
        }
        return $this->snapshot;
    }

    /** 仅关闭时继承全局。非法配置留给当前账号的 SDK 创建入口拒绝，避免中断其他账号。 */
    public function effective(array $settings): string
    {
        $enabled = $settings['proxy_enabled'] ?? false;
        if ($enabled === false) {
            return $this->global();
        }
        $url = $settings['proxy_url'] ?? null;
        return $enabled === true && is_string($url) ? $url : '';
    }

    public function client(HttpClient $http, array $settings): HttpClient
    {
        if (($settings['proxy_enabled'] ?? false) === false) {
            return $http;
        }
        try {
            return $http->withProxy($this->effective($settings));
        } catch (InvalidArgumentException $error) {
            throw new ReceiptCollectionException('configuration_conflict', 600, [
                'stage' => '代理配置', 'message' => $error->getMessage(),
            ]);
        }
    }

    /** 有效出口与登录凭证共同决定会话是否可复用，直连沿用原摘要。 */
    public function sessionDigest(string $identity, array $settings): string
    {
        $proxy = $this->effective($settings);
        return hash('sha256', $proxy === '' ? $identity : $identity . "\0" . $proxy);
    }
}
