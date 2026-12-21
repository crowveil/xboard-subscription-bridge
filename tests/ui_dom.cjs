// Run the real console against a synthetic API; browser-only APIs are shimmed.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const assets = path.join(__dirname, '../ExternalNodeBridge/resources/assets');
const pageUrl = 'https://panel.test/plugins/external_node_bridge/console.html';
const token = 'synthetic-admin-token';
const sourceName = '来源 <img alt="literal markup">';
const sourceUrl = 'https://source.test/sub?token=synthetic';
const groups = [
  { id: 1, name: '管理员' },
  { id: 2, name: '朋友' },
];
const yaml = 'proxies:\n  - {name: demo, password: "***"}\n';
const navigation = ['概览', '机场管理', '订阅预览', '设置与诊断'];

function mockApi() {
  const state = {
    authorized: true,
    revision: 'revision-1',
    config: {
      timeout: 15,
      max_stale: 86400,
      sources: [
        {
          id: 'source-1',
          name: sourceName,
          prefix: '[1]',
          url: sourceUrl,
          enabled: true,
          interval: 3600,
          group_ids: ['1'],
          targets: ['mihomo'],
        },
      ],
    },
    calls: [],
    errors: [],
    accounts: [],
    accountActions: null,
    runtime: {},
  };
  const reply = (data, status = 200) => ({ data, status });
  const version = require('../ExternalNodeBridge/config.json').version;
  state.request = (url, method, authorization, body) => {
    const { pathname, searchParams } = new URL(url, pageUrl);
    const base = '/api/v1/external-node-bridge/admin/';
    assert.ok(pathname.startsWith(base), pathname);
    assert.equal(authorization, token);
    const action = pathname.slice(base.length);
    state.calls.push({ action, method, query: Object.fromEntries(searchParams), body });
    if (!state.authorized) return reply({ error: 'NOT_SIGNED_IN' }, 403);
    if (action === 'session' && method === 'GET') return reply({ version });
    if (action === 'settings' && method === 'GET')
      return reply({
        config: state.config,
        revision: state.revision,
        groups,
      });
    if (action === 'settings' && method === 'POST') {
      if (body.revision !== state.revision) return reply({ error: 'SETTINGS_CHANGED' }, 422);
      state.revision += '-next';
      state.config = structuredClone(body.config);
      state.config.sources.forEach((source, i) => {
        source.id ||= `source-${i + 1}`;
        source.prefix ??= `[${source.name}]`;
      });
      return reply({ ok: true, config: state.config, revision: state.revision });
    }
    if (action === 'airport' && method === 'POST') {
      if (body.revision !== state.revision) return reply({ error: 'SETTINGS_CHANGED' }, 422);
      state.config.sources.push({
        id: 'source-2',
        name: 'new.test',
        prefix: body.prefix || '[new.test]',
        url: 'https://new.test/sub',
        airport: true,
        enabled: true,
        group_ids: body.group_ids,
      });
      state.accounts.push({
        source_id: 'source-2',
        revision: 'account-revision-2',
        configured: true,
        config: {
          enabled: true,
          adapter: body.config.adapter || 'airport',
          panel_url: body.config.panel_url,
          rotation_interval_days: body.config.rotation_interval_days,
          has_password: true,
          has_totp_secret: !!body.config.totp_secret,
        },
      });
      state.revision += '-next';
      return reply({ result: { count: 1 } });
    }
    if (action === 'airport-sync' && method === 'POST') {
      const source = state.config.sources.find((s) => s.id === body.source_id);
      assert.ok(source, 'Only a saved airport may be synced');
      return reply({
        result: { source_id: source.id, count: 7, usable: true, updated_at: 1700000000 },
        account: state.accounts.find((a) => a.source_id === source.id) || null,
      });
    }
    if (action === 'overview' && method === 'GET') {
      const sources = state.config.sources.map(({ url, prefix, targets, ...source }, i) => ({
        ...source,
        ...state.runtime[source.id],
        count: i === 0 ? 42 : 0,
        usable: i === 0,
        updated_at: i === 0 ? Math.floor(Date.now() / 1000) - 60 : 0,
      }));
      const enabled = sources.filter((s) => s.enabled);
      return reply({
        sources,
        groups: groups.map((group) => {
          const authorized = sources.filter((s) => s.group_ids.includes(String(group.id)));
          return {
            ...group,
            source_ids: authorized.map((s) => s.id),
            source_count: authorized.length,
          };
        }),
        totals: {
          sources: sources.length,
          enabled_sources: enabled.length,
          external_nodes: enabled.reduce((sum, source) => sum + source.count, 0),
          failing_sources: 0,
        },
      });
    }
    if (action === 'preview' && method === 'GET')
      return reply({
        yaml,
        self_count: 2,
        external_count: 1,
        sources: [{ name: state.config.sources[0].name, state: 'ok', count: 1 }],
        groups: [{ name: '🚀 节点选择', type: 'select', count: 3 }],
      });
    if (action === 'accounts' && method === 'GET')
      return reply({ accounts: state.accounts, notifications: {} });
    if (action === 'account-save' && method === 'POST') {
      let account = state.accounts.find((a) => a.source_id === body.source_id);
      if (!account) {
        account = { source_id: body.source_id, revision: null, config: {} };
        state.accounts.push(account);
      }
      assert.equal(body.revision, account.revision);
      account.configured = true;
      const { password, totp_secret, authorization, cookie, ...updated } = body.config;
      if (updated.adapter === 'pqjc') delete updated.email;
      account.config = {
        ...updated,
        has_password: !!password || account.config.has_password,
        has_totp_secret: !!totp_secret || account.config.has_totp_secret,
      };
      return reply({ account });
    }
    if (action === 'account-action' && method === 'POST' && state.accountActions)
      return reply(state.accountActions(body));
    if (action === 'status' && method === 'GET') return reply({ events: [], debug_active: false });
    if (action === 'cf-helper' && method === 'POST')
      return reply({ reachable: body.url === 'http://solver.internal:8191', compatible: true });
    assert.fail(`Unexpected request: ${method} ${pathname}`);
  };
  return state;
}

