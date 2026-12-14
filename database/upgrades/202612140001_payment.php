<?php
declare(strict_types=1);

use app\common\constant\TradeConstant;
use app\common\util\Money;
use app\service\payment\plugin\PaymentPluginPayResultValidator;
use app\service\payment\receipt\ReceiptEvent;
use app\service\system\install\MigrationService;
use think\App;

/**
 * 从 V1.3.9 或已完成分列的中间基线一次升级。先停 Web、watch、work 并备份原库。
 * 转换与进度一起提交。删除旧列和旧表前再次核对，DDL 中断后用同版继续。
 */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply') {
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new App($root);
$app->initialize();
$db = $app->make(PDO::class);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
MigrationService::assertVersion((string) $db->query('SELECT VERSION()')->fetchColumn());
$lock = MigrationService::databaseLockName((string) $db->query('SELECT DATABASE()')->fetchColumn());
$claim = $db->prepare('SELECT GET_LOCK(?,0)');
$claim->execute([$lock]);
if ((int) $claim->fetchColumn() !== 1) {
    throw new RuntimeException('数据库正在迁移或初始化');
}

/** 仅迁移程序解释旧快照，运行代码没有旧格式分支。 */
function convertPayment(array $row, bool $split): array
{
    $id = $row['id'];
    $ext = json_decode($row['ext_json'], true, 512, JSON_THROW_ON_ERROR);
    $original = (int) $row['order_amount'];
    $paid = (int) $row['status'] === TradeConstant::ORDER_STATUS_SUCCESS;
    if ($split) {
        $core = $ext;
        $view = $row['presentation_json'] === null ? null : json_decode($row['presentation_json'], true, 512, JSON_THROW_ON_ERROR);
        $data = $row['plugin_json'] === null ? null : json_decode($row['plugin_json'], true, 512, JSON_THROW_ON_ERROR);
        $amount = $row['receipt_amount'] === null ? null : (int) $row['receipt_amount'];
        $received = $row['received_amount'] === null ? null : (int) $row['received_amount'];
        $requires = $row['requires_receipt'] === null ? null : (int) $row['requires_receipt'];
        if (($core['original_amount'] ?? null) !== $original || isset($core['receipt'])) {
            throw new RuntimeException("支付单 ID $id 的中间版本原价或证据冲突");
        }
        unset($core['original_amount']);
    } else {
        $core = $ext['payment_context'] ?? [];
        $personal = $ext['personal_receipt'] ?? [];
        $data = $ext['dynamic_receipt'] ?? null;
        $view = $ext['presentation'] ?? null;
        $received = $personal['notified_amount'] ?? null;
        $amount = $personal['receipt_amount'] ?? null;
        if (array_diff(array_keys($ext), ['payment_context', 'personal_receipt', 'dynamic_receipt', 'presentation']) ||
            array_diff(array_keys($personal), ['test_only', 'plugin_version', 'config_version',
                'match_mode', 'remark', 'original_amount', 'receipt_amount', 'notified_amount', 'event_key']) ||
            array_intersect(array_keys($core), ['original_amount', 'receipt', 'test_only', 'plugin_version', 'config_version']) ||
            ($personal['original_amount'] ?? $original) !== $original ||
            (isset($personal['remark']) && !isset($personal['match_mode'])) ||
            (isset($personal['event_key']) && $personal['event_key'] !== $row['flow_event'])) {
            throw new RuntimeException("支付单 ID $id 的旧快照无法无损转换");
        }
        if (isset($personal['match_mode'])) {
            if ($data !== null || !array_key_exists('remark', $personal) || $amount === null) {
                throw new RuntimeException("支付单 ID $id 的识别信息冲突");
            }
            $data = ['match_mode' => $personal['match_mode'], 'remark' => $personal['remark']];
        }
        $core['test_only'] = $personal['test_only'] ?? false;
        $core['plugin_version'] = $personal['plugin_version'] ?? null;
        $core['config_version'] = $personal['config_version'] ?? null;
        // 只认已知旧版本的确认合同，不能用当前插件反推未知旧订单。
        $requires = $row['request_at'] === null ? null : match ($row['plugin_code']) {
            'epay_v1' => 0,
            'alipay_receipt', 'wxpay_receipt', 'alipay_bill_receipt', 'shouqianba_receipt',
            'bank_of_china_receipt', 'china_construction_bank_receipt', 'icbc_receipt',
            'shouqianbamall', 'fubei_cashier_receipt', 'lakala_jfy_receipt',
            'tianque_pretran_receipt', 'xingyifu_yhk_receipt', 'yeepay_boss_cashier_receipt' => 1,
            default => throw new RuntimeException("支付单 ID $id 的确认要求需要单独核对"),
        };
    }

    // 旧单成功时 pay_amount 已恢复为原价，提示额必须从准备快照取，不能把多付金额当应付额。
    if ($paid && $amount === null) {
        throw new RuntimeException("成功支付单 ID $id 缺少应付金额");
    }
    $amount ??= $original;
    if (!isset($core['pay_type'], $core['plugin_version'], $core['config_version']) ||
        $row['active_pay_no'] !== $row['pay_no'] || $row['biz_status'] !== $row['status'] ||
        $original < 1 || !is_int($amount) || $amount < $original ||
        (int) $row['paid_amount'] !== ($paid ? $original : 0) ||
        (int) $row['pay_amount'] !== ($paid ? $original : $amount) ||
        ($paid !== ($received !== null)) || ($received !== null && (!is_int($received) || $received < 1)) ||
        ($paid && $row['paid_at'] === null) ||
        // 自动确认必须命中当时应付，人工核实允许不同实收，但不得低于业务原价。
        ($paid && $received < $original) ||
        ($paid && (int) $row['confirmation_source'] === TradeConstant::CONFIRMATION_RECEIPT && $received !== $amount) ||
        ($row['request_at'] === null) !== ($requires === null) ||
        ($requires !== null && (!in_array($requires, [0, 1], true) || !isset($core['execution']['phase']))) ||
        ($data !== null && (!is_array($data) || $requires !== 1)) ||
        (isset($data['plugin_code']) && $data['plugin_code'] !== $row['plugin_code']) ||
        ($view !== null && ($view['pay_type'] ?? null) !== $core['pay_type']) ||
        ($paid && (int) $row['confirmation_source'] === TradeConstant::CONFIRMATION_RECEIPT &&
            $requires === 1 && $row['receipt_flow_id'] === null)) {
        throw new RuntimeException("支付单 ID $id 的配置、归属或金额不一致");
    }
    Money::assertRange($original);
    Money::assertRange($amount);
    Money::assertRange($received ?? $original);
    if ($view !== null) {
        PaymentPluginPayResultValidator::presentation($view);
    }

    if ($row['receipt_flow_id'] !== null) {
        if (!$paid || $row['flow_pay_no'] !== $row['pay_no'] ||
            $row['flow_plugin'] !== $row['plugin_code'] || $row['flow_scope'] !== $row['receipt_scope_key'] ||
            $row['flow_trade'] !== $row['channel_trade_no'] || (int) $row['flow_amount'] !== $received ||
            $row['flow_event'] === '' || ($row['channel_order_no'] ?? '') === '') {
            throw new RuntimeException("支付单 ID $id 的原流水归属或实收冲突");
        }
        $proof = json_decode($row['flow_evidence'], true, 512, JSON_THROW_ON_ERROR);
        $source = $proof['source_reference'] ?? [];
        if (($source['plugin_code'] ?? null) !== $row['plugin_code'] ||
            ($proof['pay_type'] ?? null) !== $core['pay_type'] ||
            !isset($source['plugin_version'], $source['api_config_id'], $proof['config_version'])) {
            throw new RuntimeException("支付单 ID $id 的流水来源不完整");
        }
        $event = new ReceiptEvent(
            $row['receipt_scope_key'], $proof['config_version'], $core['pay_type'], $row['flow_event'],
            $received, $row['flow_paid'], $row['flow_trade'], $row['channel_order_no'], $row['plugin_code'],
            $source['plugin_version'], $source['api_config_id'], $row['pay_no'], $original,
        );
        if (!hash_equals($row['flow_digest'], $event->digest())) {
            throw new RuntimeException("支付单 ID $id 的原消费摘要不一致");
        }
        $core['receipt'] = [
            'received_at' => $row['flow_received'],
            'reason_code' => $row['flow_reason'],
            'source_reference' => $source,
        ];
        if ($row['flow_paid'] !== $row['paid_at']) {
            $core['receipt']['source_paid_at'] = $row['flow_paid'];
        }
    }
    return [
        $amount, $received, $requires, $row['flow_event'], $row['flow_digest'],
        json_encode($core, JSON_THROW_ON_ERROR),
        $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR),
        $view === null ? null : json_encode($view, JSON_THROW_ON_ERROR),
        $id,
    ];
}

