// Real airport cards and maintenance actions with an isolated synthetic API.
const assert = require('node:assert/strict');
const test = require('node:test');
const { mockApi, consoleDom, waitFor, sourceName, sourceUrl } = require('./ui_dom.cjs');

async function airportPage(t, hash = '#sources') {
  const state = mockApi();
  const account = {
    source_id: 'source-1',
    revision: 'account-revision-1',
    configured: true,
    config: {
      enabled: true,
      adapter: 'airport',
      auth_mode: 'password',
      panel_url: 'https://upstream.test',
      email: 'airport@example.test',
      has_password: true,
      // Older summaries can still arrive from an open tab during an upgrade.
      remind_days: 7,
      sync_subscription: false,
      rotation_mode: 'manual',
      rotation_days: 5,
      rotation_verified: false,
    },
    info: { remaining_bytes: 4 * 1024 ** 3, expired_at: 1800000000 },
  };
  state.accounts = [account];
  state.accountActions = ({ action }) => {
    if (action === 'remove') {
      state.accounts = [];
      return { ok: true };
    }
    if (action === 'probe') account.checked_at = 1700000000;
    if (action === 'rotate') {
      account.rotation_at = 1700000000;
      account.refresh_pending = ['mihomo'];
    }
    return { ok: true, account };
  };
  const ui = consoleDom(t, { state, hash });
  await waitFor(
    () => ui.page.querySelector('article h3')?.textContent === sourceName,
    'airport card',
  );
  const maintenance = () => {
    const summary = [...ui.page.querySelectorAll('summary')].find(
      (s) => s.textContent.trim() === '账户维护',
    );
    assert.ok(summary, 'Account maintenance belongs to the airport');
    if (!summary.parentElement.open) summary.click();
    return summary.parentElement;
  };
  return { ...ui, maintenance };
}

const actions = (state) => state.calls.filter((c) => c.action === 'account-action');

function toggleSecret(control, name) {
  const dialog = control.closest('dialog');
  const toggle = dialog.querySelector(`button[aria-controls="${control.id}"]`);
  const show = control.type === 'password';
  const value = control.value;
  assert.ok(toggle, name);
  assert.equal(toggle.type, 'button');
  assert.equal(toggle.getAttribute('aria-label'), (show ? '显示' : '隐藏') + name);
  toggle.click();
  assert.equal(control.type, show ? 'text' : 'password');
  assert.equal(control.value, value);
  assert.equal(toggle.textContent, show ? '隐藏' : '显示');
}

test('credentials can be checked independently without submitting, retaining or fetching secrets', async (t) => {
  const { w, d, page, state, click, field, set, maintenance } = await airportPage(t);
  await waitFor(() => !page.hasAttribute('aria-busy'), 'form ready');
  const requests = state.calls.length;
  click('编辑账户', maintenance());
  const edit = d.querySelector('dialog[open]');
  const saved = field('账户密码', edit);
  toggleSecret(saved, '账户密码');
  assert.equal(saved.value, '', 'Stored password stays private');
  click('取消', edit);
  await waitFor(() => !page.hasAttribute('aria-busy'), 'account editor closed');

  click('添加机场', page);
  const dialog = d.querySelector('dialog[open]');
  const mode = field('接入方式', dialog);
  const generic = field('登录密码', dialog);
  set(generic, 'synthetic');
  toggleSecret(generic, '登录密码');
  set(mode, 'pqjc', 'change');
  const password = field('登录密码', dialog);
  const otp = field('2FA 密钥（Base32）', dialog);
  assert.equal(password.type, 'password');
  assert.equal(password.value, '');
  assert.equal(otp.type, 'password');
  const pasted = ' .+&%<中文>  ';
  set(password, pasted);
  set(otp, 'abcd efgh-ijkl mnop');
  toggleSecret(password, '登录密码');
  assert.equal(otp.type, 'password');
  toggleSecret(otp, '2FA 密钥');
  assert.equal(password.type, 'text');
  toggleSecret(password, '登录密码');
  assert.equal(otp.type, 'text');
  assert.ok(!dialog.textContent.includes(pasted));
  assert.ok(!dialog.innerHTML.includes(otp.value));
  Object.defineProperty(d, 'hidden', { value: true });
  d.dispatchEvent(new w.Event('visibilitychange'));
  assert.equal(otp.type, 'password');
  assert.equal(otp.value, 'abcd efgh-ijkl mnop');
  toggleSecret(password, '登录密码');
  w.dispatchEvent(new w.Event('pagehide'));
  assert.equal(password.type, 'password');
  assert.equal(password.value, pasted);
  toggleSecret(password, '登录密码');
  toggleSecret(otp, '2FA 密钥');
  click('取消', dialog);
  for (const control of [password, otp]) {
    assert.equal(control.type, 'password');
    assert.equal(control.value, '');
  }
  assert.equal(state.calls.length, requests);
});