function consoleDom(t, { state = mockApi(), signedIn = true, hash = '' } = {}) {
  const { JSDOM } = require(process.env.BRIDGE_JSDOM_MODULE || 'jsdom');
  const dom = new JSDOM(fs.readFileSync(path.join(assets, 'console.html'), 'utf8'), {
    url: pageUrl + hash,
    runScripts: 'outside-only',
  });
  const w = dom.window;
  const d = w.document;
  t.after(() => {
    w.close();
    assert.deepEqual(state.errors, []);
  });
  if (signedIn) w.localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: token }));
  // Simulate an OS dark preference so system mode differs from forced light.
  w.matchMedia = () => ({ matches: true, addEventListener() {} });
  w.HTMLDialogElement.prototype.showModal = function () {
    this.open = true;
  };
  w.HTMLDialogElement.prototype.close = function (value) {
    this.open = false;
    if (value !== undefined) this.returnValue = value;
    this.dispatchEvent(new w.Event('close'));
  };
  d.addEventListener('submit', (event) => {
    if (event.target.getAttribute('method') !== 'dialog') return;
    event.preventDefault();
    event.target.closest('dialog').close(event.submitter.value);
  });
  const downloads = [];
  let blob;
  w.Blob = globalThis.Blob;
  w.URL.createObjectURL = (data) => {
    blob = data;
    return 'blob:https://panel.test/mock';
  };
  w.URL.revokeObjectURL = () => {};
  w.HTMLAnchorElement.prototype.click = function () {
    downloads.push({ name: this.download, blob });
  };
  w.fetch = async (url, options) => {
    try {
      const { data, status } = state.request(
        url,
        options.method,
        options.headers.Authorization,
        options.body && JSON.parse(options.body),
      );
      return { ok: status < 400, status, text: async () => JSON.stringify(data) };
    } catch (error) {
      state.errors.push(error);
      throw error;
    }
  };
  for (const script of d.querySelectorAll('script[src]')) {
    const name = new URL(script.src).pathname.split('/').pop();
    w.eval(fs.readFileSync(path.join(assets, name), 'utf8'));
  }
  const page = d.querySelector('#bridge-page');
  const nav = d.querySelector('nav');
  const gate = d.querySelector('#bridge-gate');
  const byText = (root, selector, label) =>
    [...root.querySelectorAll(selector)].find((node) => node.textContent.trim() === label);
  const button = (label, root = d) => byText(root, 'button', label);
  const click = (label, root = d) => {
    const target = button(label, root);
    assert.ok(target && !target.disabled, `Clickable button: ${label}`);
    target.click();
  };
  const field = (label, root = page) => {
    const control =
      [...root.querySelectorAll('[aria-label]')].find(
        (node) => node.getAttribute('aria-label') === label,
      ) ||
      [...root.querySelectorAll('label')]
        .find((node) => (node.querySelector('span') || node).textContent.trim() === label)
        ?.querySelector('input, textarea, select');
    assert.ok(control?.matches('input, textarea, select'), `Control: ${label}`);
    return control;
  };
  const set = (control, value, type = 'input') => {
    control.value = value;
    control.dispatchEvent(new w.Event(type, { bubbles: true }));
  };
  const go = (label) => {
    const link = byText(nav, 'a', label);
    assert.ok(link && !nav.hidden, `Visible nav item: ${label}`);
    link.dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true }));
  };
  return { w, d, state, downloads, page, nav, gate, button, click, field, set, go };
}

