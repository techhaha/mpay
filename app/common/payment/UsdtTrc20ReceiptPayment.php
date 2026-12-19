<?php
declare(strict_types=1);

namespace app\common\payment;

use app\common\base\BasePayment;
use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\interface\PaymentOrderInterface;
use app\common\interface\ReceiptCollectorInterface;
use app\common\sdk\trongrid\TronGridClient;
use app\common\util\Clock;
use app\common\util\HttpClient;
use app\common\util\SafeLogger;
use app\exception\PaymentDefinitiveException;
use app\exception\ReceiptCollectionException;
use app\exception\UnsupportedPaymentOperationException;
use app\service\system\config\ProxyConfigService;
use DateTimeImmutable;
use think\Cache;
use think\Config;
use think\Request;

/** 每通道一个主网地址。订单按人民币分履约，链上数量独立使用六位原子单位。 */
final class UsdtTrc20ReceiptPayment extends BasePayment implements ReceiptCollectorInterface
{
    private const ATOMIC_PER_USDT = 1_000_000;
    private const ATOMIC_PER_STEP = 1_000;

    protected array $paymentInfo = [
        'code' => 'usdt_trc20_receipt',
        'name' => 'USDT TRC20 收款',
        'version' => '1.0.0',
        'pay_types' => ['usdt'],
        'description' => '通过 TronGrid 查询 TRON 主网 USDT 到账。请运行 payment:watch，无需钱包私钥或助记词。',
        'config_schema' => [
            [
                'type' => 'input',
                'field' => 'trc20_address',
                'title' => 'TRC20 收款地址',
                'validate' => [
                    'require',
                    'regex' => '/^T[1-9A-HJ-NP-Za-km-z]{33}$/D',
                    'neq' => TronGridClient::USDT,
                ],
                'help' => '请核对 TRON 主网收款地址。每个通道填写一个地址，请勿重复使用，否则同金额转账可能匹配到错误订单。多个地址请分别创建通道并加入轮询组。',
            ],
            [
                'type' => 'input',
                'field' => 'usdt_cny_rate',
                'title' => 'USDT 汇率',
                'value' => '7.000000',
                'validate' => [
                    'require',
                    'regex' => '/^(?:0|[1-9]\d{0,5})(?:\.\d{1,6})?$/D',
                    'between' => ['0.000001', '999999.999999'],
                ],
                'help' => '1 USDT 对应的人民币金额，例如 7.25，最多 6 位小数。下单后固定汇率，转账数量向上取到小数点后三位。',
            ],
            [
                'type' => 'input',
                'field' => 'trongrid_api_key',
                'title' => 'TronGrid API Key',
                'value' => '',
                'secret' => true,
                'validate' => ['regex' => '/^[\x21-\x7e]{1,256}$/D'],
                'help' => '选填。多个地址同时查账时建议填写，降低公共接口限流的影响。',
            ],
            [
                'type' => 'number',
                'field' => 'receipt_valid_seconds',
                'title' => '收款有效期（秒）',
                'value' => 300,
                'validate' => ['require', 'between' => [60, 86400]],
            ],
            [
                'type' => 'number',
                'field' => 'receipt_watcher_query_interval_seconds',
                'title' => '账号查询间隔（秒）',
                'value' => 3,
                'validate' => ['require', 'between' => [2, 300]],
            ],
            [
                'type' => 'number',
                'field' => 'usdt_amount_offset_max',
                'title' => '金额偏移最大步数',
                'value' => 99,
                'validate' => ['require', 'between' => [0, 999]],
                'help' => '同一通道内应付数量冲突时每步增加 0.001 USDT。填 0 关闭偏移，冲突时无法创建付款。',
            ],
            ...ProxyConfigService::FIELDS,
        ],
    ];

    public function __construct(
        private readonly Clock $clock,
        private readonly HttpClient $http,
        private readonly ProxyConfigService $proxies,
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly SafeLogger $logger,
    ) {}

    public function requiresReceipt(): bool
    {
        return true;
    }

    public function isPreloginEnabled(): bool
    {
        return false;
    }

    public function prelogin(array $channels, DateTimeImmutable $deadline): iterable
    {
        return [];
    }

