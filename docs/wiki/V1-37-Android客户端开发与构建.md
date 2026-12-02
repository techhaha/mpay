# Android 客户端开发与构建

客户端位于本地工作区的 `clients/android`，使用独立 Git 仓库，是单一 `app` 模块的 Gradle 工程。
MPAY 后端仓库忽略整个 clients 目录，客户端源码、提交和发布单独管理；当前客户端仓库只在本地维护。
采用原生 Kotlin + Compose，界面按已确认 Demo 实现，没有把 HTML 包装成 WebView。
使用说明见 [Android 监听助手](V1-36-Android监听助手.md)。

## 工程结构

```text
clients/android/
  app/src/main/
    AndroidManifest.xml
    kotlin/cn/mpay/listener/
      ListenerApplication.kt
      AppContainer.kt
      MainActivity.kt
      ui/             页面、表单、ViewModel、共用卡片和品牌主题
      notification/   系统通知监听、恢复及运行状态通知
      forwarding/     规则匹配、固定请求发送、重试与心跳
      data/           Room、设置及配置备份
      platform/       已安装应用、权限及系统设置入口
    assets/rules/     内置规则 JSON
    assets/help/      离线问答
    res/             原有 MPAY 品牌转换的矢量资源
  Dockerfile
  build-apk.sh
  gradlew
  gradle/wrapper/
```

界面通过 ViewModel 观察数据和发起操作；通知处理不依赖 Activity 存活。
同一编辑流程共享草稿，不为每个子页面或弹窗建立独立服务。
依赖集中在 AppContainer 创建，不增加 DI 框架或每类一套接口/实现。

### 代码与数据约定

- Kotlin 类名使用大驼峰，成员和方法使用小驼峰；包名小写，按职责划分文件。
- Coroutine/Flow 处理异步与状态，数据库和网络不在主线程执行。
- 金额内部使用整数分，协议边界格式化为两位小数的元字符串。
- Room 保存通道、规则、转发记录三类数据，筛选使用独立列及索引，不解析 JSON 查询。
- 日志分页加载；界面状态统计与列表共用筛选条件，状态切换不改变统计基数。
- 通知密钥作为普通字符串保存在应用私有数据库；编辑和草稿恢复使用真实值，不设留空保留旧值或加解密层。
- 通道启用仍要求填写密钥；通知签名、ACK、时间窗口、去重和重试保护保持。配置导出仍不包含密钥。
- 自定义规则采用线性时间 RE2，不加载脚本或远程规则，不覆盖原始通知文字。
- 原始通知与冻结请求不因改名、改规则、改地址或 APK 升级而改写。
- 业务说明、字段单位、有效期和系统限制应有注释；配置和帮助随版本维护。

## 构建版本

| 项目 | 当前固定值 |
| --- | --- |
| applicationId | cn.mpay.listener |
| versionName / versionCode | 1.0.1 / 8 |
| minSdk | 26（Android 8.0） |
| compileSdk / targetSdk | 35 |
| Build Tools | 35.0.0 |
| Gradle | 8.11.1 |
| Android Gradle Plugin | 8.9.2 |
| Kotlin / Compose compiler plugin | 2.1.20 |
| Java 编译目标 | 17 |

构建镜像复用 Cirrus Labs Android SDK 35，以及已安装的 Gradle 8.11.1。
镜像使用 JDK 21 运行 Gradle，编译字节码目标为 Java 17。
SDK 编译版本不等于最低安装系统版本。

正式版包含删除菜单 8dp 间距、内置规则 revision=2 和页面说明精简；原发布签名保持。

### 1.0.1 心跳与发送调度

