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
  const { d, page, go, click, state, button } = await airportPage(t);
  go('设置与诊断');
  const edit = await waitFor(() => button('编辑通知', page), 'notifications in settings');
  assert.ok(page.textContent.includes('Telegram 通知'));
  assert.match(page.textContent, /账户检查异常和订阅轮换通知/);
  assert.doesNotMatch(page.textContent, /到期提醒|上游到期/);
  assert.ok(button('发送测试消息', page));
  edit.click();
  const dialog = d.querySelector('dialog[open]');
  assert.equal(dialog.getAttribute('aria-label'), 'Telegram 通知设置');
  click('取消', dialog);
  assert.equal(state.calls.filter((c) => c.action === 'notifications').length, 0);
});