    public function close(array $order): array
    {
        return ['status' => 'closed', 'pay_no' => $order['pay_no'], 'close_semantics' => 'local_only'];
    }

    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult
    {
        $prepared = $access->prepare(function (iterable $pending, DateTimeImmutable $now) use ($order): array {
            $address = $this->configuration['trc20_address'];
            $rate = $this->configuration['usdt_cny_rate'];
            $atomic = $this->allocateAmount($order->orderAmount, $rate, $address, $pending);
            $expires = $now->modify('+' . $this->getConfig('receipt_valid_seconds', 300) . ' seconds');
            return [
                'pay_amount' => $order->orderAmount,
                'expire_at' => min($order->expireAt, $expires->format('Y-m-d H:i:s')),
                'plugin_data' => ['receive_address' => $address, 'usdt_cny_rate' => $rate, 'amount_atomic' => $atomic],
            ];
        });
        $meta = $prepared['plugin_data'];
        $amount = bcdiv((string) $meta['amount_atomic'], (string) self::ATOMIC_PER_USDT, 3);
        return PaymentResult::pending($order->payNo, $order->payType, 'trc20', 'address', [
            'pay_page' => 'page',
            'pay_params' => [
                '_page' => 'usdtTrc20',
                'receive_address' => $meta['receive_address'],
                'usdt_cny_rate' => $meta['usdt_cny_rate'],
                'usdt_amount' => $amount,
                '_details' => [
                    '收款网络' => 'TRC20',
                    '收款地址' => $meta['receive_address'],
                    '下单汇率（元/USDT）' => $meta['usdt_cny_rate'],
                    '应付数量（USDT）' => $amount,
                ],
            ],
        ]);
    }

    /**
     * 在原准备事务内分配，输入人民币分，返回六位原子单位。每步 0.001 USDT。
     * @param iterable<array{plugin_data:array}> $pending 同通道尚占用付款窗口的订单
     */
    private function allocateAmount(int $cents, string $rate, string $address, iterable $pending): int
    {
        $divisor = (int) bcmul($rate, (string) self::ATOMIC_PER_USDT, 0);
        if ($divisor <= 0) {
            throw new PaymentDefinitiveException('USDT 汇率无效，无法计算应付数量');
        }
        // 分转元，再按六位汇率和每 USDT 一千步换算，向上取整。
        $units = intdiv($cents * 10_000_000 + $divisor - 1, $divisor);
        $occupied = [];
        foreach ($pending as $other) {
            $meta = $other['plugin_data'];
            if (($meta['receive_address'] ?? null) === $address) {
                $occupied[$meta['amount_atomic']] = true;
            }
        }
        $max = min(
            $units + $this->getConfig('usdt_amount_offset_max', 99),
            intdiv(PHP_INT_MAX, self::ATOMIC_PER_STEP),
        );
        while ($units <= $max && isset($occupied[$units * self::ATOMIC_PER_STEP])) {
            $units++;
        }
        if ($units > $max) {
            throw new PaymentDefinitiveException('当前通道无法分配可用的 USDT 数量');
        }
        return $units * self::ATOMIC_PER_STEP;
    }

    /** 按冻结地址合并通道版本。同地址的异常版本也要覆盖，避免不完整候选被当成唯一匹配。 */
    public function collect(array $orders, array $channels, DateTimeImmutable $deadline): iterable
    {
        $groups = $this->groupOrders($orders, $channels);
        $store = $this->cache->store('receipt');
        $last = $store->get('usdt.rotation');
        $addresses = array_keys($groups);
        sort($addresses, SORT_STRING);
        $index = array_search($last, $addresses, true);
        if ($index !== false) {
            $addresses = [...array_slice($addresses, $index + 1), ...array_slice($addresses, 0, $index + 1)];
        }
        $next = $last;
        try {
            foreach ($addresses as $address) {
                $now = $this->clock->now();
                if ($now >= $deadline) {
                    break;
                }
                $group = $groups[$address];
                $key = 'usdt.address.' . hash('sha256', $address);
                if (empty($group['orders']) || $store->get($key, 0) > $now->getTimestamp()) {
                    continue;
                }
                $next = $address;
                $batch = $this->collectGroup($address, $group, $now, $deadline);
                $delay = $batch['error']['retry_after'] ??
                    max(2, (int) ($group['settings']['receipt_watcher_query_interval_seconds'] ?? 3));
                $store->set($key, $this->clock->now()->getTimestamp() + $delay, $delay);
                yield $batch;
            }
        } finally {
            if ($next !== $last) {
                $store->set('usdt.rotation', $next, 0);
            }
        }
    }

    /**
     * @return array<string,array{ids:list<string>,settings:array,proxies:array,orders?:list<array>,invalid?:bool}>
     */
    private function groupOrders(array $orders, array $channels): array
    {
        $groups = [];
        foreach ($channels as $id => $channel) {
            $settings = $channel['configuration'];
            $address = $settings['trc20_address'];
            $current = $channel['current_configuration'];
            if (($current['trc20_address'] ?? null) === $address) {
                $settings = $current;
            }
            $groups[$address]['ids'][] = (string) $id;
            $groups[$address]['settings'] ??= $settings;
            $groups[$address]['proxies'][$this->proxies->effective($settings)] = true;
        }
        foreach ($orders as $pay) {
            if ($pay['plugin_data'] === []) {
                continue;
            }
            $address = $channels[$pay['channel_revision_id']]['configuration']['trc20_address'];
            if (($pay['plugin_data']['receive_address'] ?? null) !== $address ||
                !is_int($pay['plugin_data']['amount_atomic'] ?? null) || $pay['plugin_data']['amount_atomic'] <= 0 ||
                $pay['pay_amount'] !== $pay['order_amount']) {
                $groups[$address]['invalid'] = true;
            }
            $groups[$address]['orders'][] = $pay;
        }
        return $groups;
    }