test('airport list syncs the selected account and its nodes', async (t) => {
  const { w, d, nav, page, state, click } = await airportPage(t, '#sources');
  assert.equal(w.location.hash, '#sources');
  assert.equal(nav.querySelector('[aria-current=page]').textContent, '机场管理');
  assert.ok(![...nav.querySelectorAll('a')].some((link) => link.textContent === '上游账户'));
  assert.equal(page.querySelectorAll('article').length, 1);
  assert.equal(page.querySelector('img'), null);
  assert.ok(page.textContent.includes('管理员'));
  assert.ok(!page.textContent.includes(sourceUrl));
  assert.ok(!page.textContent.includes('Telegram 通知'));
  click('立即同步', page);
  await waitFor(
    () => d.querySelector('#bridge-notice').textContent.includes('已同步'),
    'sync finished',
  );
  const posts = state.calls.filter((c) => c.method === 'POST');
  assert.deepEqual(
    posts.map(({ action, body }) => [action, body]),
    [['airport-sync', { source_id: 'source-1' }]],
  );
});

test('maintenance on an airport supports probe and editing auto-check without replacing its saved login', async (t) => {
  const { d, page, state, click, field, set, maintenance } = await airportPage(t);
  click('检测面板', maintenance());
  await waitFor(
    () => d.querySelector('#bridge-notice').textContent.includes('账户操作完成'),
    'probe completed',
  );
  assert.deepEqual(
    actions(state).map((c) => c.body),
    [{ source_id: 'source-1', action: 'probe', confirm: false }],
  );
  click('编辑账户', maintenance());
  const dialog = d.querySelector('dialog[open]');
  assert.equal(field('账户密码', dialog).value, '');
  assert.match(dialog.textContent, /同步上游最新订阅地址/);
  assert.match(dialog.textContent, /授权组内有用户套餐到期，或距上次成功轮换达到设定天数/);
  assert.doesNotMatch(dialog.textContent, /提前提醒|轮换方式|已实测/);
  assert.equal(dialog.querySelectorAll('input[type=checkbox]').length, 1);
  set(field('检查间隔', dialog), '3600', 'change');
  await waitFor(() => !page.hasAttribute('aria-busy'), 'editor ready');
  const days = field('定期轮换间隔（天）', dialog);
  assert.equal(days.value, '30', 'Old rotation_days is ignored');
  for (const value of ['', '0', '366', '2.5']) {
    set(days, value);
    assert.equal(days.checkValidity(), false);
    click('保存并同步', dialog);
    assert.ok(!state.calls.some((c) => c.action === 'account-save'));
  }
  set(days, '1');
  click('保存并同步', dialog);
  await waitFor(() => !d.querySelector('dialog[open]'), 'account updated');
  const save = state.calls.find((c) => c.action === 'account-save');
  assert.equal(save.body.source_id, 'source-1');
  assert.equal(save.body.revision, 'account-revision-1');
  assert.equal(save.body.config.adapter, 'airport');
  assert.equal(save.body.config.check_interval, 3600);
  assert.equal(save.body.config.rotation_interval_days, 1);
  await waitFor(
    () => page.textContent.includes('授权组内用户套餐到期或满 1 天'),
    'updated summary',
  );
  click('编辑账户', maintenance());
  assert.equal(field('定期轮换间隔（天）', d.querySelector('dialog[open]')).value, '1');
  for (const key of [
    'remind_days',
    'sync_subscription',
    'rotation_mode',
    'rotation_days',
    'rotation_verified',
  ]) {
    assert.ok(!Object.hasOwn(save.body.config, key), key);
  }
  assert.equal(save.body.config.password || '', '');
});

