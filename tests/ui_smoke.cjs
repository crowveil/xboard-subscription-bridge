// Real browser, synthetic authenticated API: no production credentials.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const { assets, pageUrl, mockApi, token, sourceName } = require('./ui_dom.cjs');

(async () => {
  const portable = process.env.BRIDGE_CHROMIUM_MODULE
    ? require(process.env.BRIDGE_CHROMIUM_MODULE)
    : null;
  const browser = await chromium.launch({
    headless: true,
    ...(portable
      ? {
          executablePath:
            process.env.BRIDGE_CHROMIUM_EXECUTABLE || (await portable.executablePath()),
          args: portable.args,
        }
      : { executablePath: process.env.BRIDGE_CHROMIUM_EXECUTABLE, args: ['--no-sandbox'] }),
  });
  try {
    const context = await browser.newContext({ viewport: { width: 1280, height: 960 } });
    const page = await context.newPage();
    const state = mockApi();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error));
    await context.addInitScript((value) => {
      localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value }));
    }, token);
    await context.route('https://panel.test/**', async (route) => {
      const req = route.request();
      const url = new URL(req.url());
      try {
        if (url.pathname.startsWith('/api/')) {
          const { data, status } = state.request(
            url,
            req.method(),
            req.headers().authorization,
            req.postDataJSON(),
          );
          return await route.fulfill({
            status,
            json: data,
            headers: { 'cache-control': 'no-store' },
          });
        }
        return await route.fulfill({ path: path.join(assets, path.basename(url.pathname)) });
      } catch (error) {
        errors.push(error);
        await route.abort();
      }
    });
    const nav = page.getByRole('navigation', { name: '管理页面' });
    const go = (name) => nav.getByRole('link', { name, exact: true }).click();
    const button = (name, root = page) => root.getByRole('button', { name, exact: true });
    const notice = page.locator('#bridge-notice');
    const main = page.locator('#bridge-page');
    const gate = page.getByRole('region', { name: '管理访问' });
    await page.goto(pageUrl);
    await page.locator('[aria-label="桥接统计"]').waitFor();
    assert.equal(
      await nav.getByRole('link', { name: '概览' }).getAttribute('aria-current'),
      'page',
    );
    await page.goto(pageUrl + '#sources');
    await page.waitForURL(pageUrl + '#sources');
    assert.equal(await nav.getByRole('link', { name: '上游账户' }).count(), 0);
    const edit = page.getByRole('dialog', { name: `编辑机场 · ${sourceName}` });
    await button(`编辑 ${sourceName}`).click();
    assert.equal(await edit.getByLabel('节点前缀', { exact: true }).inputValue(), '[1]');
    await button('取消', edit).click();
    await edit.waitFor({ state: 'hidden' });

    await button('添加机场').click();
    const source = page.getByRole('dialog', { name: '添加机场' });
    const interval = source.getByRole('spinbutton', { name: '定期轮换间隔（天）', exact: true });
    assert.equal(await interval.inputValue(), '30');
    await interval.fill('14');
    await source.getByLabel('机场网址', { exact: true }).fill('https://new.test');
    await source.getByLabel('登录邮箱', { exact: true }).fill('test@example.test');
    await source.getByLabel('登录密码', { exact: true }).fill('synthetic');
    await source.getByLabel('节点前缀', { exact: true }).fill('机场A');
    await source.getByLabel('朋友', { exact: true }).check();
    await button('保存并同步', source).click();
    await page.getByRole('heading', { name: 'new.test', exact: true }).waitFor();
    assert.deepEqual(state.config.sources[1].group_ids, ['2']);
    assert.equal(state.config.sources[1].prefix, '机场A');
    const newAirport = page
      .locator('article')
      .filter({ has: page.getByRole('heading', { name: 'new.test', exact: true }) });
    await newAirport
      .getByRole('button', { name: '拖动调整 new.test 的顺序' })
      .dragTo(page.locator('article').first(), { targetPosition: { x: 20, y: 4 } });
    await page.waitForFunction(
      () => document.querySelector('article h3')?.textContent === 'new.test',
    );
    assert.deepEqual(
      state.config.sources.map((s) => s.id),
      ['source-2', 'source-1'],
    );

    await go('订阅预览');
    await page.getByRole('combobox', { name: /^权限组/ }).selectOption('2');
    const download = page.waitForEvent('download');
    await button('下载预览配置').click();
    assert.equal((await download).suggestedFilename(), 'preview-2.yaml');
    await go('机场管理');
    const airport = page
      .locator('article')
      .filter({ has: page.getByRole('heading', { name: 'new.test', exact: true }) });
    await airport.getByText('账户维护', { exact: true }).click();
    await button('编辑账户', airport).click();
    const accountDialog = page.getByRole('dialog', { name: '编辑账户 · new.test' });
    await accountDialog.waitFor();
    await button('显示账户密码', accountDialog).click();
    assert.equal(await accountDialog.getByLabel(/^账户密码/).inputValue(), '');
    await button('隐藏账户密码', accountDialog).click();
    await accountDialog.getByText('自动检查与轮换', { exact: true }).click();
    await accountDialog.getByText(/检查账户时会同步上游最新订阅地址/).waitFor();
    assert.equal(await accountDialog.getByRole('checkbox').count(), 1);
    assert.equal(await accountDialog.getByLabel('检查间隔', { exact: true }).inputValue(), '21600');
    const editDays = accountDialog.getByLabel('定期轮换间隔（天）', { exact: true });
    assert.equal(await editDays.inputValue(), '14');
    await editDays.fill('60');
    await button('保存并同步', accountDialog).click();
    await airport.getByText('授权组内用户套餐到期或满 60 天', { exact: true }).waitFor();
    await go('设置与诊断');
    await button('编辑通知').waitFor();
    await page.getByLabel('请求超时（秒）', { exact: true }).fill('17');
    await button('保存设置').click();
    await notice.filter({ hasText: '配置已保存' }).waitFor();
    assert.equal(state.config.timeout, 17);

    const runtime = process.env.BRIDGE_SCREENSHOT_DIR || path.join(__dirname, 'runtime');
    fs.mkdirSync(runtime, { recursive: true });
    await go('机场管理');
    await page.getByRole('heading', { name: 'new.test', exact: true }).waitFor();
    await page.screenshot({ path: path.join(runtime, 'console-desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(runtime, 'console-mobile.png'), fullPage: true });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));

    await button('添加机场').click();
    const mode = source.getByLabel('接入方式', { exact: true });
    const panel = source.getByLabel('机场网址', { exact: true });
    const email = source.getByLabel('登录邮箱', { exact: true });
    const password = source.getByLabel('登录密码', { exact: true });
    const otp = source.getByLabel(/^2FA 密钥（Base32）/);
    assert.equal(await mode.inputValue(), 'airport');
    await panel.fill('https://example.test');
    await email.fill('other@example.test');
    await password.fill('synthetic');
    await mode.selectOption({ label: '赔钱机场' });
    assert.equal(await source.locator('input[type=url]').count(), 0);
    assert.equal(await interval.count(), 0);
    assert.equal(await email.inputValue(), '');
    assert.equal(await password.inputValue(), '');
    for (const width of [1280, 390, 320]) {
      await page.setViewportSize({ width, height: 844 });
      assert.ok(await source.evaluate((dialog) => dialog.scrollWidth <= dialog.clientWidth));
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      for (const [input, name] of [
        [password, '登录密码'],
        [otp, '2FA 密钥'],
      ]) {
        const toggle = button('显示' + name, source);
        const box = await input.boundingBox();
        const show = await toggle.boundingBox();
        assert.ok(box.width > 100 && box.x + box.width <= show.x);
        assert.ok(Math.abs(box.y - show.y) < 2 && show.x + show.width <= width);
      }
    }
    await email.fill('account@example.test');
    const pasted = ' .+&%<中文>  ';
    await password.fill(pasted);
    await otp.fill('ABCD EFGH IJKL MNOP');
    await button('显示登录密码', source).click();
    assert.equal(await password.getAttribute('type'), 'text');
    assert.equal(await password.inputValue(), pasted);
    assert.equal(await otp.getAttribute('type'), 'password');
    await button('显示2FA 密钥', source).click();
    await button('隐藏登录密码', source).click();
    assert.equal(await password.getAttribute('type'), 'password');
    assert.equal(await password.inputValue(), pasted);
    assert.equal(await otp.getAttribute('type'), 'text');
    assert.ok(await otp.evaluate((input) => input.checkValidity()));
    await mode.selectOption('airport');
    assert.equal(await otp.count(), 0);
    assert.equal(await panel.inputValue(), '');
    assert.equal(await email.inputValue(), '');
    assert.equal(await password.inputValue(), '');
    assert.equal(await interval.inputValue(), '30');
    await mode.selectOption('pqjc');
    assert.equal(await otp.inputValue(), '');
    assert.equal(await otp.getAttribute('type'), 'password');
    await email.fill('account@example.test');
    await password.fill('synthetic');
    await source.getByLabel('朋友', { exact: true }).check();
    await otp.fill('012345');
    assert.equal(await otp.evaluate((input) => input.checkValidity()), false);
    await otp.fill('ABCD EFGH IJKL MNOP');
    let submitted;
    await page.route(
      '**/admin/airport',
      async (route) => {
        submitted = route.request().postDataJSON().config;
        await route.fulfill({ status: 422, json: { error: 'UPSTREAM_LOGIN_INVALID' } });
      },
      { times: 1 },
    );
    await button('显示登录密码', source).click();
    await button('显示2FA 密钥', source).click();
    await button('保存并同步', source).click();
    await source
      .getByRole('status')
      .filter({ hasText: /核对邮箱和密码.*2FA 密钥和服务器时间/ })
      .waitFor();
    assert.equal(submitted.adapter, 'pqjc');
    assert.equal(await password.getAttribute('type'), 'password');
    assert.equal(await otp.getAttribute('type'), 'password');
    assert.equal(submitted.totp_secret, 'ABCD EFGH IJKL MNOP');
    assert.equal(Object.hasOwn(submitted, 'panel_url'), false);
    assert.equal(await otp.inputValue(), '');
    assert.equal(await password.inputValue(), '');
    await button('取消', source).click();

    await page.evaluate(() => {
      localStorage.removeItem('XBOARD_ACCESS_TOKEN');
      window.dispatchEvent(new StorageEvent('storage', { key: 'XBOARD_ACCESS_TOKEN' }));
    });
    await gate.getByRole('heading', { name: '需要管理员登录' }).waitFor();
    assert.equal(await main.isVisible(), false);
    assert.deepEqual(errors, []);
    console.log(
      'PASS: real browser console navigation, source edit/add, preview download, settings, logout and responsive layout.',
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
