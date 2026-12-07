# Changelog

## 0.3.0

订阅桥接在 XBoard 生成订阅前，按权限组注入机场节点。来源管理支持账户轮换、节点名前缀和分发顺序。各客户端使用本站订阅地址，由 XBoard 完成格式选择和版本过滤；sing-box、Hiddify 与 SFM 分别保留各外部节点的认证凭据。

上游下载使用内联 Clash/Mihomo YAML，直连重定向会检查目标地址。数据库加密保存设置、账户和节点缓存。管理员可按组预览 ClashMeta 配置，查看缓存和账户最近的访问方式。全站 Cloudflare 辅助服务处理的数据范围见[管理员手册](README.md#diagnostics)。

本版以 XBoard `cedar2025/Xboard@d826a3b` 构建。项目维护当前版本的全新安装和日常使用，旧版升级和数据迁移由站点管理员自行处理。构建基线、功能范围及上游凭据补丁的移除条件见源码中的 `docs/releases/v0.3.0.md`。