test('rotation and unlinking require confirmation and preserve the original source and permissions', async (t) => {
  const { d, page, state, click, button, maintenance } = await airportPage(t);
  const opened = () => d.querySelector('dialog[open]');
  for (const [label, action, result] of [
    ['重置上游订阅', 'rotate', () => page.textContent.includes('节点等待刷新')],
    ['解除账户关联', 'remove', () => button('关联账户', page)],
  ]) {
    const count = actions(state).length;
    click(label, maintenance());
    assert.equal(opened().querySelector('h2').textContent, label);
    assert.equal(actions(state).length, count);
    click('取消', opened());
    assert.equal(opened(), null);
    assert.equal(actions(state).length, count);
    assert.ok(!result());
    click(label, maintenance());
    click(label, opened());
    await waitFor(() => result() && !page.hasAttribute('aria-busy'), action);
    assert.deepEqual(
      actions(state)
        .slice(count)
        .map((c) => c.body),
      [{ source_id: 'source-1', action, confirm: true }],
    );
  }
  assert.equal(state.config.sources[0].url, sourceUrl);
  assert.deepEqual(state.config.sources[0].group_ids, ['1']);
  assert.equal(button('重置上游订阅', page), undefined);
  click('关联账户', page);
  assert.ok(
    d.querySelector('dialog[open]'),
    'An old URL-only airport can link its account in place',
  );
});

test('Telegram notifications open in settings and do not send a test message merely by opening', async (t) => {
  const { d, page, go, click, state, button, field, set } = await airportPage(t);
  go('设置与诊断');
  const edit = await waitFor(() => button('编辑通知', page), 'notifications in settings');
  assert.ok(page.textContent.includes('Telegram 通知'));
  assert.match(page.textContent, /账户检查异常和订阅轮换通知/);
  assert.doesNotMatch(page.textContent, /到期提醒|上游到期/);
  assert.ok(button('发送测试消息', page));
  edit.click();
  const dialog = d.querySelector('dialog[open]');
  assert.equal(dialog.getAttribute('aria-label'), 'Telegram 通知设置');
  const token = field('机器人 Token', dialog);
  assert.equal(token.type, 'password');
  set(token, 'synthetic-token');
  toggleSecret(token, '机器人 Token');
  click('取消', dialog);
  assert.equal(token.value, '');
  assert.equal(token.type, 'password');
  assert.equal(state.calls.filter((c) => c.action === 'notifications').length, 0);
});

test('adding PQJC uses fixed endpoints, a Base32 secret and the selected prefix and groups', async (t) => {
  const { page, d, click, state, field, set } = await airportPage(t);
  click('添加机场', page);
  const dialog = d.querySelector('dialog[open]');
  const mode = field('接入方式', dialog);
  assert.equal(mode.value, 'airport');
  assert.match(mode.selectedOptions[0].textContent, /XBoard.*V2Board/);
  set(field('机场网址', dialog), 'https://example.test');
  set(field('登录邮箱', dialog), 'user@example.test');
  set(field('登录密码', dialog), 'synthetic');
  set(field('节点前缀', dialog), '自定义');
  field('朋友', dialog).click();
  set(mode, 'pqjc', 'change');
  assert.equal(mode.selectedOptions[0].textContent, '赔钱机场');
  assert.equal(dialog.querySelector('input[type=url]'), null);
  assert.doesNotMatch(dialog.textContent, /轮换|重置/);
  const email = field('登录邮箱', dialog);
  const password = field('登录密码', dialog);
  const otp = field('2FA 密钥（Base32）', dialog);
  assert.equal(email.value, '');
  assert.equal(password.value, '');
  assert.equal(otp.type, 'password');
  assert.equal(otp.getAttribute('spellcheck'), 'false');
  assert.equal(otp.autocomplete, 'off');
  set(email, 'account@example.test');
  set(password, 'synthetic-password');
  await waitFor(() => !page.hasAttribute('aria-busy'), 'add form ready');
  for (const value of [
    '',
    '123456',
    '12a456',
    'ABCDEFGHIJKLMNO',
    'ABCDEFGHIJKLMNOP0',
    'A'.repeat(129),
  ]) {
    set(otp, value);
    assert.equal(otp.checkValidity(), false);
    click('保存并同步', dialog);
    assert.ok(!state.calls.some((c) => c.action === 'airport'));
  }
  set(otp, 'abcd efgh-ijkl mnop');
  click('保存并同步', dialog);
  await waitFor(() => !dialog.open && page.querySelectorAll('article').length === 2, 'PQJC added');
  assert.deepEqual(state.calls.find((c) => c.action === 'airport').body, {
    revision: 'revision-1',
    prefix: '自定义',
    group_ids: ['2'],
    config: {
      adapter: 'pqjc',
      auth_mode: 'password',
      email: 'account@example.test',
      password: 'synthetic-password',
      totp_secret: 'abcd efgh-ijkl mnop',
    },
  });
  for (const input of [otp, password, email]) assert.equal(input.value, '');
  const card = page.querySelectorAll('article')[1];
  assert.match(card.textContent, /赔钱机场/);
  assert.doesNotMatch(card.textContent, /轮换|重置|example\.test|synthetic|abcd efgh-ijkl mnop/);
});