- `ForwardCoordinator` 保留收款接收、冻结请求和重试；`HeartbeatReporter` 只管理心跳任务、系统恢复信号及最新结果，不接管订单。
- 心跳任务有唯一 Job，重复启动不重复注册。单次发送/结果保存分别隔离异常；Flow 数据源异常后等待 5 秒重新订阅，不依赖全局异常处理重启任务。
- 普通周期从本轮起点计约 60 秒，使用 elapsedRealtime 测量间隔、延后和耗时。每轮最多两个通道并发，不补跑错过的轮次。
- 前台恢复、解锁、屏幕唤醒、退出 Doze 和默认网络恢复触发合并到单个待处理信号，普通补报最小间隔 5 秒。网络可用即允许补报，互联网验证只是另一个恢复信号，不限制局域网地址。
- 广播/网络回调只注册一份，跟随进程存活；心跳关闭时不发请求。请求配置只投影 ID、URL、密钥、包名和成功正文，诊断字段更新不会重新触发发送。
- 心跳发送持有至多 15 秒 PARTIAL_WAKE_LOCK，并在完成/取消时释放。没有 AlarmManager、每分钟 WorkManager 或第二套保活服务；这只保护已经开始的处理，不保证深度休眠时准点执行。系统强行停止仍需用户重新打开。
- 收款的四个 Semaphore 名额只包住一次尝试，重试等待在名额外。获取名额后再次检查监听/通道、原有效期和 claim；冻结内容、时间戳、HMAC、30 秒窗口、最多三次、去重及 ACK 规则保持。
- 首页/设置按全部启用通道显示已确认、失败、过时和待上报；可见页面每 15 秒更新一次新鲜度，没有新增后台轮询。通道详情显示最近尝试/成功、耗时和调度延后。
- Room schema 2 → 3 只用三条 ALTER TABLE 添加 `heartbeatSuccessAt`、`heartbeatDurationMs`、`heartbeatDelayMs`。不重建、清空或改写配置/密钥/规则/转发记录，没有破坏性迁移；旧诊断缺省值不冒充历史成功。
- `MPAY.Heartbeat` 日志仅含原因、通道本地 ID、耗时/延后及状态码；不输出通知正文、URL、密钥或签名。现有 `MPAY.Listener` 诊断保留。

后端协议、180 秒显示阈值与缓存规范不变，本轮客户端升级不要求部署后端或迁移服务端数据库。

### 1.0.1 构建交付

2026-12-02 使用既有构建镜像、Gradle 缓存及原签名完成离线 `assembleRelease` 和 `lintRelease`，构建约 1 分钟。
没有新增 Lint 问题；原有六项警告和剪贴板弃用提示保留。没有执行独立单元/仪器/业务测试或安装到设备。

- APK：`clients/android/artifacts/MPAY监听助手-1.0.1.apk`，9,113,673 字节；包名 `cn.mpay.listener`，最低 API26、目标 API35。
- APK SHA256：`f208b2f5dcadc8ddf5953e5360591eea89a16d6a4e36528a96db2f83f56c6615`。
- 签名证书 SHA256：`9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715`，与 1.0.0 一致；签名目录只读挂载。
- 58 份构建输入及下载摘要一致；KSP 已导出 Room schema3，静态对比确认原字段、规则/日志表和索引保持，仅通道增加三列诊断。
- APK ZIP 16KB 对齐及八个原生库的 ELF LOAD 对齐核对通过；直接覆盖旧版，不先卸载或清除数据。配置/日志迁移、锁屏和断网恢复由用户真机验收。

构建、签名、结构及下载证据位于本地 `runtime/backups/android-heartbeat-20261202-121854`。

### Docker 工作目录

构建环境使用独立目录保存：

```text
source/         当前客户端源码
gradle-cache/   Gradle 与依赖缓存
android-home/   Android 命令行工具用户目录
signing/        MPAY 专属密钥和签名配置
artifacts/      APK 与校验信息
logs/           构建及静态检查日志
```

镜像固定为已验证版本，构建时挂载源码和缓存。签名目录只读挂载，
不把密钥 COPY 进镜像，不复用其他应用的签名，也不写入 Git。
Android 构建与原有 PHP SDK 容器独立。

### 构建命令

容器内使用：

```sh
gradle --no-daemon --console=plain :app:assembleRelease :app:lintRelease
```

`MPAY_SIGNING_PROPERTIES` 指向私有签名配置，包含 `storeFile`、`storePassword`、
`keyAlias`、`keyPassword`。APK 位于 `app/build/outputs/apk/release/`。
标准 Gradle Wrapper 同时保留；没有网络下载条件时，构建容器直接使用相同版本的预装 Gradle。

检查范围为编译、Android Lint、资源/Manifest、APK 签名和打包结构。
不执行 `test`、`connectedAndroidTest`、模拟器或真实付款。成功构建不代表真机验收通过。
首次下载依赖会比后续增量构建慢；构建缓存需保留并按实际磁盘空间维护。

