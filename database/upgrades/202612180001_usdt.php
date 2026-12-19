<?php
declare(strict_types=1);

use app\repository\payment\config\PaymentCatalogRepository;
use app\service\payment\routing\DefaultRoutingService;
use app\service\system\audit\ConfigurationActionContext;
use app\service\system\audit\ConfigurationAuditService;
use app\service\system\install\InitializationService;
use think\App;
use think\facade\Db;

/** 已初始化的 V1 站点按需补充 USDT 字典、品牌及默认路由。保留已有同编码方式的所有设置。 */
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply') {
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new App($root);
$app->initialize();
$created = Db::transaction(static function () use ($app, $root): bool {
    $audit = $app->make(ConfigurationAuditService::class);
    $actor = ConfigurationActionContext::cli();
    $audit->authorize($actor);
    $types = $app->make(PaymentCatalogRepository::class);
    if ($types->lockType('usdt') !== null) {
        return false;
    }
    $seed = array_column(require $root . '/database/seeds/payment_types.php', null, 'code')['usdt'];
    $id = $types->save(null, ['code' => 'usdt', 'name' => $seed['name'], 'enabled' => $seed['enabled']]);
    $app->make(InitializationService::class)->seedPaymentTypeImages('usdt');
    $app->make(DefaultRoutingService::class)->addType($types->find($id, true));
    $audit->record($actor, 'payment_type.save', 'payment_type', $id, 'created', ['enabled' => (bool) $seed['enabled']]);
    return true;
});
echo $created ? "已添加 USDT，请刷新插件列表并配置通道。\n" : "USDT 已存在，保留当前设置。\n";
