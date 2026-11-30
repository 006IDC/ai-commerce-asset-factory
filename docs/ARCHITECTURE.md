# 源码与运行结构

`apps/server` 为 ThinkPHP 8 应用。PHP 负责商户权限、商品资料、提示词、任务队列、点数结算、素材归属、内容检查与审计。外部模型网关独立部署，通过受配置的公开协议调用，不把其管理面复制进应用。

商家创作由套图、自由创作、视频和生成记录组成；经营模块有独立的连接、选品、资料和上架准备页面。Web 与 `jobs:work` 共用数据库及私有素材。视频请求沿提交时的通道查询，结果未知时不盲目重复提交。

`app/controller` 负责入口与权限，`app/service` 管理业务状态，`view` 和 `public/static` 提供界面；`tests` 使用临时数据库和 Mock 验证同一业务合同。`scripts/build-release.sh` 只打包可部署文件。

本版不运行旧画布、ComfyUI 或 Ark Bridge。历史实现可从旧标签或提交查阅，不作为当前架构依赖。

经营基础已拥有 11 张运行表，商家七页由同一应用提供；迁移标识为 `20260830_001_commerce_foundation` 和 `20260830_002_commerce_listing_copy`。真实店铺读取器或商品发布器须经授权、适配与合同验证后才启用，未配置时失败关闭。扩展语义见 [经营扩展合同](EXTENSION_CONTRACTS.md)。