## 收款通知协议

保持 MPAY 当前四字段表单：

```text
POST /api/pay/{通道ID}/notify
Content-Type: application/x-www-form-urlencoded
Accept: text/plain

from=<来源应用包名>
content=<JSON字符串>
timestamp=<13位毫秒时间戳字符串>
sign=<Base64 HMAC-SHA256>
```

content 示例：

```json
{
  "title": "微信收款助手",
  "msg": "微信支付收款0.50元（朋友到店）",
  "amount": "0.50",
  "package_name": "com.tencent.mm",
  "device_name": "收款手机01",
  "client": "MPAY监听助手/1.0.0"
}
```

签名算法保持：

```text
Base64(HMAC-SHA256(
    key = 通知密钥,
    data = timestamp + "\n" + 通知密钥
))
```

FormBody 只编码一次。当前签名不覆盖 content，不能将签名通过解释为通知正文或到账真实性已获证明。
来源、金额、时间窗口、订单唯一匹配和交易防重仍由接收插件与 MPAY 原支付链路负责。

amount 是客户端识别金额，服务端可采用或自行识别；当前 MPAY 继续自行从原文识别。
本客户端完整命中规则才转发，正常请求携带金额；协议允许其他实现使用 null 表示无法提供金额。
客户端不会发送虚构的订单号、第三方流水号或付款成功状态。

成功默认要求 HTTP 2xx 且正文 trim 后等于通道配置，MPAY 默认值为纯文本 `200`。
HTTP 200 不代表业务成功。网络异常、HTTP 5xx/429 才自动重试，且不延长原 30 秒窗口。
并发发送数量有限，进程恢复、手动重试和自动重试共用原始请求及总次数限制。

## 心跳约定及接收端范围

心跳直接使用通道中配置的 notify URL、from/content/timestamp/sign 四字段和原签名。
content 示例：

```json
{
  "listening": false,
  "package_name": "com.tencent.mm",
  "device_name": "收款手机01",
  "client": "MPAY监听助手/1.0.0"
}
```

不增加 type 等消息类型字段。普通收款不携带 listening；心跳按字段存在性判断，
true 和 false 都属于心跳，字符串或 null 不满足布尔约定。

心跳开关开启后约每 60 秒向已启用通道发送实际监听状态，包括暂停或监听服务尚未连接的 false。
不积压、不补发，不进入收款日志；失败不自动改变通道启停。

MPAY 手机插件复用 SmsForwarderValidator 的来源、签名及时间检查，验签后解析心跳。
notify 的 PHP 返回类型保持 array：收款返回原成功结果列表，心跳返回四字段关联数组
`{listening, package_name, device_name, client}`，不新增结果类或联合返回类型。
回调服务在收款列表校验之前识别心跳，更新运行快照并使用插件原 ACK 提前应答，
不进入订单匹配、交易确认或“忽略回调”日志。心跳使用通道通知地址，不使用单笔支付号入口。