test('linking PQJC to a subscription clears secrets on mode changes and after a failed login', async (t) => {
  const { page, d, click, state, button, field, set } = consoleDom(t, { hash: '#sources' });
  await waitFor(() => button('关联账户', page), 'link account button');
  click('关联账户', page);
  const dialog = d.querySelector('dialog[open]');
  const mode = field('接入方式', dialog);
  const fill = () => {
    set(field('账户邮箱', dialog), 'account@example.test');
    set(field('账户密码', dialog), 'synthetic-password');
    set(field('2FA 密钥（Base32）', dialog), 'abcd efgh-ijkl mnop');
  };
  set(mode, 'pqjc', 'change');
  fill();
  set(mode, 'airport', 'change');
  assert.equal(field('账户邮箱', dialog).value, '');
  assert.equal(field('账户密码', dialog).value, '');
  assert.equal(dialog.querySelector('input[autocomplete=off][type=password]'), null);
  assert.match(dialog.textContent, /轮换/);
  set(mode, 'pqjc', 'change');
  assert.equal(field('2FA 密钥（Base32）', dialog).value, '');
  fill();
  const request = state.request;
  state.request = () => ({ data: { error: 'UPSTREAM_PQJC_TOTP_REQUIRED' }, status: 422 });
  await waitFor(() => !page.hasAttribute('aria-busy'), 'link form ready');
  toggleSecret(field('账户密码', dialog), '账户密码');
  toggleSecret(field('2FA 密钥（Base32）', dialog), '2FA 密钥');
  click('保存并同步', dialog);
  await waitFor(() => dialog.textContent.includes('HTTP 422'), 'code rejected');
  assert.equal(dialog.querySelectorAll('input[type=password]').length, 2);
  assert.match(dialog.querySelector('[role=status]').textContent, /有效的 2FA 密钥/);
  for (const key of ['账户邮箱', '账户密码', '2FA 密钥（Base32）'])
    assert.equal(field(key, dialog).value, '');
  state.request = request;
  fill();
  click('保存并同步', dialog);
  await waitFor(() => !dialog.open && button('编辑账户', page), 'account linked');
  const save = state.calls.find((c) => c.action === 'account-save');
  assert.equal(save.body.source_id, 'source-1');
  assert.equal(save.body.revision, null);
  assert.equal(save.body.config.adapter, 'pqjc');
  assert.equal(save.body.config.totp_secret, 'abcd efgh-ijkl mnop');
  assert.deepEqual(state.config.sources[0].group_ids, ['1']);
  assert.equal(state.config.sources[0].prefix, '[1]');
});

test('PQJC onboarding identifies the upstream step and never promises an unsaved retry', async (t) => {
  const { page, d, click, state, field, set, button } = consoleDom(t, { hash: '#sources' });
  await waitFor(() => button('添加机场', page), 'add available');
  click('添加机场', page);
  const dialog = d.querySelector('dialog[open]');
  set(field('接入方式', dialog), 'pqjc', 'change');
  set(field('登录邮箱', dialog), 'user@example.test');
  set(field('登录密码', dialog), 'dummy-password');
  set(field('2FA 密钥（Base32）', dialog), 'ABCDEFGHIJKLMNOP');
  field('朋友', dialog).click();
  await waitFor(() => !page.hasAttribute('aria-busy'), 'add ready');
  state.request = () => ({
    status: 422,
    data: {
      error: 'UPSTREAM_UNAVAILABLE',
      upstream_stage: 'pqjc_info',
      upstream_status: 502,
      trace: 'aabbccddeeff0011',
      message: 'sensitive-fixture',
    },
  });
  click('保存并同步', dialog);
  await waitFor(() => dialog.textContent.includes('aabbccddeeff0011'), 'safe error details');
  const error = dialog.querySelector('[role=status]').textContent;
  assert.match(error, /查询账户信息失败.*上游 HTTP 502.*本次未保存/);
  assert.doesNotMatch(error, /退避|422|sensitive-fixture|dummy-password|ABCDEFGHIJKLMNOP/);
});

