# MPAY V1 研发文档

这里是 ThinkPHP + Layui 版的研发入口。先判断要处理的业务，再读对应专题。代码行为以目标版本的源码、安装基线和配置为准。

## 接手顺序

1. 查看当前分支、工作区和目标版本。本地维护环境先读根目录 `AGENTS.md`，再读 `docs/implementation-plan.md`，了解已完成事项、验证范围和风险。
2. 阅读 `docs/development-standards.md`，按下表定位实现。开发中只更新发生变化的专题。
3. 提交前核对代码、说明和实际验证结果。历史记录可追溯当时的决策，不代表现网状态。

## 本地资料地图

下列路径相对于 `docs/`。按仓库现行忽略规则，内部资料只存在于维护工作区。公开源码检出后可直接从右栏定位实现。

| 任务 | 本地专题 | 代码入口 |
| --- | --- | --- |
| 理解项目范围和目录 | `architecture/overview.md`、`architecture/structure.md` | [路由装配](../route/app.php)、[服务层](../app/service/) |
| 下单、收银台、确认与退款 | `architecture/payment.md` | [订单服务](../app/service/payment/order/) |
| 应用、通道与轮询 | `architecture/routing.md` | [选路服务](../app/service/payment/routing/) |
| 消息监听、查账和回调 | `architecture/collection.md` | [采集](../app/service/payment/collection/)、[收款回调](../app/service/payment/receipt/) |
| 商户通知和任务运行 | `architecture/notification.md`、`architecture/runtime.md` | [商户通知](../app/service/payment/notify/)、[命令注册](../config/console.php) |
| 数据关系、字典、迁移 | `database/overview.md`、`dictionary.md`、`migrations.md`（同目录） | [安装基线](../database/migrations/)、[安装服务](../app/service/system/install/) |
| 后端、页面和客户端 | `development/backend.md`、`frontend.md`、`clients.md`（同目录） | [HTTP 入口](../app/http/)、[页面脚本](../public/assets/js/) |
| 插件实现和表单 | `development/plugins.md`、`development/plugin-config.md` | [接口](../app/common/interface/)、[插件](../app/common/payment/) |
| 测试、部署、恢复和交付 | `development/testing.md`、`operations/` | [运行配置](../config/)、[命令实现](../app/command/) |

[收费插件维护与交付](paid-plugins/README.md)和[交付清单](paid-plugins/delivery.json)保留独立路径。框架原始说明位于本地 `development/framework-notice.md`，仓库许可见 [LICENSE.txt](../LICENSE.txt)。

## 文档边界

- 产品官网和用户教程由独立 VitePress 工程维护。此处记录实现、约束、验证和维护操作。
- [Wiki 源文件](wiki/Home.md)与[原有工具](wiki/tools/README.md)保留原路径。应用提供的 `/docs/` 是易支付接入页，对应 `public/docs/`，与本目录和独立官网分别维护。
- 已结束的方案、审查、实施记录在本地 `archive/README.md` 查找。每个现行主题保留一个维护位置，细节通过链接引用。
