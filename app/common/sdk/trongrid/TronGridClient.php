<?php
declare(strict_types=1);

namespace app\common\sdk\trongrid;

use app\common\util\HttpClient;
use app\exception\HttpRequestException;
use app\exception\ReceiptCollectionException;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use JsonException;

/** 只读 TRON 主网已确认转入。官方合约和 API 固定，不向第三方地址传递 API Key。 */
final class TronGridClient
{
    public const USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    private const LIMIT = 200;

    public function __construct(private readonly HttpClient $http) {}

    /**
     * 查询窗口按秒左闭右开，TronGrid 时间戳为毫秒。只查一页，达到上限交给运行维护提示。
     * @return array{rows:list<array{txid:string,address:string,atomic:string,paid_at:string,raw:array}>,limit_reached:bool}
     */
    public function query(
        string $address,
        string $apiKey,
        int $from,
        int $until,
        DateTimeImmutable $deadline,
    ): array {
        if (preg_match('/[^\x21-\x7e]/', $apiKey)) {
            throw new ReceiptCollectionException('configuration_conflict', 60, [
                'stage' => '查询准备', 'message' => '请检查 TronGrid API Key',
            ]);
        }
        $url = 'https://api.trongrid.io/v1/accounts/' . rawurlencode($address) . '/transactions/trc20?' . http_build_query([
            'only_confirmed' => 'true',
            'only_to' => 'true',
            'contract_address' => self::USDT,
            'order_by' => 'block_timestamp,desc',
            'limit' => self::LIMIT,
            'min_timestamp' => $from * 1000,
            'max_timestamp' => $until * 1000 - 1,
        ]);
        $headers = $apiKey === '' ? [] : ['TRON-PRO-API-KEY' => $apiKey];
        try {
            $response = $this->http->send(new Request('GET', $url, $headers), $deadline, 1048576);
        } catch (HttpRequestException $error) {
            throw new ReceiptCollectionException(
                $error->reasonCode === 'deadline_elapsed' ? 'budget_exhausted' : 'network_error',
                null,
                [
                    'source' => 'system',
                    'stage' => 'TronGrid 查询',
                    'http_status' => $error->httpStatus,
                    'message' => $error->httpStatus === 407 ? '代理认证失败' : 'TronGrid 请求未完成',
                ],
            );
        }
        $status = $response->getStatusCode();
        try {
            $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            $data = null;
        } finally {
            $response->getBody()->close();
        }
        if ($status !== 200 || ($data['success'] ?? null) !== true ||
            !is_array($data['data'] ?? null) || !array_is_list($data['data']) || count($data['data']) > self::LIMIT) {
            $message = $data['error'] ?? $data['message'] ?? null;
            $message = is_string($message) ? $message : 'TronGrid 未返回有效的交易列表';
            throw new ReceiptCollectionException($status === 429 ? 'rate_limited' : 'protocol_error', null, [
                'source' => 'platform', 'stage' => 'TronGrid 查询', 'http_status' => $status,
                'message' => $apiKey === '' ? $message : str_replace($apiKey, '[已隐藏]', $message),
            ]);
        }
        $rows = [];
        foreach ($data['data'] as $item) {
            $row = self::transfer(is_array($item) ? $item : [], $address);
            if ($row !== null && $item['block_timestamp'] >= $from * 1000 && $item['block_timestamp'] < $until * 1000) {
                $rows[] = $row;
            }
        }
        return [
            'rows' => $rows,
            'limit_reached' => count($data['data']) === self::LIMIT || !empty($data['meta']['fingerprint']),
        ];
    }

    /**
     * 从原始交易核对代币、方向和精度。数量保留十进制原子单位字符串。
     * @return array{txid:string,address:string,atomic:string,paid_at:string,raw:array}|null
     */
    public static function transfer(array $item, string $address): ?array
    {
        if (!is_string($item['type'] ?? null)) {
            throw new ReceiptCollectionException('protocol_error', null, [
                'stage' => 'TronGrid 查询', 'message' => '链上记录缺少交易类型',
            ]);
        }
        if ($item['type'] !== 'Transfer' || ($item['to'] ?? null) !== $address ||
            ($item['from'] ?? null) === $address || ($item['token_info']['address'] ?? null) !== self::USDT ||
            ($item['token_info']['decimals'] ?? null) !== 6 || ($item['confirmed'] ?? true) !== true) {
            return null;
        }
        $txid = $item['transaction_id'] ?? null;
        $value = $item['value'] ?? null;
        $time = $item['block_timestamp'] ?? null;
        if (!is_string($txid) || !preg_match('/^[0-9a-fA-F]{64}$/D', $txid) ||
            !is_string($value) || !preg_match('/^[0-9]{1,78}$/D', $value) ||
            !is_int($time) || !is_string($item['from'] ?? null) || $item['from'] === '') {
            throw new ReceiptCollectionException('protocol_error', null, [
                'stage' => 'TronGrid 查询', 'message' => '链上交易哈希、来源、数量或时间无效',
            ]);
        }
        if ($value === '0') {
            return null;
        }
        return [
            'txid' => strtolower($txid), 'address' => $address, 'atomic' => $value,
            'paid_at' => date('Y-m-d H:i:s', intdiv($time, 1000)), 'raw' => $item,
        ];
    }
}
