# 开发指南

应用源码在 apps/server。入口由 controller 与 route/app.php 管理，service 持有业务状态，view/public/static 提供当前创作和经营界面。新增功能先确认状态、素材、点数和租户归属；不要另造重复队列或账本。

修改后运行 README 所列合同、提示词、DOM和依赖检查；网络测试只使用本地Mock，安装测试只针对全新临时目录。不调用真实付费模型、不使用真实商户或生产数据库。

[架构](ARCHITECTURE.md) · [经营扩展合同](EXTENSION_CONTRACTS.md) · [路由归属](ROUTE_OWNERSHIP.md) · [部署](DEPLOYMENT.md)
