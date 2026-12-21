'use strict';
(() => {
  const K = window.Kit;
  const { el, fmt, field, table, status, stat } = K;
  const { explain, pqjcStep, hideSecrets } = window.BridgeAccounts;
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) hideSecrets(document);
  });
  window.addEventListener('pagehide', () => hideSecrets(document));
  const apiBase = '/api/v1/external-node-bridge/admin/';
  const nav = el('nav', { class: 'kit-nav', 'aria-label': '管理页面', hidden: true });
  const header = K.header({ title: '订阅桥接', version: '…', nav });
  const page = document.getElementById('bridge-page');
  const gate = document.getElementById('bridge-gate');
  const noticeBox = document.getElementById('bridge-notice');
  document.getElementById('bridge-header').append(header);
  document
    .getElementById('bridge-intro')
    .append(
      K.banner(
        'info',
        '机场节点按权限组分发，XBoard 按客户端生成订阅。此处预览 mihomo 配置，其他客户端的可用节点数可能不同。',
      ),
    );

  let generation = 0,
    busy = false,
    checking = false,
    active = false;
  let config,
    revision,
    groups = [],
    settingsDraft,
    previewGroup = '',
    modalDirty = false;
  const gates = {
    loading: ['正在检查管理访问', '正在连接 XBoard…'],
    auth: ['需要管理员登录', '请在同一域名登录 XBoard 管理后台，然后点击“重新检查”。'],
    restart: [
      '插件组件需要重新加载',
      '请重启 XBoard 容器或 PHP / Octane 常驻服务，然后点击“重新检查”。若仍报错，请检查插件是否完整更新。',
    ],
    unavailable: ['管理控制台加载失败', '暂时无法读取管理数据。请按错误提示排查后重新检查。'],
  };
  const scopes = {
    session: '检查管理访问',
    airport: '保存并同步机场',
    'account-save': '保存账户',
    'airport-sync': '同步机场',
    settings: '读取配置',
    overview: '读取概览',
    preview: '生成预览',
    status: '读取运行状态',
    accounts: '读取上游账户',
    'cf-helper': '测试辅助容器',
  };
  const button = (text, onclick, cls = '', disabled = false, attrs = {}) =>
    el('button', { type: 'button', class: cls, onclick, disabled, ...attrs }, text);
  const input = (value, change, attrs = {}) =>
    el('input', {
      value: value ?? '',
      autocomplete: attrs.type === 'password' ? 'new-password' : 'off',
      spellcheck: 'false',
      oninput: (event) => change(event.target.value),
      ...attrs,
    });
  function select(options, value, change) {
    const control = el(
      'select',
      { onchange: change && ((event) => change(event.target.value)) },
      options.map(([id, text]) => el('option', { value: id }, text)),
    );
    control.value = String(value ?? '');
    return control;
  }
  const subtle = (text) => el('p', { class: 'subtle bridge-wrap' }, text);
  const actions = (...children) => el('div', { class: 'actions' }, children);
  const card = (title, contents, controls) =>
    el(
      'section',
      { class: 'card' },
      el('div', { class: 'heading' }, el('h2', {}, title), controls),
      contents,
    );
  const column = (label, render, num = false) => ({ label, render, num });
  const tags = (items) =>
    items.length
      ? el(
          'div',
          { class: 'tags' },
          items.map((item) => el('span', { class: 'tag' }, item)),
        )
      : '—';
  const relative = (ts) =>
    el('span', { class: 'bridge-nowrap', title: fmt.datetime(ts) }, fmt.relative(ts));
  const dirty = () => !!settingsDraft || modalDirty;

  function notice(text, error = false) {
    K.clear(noticeBox, text ? K.banner(error ? 'bad' : 'info', text) : null);
    noticeBox.hidden = !text;
  }
  function requireSaved(text = '请先保存设置中的修改。') {
    if (settingsDraft) throw new Error(text);
  }
  function lock(reason, text = '', error = false) {
    generation++;
    active = false;
    config = revision = settingsDraft = undefined;
    groups = [];
    modalDirty = false;
    previewGroup = '';
    nav.hidden = true;
    page.hidden = true;
    K.clear(page);
    document.querySelectorAll('dialog[open]').forEach((dialog) => {
      dialog.close();
      dialog.remove();
    });
    gate.hidden = false;
    const [title, message] = gates[reason];
    K.clear(
      gate,
      K.gate({ title, message, onAction: reason === 'loading' ? null : () => check(true) }),
    );
    notice(text, error);
  }
  async function api(path, body) {
    const epoch = generation;
    function ensureCurrent() {
      if (epoch === generation) return;
      throw Object.assign(new Error('管理访问状态已改变，请重新检查。'), { presented: true });
    }
    try {
      const result = await K.api(apiBase, path, body);
      ensureCurrent();
      return result;
    } catch (error) {
      ensureCurrent();
      if (!(error instanceof K.ApiError)) throw new Error('无法读取服务器响应，请重试。');
      const { code, status: http, body: data } = error;
      const reason =
        code === 'PLUGIN_RESTART_REQUIRED'
          ? 'restart'
          : code === 'NOT_SIGNED_IN' || http === 401 || http === 403
            ? 'auth'
            : null;
      const endpoint = path.split('?')[0];
      const operation =
        endpoint === 'settings' && body !== undefined ? '保存配置' : scopes[endpoint] || '执行操作';
      const saving = ['airport', 'account-save'].includes(endpoint);
      const step = saving && pqjcStep(data.upstream_stage);
      const upstream = data.upstream_status;
      const statusLabel =
        Number.isInteger(upstream) && upstream >= 100 && upstream <= 599
          ? `（上游 HTTP ${upstream}）`
          : '';
      const saveErrors = {
        UPSTREAM_UNAVAILABLE: '上游暂时不可用，请稍后再试。',
        UPSTREAM_NETWORK_ERROR: '连接上游失败，请检查网络后再试。',
        UPSTREAM_RATE_LIMITED: '上游限制了请求频率，请稍后再试。',
      };
      const text =
        reason === 'auth'
          ? '需要在同一域名重新登录 XBoard 管理后台。'
          : saving && Object.hasOwn(saveErrors, code)
            ? saveErrors[code]
            : explain(code);
      const parts = [
        step
          ? `赔钱机场 · ${step}失败${statusLabel}。本次未保存。${text}`
          : `${operation}失败${http ? `（HTTP ${http}）` : ''}：${text}`,
      ];
      if (/^[a-f0-9]{16}$/.test(data.trace)) parts.push(`诊断编号：${data.trace}`);
      const site = data.diagnostic;
      if (
        site &&
        /^[A-Za-z0-9_.-]{1,64}$/.test(site.error_file) &&
        Number.isInteger(site.error_line)
      )
        parts.push(`位置：${site.error_file}:${site.error_line}`);
      const wrapped = Object.assign(new Error(parts.join(' · ')), { code, presented: !!reason });
      if (reason) lock(reason, wrapped.message, true);
      throw wrapped;
    }
  }
  function showError(container, error) {
    if (!error.presented) K.clear(container, K.banner('bad', error.message));
  }
  async function run(fn, report = (error) => notice(error.message, true)) {
    if (busy || !active) return false;
    busy = true;
    page.setAttribute('aria-busy', 'true');
    try {
      await fn();
      return true;
    } catch (error) {
      if (!error.presented) report(error);
      return false;
    } finally {
      busy = false;
      page.removeAttribute('aria-busy');
    }
  }
  function replaceSettings(data) {
    if (data.config) config = data.config;
    revision = data.revision;
    if (data.groups) groups = data.groups;
  }
  async function reloadSettings() {
    replaceSettings(await api('settings'));
  }
  async function check(enter = false) {
    if (checking) return;
    checking = true;
    try {
      const state = await api('session');
      if (state.version)
        header.querySelector('.version').textContent =
          `v${state.version}` +
          (state.release?.channel === 'development'
            ? ` · ${state.release.target_version} 开发版`
            : '');
      if (enter && !active) {
        await reloadSettings();
        active = true;
        gate.hidden = true;
        page.hidden = nav.hidden = false;
        notice('');
        void router.go();
      }
    } catch (error) {
      if (!error.presented) {
        if (enter || !active) lock('unavailable', error.message, true);
        else notice(error.message, true);
      }
    } finally {
      checking = false;
    }
  }
  const saveConfig = async (next) =>
    replaceSettings(await api('settings', { config: next, revision }));
  const staleConfig = (error) =>
    [
      'SETTINGS_CHANGED',
      'UPSTREAM_CONFIG_CHANGED',
      'SOURCE_ID_INVALID',
      'GROUP_NOT_FOUND',
    ].includes(error.code);
  async function confirmReload() {
    return K.confirm({
      title: '重新载入配置',
      message: '这将放弃未保存的修改，并载入服务器上的最新配置。',
      confirmText: '放弃并重载',
      danger: true,
    });
  }
  function editModal(title, fields, submit, afterSave, submitLabel = '保存') {
    const errorBox = el('div', { class: 'full', role: 'status' });
    const form = el('form', { class: 'form' }, fields, errorBox);
    const save = el('button', { type: 'submit', class: 'primary' }, submitLabel);
    const dismiss = button('取消', () => dialog.close());
    form.append(el('div', { class: 'actions bridge-form-actions full' }, dismiss, save));
    const onEdit = () => {
      modalDirty = true;
    };
    form.addEventListener('input', onEdit);
    form.addEventListener('change', onEdit);
    form.addEventListener('invalid', () => hideSecrets(form), true);
    const dialog = K.modal({
      title,
      content: form,
      onClose: () => {
        hideSecrets(form);
        form.querySelectorAll('input[type=password], input[type=email]').forEach((control) => {
          control.value = '';
        });
        modalDirty = false;
      },
    });
    dialog.dialog.setAttribute('aria-label', title);
    dialog.dialog.addEventListener('cancel', (e) => {
      if (busy) e.preventDefault();
    });
    const close = dialog.dialog.querySelector('.heading button');
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      hideSecrets(form);
      if (busy || !active) return;
      K.clear(errorBox);
      const controls = [...form.elements, close].filter((item) => !item.disabled);
      controls.forEach((item) => {
        item.disabled = true;
      });
      let ok;
      try {
        ok = await run(submit, (error) => {
          showError(errorBox, error);
          if (staleConfig(error))
            errorBox.append(
              button(
                '重新载入配置',
                async () => {
                  if (!(await confirmReload())) return;
                  await run(
                    async () => {
                      await reloadSettings();
                      dialog.close();
                      await router.refresh();
                      notice('已载入最新配置。');
                    },
                    (failure) => showError(errorBox, failure),
                  );
                },
                'small',
              ),
            );
        });
      } finally {
        controls.forEach((item) => {
          item.disabled = false;
        });
      }
      if (ok && active) {
        dialog.close();
        if (afterSave) await afterSave();
      }
    });
  }

  function sourceStatus(s) {
    if (!s.enabled) return status('', '已停用');
    if (!s.group_ids?.length) return status('warn', '未授权');
    if (s.error === 'NO_COMPATIBLE_NODES') return status('warn', '没有兼容节点');
    if (s.error)
      return status(s.usable ? 'warn' : 'bad', s.usable ? '刷新失败，使用缓存' : '刷新异常');
    if (s.usable) return status('ok', '可用');
    return status('warn', s.updated_at ? '缓存过期' : '待刷新');
  }
  function sourceState(s) {
    return el(
      'div',
      {},
      sourceStatus(s),
      s.enabled && s.error
        ? subtle(explain(s.error, '请查看诊断') + (s.http_status ? ` · HTTP ${s.http_status}` : ''))
        : null,
    );
  }
  function traffic(info) {
    if (!info) return '—';
    const used =
      info.upload != null || info.download != null
        ? (info.upload || 0) + (info.download || 0)
        : null;
    return el(
      'div',
      { class: 'bridge-nowrap' },
      `${fmt.bytes(used)} / ${fmt.bytes(info.total)}`,
      subtle(`到期：${fmt.date(info.expire)}`),
    );
  }
  const refreshable = (s) => s.enabled && !!s.group_ids?.length;
  async function syncAirport(source) {
    const { result } = await api('airport-sync', { source_id: source.id });
    return result;
  }
  function refreshButton(s, reload, suspended = false) {
    return button(
      '立即同步',
      () =>
        run(async () => {
          try {
            const result = await syncAirport(s);
            notice(
              result.error
                ? `「${s.name}」${explain(result.error)}`
                : `「${s.name}」已同步 ${result.count} 个节点。`,
              !!result.error,
            );
          } finally {
            if (active) await reload();
          }
        }),
      'small',
      suspended || !refreshable(s),
      { 'aria-label': `立即同步 ${s.name}` },
    );
  }
  function refreshAll(items, reload) {
    const sources = items.filter(refreshable);
    return button(
      '同步全部',
      () =>
        run(async () => {
          let done = 0,
            failed = 0;
          for (const source of sources) {
            try {
              if ((await syncAirport(source)).error) failed++;
            } catch (error) {
              if (error.presented) throw error;
              failed++;
            }
            notice(`正在同步 ${++done}/${sources.length}…`);
          }
          await reload();
          notice(`已同步 ${done - failed} 个机场，${failed} 个需要检查。`, failed > 0);
        }),
      'small',
      !sources.length,
    );
  }
  async function renderOverview(host) {
    const data = await api('overview');
    const totals = data.totals || {};
    const sources = data.sources || [];
    const latest = Math.max(0, ...sources.map((s) => s.updated_at || 0));
    const sourceNames = new Map(sources.map((s) => [String(s.id), s.name]));
    const reload = async () => {
      await reloadSettings();
      if (host.isConnected) await router.refresh();
    };
    host.append(
      el(
        'section',
        { class: 'stats', 'aria-label': '桥接统计' },
        stat(
          '外部节点',
          totals.external_nodes ?? 0,
          '已启用且获授权的来源中可用的缓存节点',
          'lead',
        ),
        stat('外部来源', `${totals.enabled_sources ?? 0} / ${totals.sources ?? 0}`, '启用 / 全部'),
        stat(
          '异常来源',
          totals.failing_sources ?? 0,
          totals.failing_sources ? '请查看下方来源状态' : '全部正常',
          totals.failing_sources ? 'bad' : 'ok',
        ),
        stat('最近刷新', fmt.relative(latest), latest ? fmt.datetime(latest) : '尚无成功刷新'),
      ),
      card(
        '权限组授权',
        table(
          [
            column('权限组', (g) => g.name),
            column('授权来源', (g) =>
              tags((g.source_ids || []).map((id) => sourceNames.get(String(id)) ?? id)),
            ),
            column('来源数', (g) => g.source_count ?? 0, true),
          ],
          data.groups || [],
          '暂无 XBoard 权限组',
        ),
      ),
      card(
        '外部来源状态',
        table(
          [
            column('来源', (s) => s.name),
            column('状态', sourceState),
            column('节点数', (s) => s.count ?? 0, true),
            column('上游用量 / 总量与到期', (s) => traffic(s.userinfo)),
            column('上次刷新', (s) => relative(s.updated_at)),
            column('操作', (s) => refreshButton(s, reload)),
          ],
          sources,
          '暂无外部来源',
        ),
        actions(
          button('更新状态', () => run(reload), 'small'),
          refreshAll(sources, reload),
        ),
      ),
    );
  }

  function editAirport(source, reload) {
    requireSaved();
    const adding = !source;
    const connection = adding ? accounts.connectionForm() : null;
    const prefix = el('input', {
      type: 'text',
      maxlength: 80,
      autocomplete: 'off',
      placeholder: '[机场域名]',
    });
    if (!adding) prefix.value = source.prefix;
    const checks = groups.map((group) =>
      el('input', {
        type: 'checkbox',
        value: group.id,
        checked: source?.group_ids.includes(String(group.id)) || false,
      }),
    );
    const permissions = el(
      'fieldset',
      { class: 'full' },
      el('legend', {}, '允许使用的权限组'),
      el(
        'div',
        { class: 'check-group' },
        groups.map((group, index) => el('label', {}, checks[index], group.name)),
      ),
    );
    const prefixHint = el(
      'p',
      { class: 'subtle full' },
      '节点名称显示为「前缀 + 空格 + 原节点名」。留空使用默认标记 [来源名]。',
    );
    editModal(
      adding ? '添加机场' : '编辑机场 · ' + source.name,
      [connection?.fields, field('节点前缀', prefix), prefixHint, permissions],
      async () => {
        const groupIds = checks.filter((check) => check.checked).map((check) => check.value);
        if (adding) {
          if (!groupIds.length) throw new Error('请选择至少一个权限组。');
          const { result } = await api('airport', {
            config: connection.config(),
            prefix: prefix.value.trim(),
            group_ids: groupIds,
            revision,
          });
          notice(
            result.error
              ? '机场已保存，节点同步失败：' + explain(result.error)
              : '已同步 ' + result.count + ' 个节点。',
            !!result.error,
          );
        } else {
          await saveConfig({
            ...config,
            sources: config.sources.map((s) =>
              s.id === source.id
                ? { ...s, group_ids: groupIds, prefix: prefix.value.trim() || `[${source.name}]` }
                : s,
            ),
          });
          notice('机场设置已保存。');
        }
      },
      reload,
      adding ? '保存并同步' : '保存',
    );
  }
  async function reloadSourceConflict(error) {
    notice(error.message, true);
    if (!staleConfig(error) || !(await confirmReload()) || !active) return;
    await run(async () => {
      await reloadSettings();
      await router.refresh();
      notice('已载入最新配置。');
    });
  }
  async function renderSources(host) {
    const list = el('div', { class: 'stack' });
    host.append(list);
    let dragging = null;
    const clearDrop = () =>
      list
        .querySelectorAll('.bridge-drop-before, .bridge-drop-after')
        .forEach((node) => node.classList.remove('bridge-drop-before', 'bridge-drop-after'));
    const reload = async () => {
      await reloadSettings();
      if (host.isConnected) await paint();
    };
    const reorder = (fromId, toId, after) => {
      if (fromId === toId) return null;
      const sources = config.sources.slice();
      const from = sources.findIndex((s) => s.id === fromId);
      if (from < 0) return null;
      const [item] = sources.splice(from, 1);
      const to = sources.findIndex((s) => s.id === toId);
      if (to < 0) return null;
      sources.splice(to + (after ? 1 : 0), 0, item);
      return sources.every((s, i) => s.id === config.sources[i].id) ? null : sources;
    };
    const move = async (source, target, after) => {
      if (busy || !active) return;
      if (settingsDraft) {
        notice('请先保存设置中的修改，再调整顺序。', true);
        return;
      }
      const sources = reorder(source.id, target.id, after);
      if (!sources) return;
      let failure;
      await run(
        async () => {
          await saveConfig({ ...config, sources });
          await reload();
          notice(`「${source.name}」已移动到「${target.name}」${after ? '之后' : '之前'}。`);
          list
            .querySelector(`article[data-airport-id="${source.id}"] .bridge-drag-handle`)
            ?.focus();
        },
        (error) => {
          failure = error;
        },
      );
      if (failure) await reloadSourceConflict(failure);
    };
    const dragHandle = (source, article) => {
      const handle = button('⠿', () => {}, 'small bridge-drag-handle', false, {
        draggable: 'true',
        'aria-label': `拖动调整 ${source.name} 的顺序`,
        title: '拖动调整顺序；聚焦后也可按上下方向键移动',
      });
      handle.addEventListener('dragstart', (event) => {
        if (busy || !active || settingsDraft) {
          event.preventDefault();
          if (settingsDraft) notice('请先保存设置中的修改，再调整顺序。', true);
          return;
        }
        dragging = source.id;
        if (event.dataTransfer) {
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData('text/plain', source.id);
        }
        article.classList.add('bridge-dragging');
      });
      handle.addEventListener('dragend', () => {
        dragging = null;
        article.classList.remove('bridge-dragging');
        clearDrop();
      });
      handle.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
        event.preventDefault();
        const index = config.sources.findIndex((s) => s.id === source.id);
        const target = config.sources[index + (event.key === 'ArrowUp' ? -1 : 1)];
        if (target) void move(source, target, event.key === 'ArrowDown');
      });
      article.addEventListener('dragover', (event) => {
        if (!dragging || dragging === source.id) return;
        event.preventDefault();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
        const after =
          event.clientY > article.getBoundingClientRect().top + article.offsetHeight / 2;
        article.classList.toggle('bridge-drop-before', !after);
        article.classList.toggle('bridge-drop-after', after);
      });
      article.addEventListener('dragleave', (event) => {
        if (!article.contains(event.relatedTarget))
          article.classList.remove('bridge-drop-before', 'bridge-drop-after');
      });
      article.addEventListener('drop', (event) => {
        if (!dragging) return;
        event.preventDefault();
        const from = config.sources.find((s) => s.id === dragging);
        const after =
          event.clientY > article.getBoundingClientRect().top + article.offsetHeight / 2;
        clearDrop();
        article.classList.remove('bridge-dragging');
        dragging = null;
        if (from && from.id !== source.id) void move(from, source, after);
      });
      return handle;
    };
    const update = async (source, enabled, control) => {
      control.checked = source.enabled;
      let failure;
      await run(
        async () => {
          requireSaved();
          await saveConfig({
            ...config,
            sources: config.sources.map((s) => (s.id === source.id ? { ...s, enabled } : s)),
          });
          await reload();
          notice(enabled ? '来源已启用。' : '来源已停用。');
        },
        (error) => {
          failure = error;
        },
      );
      if (failure) await reloadSourceConflict(failure);
    };
    const remove = async (source) => {
      if (
        !(await K.confirm({
          title: '删除机场',
          message: `删除「${source.name}」及其账户关联？此操作无法撤销。`,
          confirmText: '删除',
          danger: true,
        }))
      )
        return;
      let failure;
      await run(
        async () => {
          requireSaved();
          await saveConfig({
            ...config,
            sources: config.sources.filter((s) => s.id !== source.id),
          });
          await reload();
          notice('机场已删除。');
        },
        (error) => {
          failure = error;
        },
      );
      if (failure) await reloadSourceConflict(failure);
    };
    async function paint() {
      const [overview, accountData] = await Promise.all([api('overview'), api('accounts')]);
      const groupNames = new Map((overview.groups || []).map((g) => [String(g.id), g.name]));
      const runtime = new Map((overview.sources || []).map((s) => [s.id, s]));
      const bySource = new Map(
        (accountData.accounts || []).map((account) => [account.source_id, account]),
      );
      const rows = config.sources.map((s) => ({ ...runtime.get(s.id), ...s }));
      const expanded = new Set(
        [...list.querySelectorAll('article')]
          .filter((entry) => entry.querySelector('details[open]'))
          .map((entry) => entry.dataset.airportId),
      );
      K.clear(
        list,
        actions(
          button('添加机场', () => run(() => editAirport(null, reload)), 'primary small'),
          refreshAll(
            rows.filter((s) => !bySource.get(s.id)?.suspended),
            reload,
          ),
        ),
        rows.map((s, index) => {
          const account = bySource.get(s.id) || {};
          const info = account.info || {};
          const usage =
            info.used_bytes != null
              ? info.used_bytes
              : s.userinfo
                ? (s.userinfo.upload || 0) + (s.userinfo.download || 0)
                : null;
          const total = info.total_bytes ?? s.userinfo?.total;
          const expiry = Object.hasOwn(info, 'expired_at') ? info.expired_at : s.userinfo?.expire;
          const route = (via) =>
            via === true || via === 'cf_helper' ? '经 Cloudflare 辅助容器' : '直接访问';
          const facts = [
            ['节点', String(s.count ?? 0)],
            ['权限组', tags(s.group_ids.map((g) => groupNames.get(String(g)) || g))],
            ['节点前缀', s.prefix],
            ...(s.via_helper != null ? [['节点获取', route(s.via_helper)]] : []),
            ...(account.configured && account.access_via
              ? [['账户访问', route(account.access_via)]]
              : []),
            ...(info.plan_name ? [['套餐', info.plan_name]] : []),
            ['已用 / 总流量', `${fmt.bytes(usage)} / ${fmt.bytes(total)}`],
            ['套餐到期', expiry === null || expiry === 0 ? '无到期时间' : fmt.date(expiry)],
            ['最近同步', fmt.datetime(s.updated_at)],
          ];
          const viaContainer =
            s.via_helper === true || (account.configured && account.access_via === 'cf_helper');
          const article = el(
            'article',
            { class: 'card stack bridge-airport', dataset: { airportId: s.id } },
            el(
              'div',
              { class: 'heading' },
              el(
                'div',
                { class: 'bridge-airport-title' },
                el('h3', { class: 'bridge-wrap' }, s.name),
                viaContainer ? status('info', '经 Cloudflare 容器') : null,
                !account.suspended && sourceStatus(s),
                accounts.accountStatus(account),
              ),
              K.toggle('启用', s.enabled, {
                role: 'switch',
                'aria-label': `启用 ${s.name}`,
                onchange: (e) => update(s, e.target.checked, e.target),
              }),
            ),
            el(
              'dl',
              { class: 'bridge-account-meta' },
              facts.map(([key, value]) =>
                el('div', {}, el('dt', { class: 'subtle' }, key), el('dd', {}, value)),
              ),
            ),
            s.enabled && s.error ? K.banner('warn', explain(s.error)) : null,
            account.error ? K.banner('warn', explain(account.error)) : null,
            actions(
              refreshButton(s, reload, account.suspended),
              button('编辑机场', () => run(() => editAirport(s, reload)), 'small', false, {
                'aria-label': `编辑 ${s.name}`,
              }),
              !account.configured ? accounts.renderAccount(s, account, reload, false) : null,
              button('↑', () => move(s, config.sources[index - 1], false), 'small', index === 0, {
                'aria-label': `上移 ${s.name}`,
                title: '上移',
              }),
              button(
                '↓',
                () => move(s, config.sources[index + 1], true),
                'small',
                index === config.sources.length - 1,
                { 'aria-label': `下移 ${s.name}`, title: '下移' },
              ),
              button('删除', () => remove(s), 'small danger', false, {
                'aria-label': `删除 ${s.name}`,
              }),
            ),
            account.configured
              ? accounts.renderAccount(s, account, reload, expanded.has(s.id))
              : null,
          );
          article.querySelector('.bridge-airport-title').prepend(dragHandle(s, article));
          return article;
        }),
        rows.length ? null : el('p', { class: 'subtle' }, '暂无机场。'),
        rows.length
          ? el(
              'p',
              { class: 'subtle bridge-wrap' },
              '拖动机场左侧手柄（⠿）可调整顺序，外部节点会按此顺序追加在自有节点之后。也可用 ↑ / ↓ 或聚焦手柄后按上下方向键移动。',
            )
          : null,
      );
    }
    await paint();
  }

  async function renderPreview(host) {
    const results = el('div', { class: 'stack', role: 'region', 'aria-label': '订阅预览结果' });
    if (!groups.some((g) => String(g.id) === previewGroup)) previewGroup = '';
    let request = 0;
    const load = async (id) => {
      if (!active) return;
      previewGroup = id;
      const seq = ++request;
      if (!id) {
        K.clear(results);
        results.removeAttribute('aria-busy');
        return;
      }
      results.setAttribute('aria-busy', 'true');
      K.clear(results, subtle('正在生成预览…'));
      try {
        const data = await api('preview?group_id=' + encodeURIComponent(id));
        if (seq !== request) return;
        const states = {
          ok: ['ok', '可用'],
          empty: ['warn', '暂无节点'],
          stale: ['warn', '缓存过期'],
          suspended: ['bad', '暂停下发'],
        };
        const download = button(
          '下载预览配置',
          () => K.download(`preview-${id}.yaml`, data.yaml, 'application/yaml'),
          'small primary',
        );
        const copy = button('复制', () => K.copy(data.yaml), 'small');
        K.clear(
          results,
          el(
            'section',
            { class: 'stats', 'aria-label': '预览节点统计' },
            stat('自建节点', data.self_count),
            stat('已注入机场节点', data.external_count),
          ),
          card(
            '第三方来源',
            table(
              [
                column('来源', (s) => s.name),
                column('状态', (s) => status(...(states[s.state] || ['', '未知']))),
                column('节点数', (s) => s.count, true),
              ],
              data.sources || [],
              '该权限组没有授权的第三方来源',
            ),
          ),
          card(
            '策略组',
            table(
              [
                column('名称', (g) => g.name),
                column('类型', (g) => g.type),
                column('成员数', (g) => g.count, true),
              ],
              data.groups || [],
              '模板未配置策略组',
            ),
          ),
          card(
            '预览配置',
            el('pre', { class: 'block', tabindex: '0', 'aria-label': '脱敏 YAML' }, data.yaml),
            actions(download, copy),
          ),
        );
      } catch (error) {
        if (seq === request) showError(results, error);
      } finally {
        if (seq === request) results.removeAttribute('aria-busy');
      }
    };
    host.append(
      card(
        '按权限组预览',
        el(
          'div',
          { class: 'stack' },
          field(
            '权限组',
            select(
              [['', '请选择权限组'], ...groups.map((g) => [g.id, g.name])],
              previewGroup,
              load,
            ),
          ),
          subtle('预览为脱敏配置，密码等字段已替换为 ***。预览反映已保存的配置与当前缓存。'),
          !groups.length ? subtle('暂无权限组，请先在 XBoard 创建。') : null,
        ),
      ),
      results,
    );
    if (previewGroup) await load(previewGroup);
  }

  function settingValues() {
    return {
      timeout: config.timeout,
      max_stale: config.max_stale / 60,
      cf_helper_enabled: config.cf_helper_enabled !== false,
      cf_helper_url: config.cf_helper_url || 'http://flaresolverr:8191',
    };
  }
  async function saveSettings() {
    if (!settingsDraft) return;
    const draft = settingsDraft;
    const timeout = Number(draft.timeout),
      stale = Number(draft.max_stale);
    if (!Number.isInteger(timeout) || timeout < 2 || timeout > 30)
      throw new Error('请求超时须为 2–30 秒的整数。');
    if (!Number.isFinite(stale) || stale < 5 || stale > 10080)
      throw new Error('缓存最长可用时间须为 5–10080 分钟。');
    const helperUrl = String(draft.cf_helper_url || '').trim();
    if (!/^https?:\/\/[^\s?#]+$/i.test(helperUrl))
      throw new Error('辅助容器地址须为 http(s) 地址，且不含查询参数。');
    await saveConfig({
      sources: config.sources,
      timeout,
      max_stale: Math.round(stale * 60),
      cf_helper_enabled: !!draft.cf_helper_enabled,
      cf_helper_url: helperUrl,
    });
    if (settingsDraft === draft) settingsDraft = undefined;
  }
  function renderSettings(host) {
    const values = { ...(settingsDraft || settingValues()) };
    const dirtyLabel = el(
      'span',
      { class: 'subtle', role: 'status', hidden: !settingsDraft },
      '未保存的修改',
    );
    const saveButton = el(
      'button',
      { type: 'submit', class: 'primary', disabled: !settingsDraft },
      '保存设置',
    );
    const change = (key) => (value) => {
      values[key] = value;
      settingsDraft = { ...values };
      dirtyLabel.hidden = saveButton.disabled = false;
    };
    const asField = (key, label, attrs, help) =>
      field(label, input(values[key], change(key), attrs), help);
    const errors = el('div', { class: 'full', role: 'status' });
    const helperStatus = el('span', { class: 'subtle bridge-helper-status', role: 'status' }, '');
    const form = el(
      'form',
      { class: 'form' },
      asField('timeout', '请求超时（秒）', { type: 'number', min: 2, max: 30, required: true }),
      asField('max_stale', '缓存最长可用时间（分钟）', {
        type: 'number',
        min: 5,
        max: 10080,
        step: 'any',
        required: true,
      }),
      el(
        'div',
        { class: 'stack full' },
        field(
          'Cloudflare 辅助验证',
          el(
            'span',
            { class: 'bridge-check' },
            el('input', {
              type: 'checkbox',
              checked: !!values.cf_helper_enabled,
              onchange: (event) => change('cf_helper_enabled')(event.target.checked),
            }),
            el('span', {}, '上游返回人机验证时，经辅助容器取得 clearance 后自动重试。'),
          ),
          '关闭后遇到挑战直接按原错误上报。账户 API 与订阅抓取共用这个开关。',
        ),
        asField(
          'cf_helper_url',
          '辅助容器地址',
          { type: 'url', placeholder: 'http://flaresolverr:8191', required: true },
          '容器需与 XBoard 在同一内网，提供 FlareSolverr 兼容的 /v1 接口。只填协议、主机和端口，不含路径或查询参数。',
        ),
        actions(
          button(
            '测试连接',
            () => {
              if (busy || !active) return;
              helperStatus.textContent = '正在连接…';
              run(
                async () => {
                  const url = String(values.cf_helper_url || '').trim();
                  if (!/^https?:\/\/[^\s?#]+$/i.test(url))
                    throw new Error('辅助容器地址须为 http(s) 地址，且不含查询参数。');
                  const result = await api('cf-helper', { url });
                  helperStatus.textContent = result.reachable
                    ? result.compatible
                      ? '接口正常。'
                      : '可达，但未返回预期的 FlareSolverr 接口。'
                    : `不可访问：${explain(result.error || 'CF_HELPER_UNAVAILABLE')}`;
                },
                (error) => {
                  helperStatus.textContent = error.message;
                },
              );
            },
            'small',
          ),
          helperStatus,
        ),
      ),
      errors,
      el('div', { class: 'actions bridge-form-actions full' }, dirtyLabel, saveButton),
    );
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (busy || !active || !settingsDraft) return;
      K.clear(errors);
      const controls = [...form.elements].filter((control) => !control.disabled);
      controls.forEach((control) => {
        control.disabled = true;
      });
      try {
        await run(
          async () => {
            await saveSettings();
            await router.refresh();
            notice('配置已保存。');
          },
          (error) => {
            showError(errors, error);
            if (staleConfig(error))
              errors.append(
                button(
                  '重新载入配置',
                  async () => {
                    if (!(await confirmReload())) return;
                    await run(async () => {
                      await reloadSettings();
                      settingsDraft = undefined;
                      await router.refresh();
                      notice('已载入最新配置。');
                    });
                  },
                  'small',
                ),
              );
          },
        );
      } finally {
        controls.forEach((control) => {
          control.disabled = false;
        });
      }
    });
    host.append(card('桥接设置', form));
    const notifications = el('div');
    host.append(notifications);
    const showNotifications = (state) =>
      K.clear(notifications, accounts.renderNotifications(state, showNotifications));
    return Promise.all([
      renderDiagnostics(host),
      api('accounts').then((data) => showNotifications(data.notifications || {})),
    ]);
  }

  async function renderDiagnostics(host) {
    const deployState = subtle('检查插件数据表、私有配置与控制台资源能否读取。');
    const debugState = subtle('正在读取 Debug 状态…');
    const events = el('pre', { class: 'block', tabindex: '0', 'aria-label': '最近诊断事件' });
    const eventCard = el(
      'details',
      { class: 'card bridge-advanced' },
      el('summary', {}, '最近诊断事件'),
      events,
    );
    let debugActive = false;
    const loadStatus = async () => {
      const report = await api('status');
      debugActive = !!report.debug_active;
      debugButton.disabled = false;
      debugButton.textContent = debugActive ? '关闭 Debug' : '开启 Debug（1 小时）';
      debugState.textContent = debugActive
        ? `已开启 · 有效期至 ${fmt.datetime(report.debug_until)}`
        : '已关闭。开启后，一小时自动关闭。';
      events.textContent = report.events?.length
        ? JSON.stringify(report.events.slice(-80), null, 2)
        : '暂无诊断事件。';
    };
    const debugButton = button(
      '开启 Debug（1 小时）',
      () =>
        run(async () => {
          requireSaved('请先保存设置，再切换 Debug。');
          await api('debug', { enabled: !debugActive });
          await reloadSettings();
          await loadStatus();
        }),
      'small',
      true,
    );
    host.append(
      el(
        'div',
        { class: 'grid-2' },
        card(
          '部署自检',
          deployState,
          button(
            '开始自检',
            () =>
              run(async () => {
                const result = await api('preflight', {});
                const failed = Object.entries(result.checks || {})
                  .filter(([, ok]) => !ok)
                  .map(([name]) => name);
                deployState.textContent = result.ok
                  ? '部署自检通过。重建后仍须保留插件目录、数据库和原 APP_KEY。'
                  : `检查未通过${failed.length ? '：' + failed.join('、') : ''}。${explain(result.state, '请检查插件部署。')}`;
              }),
            'small',
          ),
        ),
        card('Debug', debugState, debugButton),
        card(
          '诊断导出',
          subtle('下载已脱敏的运行状态和诊断事件。'),
          actions(
            button('更新状态', () => run(loadStatus), 'small'),
            button(
              '导出诊断',
              () =>
                run(async () => {
                  const data = await api('export');
                  K.download(
                    'external-node-bridge-diagnostics.json',
                    JSON.stringify(data, null, 2),
                  );
                }),
              'small',
            ),
          ),
        ),
      ),
      eventCard,
    );
    try {
      await loadStatus();
    } catch (error) {
      if (!error.presented) {
        debugState.textContent = '未能读取运行状态，请点击「更新状态」。';
        host.append(K.banner('bad', error.message));
      }
    }
  }

  const accounts = window.BridgeAccounts.create({
    api,
    run,
    notice,
    requireSaved,
    syncAirport,
    button,
    input,
    select,
    editModal,
  });
  function view(title, render, description) {
    return {
      title,
      async render(main) {
        if (!active) return;
        // Each navigation owns a slot so late responses cannot repaint a newer tab.
        const host = el('div', { class: 'stack', 'aria-label': title });
        host.append(K.pageHead(title, description));
        const loading = el('p', { class: 'subtle', role: 'status' }, '正在载入…');
        main.append(host, loading);
        try {
          await render(host);
        } catch (error) {
          if (!error.presented && host.isConnected)
            host.append(
              K.banner('bad', error.message),
              button('重试', () => router.refresh(), 'small'),
            );
        } finally {
          loading.remove();
        }
      },
    };
  }
  const router = K.router({
    nav,
    main: page,
    fallback: 'overview',
    pages: Object.assign(Object.create(null), {
      overview: view(
        '概览',
        renderOverview,
        '外部来源是否正常、各权限组拿到多少第三方节点，一眼看清。',
      ),
      sources: view('机场管理', renderSources, '添加机场并选择有权使用其节点的用户组。'),
      preview: view(
        '订阅预览',
        renderPreview,
        '选择权限组，查看 XBoard 使用 ClashMeta 模板生成的订阅预览。',
      ),
      settings: view('设置与诊断', renderSettings, '管理分发设置、Telegram 通知和诊断工具。'),
    }),
  });
  window.addEventListener('beforeunload', (event) => {
    if (dirty()) {
      event.preventDefault();
      event.returnValue = '';
    }
  });
  window.addEventListener('storage', (event) => {
    if (event.key === 'XBOARD_ACCESS_TOKEN' || event.key === null) lock('auth');
  });
  setInterval(() => {
    if (active && !busy) void check();
  }, 10000);
  lock('loading');
  void check(true);
})();
