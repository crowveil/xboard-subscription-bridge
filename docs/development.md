# 开发与测试

当前维护范围为 0.3.1 的安装与运行，旧版升级及数据迁移由站点管理员自行处理。

## 订阅生成

`ExternalNodeBridge/Plugin.php` 通过 XBoard 的 `client.subscribe.servers` 钩子接收原生节点列表。可用节点和权限组来自 XBoard；桥接插件按用户组读取有权访问的来源缓存，通过 `Services/ExternalNodeMapper.php` 将可表示的节点追加到本次请求的原生数组。插件从上游读取内联 mihomo 节点，保留能用 XBoard 内部字段表达的连接参数。各客户端请求使用同一套转换规则。XBoard 使用原始请求选择生成器，执行版本过滤并填充模板。sing-box 的凭据兼容补丁与停用验证命令见[兼容补丁说明](releases/v0.3.0.md#xboard-上游兼容补丁)。

XBoard 每分钟调用插件登记的两个调度任务。`Services/Refresher.php` 刷新到期来源，`Services/SourceFetcher.php` 获取并解析上游返回的 YAML。`Services/Upstream/` 处理账户检查、订阅轮换和通知。订阅下载使用已生成的缓存。

## 赔钱机场账户

`Services/Upstream/PqjcAdapter.php` 使用固定站点及接口，读取登录页公开参数，不执行上游脚本。账户请求直接发往上游，禁止重定向。`PqjcTotp.php` 在发起登录时按 30 秒周期生成六位动态码。首次添加和变更凭据先验证登录及账户信息，再保存账户。账户检查复用会话，只有缺少会话或账户查询明确返回过期状态才会尝试登录一次。

使用 `vendor/bin/phpunit --filter Pqjc` 运行专用回归。测试使用虚构账户和模拟 HTTP 响应，覆盖动态码时间边界、凭据保留、失败回滚、会话复用、自动重登和错误分类。请勿在测试、日志或问题报告中加入真实账户资料。

## 本地验证

在仓库根目录使用 PHP 8.3、Composer、Node.js 22 和 Python 3。PHP 测试需要 mbstring、PDO SQLite、Sodium 和支持 AES-256-GCM 的 OpenSSL。

```bash
composer install
npm ci
composer format:check
npm run format:check
python3 tools/build.py --check
composer test
npm test
python3 -m unittest discover -s tests -p 'test_publish.py' -v
npx playwright install chromium
npm run test:browser
python3 tools/build.py --package
```

本版构建目标是 XBoard `cedar2025/Xboard@d826a3b`，客户端分发路径已在该基线的隔离测试站验收。`tests/upstream/` 中的自动化测试样本取自 `4f48e61`，仅覆盖套件引用的代码路径。[测试样本来源与版权](../tests/upstream/README.md)

PHPUnit 从空 SQLite 库验证安装、权限组授权、来源刷新、缓存持久化和混合订阅。测试分别核对两个本站用户和多个机场在 sing-box、Hiddify 与 SFM 下的节点凭据。DOM 和浏览器测试使用模拟管理员接口。Python 发布测试在临时 Git 仓库中验证测试门槛、标签、安装包和附件校验。

GitHub Actions 先核对控制台资源摘要，再从本次安装 ZIP 解压 `ExternalNodeBridge/` 并运行测试。部分使用原生 ClashMeta 预览的样本会触发基线生成器的 `preg_match` 警告，涉及原生策略组的固定成员。[Tests 工作流](../.github/workflows/test.yml)

更新控制台资源后运行 `python3 tools/build.py` 刷新页面引用的资源摘要。构建结果位于 `dist/<版本>/`。正式发布步骤见[发布流程](publishing.md)。