try {
    $baseline = require $root . '/database/migrations/202610140100_install.php';
    $target = array_map(static fn(string $sql) => hash('sha256', $sql), $baseline);
    $ledger = $db->query("SELECT step,checksum FROM _mpay_migration_step
        WHERE version='202610140100_install' AND state='complete'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $progress = $db->query("SELECT checksum FROM _mpay_migration_step
        WHERE version='202612140001_payment' AND step='converted' AND state='pending'")->fetchColumn();
    $done = $progress !== false;
    if (count($ledger) + (int) $done !== (int) $db->query('SELECT COUNT(*) FROM _mpay_migration_step')->fetchColumn() ||
        ($done && $progress !== $target['ma_pay_order'])) {
        throw new RuntimeException('安装账本含未知版本或未完成步骤');
    }
    if (!$done && $target == $ledger) {
        echo "支付订单结构已升级。\n";
        return;
    }
    $split = ($ledger['ma_pay_order'] ?? '') === '18d4d4789ab5773f29ce6e6d1ae36615f6218cb7758260b520d62d11002442a3';
    $source = array_replace($target, [
        'ma_pay_order' => $split ? $ledger['ma_pay_order'] : '70da8e0d038cd876a35b705c5b0632dde83c0e6f86f0e98f58c04a0d14c93e07',
        'ma_biz_order' => 'c4d59895698c5072a8d418bb8e9b30cf8c0bc1ceb7e1d45a95ba93da9fe035ba',
        'ma_pay_callback_log' => 'abce8ed0c4d84e9087b539012aa4f6af245b318ef518ee46f701843ac4eaf3b6',
        'ma_receipt_flow' => 'b70f3c446c900c735da703b1220accbff6ac64d87da22d4d25dbfb0feac0e2e1',
    ]);
    if ($source != $ledger) {
        throw new RuntimeException('安装包摘要或版本不符，拒绝升级');
    }
    $columns = static fn(string $table) => $db->query("SHOW COLUMNS FROM $table")->fetchAll(PDO::FETCH_COLUMN);
    $columnSql = static function (string $table, string $name) use ($baseline): string {
        if (!preg_match("/^  (\x60$name\x60 [^\r\n]+),\r?$/m", $baseline[$table], $match)) {
            throw new RuntimeException("缺少目标列定义 $name");
        }
        return $match[1];
    };
    if (!$done) {
        $fields = $columns('ma_pay_order');
        if (!in_array('receipt_flow_id', $fields, true) ||
            ($split && !in_array('receipt_amount', $fields, true)) ||
            $db->query('SELECT 1 FROM ma_pay_order WHERE ext_json IS NULL LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('原支付表结构不完整');
        }
        if ($db->query('SELECT 1 FROM ma_receipt_flow f LEFT JOIN ma_pay_order p
            ON p.receipt_flow_id=f.id AND p.pay_no=f.pay_no WHERE p.id IS NULL LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('存在未绑定或关联错误的流水，拒绝转换');
        }
        if ($db->query('SELECT 1 FROM ma_biz_order WHERE paid_amount<>IF(status=2,order_amount,0) LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('业务单确认金额与状态不符');
        }
        if (!in_array('event_key', $fields, true)) {
            $ddl = [];
            $previous = 'ext_json';
            foreach (['pay_amount','channel_trade_no','ext_json','received_amount','event_key',
                'receipt_digest','requires_receipt','plugin_json','presentation_json'] as $name) {
                $definition = $columnSql('ma_pay_order', $name);
                $ddl[] = in_array($name, $fields, true)
                    ? "MODIFY COLUMN $definition"
                    : "ADD COLUMN $definition AFTER \x60$previous\x60";
                $previous = $name;
            }
            $ddl[] = 'ADD UNIQUE KEY uk_pay_plugin_event (plugin_code,event_key)';
            $db->exec('ALTER TABLE ma_pay_order ' . implode(', ', $ddl));
        }
        $indexes = $db->query("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ma_pay_order'
            AND NON_UNIQUE=0 AND SUB_PART IS NULL GROUP BY INDEX_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (($indexes['uk_pay_plugin_event'] ?? '') !== 'plugin_code,event_key' ||
            ($indexes['uk_pay_plugin_trade'] ?? '') !== 'plugin_code,channel_trade_no') {
            throw new RuntimeException('支付单缺少完整的事件或交易号唯一索引');
        }
        // 失败后可再次进入已扩列的状态，但不能接管手工建错的列，特别是二进制事件键。
        $types = $db->query("SELECT COLUMN_NAME,LOWER(COLUMN_TYPE) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ma_pay_order'")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['pay_amount','received_amount','event_key','receipt_digest','requires_receipt',
            'ext_json','plugin_json','presentation_json'] as $column) {
            $expected = match ($column) {
                'event_key' => 'varbinary(128)',
                'receipt_digest' => 'char(64)',
                'requires_receipt' => 'tinyint unsigned',
                'pay_amount','received_amount' => 'bigint unsigned',
                default => 'json',
            };
            $actual = preg_replace('/^(bigint|tinyint)\(\d+\)/', '$1', $types[$column] ?? '');
            if ($actual !== $expected) {
                throw new RuntimeException("支付单字段 $column 的类型不符");
            }
        }
        $db->beginTransaction();
        $read = $db->prepare('SELECT p.*, b.active_pay_no, b.order_amount, b.status AS biz_status, b.paid_amount,
            f.amount AS flow_amount, f.pay_no AS flow_pay_no, f.plugin_code AS flow_plugin,
            f.receipt_scope_key AS flow_scope, f.platform_trade_no AS flow_trade, f.event_key AS flow_event,
            f.payload_digest AS flow_digest, f.received_at AS flow_received, f.paid_at AS flow_paid,
            f.evidence_json AS flow_evidence, f.reason_code AS flow_reason
            FROM ma_pay_order p LEFT JOIN ma_biz_order b ON b.biz_no=p.biz_no
            LEFT JOIN ma_receipt_flow f ON f.id=p.receipt_flow_id
            WHERE p.id > ? ORDER BY p.id LIMIT 500');
        $write = $db->prepare('UPDATE ma_pay_order SET pay_amount=?,received_amount=?,requires_receipt=?,
            event_key=?,receipt_digest=?,ext_json=?,plugin_json=?,presentation_json=?,updated_at=updated_at WHERE id=?');
        $id = '0';
        $converted = 0;
        do {
            $read->execute([$id]);
            $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $id = $row['id'];
                if ($row['event_key'] !== null || $row['receipt_digest'] !== null ||
                    (!$split && ($row['plugin_json'] !== null || $row['presentation_json'] !== null ||
                        $row['requires_receipt'] !== null || $row['received_amount'] !== null))) {
                    throw new RuntimeException("支付单 ID $id 已有未登记的转换数据");
                }
                $write->execute(convertPayment($row, $split));
                if ($write->rowCount() !== 1) {
                    throw new RuntimeException("支付单 ID $id 写入异常");
                }
                $converted++;
            }
        } while (count($rows) === 500);
        if ($converted !== (int) $db->query('SELECT COUNT(*) FROM ma_pay_order')->fetchColumn()) {
            throw new RuntimeException('支付订单数发生变化');
        }
        $db->prepare("INSERT INTO _mpay_migration_step (version,step,checksum,state)
            VALUES ('202612140001_payment','converted',?,'pending')")->execute([$target['ma_pay_order']]);
        $db->commit();
    }
    // DDL 不可随事务回滚。已写入 converted 时从这里继续，绝不再次解析已转换的快照。
    if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='ma_receipt_flow'")->fetchColumn()) {
        if ($db->query('SELECT 1 FROM ma_receipt_flow f LEFT JOIN ma_pay_order p
            ON p.receipt_flow_id=f.id AND p.pay_no=f.pay_no AND p.plugin_code=f.plugin_code
            AND p.event_key=f.event_key AND p.receipt_digest=f.payload_digest
            AND p.received_amount=f.amount AND (p.channel_trade_no <=> f.platform_trade_no)
            AND p.receipt_scope_key=f.receipt_scope_key WHERE p.id IS NULL LIMIT 1')->fetchColumn() ||
            (int) $db->query('SELECT COUNT(*) FROM ma_receipt_flow')->fetchColumn() !==
            (int) $db->query('SELECT COUNT(*) FROM ma_pay_order WHERE event_key IS NOT NULL')->fetchColumn()) {
            throw new RuntimeException('流水迁移复核失败，保留原表');
        }
        $db->exec('DROP TABLE ma_receipt_flow');
    }
    $fields = $columns('ma_pay_order');
    if (in_array('receipt_flow_id', $fields, true)) {
        $db->exec('ALTER TABLE ma_pay_order DROP INDEX uk_pay_flow, DROP COLUMN receipt_flow_id' .
            (in_array('receipt_amount', $fields, true) ? ', DROP COLUMN receipt_amount' : ''));
    }
    if (in_array('paid_amount', $columns('ma_biz_order'), true)) {
        $db->exec('ALTER TABLE ma_biz_order DROP COLUMN paid_amount');
    }
    $db->exec('ALTER TABLE ma_pay_callback_log MODIFY COLUMN ' .
        $columnSql('ma_pay_callback_log', 'event_key') .
        ", COMMENT='收款回调处理记录，每次投递独立记录，支付单保存最终证据'");
    $db->beginTransaction();
    $update = $db->prepare("UPDATE _mpay_migration_step SET checksum=?,completed_at=NOW()
        WHERE version='202610140100_install' AND step=? AND checksum=? AND state='complete'");
    foreach (['ma_pay_order', 'ma_biz_order', 'ma_pay_callback_log'] as $name) {
        preg_match_all('/^  \x60(\w+)\x60 /m', $baseline[$name], $matches);
        if ($columns($name) !== $matches[1]) {
            throw new RuntimeException("目标表 $name 字段不一致");
        }
        $update->execute([$target[$name], $name, $source[$name]]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('迁移账本发生变化');
        }
    }
    if ($db->exec("DELETE FROM _mpay_migration_step
        WHERE (version='202610140100_install' AND step='ma_receipt_flow')
           OR (version='202612140001_payment' AND step='converted')") !== 2) {
        throw new RuntimeException('旧表或转换进度记录异常');
    }
    $db->commit();
    echo "支付订单和收款证据升级完成。\n";
} catch (Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $error;
} finally {
    $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}
