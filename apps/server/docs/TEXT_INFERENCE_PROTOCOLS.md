# 文本与图片理解协议

Studio 的文本与图片审核、AI 上架文案可选用独立上游。默认 `TEXT_GATEWAY_ENABLED=0`，继续使用现有 Sub2API 路由。启用后只切换填写了模型的能力，未填写模型的能力继续使用原通道。选定的独立通道报错时按原业务的失败策略处理。

在受控运行环境中设置以下变量，并重启应用/Worker：

| 变量 | 内容 |
|---|---|
| `TEXT_GATEWAY_ENABLED` | `1` 启用独立文本上游；`0` 保持现有链路 |
| `TEXT_GATEWAY_PROTOCOL` | `openai_chat`、`openai_responses`、`anthropic_messages`、`gemini_generate_content` |
| `TEXT_GATEWAY_BASE_URL` | 上游 API 根地址，可带 `/v1` 或 `/v1beta` 前缀。公网 HTTPS 使用标准 443 端口，本机隔离测试可用 `http://127.0.0.1` 加端口。 |
| `TEXT_GATEWAY_SERVICE_KEY` | 该文本上游专用凭据，不复用视频或 Sub2API 密钥 |
| `TEXT_GATEWAY_SAFETY_TEXT_MODEL` | 文本审核模型名 |
| `TEXT_GATEWAY_SAFETY_VISION_MODEL` | 支持图片理解的模型名 |
| `TEXT_GATEWAY_LISTING_COPY_MODEL` | 上架文案模型名 |

只有为各能力填好模型且上游返回正确内容，相关操作才会成功。图片审核发送已上传图片的 base64 数据；所选模型必须支持视觉输入。OpenAI Chat 与 Responses 分别请求 `/v1/chat/completions`、`/v1/responses`，Anthropic Messages 请求 `/v1/messages`，Gemini 请求 `/v1beta/models/{model}:generateContent`。这些是文本/图片理解接口，不能据此推断视频生成可用。

Anthropic 直连需要绑定工作区的 API 凭据。接口请求与输出使用本地 Mock 验证协议形状。接入时需要验证所选上游的认证、模型、审核结果格式和计费，凭据由运行环境安全注入。
