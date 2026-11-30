# 部署与发行

## 环境与目录

PHP 8.2+，推荐受支持的 PHP 8.3 或更新版本；安装 PDO 数据库驱动、cURL、Mbstring、OpenSSL、Fileinfo、GD、XML 和 ZIP。应用 Web 根必须是 `apps/server/public`，不能暴露应用根或 `.env`。Nginx 示例在 [asset-factory.example.conf](../infra/nginx/asset-factory.example.conf)。

使用发布包时按包内 [安装说明](../apps/server/README_INSTALL.md) 安装；源码部署在 `apps/server` 执行 `composer install --no-dev --prefer-dist --no-interaction`。将实际环境变量写入受控 `.env`，设置随机 APP_KEY 和管理员初始强密码。Web/PHP-FPM 与 Worker 使用同一配置和私有素材目录。

## 安装与 Worker

运行 `php think app:install` 和 `php think app:upgrade`。启动 Web 后验证 `/api/health` 和安装锁，再登录后台配置模型、内容检查、存储与点数。长期任务消费者为 `php think jobs:work`，可使用 [systemd 示例](../infra/systemd/asset-factory-worker.service)。本仓仅提供模板，不自动改部署者的系统服务。

## 升级与回退

先保存数据库、素材、实际配置及当前版本，隔离复制后验证升级。新版沿用同一套创作队列和点数账务；旧画布/桥接不再启用。升级失败先停止新任务和消费者，再根据备份时点恢复配套数据库与代码，保护升级后新增业务。不要仅覆盖旧代码而忽略数据库变化。

## 构建发行包

在已提交的准确版本执行：

```sh
cd apps/server
composer validate --strict
composer audit --locked --no-dev
scripts/build-release.sh 0.66.0-open-source.1
```

发行脚本安装生产依赖，排除环境配置、运行数据、测试输出和开发依赖，输出 ZIP 及源码来源说明。测试时允许在隔离目录显式设置 `ALLOW_UNVERSIONED_RELEASE=1`；正式发行必须对应已提交源码。下载后核对 Release 中的 SHA256SUMS，不把 GitHub 自动源码 ZIP 当成含生产依赖的安装包。

## 验证

先运行 README 的合同、提示词与 DOM 回归；对发行包在全新临时目录执行 `tests/install_smoke.php`，再验证 Web/Worker、任务结果及备份恢复。没有配置真实模型通道时不要宣称已完成真实付费生成。测试只用合成资料与本地 Mock。
