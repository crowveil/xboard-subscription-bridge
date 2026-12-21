# XBoard Subscription Bridge

订阅桥接把一个或多个上游机场的节点，按 XBoard 权限组追加到用户原有的订阅中。例如，你可以让「进阶组」同时看到自建节点和合作机场的节点，让「基础组」继续只使用自建节点。用户保留自己的 XBoard 订阅地址，管理员在一个控制台管理机场账户、节点缓存和分发权限。

**当前插件版本为 0.3.1，构建基线为 XBoard `cedar2025/Xboard@d826a3b`。** 本项目维护当前版本的安装与运行，旧版升级和数据迁移由站点管理员自行处理。

上游机场需提供 Clash/Mihomo 格式的内联节点。用户更新订阅时，插件读取已授权来源的有效缓存，把可转换的节点放在本站节点之后。XBoard 按该次请求的客户端标识、版本和模板生成订阅。外部节点使用机场分配的凭据。

## Quick start

1. 准备一个 XBoard 权限组，以及一个可登录、获准用于节点分发的兼容机场账户。上游订阅须能返回含有效内联 `proxies` 的 Clash/Mihomo YAML。上游若声明了任何 `proxy-providers` 条目，即使同时包含内联节点，整份上游配置也会被拒绝。
2. 首次安装时，在 XBoard 插件管理中上传 `ExternalNodeBridge-0.3.1.zip` 并启用。可在 Releases 查找对应版本，或在本仓库根目录执行 `python3 tools/build.py --package`，从 `dist/0.3.1/` 取安装包。[GitHub Releases](https://github.com/crowveil/xboard-subscription-bridge/releases)
3. 在已登录 XBoard 管理员的浏览器中打开插件「配置」显示的地址。进入「机场管理 → 添加机场」，选择接入方式。通用 XBoard / V2Board 填写机场网址、邮箱和密码。选择「赔钱机场」时，填写邮箱、密码和验证器的 Base32 设置密钥，无需填写网址。勾选权限组后点「保存并同步」。
4. 进入「订阅预览」选择该权限组，核对可注入的节点。再用该组有效用户的实际客户端更新原有订阅，并连接一个机场节点。首次接入、账户轮换、备份和常见故障的完整步骤见[管理员使用手册](ExternalNodeBridge/README.md)。

## Documentation

赔钱机场账户使用已保存的会话，过期后由插件生成动态码重新登录。请先阅读[密钥保管与账户检查说明](ExternalNodeBridge/README.md#pqjc)。该接入方式不支持重置或轮换上游订阅。

需要配置 XBoard 的「订阅模板 → ClashMeta」时，可从随安装包提供的[精简 mihomo 模板](ExternalNodeBridge/examples/mihomo.yaml)开始。

| 要做什么                                             | 去哪里                                         |
| ---------------------------------------------------- | ---------------------------------------------- |
| 配置机场、调整来源顺序，排查用户看不到节点或账户暂停 | [管理员使用手册](ExternalNodeBridge/README.md) |
| 了解本版特性和适用范围                               | [0.3.1 版本说明](docs/releases/v0.3.1.md)      |
| 了解订阅生成和缓存机制，在本地测试或构建             | [开发与测试](docs/development.md)              |
| 准备 GitHub 版本和下载附件                           | [发布流程](docs/publishing.md)                 |

本项目采用 MIT 许可证，兼容性测试中的 XBoard 源码另附来源和许可证。[项目许可证](LICENSE) · [测试代码来源](tests/upstream/README.md) · [测试代码许可证](tests/upstream/LICENSE)
