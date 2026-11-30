# 经营扩展合同

创作与经营使用一个 ThinkPHP 代码库和发行包，在同一数据库和 Worker 中通过进程内 Service/Repository/Queue 协作。SQLite、MySQL、PostgreSQL 的应用模式保持一致，不为经营模块另启私有控制面。不得获取 Sub2API 上游账号；每店授权令牌独立加密保存，不能跨商户或连接读取。

## 扩展边界

shop_connection 管理店铺连接；shop_data_sync 只读取已授权数据；selection_provider 产生 SelectionCandidate；supply_matcher 形成合法供给匹配；product_import 产生 ProductDossierDraft；listing_publisher 接收 ListingDraft；asset_exporter 输出所属商户素材；webhook_subscriber 只消费经验证事件。未接真实适配器的边界失败关闭，不把演示配置当成已获得授权。

候选和商品草稿必须保留 provenance、collectedAt、来源及证据。缺少事实时返回 pendingConfirmation，不能以模型猜测覆盖商品硬事实。请求结果无法确认时标为 result_unknown，不能盲目重试以造成重复发布或扣费。

## 上架顺序与状态

Studio 登录 → 官方店铺授权 → 合法供给匹配 → 用户确认商品硬事实 → 平台动态预检 → 用户确认当前草稿版本 → 幂等提交 → 失败补偿。实际写入必须使用部署者自己的平台授权与当前有效草稿。

状态包括 needs_supply、supply_matched、needs_confirmation、preflight_failed、ready_to_confirm、submitting、reviewing、listed、result_unknown；它们是业务状态而非营销承诺。读取和发布接口每次显式携带商户ID与店铺连接ID，不依赖浏览器隐藏字段授权。

## 导入与网络

外部商品资料导入仅 HTTPS，抵御 DNS Rebinding；拒绝私网、回环和未核实的重定向目的地，并验证 Content-Type 与响应字节上限。平台返回地址和凭据须由合法授权入口管理；公共样例不附带实际商户、供应商或生产拓扑。

## 现有运行表

经营模块采用11张运行表：commerce_shop_connections、commerce_authorization_sessions、commerce_sync_runs、commerce_data_snapshots、commerce_selection_plans、commerce_selection_runs、commerce_selection_candidates、commerce_supply_items、commerce_product_dossiers、commerce_listing_publications、commerce_publication_events。新扩展必须复用实际消费者与既有租户边界，不预建无用的插件市场或另一套业务状态。
