# Lemon 客服适配

Lemon 客服是按账号保存的连续对话，消息、历史、附件和已读状态由本插件维护。网页客服继续使用面板工单。

启用现有「Telegram Bot 集成」、沿用原 Bot 和 Webhook，并绑定管理员或客服账号。客服在 Telegram 私聊中直接回复以「Lemon 在线客服」开头的通知，回复会保存到对应的 Lemon 会话并实时推送。离线期间的回复可以从消息历史读取。

## 启用与接口

在 Yboard 插件管理里安装并启用「Lemon 客服适配」，随后重启现有 `ws-server` 进程。自定义反向代理需将 `/api/v1/lemon-support/ws` 转发到原有的 WebSocket 服务。仓库的两份 Caddy 配置均已包含此路径。

后续接入时，`onlineSupport` 的 HTTP 和 WebSocket 基础地址都使用面板域名下的 `/api/v1/lemon-support` 前缀。Lemon 会分别追加 `/messages/`、`/files/` 和 `/ws`，认证沿用该账号的登录令牌。

Lemon 上传的图片保存在 `storage/app/lemon-support`。容器部署使用附件时，由处理上传和下载的 Web 服务持久化该目录。客服通过 Telegram 通知里的 24 小时附件链接查看图片。