运行快照使用独立 `runtime_status` 文件缓存，优先 `/dev/shm/mpay-站点摘要/status/`，不可用时为 `runtime/status/`。每份配置只覆盖最新心跳，
归属统一包含插件编码、配置 ID、版本、创建时间；配置更新或 ID 复用后不读取旧快照。
保留服务端接收时间及三项客户端说明，不建数据库表。RuntimeStatusService 统一读写，
RuntimeQueryService 合并到既有运行列表；原查询只补取配置创建时间，无新增联表、JSON 查询或逐单读取。
维护页可单独清理展示快照，插件登录和交易数据保留，详见[缓存边界](V1-18-部署与后台任务.md#统一缓存归属与清理边界)。

原“采集状态”区块改名为“通道运行状态”，不新增菜单、区块或设备注册体系。
采集专属错误、验证时间、耗时和批次只对采集插件展示；通知插件不读取采集摘要，失败批次显示“—”。心跳超时读取时按 180 秒计算，没有心跳即等待上报，不借用采集时间。
最近活动按来源展示查单成功或有效心跳时间；详情补充设备、客户端及应用。
本轮不添加外部掉线推送、定时扫描、自动停用通道、独立 heartbeat 路由或旧地址兼容。

## 本地数据库与恢复

| 表 | 主要内容 |
| --- | --- |
| channels | 地址、明文密钥、应用、规则引用、成功正文、启停及最近心跳 |
| rules | 内置/自定义规则与版本；APK 更新仅刷新内置规则 |
| deliveries | 原始通知、金额、目标快照、固定请求、有效期、次数与结果 |

`(channelId, fingerprint)` 唯一索引防止同一通知对同一通道重复入队；
fingerprint 包含系统通知标识、发布时间和原始内容，不以金额/正文相同合并不同交易。
时间、通道、来源应用和状态列建立查询索引。

只有命中的通知才保存记录。超长或历史通知会保留明确失败/过期说明，不绕过接收端限制发送。
收到真实 ACK 后记录成功；不因为开始请求、HTTP 200 或客户端识别出金额就显示成功。
进程中断后只恢复仍在有效期内的原请求，已超时记录不重新签名。

屏幕宽度和字体以 dp/sp 及系统窗口 Insets 为准，表单和详情可滚动，键盘打开时保留操作入口。
宽屏内容居中限宽，日志标题、消息和错误说明可换行或在详情中完整查看。
各机型的窗口、权限、锁屏及后台行为由用户真机验收。

### UI 与升级约定

- 功能图标使用 lucide-static 0.468.0 的 37 个离线矢量，统一线宽，移除整包 Material 扩展图标依赖；许可随 APK 的 assets/licenses/Lucide.txt 交付。
- 统一中性色容器与青绿色交互色；TextInput 统一上方标签和输入框，密钥仅增加可见性按钮。
- 分组列表的 Panel 使用 spacing=0、verticalPadding=0，仅保留左右留白。行自身控制高度与上下内边距，首尾不额外增高。普通单行行高至少 56dp，带说明至少 72dp，三行通道至少 88dp，允许大字体自然增高。
- ListDivider 使用 0.5dp 浅色细线，从文字起始处对齐；无图标行起点为 0，有图标菜单为 35dp，通道为 46dp。组间留白，不在页脚、底部导航、首页统计增加装饰分隔线。
- 通用 SelectField 使用底部单选列表；日志筛选在一个面板中切换应用、通道和日期，来源应用取已启用通道并按包名去重。
- 日期保留 Material 日期状态与算法，只替换紧凑标题、颜色与容器；小高度窗口采用内置输入模式。
- NavHost 只有一个主页面目的地；首页/日志/我的通过普通 when 直接切换，使用 SaveableStateHolder 保留各页滚动状态，不参与透明度或位移动画。
- 每个目的地使用同一 PageLayout，完整持有不透明背景、顶部栏、内容及操作区。NavHost 以 240ms 滑动整页；ChildPage 的正文透明度挂在同一 transition 上，与滑动同时完成，不启动额外计时器或逐项动画。
- 返回只向右退出当前整页，恢复的页面不重复渐显。保留编辑放弃确认、系统返回、窗口裁剪、安全区、字体缩放与键盘避让。
- 1.0.0 使用原包名和签名、versionCode=7，高于此前临时版本。Room schema 2、DataStore 键和业务表保持，继续保留密钥、通道启停、规则和日志。rc1/rc2 的旧密钥字段仍按已有的 rc3 单次调整处理，没有新增数据迁移。

动画使用 Compose 自带的过渡状态，依据 [Compose 自定义过渡文档](https://developer.android.com/develop/ui/compose/animation/composables-modifiers#add-custom-animation)，不另建路由或动画调度框架。


### 日志分页、删除及通用反馈

- 配套依赖为 `room-paging:2.7.1` 和 `paging-compose:3.3.6`，保持现有 Room/Compose/SDK 版本。使用 [AndroidX Paging 官方分层](https://developer.android.com/topic/libraries/architecture/paging/v3-overview)，不自建分页或失效状态机。
- DAO 返回 `PagingSource<Int, Delivery>`，仅拼接已选的日期、包名、通道及状态谓词；顺序固定为 `capturedAt DESC, id DESC`，同毫秒记录也有稳定顺序。Room 生成 LIMIT/OFFSET 并处理记录变化后的失效。
- Pager 的首次及后续批量为 50、预取距离为 5、关闭占位项，内存分页窗口 maxSize=200；实际页保留由 Paging 管理，不代表删除数据库记录。ViewModel 使用 cachedIn，Compose 通过 collectAsLazyPagingItems 自动触发加载；筛选变化重建页，详情返回保留原滚动位置。没有 LIMIT 50→100→150 的反复全量重读。
- 统计继续按全部筛选结果聚合，不局限于当前已加载页。加载错误保留明确提示和重试，不当成空数据；首页最新三条保持。
- 单条删除只在详情右上角菜单提供。图标和文字在同一 Row 中使用 8dp 间距、垂直居中，避免 leadingIcon 槽位额外留白；保留标准菜单项触控高度。DAO 执行一条条件 DELETE，限定 id 且状态属于 success/failed/expired，返回实际删除行数；与转发认领竞争时由数据库条件保护 pending/sending。删除不触发发送，不更新服务器订单；本机列表和计数由 Room 自动失效刷新。
- ConfirmDialog 统一使用 Compose Dialog：20dp 圆角、18sp 居中标题、左对齐正文、底部等宽按钮和 0.5dp 分隔线。小屏或大字体可换行/滚动，按钮至少 50dp 高，取消灰色、普通确认主题绿、破坏性操作红色。
- AppScreen 是轻提示的唯一宿主，不再为每个目的地创建 SnackbarHost。UiNotice 只携带消息及错误标记，新对象替换旧提示并取消旧计时；普通 2 秒、错误 3 秒，遵循辅助功能推荐时长。宽度随内容变化，最大 360dp，最多三行，超长文本省略；日志详情保留完整响应。底部间距按实际导航高度和系统 Insets 计算。
- 检查连接复用已有 HttpOutcome 的成功标志区分提示时长，不根据响应文案猜测结果；请求内容、心跳签名和 ACK 判定保持。外部浏览器打不开也使用同一轻提示。

### 内置规则与手机通知解析

- 仅调整两份内置规则 JSON 和两个 PHP 插件的手机通知解析；JSON schema_version=1、amount_group=1、规则 ID 及现有表单合同不变，revision 递增到2。不在通用 RuleMatcher 中硬编码微信或支付宝判断，不新增规则下发、迁移或兼容分支。
- 两端分别使用一致的金额模板。微信三个指定标题从msg提取，支付宝“收款通知”从msg、其他匹配标题从title提取；支付宝标题不再只限定“你已成功收款”前缀。支持收款、到账和付款模板，可带¥/￥；金额最多两位小数，后面必须是元或文本结束，不把可选单位当作任意数字截断点。
- PHP使用PREG_OFFSET_CAPTURE取得本次关键词的位置，只核对其前缀：退款/退回/退还/提现/转出/支出及明确完成词修饰的到账，不是订单收款；你/您向或给某人付款、你/您已付款等明确支出拒绝处理。“某某付款”及金额后的备注照常保留。
- 收支检查属于平台插件。APK只筛选候选，后端拒绝的消息仍按原ACK合同反馈；不会用客户端amount兜底来源解析失败。原始请求和事件键不重写，Money精度/范围、来源签名与时间、备注模式、唯一候选、原单窗口及核心幂等核验保持。微信PC XML路径不受影响。
- 常用页面去掉重复的独立运行说明、技术解释和同屏重复添加入口；确认前必须知道的删除/导入范围、填写约束和真实错误保留。数据使用说明归入离线FAQ及隐私页。

## 监听恢复与诊断

AppContainer.requestListenerConnection 是唯一重连入口，由启动恢复、MY_PACKAGE_REPLACED/BOOT_COMPLETED、
前台恢复、用户开始/暂停/重新连接，以及已连接服务断开回调调用。请求和 Job 管理统一在主线程；
只保留一个进行中的恢复任务。暂停会取消等待，已连接会跳过请求，连接成功回调取消剩余等待并清除错误。

普通 requestRebind 等待实际 listenerConnected Flow 最多 5 秒。Android API34 及以上超时后，
通过组件级 requestUnbind(ComponentName) 与 requestRebind 重置绑定一次，再等待最多 10 秒；
没有调用 PackageManager 禁用组件，没有定时轮询、无限重试、额外服务或厂商分支。
API26～33 沿用普通请求，失败时引导用户在系统中重新授予通知使用权。
接口级别依据 [Android NotificationListenerService 文档](https://developer.android.google.cn/reference/android/service/notification/NotificationListenerService)。

只有服务的 onListenerConnected 回调可以将实际连接状态置为 true；发出请求只显示“正在连接”。
首次回调、断开和销毁均记录生命周期；重复的未连接状态回调不再启动新的恢复任务。
连接失败在首页、通知读取权限页及常驻通知中明确展示，不再统一误报为权限未开。
心跳继续读取原 listening 开关与真实连接状态，不因发出重连请求就上报正在监听。

诊断使用系统 Logcat 的 MPAY.Listener 标签，不增加数据库表、文件日志框架或远程日志接口。
记录版本、SDK/机型、恢复来源、服务实例的创建/连接/断开/销毁、一次重置、超时和框架异常；
不记录收款标题正文、URL、密钥、签名或完整请求。系统日志由手机维护，可能滚动覆盖，应及时保存。

已安装 ADB 并完成 USB 调试授权后，可在覆盖安装前开始捕获：

```sh
adb logcat -v threadtime -s MPAY.Listener:I > mpay-listener-connection.log
```

复现后停止捕获，或立即读取现存缓冲区：

```sh
adb logcat -d -v threadtime -s MPAY.Listener:I > mpay-listener-connection.log
```

按 app_start/restore_broadcast、reconnect_requested、service_created/service_connected 的顺序定位；
若出现 reconnect_reset_once 后仍然 reconnect_timeout，结合系统版本和授权开关结果继续核对。
日志用于诊断，不能据此证明特定机型的升级和后台行为已通过验收；实际覆盖安装由用户真机验收。

## 1.0.0 正式版构建记录

2026-11-08 完成正式版（versionCode=7）：内置规则revision=2、完整金额边界、付款模板、8dp删除菜单间距及页面文案精简；保留rc5日志分页/删除/弹窗与rc4监听恢复。

原镜像及Gradle缓存增量构建，`assembleRelease`、`lintRelease`在1分29秒完成。未新增Lint提示，原六项非阻断提示保留。未运行独立单元/仪器测试、模拟器、ADB安装、模拟通知或真实付款请求，实际收款由用户验收。

- 安装包：`mpay-listener-1.0.0.apk`，9,096,833字节。
- 包名：`cn.mpay.listener`，最低API26、目标API35。
- 原签名证书SHA-256：`9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715`。
- APK SHA-256：`b0571fc184850c00aaa733a8dd14c0288ee44bca3046387cf143186a3fbc50e0`。

签名、ZIP16KB、八个原生库ELF LOAD对齐、57份源码构建输入和下载摘要均已核对。Manifest、Room schema2、DataStore、监听恢复、收款签名与重试实现保持；覆盖升级保留配置、密钥、规则和日志，原7/30天保留策略照常生效。

## 1.0.0-rc5 构建记录

2026-11-08 完成日志分页、单条删除、统一确认弹窗和轻提示；沿用 rc4 的覆盖安装监听恢复。
复用原构建镜像、Gradle 缓存及签名，首次构建 1 分 31 秒；补充长提示三行限制后的最终增量构建 1 分 13 秒。
编译和 Android Lint 通过，无新增 Lint 提示，原六项非阻断提示保留。

- APK：`mpay-listener-1.0.0-rc5.apk`
- 包名：`cn.mpay.listener`，versionCode=5，最低 API26、目标 API35。
- 文件大小：9,112,869 字节。
- 原签名证书 SHA-256：`9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715`。

最终安装包 SHA-256：

```text
7600fd181081c731cec148da01368aede0e0ec74b374ced4edc81b9a39343b48
```

签名、ZIP 16KB、八个原生库 ELF LOAD 对齐、源码输入和下载摘要已核对。
Room schema 2、Manifest、配置存储和收款/重试协议保持，没有新增迁移或清数据步骤。
未执行独立单元/仪器测试、模拟器、ADB 安装、业务请求或实际日志删除，由用户真机验收。

## 1.0.0-rc4 构建记录

2026-11-08 release 编译与 Android Lint 通过，versionCode 为 4，APK 为 8,915,372 字节。
复用现有固定构建镜像、Gradle 缓存和原发布签名，最终构建耗时 1 分 20 秒。
证书 SHA-256 保持：

```text
9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715
```

APK SHA-256：

```text
b1fd5e4f933d24c2290122056281f062fc1b57a7fbd746b50f292947522e8821
```

包名、最低 API26、目标 API35、签名、ZIP16KB 和八个原生库 ELF LOAD 段对齐均已核对。
源码与构建输入、下载摘要一致；Manifest、数据库/schema、配置存储、通知提取和收款转发链路静态核对无变化。
Lint 无错误和新增提示，保留原有 6 条非阻断提示及一条编译接口弃用提示。
没有执行独立单元、仪器、模拟器、数据库迁移或真实通知测试。
覆盖安装后的恢复与红米 Note 14 Pro 实际表现由用户真机验收，不能把构建通过当成故障已在真机复现并消除。

## 1.0.0-rc3 构建记录

2026-11-08 release 编译与 Android Lint 通过，versionCode 为 3，APK 为 8,898,536 字节。
最终构建使用原固定镜像、Gradle 缓存与发布签名，证书 SHA-256 保持：

```text
9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715
```

APK SHA-256：

```text
1dfbef7d129bd5b56755281245548f61d7ee212ebd7845d1191c1adf0f250736
```

包名、API26 最低版本和 API35 目标版本已核对；签名、ZIP 16KB 及八个原生库 ELF LOAD 段对齐通过。
生成的 Room schema 2 仅替换通道密钥字段，规则表、日志表及索引保持；没有运行数据库迁移测试。
本次新增的 Compose 参数规范提示已消除；Lint 无错误，保留原有 6 条非阻断提示。
没有执行独立单元、仪器、模拟器或真实交易测试，切换效果、首尾行高与覆盖升级由用户真机验收。
旧开发版密钥不转换，覆盖安装后需重新填写密钥并启用通道。

## 1.0.0-rc2 构建记录

2026-11-08 release 编译与 Android Lint 通过。APK 为 8,898,284 字节，versionCode 为 2，
最低 API26、目标 API35，签名证书 SHA-256 与 rc1 完全一致：

```text
9a5b4bb07d0e52065e66ceebfa4cdee40edaa3810edcabca749af0f8c2097715
```

APK SHA-256：

```text
8c0854e13f09290325c1be9612e2c3e71c1e72c1130b765d046fe06ccf28fdc8
```

签名、ZIP 16KB 对齐及八个原生库的 ELF LOAD 段对齐检查通过；Room schema 与 rc1 摘要一致。
Lint 无错误，仍有 6 条电池豁免、资源目录限定及品牌矢量长度提示；编译保留一条剪贴板接口弃用提示。
没有设置 Lint 基线或屏蔽错误，没有执行独立单元、仪器、模拟器或真实交易测试。
真实覆盖升级、通知与心跳、机型布局由用户验收；安装新版时不要先卸载旧版。

## 1.0.0-rc1 构建记录

2026-11-07 使用独立 MPAY 镜像完成 release APK 编译和 Android Lint。
APK 大小 13,042,858 字节，包名、API 26 最低版本和 API 35 目标版本已从安装包读取确认。
APK v2 签名校验通过，ZIP 16 KB 对齐及全部内置原生库的 LOAD 段对齐检查通过。

SHA-256：

```text
cc90b5b8a33e56de87c1235576c3fbe7cedf618f18085bc95581f027c4c13798
```

Lint 没有错误；保留 6 条提示：用户主动请求电池优化豁免、最低版本资源目录限定，
以及四处原有品牌矢量路径长度。另有 Compose 图标和剪贴板接口弃用提示，
当前固定依赖仍支持这些接口。没有通过关闭 Lint、基线或忽略错误来放行构建。
APK 的真实通知、后台运行及多机型界面仍待人工验收。

Android 12 及以上显式关闭应用数据的云备份和设备迁移，只通过应用内导出配置，
避免将本机通知和密钥自动复制到其他设备。相关平台依据：
[Android 自动备份规则](https://developer.android.com/identity/data/autobackup)、
[自适应应用图标](https://developer.android.com/develop/ui/compose/system/icon_design_adaptive)。
