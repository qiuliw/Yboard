# Lemon 客服适配

启用插件后，Lemon 的原生聊天接口直接使用当前账号的面板工单。有未关闭工单时追加消息，工单关闭后收到的新消息会创建工单。Lemon 的聊天历史包含该账号的网页工单消息，现有网页工单接口照常使用。

后台与 Telegram 共用现有工单流程。开启「Telegram Bot 集成」的工单通知并绑定客服账号后，客服回复 Bot 的工单提醒即可。回复保存在原工单，并通过 WebSocket 推送给该账号的 Lemon 会话。离线期间的回复可以从消息历史读取。

## 启用与接口

在 Yboard 插件管理里安装并启用「Lemon 客服适配」，随后重启现有 `ws-server` 进程。自定义反向代理需将 `/api/v1/lemon-support/ws` 转发到原有的 WebSocket 服务。仓库的两份 Caddy 配置均已包含此路径。

后续接入时，`onlineSupport` 的 HTTP 和 WebSocket 基础地址都使用面板域名下的 `/api/v1/lemon-support` 前缀。Lemon 会分别追加 `/messages/`、`/files/` 和 `/ws`，认证沿用该账号的登录令牌。

Lemon 上传的图片保存在 `storage/app/lemon-support`。容器部署使用附件时，由处理上传和下载的 Web 服务持久化该目录。客服通过工单里的 24 小时附件链接查看图片。
