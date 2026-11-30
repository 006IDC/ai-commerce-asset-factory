# Sub2API 模型网关

Sub2API 是本系统外部部署的模型网关，负责上游账号、服务密钥、物理模型、请求路由、限流和网关日志。业务应用继续负责商户、套餐、点数、任务、提示词、素材和业务结算，两套系统不共用用户体系。

本仓库不包含 Sub2API 源码或账号池实现。请按 Sub2API 上游项目文档独立安装，并只向 Studio 签发最小权限服务凭据。

## 连接示例

```dotenv
SUB2API_BASE_URL=http://127.0.0.1:3002
SUB2API_SERVICE_KEY=example-application-service-key
DEFAULT_IMAGE_MODEL=example-image-model
```

管理端反向代理示例位于 `infra/nginx/sub2api.conf`，示例域名为 `ai-console.example.com`。

## 边界

- Sub2API 管理模型账号、上游凭据、物理模型和网关路由，不管理商户点数。
- 商品套图和自由创作由图片 Worker 直接调用 Sub2API。
- 服务凭据必须保存在部署环境的受保护配置中，不得进入仓库、前端、工作流 JSON 或日志。
- 建议只在回环地址或隔离的私有服务网络开放 Sub2API；公网管理入口必须使用 HTTPS 和管理端认证。
- 物理模型名称和上游账号只属于 Sub2API。业务系统只保存已同步的逻辑模型及其能力快照。

## 上线前验证

1. 业务应用凭据只能访问所需模型接口。
2. 模型能力同步成功，未发布模型不能进入业务路由。
3. 同一个幂等键不会触发重复收费请求。
4. 超时、响应大小、错误映射和网关日志均符合部署策略。