    /**
     * 每组只查一次平台，错误映射到该组版本，不影响其余地址。
     * @return array{channel_revision_ids:list<string>,records:list<array>,limit_reached:bool,error:?array}
     */
    private function collectGroup(
        string $address,
        array $group,
        DateTimeImmutable $now,
        DateTimeImmutable $deadline,
    ): array {
        $settings = $group['settings'];
        $batch = [
            'channel_revision_ids' => $group['ids'],
            'records' => [],
            'limit_reached' => false,
            'error' => null,
        ];
        try {
            if (isset($group['invalid']) || count($group['proxies']) !== 1) {
                throw new ReceiptCollectionException('configuration_conflict', 60, [
                    'message' => '收款快照异常或同一 TRC20 地址的代理设置不一致，请核对通道',
                ]);
            }
            $budget = (int) $this->config->get('receipt.account_budget_seconds', 15);
            $client = new TronGridClient($this->proxies->client($this->http, $settings));
            $data = $client->query(
                $address,
                $settings['trongrid_api_key'] ?? '',
                strtotime(min(array_column($group['orders'], 'request_at'))),
                min($now->getTimestamp() + 1, strtotime(max(array_column($group['orders'], 'expire_at')))),
                min($deadline, $now->modify("+$budget seconds")),
            );
            $batch['limit_reached'] = $data['limit_reached'];
            $batch['records'] = $this->records($group['orders'], $data['rows']);
        } catch (ReceiptCollectionException $error) {
            $batch['error'] = [
                'reason' => $error->reasonCode,
                'retry_after' => $error->retryAfterSeconds ?? 30,
            ] + $error->diagnostic;
        }
        return $batch;
    }

    /** 先用链上原子数量唯一定位，才有对应的人民币履约金额。相同 TXID 多条转入不自动分配。 */
    private function records(array $orders, array $rows): array
    {
        $counts = array_count_values(array_column($rows, 'txid'));
        // 按时间升序交给 notify，优先采用同单最早的未消费流水。
        usort($rows, static fn(array $a, array $b): int => $a['raw']['block_timestamp'] <=> $b['raw']['block_timestamp']);
        $records = [];
        foreach ($rows as $row) {
            if ($counts[$row['txid']] !== 1 || ($pay = $this->match($orders, $row)) === null) {
                continue;
            }
            $records[] = [
                'pay_type' => 'usdt',
                'trade_no' => $row['txid'],
                'event_key' => $row['txid'],
                'amount' => $pay['pay_amount'],
                'paid_at' => $row['paid_at'],
                'remark' => null,
                'extra' => ['address' => $row['address'], 'atomic' => $row['atomic']],
                'raw' => $row['raw'],
            ];
        }
        return $records;
    }

    /** @param array{txid:string,address:string,atomic:string,paid_at:string,raw:array} $transfer */
    private function match(array $orders, array $transfer): ?array
    {
        $matched = null;
        foreach ($orders as $pay) {
            $meta = $pay['plugin_data'];
            if ($pay['pay_type'] !== 'usdt' || ($meta['receive_address'] ?? null) !== $transfer['address'] ||
                (string) ($meta['amount_atomic'] ?? '') !== $transfer['atomic'] ||
                $pay['request_at'] > $transfer['paid_at'] || $transfer['paid_at'] >= $pay['expire_at']) {
                continue;
            }
            if ($matched !== null) {
                $this->logger->record('receipt.match', [
                    'plugin_code' => $this->getCode(), 'reason_code' => 'ambiguous_channel',
                ], 'warning');
                return null;
            }
            $matched = $pay;
        }
        return $matched;
    }

    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array
    {
        if ($payload instanceof Request) {
            throw new UnsupportedPaymentOperationException();
        }
        $results = [];
        foreach ($payload['records'] as $entry) {
            if ($entry['consumed_pay_no'] !== null) {
                continue;
            }
            $r = $entry['record'];
            $transfer = TronGridClient::transfer($r['raw'], $r['extra']['address']);
            if ($transfer === null || $transfer['atomic'] !== $r['extra']['atomic'] ||
                $transfer['txid'] !== $r['trade_no'] || $transfer['txid'] !== $r['event_key'] ||
                $transfer['paid_at'] !== $r['paid_at']) {
                continue;
            }
            $pay = $this->match($payload['orders'], $transfer);
            if ($pay === null || $pay['channel_id'] !== $context['channel_id'] ||
                $pay['pay_amount'] !== $r['amount'] || $r['paid_at'] > $context['received_at']) {
                continue;
            }
            $results[$pay['pay_no']] ??= new PaymentConfirmation(
                $pay['pay_no'],
                'usdt',
                $pay['order_amount'],
                $r['amount'],
                $r['paid_at'],
                null,
                $r['trade_no'],
                $r['event_key'],
                $r['raw'],
            );
        }
        return array_values($results);
    }
}
