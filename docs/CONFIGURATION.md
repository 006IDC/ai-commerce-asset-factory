# 配置参考

唯一应用环境模板为 `apps/server/.example.env`。复制到同目录私密 `.env` 后配置；模板不包含实际密钥。

- APP_KEY：部署者生成的随机应用密钥，用于加密私有配置。已有数据时不要随意更换。
- ADMIN_INITIAL_PASSWORD：首次安装使用的强随机密码；不要使用演示测试密码上线。
- 数据库：选择 SQLite、MySQL 或 PostgreSQL 的 PDO 驱动，配置同一实例给 Web 与 Worker。
- 模型与内容检查：在后台配置 Sub2API 兼容图片网关，以及所需文本协议。视频支持 H3 V2 或 OpenAI Videos 兼容网关，默认关闭；应向实际服务商确认支持范围。
- 点数与套餐：按部署者自己的采购、售价和业务规则配置，模板价格不是收益承诺。
- 素材与 Worker：共享私有运行目录，按安装说明配置存储权限；不要让用户通过 URL 直接读取参考素材或凭据。
- 店铺经营：只有部署者具备平台授权和合法数据权限时才启用实际同步或发布；文件导入、预检和写入边界分别配置。

[文本/视觉协议配置](../apps/server/docs/TEXT_INFERENCE_PROTOCOLS.md) · [部署](DEPLOYMENT.md) · [安全报告](../SECURITY.md)