async function waitFor(condition, description) {
  for (let i = 0; i < 100; i++) {
    const value = condition();
    if (value) return value;
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
  assert.fail(`Timed out: ${description}`);
}

if (require.main === module) {
  test('administrator login gates protected routes, including cross-tab logout', async (t) => {
    const { w, state, nav, gate, page, click } = consoleDom(t, { signedIn: false });
    await waitFor(() => gate.textContent.includes('需要管理员登录'), 'login gate');
    assert.equal(nav.hidden, true);
    assert.equal(page.hidden, true);
    assert.deepEqual(state.calls, []);

    w.localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: token }));
    click('重新检查', gate);
    await waitFor(() => page.querySelector('[aria-label="桥接统计"]'), 'reopened overview');
    assert.equal(gate.hidden, true);
    assert.equal(nav.hidden, false);
    w.localStorage.removeItem('XBOARD_ACCESS_TOKEN');
    w.dispatchEvent(new w.StorageEvent('storage', { key: 'XBOARD_ACCESS_TOKEN' }));
    assert.equal(page.hidden, true);
    assert.equal(nav.hidden, true);
    assert.match(gate.textContent, /需要管理员登录/);
    assert.equal(page.childElementCount, 0);
  });

  test('an API rejection of administrator credentials hides protected pages immediately', async (t) => {
    const { state, nav, gate, page, go } = consoleDom(t);
    await waitFor(() => page.querySelector('[aria-label="桥接统计"]'), 'protected overview');
    state.authorized = false;
    go('机场管理');
    await waitFor(() => gate.textContent.includes('需要管理员登录'), 'backend access rejection');
    const rejectedPageCalls = state.calls.slice(
      state.calls.findIndex((c) => c.action === 'settings') + 1,
    );
    assert.ok(rejectedPageCalls.some((c) => c.method === 'GET' && c.action === 'overview'));
    assert.ok(rejectedPageCalls.every((c) => c.method === 'GET'));
    assert.equal(page.hidden, true);
    assert.equal(nav.hidden, true);
    assert.equal(page.childElementCount, 0);
  });

  test('header navigation and overview render API stats and source names as text', async (t) => {
    const { state, nav, page } = consoleDom(t);
    const stats = await waitFor(() => page.querySelector('[aria-label="桥接统计"]'), 'overview');
    assert.deepEqual(
      [...nav.querySelectorAll('a')].map((link) => link.textContent),
      navigation,
    );
    assert.equal(nav.querySelector('[aria-current=page]').textContent, '概览');
    assert.deepEqual(
      state.calls.map(({ action, method }) => [method, action]),
      [
        ['GET', 'session'],
        ['GET', 'settings'],
        ['GET', 'overview'],
      ],
    );
    assert.deepEqual(
      Object.fromEntries(
        [...stats.querySelectorAll('.stat')]
          .slice(0, 3)
          .map((stat) => [
            stat.querySelector('.label').textContent,
            stat.querySelector('strong').textContent,
          ]),
      ),
      { 外部来源: '1 / 1', 外部节点: '42', 异常来源: '0' },
    );
    assert.ok([...page.querySelectorAll('td')].some((cell) => cell.textContent === sourceName));
    assert.equal(page.querySelector('img'), null);
    assert.ok(!page.textContent.includes(sourceUrl));
  });

  test('source add/edit posts the revision and preserves draft on conflict until confirmed reload', async (t) => {
    const ui = consoleDom(t);
    const { d, state, page, field, set, click, button, go } = ui;
    const writes = () => state.calls.filter((c) => c.action === 'settings' && c.method === 'POST');
    const opened = () => d.querySelector('dialog[open][aria-label]');
    await waitFor(() => !ui.nav.hidden, 'navigation');
    go('机场管理');
    await waitFor(() => button('添加机场', page), 'airports');
    click('添加机场', page);
    let dialog = opened();
    set(field('机场网址', dialog), 'https://new.test');
    set(field('登录邮箱', dialog), 'user@example.test');
    set(field('登录密码', dialog), 'synthetic-password');
    set(field('节点前缀', dialog), '测试标记');
    const interval = field('定期轮换间隔（天）', dialog);
    assert.equal(interval.value, '30');
    set(interval, '365');
    field('朋友', dialog).click();
    await waitFor(() => !page.hasAttribute('aria-busy'), 'editor ready');
    click('保存并同步', dialog);
    await waitFor(() => !opened() && page.textContent.includes('new.test'), 'airport saved');
    const create = state.calls.find((c) => c.action === 'airport');
    assert.equal(create.body.revision, 'revision-1');
    assert.equal(create.body.config.rotation_interval_days, 365);
    assert.equal(create.body.prefix, '测试标记');
    assert.deepEqual(state.config.sources[1].group_ids, ['2']);
    const airport = [...page.querySelectorAll('article')].find(
      (card) => card.querySelector('h3')?.textContent === 'new.test',
    );
    assert.ok(airport, 'Created airport and its account appear on a single card');
    click('编辑机场', airport);
    dialog = opened();
    assert.equal(field('节点前缀', dialog).value, '测试标记');
    field('朋友', dialog).click();
    const oldRevision = state.revision;
    state.revision = 'other-admin-revision';
    state.config.sources[1].name = '他人已修改';
    await waitFor(() => !page.hasAttribute('aria-busy'), 'editor ready');
    click('保存', dialog);
    await waitFor(() => button('重新载入配置', dialog), 'conflict recovery action');
    assert.match(dialog.textContent, /HTTP 422/);
    assert.equal(writes()[0].body.revision, oldRevision);
    assert.equal(field('朋友', dialog).checked, false);
    assert.equal(state.config.sources[1].name, '他人已修改');
    click('重新载入配置', dialog);
    const confirm = d.querySelector('dialog[open]:not([aria-label])');
    click('放弃并重载', confirm);
    await waitFor(() => !opened() && page.textContent.includes('他人已修改'), 'latest config');
    assert.equal(writes().length, 1);
    assert.equal(
      state.calls.filter((c) => c.action === 'settings' && c.method === 'GET').length,
      3,
    );
  });

  test('a URL-only airport can sync and change authorization in place', async (t) => {
    const { d, state, page, field, set, click, button } = consoleDom(t, { hash: '#sources' });
    const airport = () => page.querySelector('article');
    await waitFor(() => airport() && button('关联账户', airport()), 'existing subscription');
    click('立即同步', airport());
    await waitFor(
      () => d.querySelector('#bridge-notice').textContent.includes('已同步'),
      'legacy sync',
    );
    const sync = state.calls.find((c) => c.action === 'airport-sync');
    assert.deepEqual(sync.body, { source_id: 'source-1' });
    assert.deepEqual(state.accounts, []);
    click('编辑机场', airport());
    const dialog = d.querySelector('dialog[open]');
    set(field('节点前缀', dialog), '自定义标记');
    field('朋友', dialog).click();
    await waitFor(() => !page.hasAttribute('aria-busy'), 'editor ready');
    click('保存', dialog);
    await waitFor(
      () => !d.querySelector('dialog[open]') && page.textContent.includes('朋友'),
      'groups updated',
    );
    assert.equal(state.config.sources[0].url, sourceUrl);
    assert.equal(state.config.sources[0].id, 'source-1');
    assert.equal(state.config.sources[0].prefix, '自定义标记');
    assert.deepEqual(state.config.sources[0].group_ids, ['1', '2']);
  });

  test('group preview requests masked YAML and downloads the same contents', async (t) => {
    const ui = consoleDom(t);
    const { nav, page, state, go, field, set, button, click, downloads } = ui;
    await waitFor(() => !nav.hidden, 'navigation');
    go('订阅预览');
    await waitFor(() => page.querySelector('select'), 'preview group selector');
    assert.equal(
      state.calls.some(({ action }) => action === 'preview'),
      false,
    );
    set(field('权限组'), '2', 'change');
    await waitFor(() => button('下载预览配置', page), 'preview response');
    assert.deepEqual(
      state.calls.filter(({ action }) => action === 'preview'),
      [{ action: 'preview', method: 'GET', query: { group_id: '2' }, body: undefined }],
    );
    assert.equal(page.querySelector('pre[aria-label="脱敏 YAML"]').textContent, yaml);
    assert.match(page.textContent, /节点选择/);
    assert.equal(page.querySelector('img'), null);
    click('下载预览配置', page);
    assert.equal(downloads.length, 1);
    assert.equal(downloads[0].name, 'preview-2.yaml');
    assert.equal(downloads[0].blob.type, 'application/yaml');
    assert.equal(await downloads[0].blob.text(), yaml);
  });

  test('settings saves timeout and preserves sources', async (t) => {
    const { nav, page, state, go, field, set, button, click, d } = consoleDom(t);
    const originalSources = structuredClone(state.config.sources);
    await waitFor(() => !nav.hidden, 'navigation');
    go('设置与诊断');
    await waitFor(() => button('保存设置', page), 'settings form');
    assert.equal(button('保存设置', page).disabled, true);
    assert.doesNotMatch(
      page.textContent,
      /mihomo 客户端关键词|上游 User-Agent|转换器|检测连接与版本|分隔节点名称/,
    );
    set(field('请求超时（秒）'), '17');
    click('保存设置', page);
    await waitFor(
      () => d.querySelector('#bridge-notice').textContent.includes('配置已保存'),
      'settings saved',
    );
    const write = state.calls.find((c) => c.action === 'settings' && c.method === 'POST');
    assert.equal(write.body.revision, 'revision-1');
    assert.ok(!Object.hasOwn(write.body.config, 'client_keywords'));
    assert.ok(!Object.hasOwn(write.body.config, 'upstream_user_agent'));
    assert.ok(!Object.hasOwn(write.body.config, 'converter_url'));
    assert.ok(!Object.hasOwn(write.body.config, 'separator_names'));
    assert.equal(write.body.config.timeout, 17);
    assert.deepEqual(write.body.config.sources, originalSources);
    assert.equal(button('保存设置', page).disabled, true);
  });

  test('settings saves the Cloudflare helper target and tests it', async (t) => {
    const { w, page, state, go, field, set, button, click, d, nav } = consoleDom(t);
    await waitFor(() => !nav.hidden, 'navigation');
    go('设置与诊断');
    await waitFor(() => button('保存设置', page), 'settings form');
    const toggle = field('Cloudflare 辅助验证');
    assert.equal(toggle.type, 'checkbox');
    const url = field('辅助容器地址');
    set(url, 'http://solver.internal:8191');
    toggle.checked = false;
    toggle.dispatchEvent(new w.Event('change', { bubbles: true }));
    click('保存设置', page);
    await waitFor(
      () => d.querySelector('#bridge-notice').textContent.includes('配置已保存'),
      'settings saved',
    );
    const write = state.calls.find((c) => c.action === 'settings' && c.method === 'POST');
    assert.equal(write.body.config.cf_helper_enabled, false);
    assert.equal(write.body.config.cf_helper_url, 'http://solver.internal:8191');
    click('测试连接', page);
    await waitFor(
      () => d.querySelector('.bridge-helper-status').textContent.includes('接口正常'),
      'helper probe',
    );
    assert.equal(
      state.calls.find((c) => c.action === 'cf-helper').body.url,
      'http://solver.internal:8191',
    );
  });

  test('airport cards can be reordered by dragging the handle or with arrow controls', async (t) => {
    const state = mockApi();
    state.config.sources.push({
      ...structuredClone(state.config.sources[0]),
      id: 'source-2',
      name: 'second.test',
      prefix: '[2]',
      url: 'https://second.test/sub',
    });
    const ui = consoleDom(t, { state, hash: '#sources' });
    const { w, d, page, click } = ui;
    const card = (id) => page.querySelector(`article[data-airport-id="${id}"]`);
    await waitFor(
      () =>
        card('source-1') &&
        card('source-2') &&
        page.querySelectorAll('.bridge-drag-handle').length === 2,
      'drag handles',
    );
    const dragEvent = (type, clientY) => {
      const event = new w.Event(type, { bubbles: true, cancelable: true });
      Object.defineProperty(event, 'dataTransfer', {
        value: { effectAllowed: '', dropEffect: '', setData() {} },
      });
      Object.defineProperty(event, 'clientY', { value: clientY });
      return event;
    };
    card('source-2').querySelector('.bridge-drag-handle').dispatchEvent(dragEvent('dragstart', 0));
    card('source-1').dispatchEvent(dragEvent('dragover', 0));
    card('source-1').dispatchEvent(dragEvent('drop', 0));
    await waitFor(() => state.config.sources[0].id === 'source-2', 'dropped before the first card');
    assert.deepEqual(
      state.config.sources.map((s) => s.id),
      ['source-2', 'source-1'],
    );
    await waitFor(
      () =>
        page.querySelectorAll('article')[0]?.dataset.airportId === 'source-2' &&
        d.querySelector('#bridge-notice').textContent.includes('已移动到'),
      'reordered cards and notice',
    );
    click('↓', card('source-2'));
    await waitFor(
      () =>
        state.config.sources[0].id === 'source-1' &&
        page.querySelectorAll('article')[0]?.dataset.airportId === 'source-1' &&
        d.querySelector('#bridge-notice').textContent.includes('之后'),
      'arrow moved it back and repainted',
    );
    assert.deepEqual(
      state.config.sources.map((s) => s.id),
      ['source-1', 'source-2'],
    );
    assert.match(page.textContent, /拖动机场左侧手柄/);
  });

  test('airport cards show which requests used the Cloudflare container', async (t) => {
    const state = mockApi();
    state.config.sources.push({
      ...structuredClone(state.config.sources[0]),
      id: 'source-2',
      name: 'second.test',
      prefix: '[2]',
      url: 'https://second.test/sub',
    });
    state.runtime['source-1'] = { via_helper: true };
    state.runtime['source-2'] = { via_helper: false };
    state.accounts = [
      {
        source_id: 'source-1',
        revision: 'account-revision-1',
        configured: true,
        access_via: 'cf_helper',
        access_at: 1700000000,
        config: { enabled: true, adapter: 'airport', panel_url: 'https://upstream.test' },
      },
    ];
    const { page } = consoleDom(t, { state, hash: '#sources' });
    const card = (id) => page.querySelector(`article[data-airport-id="${id}"]`);
    await waitFor(() => card('source-2'), 'airport cards');
    assert.match(card('source-1').textContent, /经 Cloudflare 容器/);
    assert.match(card('source-1').textContent, /节点获取[\s\S]*经 Cloudflare 辅助容器/);
    assert.match(card('source-1').textContent, /账户访问[\s\S]*经 Cloudflare 辅助容器/);
    assert.doesNotMatch(card('source-1').textContent, /直接访问/);
    assert.doesNotMatch(card('source-2').textContent, /经 Cloudflare 容器/);
    assert.match(card('source-2').textContent, /节点获取[\s\S]*直接访问/);
    assert.doesNotMatch(card('source-2').textContent, /账户访问/);
  });

  test('theme button cycles system → light → dark → system', async (t) => {
    const { d, w } = consoleDom(t, { signedIn: false });
    const theme = d.querySelector('[data-kit-theme]');
    await waitFor(() => theme.textContent.includes('跟随系统'), 'initial theme');
    assert.equal(d.documentElement.dataset.theme, 'dark');
    for (const [mode, label, palette] of [
      ['light', '浅色', 'light'],
      ['dark', '深色', 'dark'],
      ['system', '跟随系统', 'dark'],
    ]) {
      theme.click();
      assert.equal(theme.textContent, label);
      assert.equal(w.localStorage.getItem('xboard-plugin-console-theme'), mode);
      assert.equal(d.documentElement.dataset.theme, palette);
    }
  });
}

module.exports = { assets, pageUrl, token, mockApi, consoleDom, waitFor, sourceName, sourceUrl };
