# AI 商品素材工厂

面向电商商家的开源素材工作台，支持商品套图、对话式图片创作、视频任务与素材下载，并提供独立的店铺经营入口。

[安装与使用](docs/repository-guide.md) · [部署说明](docs/DEPLOYMENT.md) · [配置参考](docs/CONFIGURATION.md) · [版本下载](https://github.com/006IDC/ai-commerce-asset-factory/releases) · [变更记录](CHANGELOG.md)

**当前源码版本：0.66.0-open-source.1。** 发行包以 Releases 为准。

## 能做什么

- 商品套图：保存商品资料、选择套图规格、确认生成；支持参考图片和结果下载。
- 自由创作：对话式提交图片创作要求，保留会话、参考图、生成记录和继续创作入口。
- 视频任务：文生视频、首帧和 H3 多图参考，异步查询、播放和下载；默认关闭，配置通道和点数后再启用。
- 店铺与上架准备：独立授权、文件导入、选品、货源、商品资料、上架预检和操作核对；实际平台写入须具备部署者自己的平台权限。
- 运营后台：商户、套餐、点数、提示词、模型、内容安全、任务、存储和审计。

本版使用新版 PHP 创作与经营链路，同时保留公开主线已修复的依赖与前端地址校验。旧画布、ComfyUI 编辑和 Ark Bridge 不再作为本版运行组件；旧源码与发行仍可从 Git 历史查询，升级前请备份数据库及素材并阅读部署说明。

## 开始使用

需要 PHP 8.2+、Composer 2，以及 PDO、cURL、Mbstring、OpenSSL、Fileinfo、GD、XML、ZIP。数据库支持 SQLite、MySQL 和 PostgreSQL。

```sh
cd apps/server
cp .example.env .env
# 在私密 .env 中设置 APP_KEY 和 ADMIN_INITIAL_PASSWORD
composer install
php think app:install
php think app:upgrade
php think run -H 127.0.0.1 -p 8088
```

后台入口 `/admin/login`，商家入口 `/login`，安装向导 `/install`。AI 功能需要部署者自己的上游网关和凭据；本仓不提供账户、密钥或免费模型额度。Web 与 Worker 需要共享应用数据库及私有素材目录。

## 开发与验证

```sh
cd apps/server
composer validate --strict
composer audit --locked --no-dev
php tests/run-contracts.php
php tests/unit/prompt_renderer_test.php
node tests/dom_security_regression.js
```

测试使用临时数据库、合成商户和本地 Mock，不调用真实付费模型。安装包构建见 [部署说明](docs/DEPLOYMENT.md)，贡献与安全反馈见 [CONTRIBUTING](CONTRIBUTING.md) 和 [SECURITY](SECURITY.md)。

## 许可

由 [006IDC](https://github.com/006IDC) 维护。自有源码按 [Apache License 2.0](LICENSE) 发布；框架、图标和依赖保留各自版权及许可，见 [NOTICE](NOTICE) 与 [第三方声明](THIRD_PARTY_NOTICES.md)。