test('PQJC keeps a stored key for edits and asks for a key on accounts created with a code', async (t) => {
  const state = mockApi();
  const account = {
    source_id: 'source-1',
    revision: 'account-revision-1',
    configured: true,
    config: {
      adapter: 'pqjc',
      has_password: true,
      has_totp_secret: true,
      enabled: true,
      check_interval: 21600,
    },
  };
  state.accounts = [account];
  const { d, page, click, field, set, button } = consoleDom(t, { state, hash: '#sources' });
  const edit = async () => {
    click('编辑账户', page);
    await waitFor(() => !page.hasAttribute('aria-busy'), 'account editor ready');
    const dialog = d.querySelector('dialog[open]');
    assert.equal(field('接入方式', dialog).value, 'pqjc');
    assert.equal(dialog.querySelector('input[type=url]'), null);
    assert.doesNotMatch(dialog.textContent, /重置|轮换|Token|Cookie/);
    for (const key of ['账户邮箱', '账户密码', '2FA 密钥（Base32）'])
      assert.equal(field(key, dialog).value, '');
    return dialog;
  };
  await waitFor(() => button('编辑账户', page), 'PQJC account');
  assert.equal(button('重置上游订阅', page), undefined);
  assert.doesNotMatch(page.textContent, /轮换/);
  const first = await edit();
  assert.match(first.textContent, /已加密保存/);
  set(field('账户密码', first), 'synthetic');
  assert.equal(field('2FA 密钥（Base32）', first).required, false);
  set(field('账户邮箱', first), 'changed@example.test');
  assert.equal(field('2FA 密钥（Base32）', first).required, true);
  set(field('账户邮箱', first), '');
  set(field('账户密码', first), '');
  assert.equal(field('2FA 密钥（Base32）', first).required, false);
  set(field('检查间隔', first), '3600', 'change');
  account.error = 'UPSTREAM_PQJC_TOTP_REQUIRED';
  account.config.has_totp_secret = false;
  click('保存并同步', first);
  await waitFor(
    () => !first.open && page.textContent.includes('有效的 2FA 密钥'),
    'expired session',
  );
  const saves = () => state.calls.filter((c) => c.action === 'account-save');
  const expected = {
    adapter: 'pqjc',
    auth_mode: 'password',
    enabled: true,
    check_interval: 3600,
    email: '',
    password: '',
    totp_secret: '',
  };
  assert.deepEqual(saves()[0].body.config, expected);
  assert.match(page.textContent, /编辑账户.*有效的 2FA 密钥/);
  const second = await edit();
  assert.equal(field('2FA 密钥（Base32）', second).required, true);
  click('保存并同步', second);
  assert.equal(saves().length, 1);
  delete account.error;
  set(field('2FA 密钥（Base32）', second), 'ABCDEFGHIJKLMNOP');
  click('保存并同步', second);
  await waitFor(() => !second.open, 'first key saved');
  assert.deepEqual(saves()[1].body.config, { ...expected, totp_secret: 'ABCDEFGHIJKLMNOP' });
  assert.match(page.textContent, /自动重新登录.*已配置/);
  assert.doesNotMatch(page.textContent, /ABCDEFGHIJKLMNOP/);
  assert.equal(state.calls.filter((c) => c.action === 'airport-sync').length, 2);
});

test('generic V2Board still supports token and cookie login, independently of PQJC', async (t) => {
  const state = mockApi();
  const config = {
    adapter: 'v2board',
    auth_mode: 'token',
    has_authorization: true,
    enabled: false,
    check_interval: 14400,
    rotation_interval_days: 14,
    panel_url: 'https://upstream.test',
    api_url: 'https://upstream.test/api/v1',
  };
  state.accounts = [{ source_id: 'source-1', configured: true, revision: 'rev', config }];
  const { d, page, click, field, set, button } = consoleDom(t, { state, hash: '#sources' });
  await waitFor(() => button('编辑账户', page), 'generic account');
  click('编辑账户', page);
  const dialog = d.querySelector('dialog[open]');
  assert.equal(field('接入方式', dialog).value, 'airport');
  assert.equal(field('面板适配', dialog).value, 'v2board');
  assert.equal(field('账户鉴权方式', dialog).value, 'token');
  const loginToken = field('登录 Token（auth_data）', dialog);
  assert.equal(loginToken.type, 'password');
  set(loginToken, 'synthetic');
  toggleSecret(loginToken, '登录 Token');
  set(field('账户鉴权方式', dialog), 'cookie', 'change');
  const cookie = field('登录 Cookie', dialog);
  assert.equal(cookie.value, '');
  assert.equal(cookie.type, 'password');
  set(cookie, 'synthetic-cookie');
  toggleSecret(cookie, '登录 Cookie');
  await waitFor(() => !page.hasAttribute('aria-busy'), 'generic editor ready');
  click('保存并同步', dialog);
  await waitFor(() => !dialog.open, 'generic account saved');
  const { has_authorization, ...previous } = config;
  assert.deepEqual(state.calls.find((c) => c.action === 'account-save').body.config, {
    ...previous,
    auth_mode: 'cookie',
    cookie: 'synthetic-cookie',
    email: '',
  });
});
