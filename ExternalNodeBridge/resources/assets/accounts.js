'use strict';
(() => {
  const K = window.Kit;
  const { el, fmt } = K;
  const messages = {
    STORAGE_UNAVAILABLE: '插件存储不可读写，请检查 PHP 运行用户的目录权限。',
    PRIVATE_STATE_UNREADABLE:
      '已保存数据无法解密或损坏，请检查原 APP_KEY 和持久化目录，不要删除原数据。',
    CREDENTIAL_JSON_REQUIRED: '账户保存必须使用 JSON 请求，请更新控制台页面。',
    PLUGIN_RESTART_REQUIRED:
      '插件升级后仍加载着旧组件。请重启 XBoard 容器或 PHP 服务，再重新检查。',
    ADMIN_OPERATION_FAILED: 'XBoard 插件处理请求时发生异常，请根据下方诊断信息排查。',
    CF_HELPER_URL_INVALID: '辅助验证服务地址无效。',
    CF_HELPER_UNAVAILABLE: 'Cloudflare 辅助验证服务未响应，账户任务已暂停。',
    CF_HELPER_FAILED: 'Cloudflare 辅助验证失败，账户任务已暂停。',
    CF_HELPER_RESPONSE_INVALID: 'Cloudflare 辅助验证返回的响应无效，账户任务已暂停。',
    CF_HELPER_NO_CLEARANCE: 'Cloudflare 辅助验证未取得有效凭据，账户任务已暂停。',
    CF_HELPER_STILL_BLOCKED: 'Cloudflare 辅助验证后，上游仍拦截请求，账户任务已暂停。',
    CF_HELPER_RETRY_FAILED: 'Cloudflare 辅助验证后重试请求失败，账户任务已暂停。',
    CF_HELPER_RESET_NOT_RETRIED: '上游返回的结果无法确认重置是否已执行，请核对上游后重新检测。',
    UPSTREAM_SECURITY_CHALLENGE: '上游要求人机验证，自动账户任务已暂停。',
    CF_HELPER_DISABLED: '上游要求 Cloudflare 验证，辅助服务未启用，账户任务已暂停。',
    UPSTREAM_SECURITY_BLOCKED: '网站安全防护拦截了服务器请求，自动账户任务已暂停。',
    UPSTREAM_ACCESS_DENIED: '网站拒绝访问（403），请检查网站权限或防护规则。',
    UPSTREAM_HTML_RESPONSE: '接口返回网页而非 JSON，可能是登录页或安全验证页。',
    UPSTREAM_REDIRECT: '接口要求跳转；请核对后台域名与 API 地址。',
    UPSTREAM_AUTH_EXPIRED: '登录状态已失效，请更新 Token／Cookie，或检查账户登录。',
    UPSTREAM_LOGIN_FAILED: '登录失败，请核对账号密码；不会连续尝试。',
    UPSTREAM_VERIFICATION_REQUIRED: '登录需要验证码或额外验证，自动账户任务已暂停。',
    UPSTREAM_LOGIN_INVALID: '登录响应缺少有效 auth_data，需适配此面板。',
    UPSTREAM_SUBSCRIPTION_INVALID: '订阅响应不符合兼容格式，请导出诊断供排查。',
    UPSTREAM_UNRECOGNIZED: '尚未识别为 V2Board/XBoard 兼容接口。',
    UPSTREAM_RESPONSE_INVALID: '网站返回了无法识别的数据。',
    UPSTREAM_NETWORK_ERROR: '连接上游失败，将按退避间隔重试。',
    UPSTREAM_UNAVAILABLE: '上游暂时不可用，将按退避间隔重试。',
    UPSTREAM_RATE_LIMITED: '上游限流，已降低重试频率。',
    UPSTREAM_URL_INVALID: '请填写 HTTPS 后台地址；API 地址须同域并以 /api/v1 结尾。',
    UPSTREAM_CREDENTIAL_REQUIRED: '请填写此鉴权方式需要的账号密码、登录 Token 或 Cookie。',
    UPSTREAM_CREDENTIAL_INVALID: '凭据必须为文本，且长度不能超过 16384 字节。',
    UPSTREAM_CREDENTIAL_CONTROL_CHARACTERS:
      '密码、登录 Token 或 Cookie 中含有换行或空字符，请检查复制内容。',
    UPSTREAM_CONFIG_CHANGED: '账户配置已被其他页面修改，请更新状态后再保存。',
    SETTINGS_CHANGED: '来源配置已更新，可能已自动轮换。请重新载入后再编辑。',
    UPSTREAM_ROTATION_PENDING: '有未完成的轮换，请先重新检测并恢复；不会重复重置。',
    UPSTREAM_RESET_UNCONFIRMED: '尚未确认重置结果；已暂停此来源下发。请检查上游后重新检测。',
    UPSTREAM_ROTATION_COOLDOWN: '距离上次轮换不足一小时，请稍后再试。',
    UPSTREAM_ROTATION_INTERVAL_INVALID: '定期轮换间隔须为 1 至 365 天的整数。',
    NOTIFICATION_CONFIG_INVALID: '请填写有效的机器人 Token 和数字 Chat ID。',
    NOTIFICATION_FAILED: '通知发送失败，请检查 Token、Chat ID 与服务器网络。',
    NOTIFICATION_DISABLED: '请先启用并保存 Telegram 提醒。',
  };
  Object.assign(messages, {
    PLUGIN_DISABLED: '订阅桥接插件未启用。',
    NETWORK_ERROR: '无法连接 XBoard，请检查网络后重试。',
    VALIDATION_FAILED: '请求参数未通过验证，请检查输入。',
    STORAGE_BUSY: '配置正在使用，请稍后重试。',
    STORE_TABLE_MISSING: '插件数据表尚未建立，请检查插件安装与数据库迁移。',
    CONFIG_INVALID: '配置格式无效。',
    SOURCE_URL_INVALID: '请填写完整的 HTTP 或 HTTPS 订阅地址。',
    SOURCE_NOT_FOUND: '来源不存在，请重新载入配置。',
    SOURCE_NOT_ACTIVE: '请先启用此来源并授权至少一个权限组。',
    SOURCE_ID_INVALID: '来源编号已变更，请重新载入配置。',
    TOO_MANY_SOURCES: '最多支持 20 个来源。',
    GROUP_NOT_FOUND: '权限组不存在，请重新载入配置。',
    GROUPS_INVALID: '权限组配置无效。',
    PREFIX_INVALID: '前缀最多 80 字，不能包含逗号、等号、双引号、反斜杠或控制字符。',
    NO_COMPATIBLE_NODES: '无兼容节点，已跳过',
    SOURCE_NOT_MIHOMO:
      '机场返回的订阅格式无法解析，请确认上游提供含节点列表的 Clash/Mihomo YAML 订阅。',
    SOURCE_HTTP_ERROR: '上游订阅返回 HTTP 错误。',
    SOURCE_UNREACHABLE: '无法连接上游订阅，请检查地址和网络。',
    ACTION_INVALID: '此操作不受支持。',
    UPSTREAM_INTERNAL_ERROR: '上游账户操作异常，已暂停。请导出诊断排查。',
    UPSTREAM_RESPONSE_TOO_LARGE: '上游接口响应过大。',
    UPSTREAM_ENDPOINT_INVALID: '上游接口地址无效。',
    RESPONSE_TOO_LARGE: '来源响应过大。',
    PROVIDER_OUTPUT_REJECTED: '响应依赖外部节点提供者，未采用。',
    TOO_MANY_NODES: '来源中的节点数量超出限制。',
    CLASHMETA_PROTOCOL_UNAVAILABLE: '无法使用 XBoard 原生 ClashMeta 协议，请检查版本。',
    PREVIEW_GENERATION_FAILED: '预览生成失败，请检查 XBoard 的 ClashMeta 模板。',
    MERGED_TOO_LARGE: '合并后的订阅过大。',
    UPSTREAM_ADAPTER_UNSUPPORTED: '上游面板适配类型不受支持。',
    UPSTREAM_CONFIG_INVALID: '上游账户配置无效。',
    UPSTREAM_NOT_CONFIGURED: '请先保存上游账户配置。',
    UPSTREAM_CONFIRM_REQUIRED: '此操作需要确认。',
  });
  const explain = (code, fallback = '服务器未能完成请求。') =>
    Object.hasOwn(messages, code) ? messages[code] : fallback;
  const defaultRotationDays = 30;
  const rotationPolicy =
    '授权组内有用户套餐到期，或距上次成功轮换达到设定天数时，自动重置上游订阅。共用该机场的用户需更新订阅。';
  function rotationInterval(days = defaultRotationDays) {
    const label = '定期轮换间隔（天）';
    const control = el('input', {
      type: 'number',
      min: 1,
      max: 365,
      step: 1,
      required: true,
      value: days,
      'aria-label': label,
    });
    return { control, field: K.field(label, control, '可填 1 至 365 天。') };
  }
  const phases = {
    reset_requested: '已发起重置，等待确认',
    reset_confirmed: '重置接口已响应，等待核对新凭据',
    sync_pending: '已确认上游变化，等待同步地址',
    complete: '新订阅地址已同步',
  };

  function create({
    api,
    run,
    notice,
    requireSaved,
    syncAirport,
    button,
    input,
    select,
    editModal,
  }) {
    function editAccount(source, account, reload) {
      const current = account.config || {};
      const interval = rotationInterval(current.rotation_interval_days);
      const draft = {
        enabled: current.enabled ?? true,
        adapter: current.adapter ?? 'airport',
        panel_url: current.panel_url ?? '',
        api_url: current.api_url ?? '',
        auth_mode: current.auth_mode ?? 'password',
        email: current.email ?? '',
        check_interval: current.check_interval ?? 21600,
        password: '',
        authorization: '',
        cookie: '',
      };
      const set = (key) => (v) => {
        draft[key] = v;
      };
      const text = (key, label, attrs, help) =>
        K.field(label, input(draft[key], set(key), attrs), help);
      const choice = (key, label, options, number = false) => {
        const control = select(options, draft[key], (v) => set(key)(number ? Number(v) : v));
        control.setAttribute('aria-label', label);
        return K.field(label, control);
      };
      const auth = el('div', { class: 'form full' });
      const secret = (key, label, help) =>
        text(
          key,
          label,
          { type: 'password' },
          current['has_' + key] ? '已保存，留空保留。更改域名或账户后需重新填写。' : help,
        );
      function renderAuth() {
        if (draft.auth_mode === 'token')
          K.clear(
            auth,
            secret(
              'authorization',
              '登录 Token（auth_data）',
              '使用登录接口的 auth_data，不是订阅地址中的 token。',
            ),
          );
        else if (draft.auth_mode === 'cookie')
          K.clear(
            auth,
            secret('cookie', '登录 Cookie', '仅适用于 Cookie 登录；不能用于自动通过网站安全验证。'),
          );
        else
          K.clear(
            auth,
            text('email', '账户邮箱', { type: 'email' }),
            secret('password', '账户密码'),
          );
      }
      renderAuth();
      const apiUrl = input(draft.api_url, set('api_url'), { type: 'url' });
      const fields = [
        K.field(
          '机场后台地址',
          input(
            draft.panel_url,
            (v) => {
              draft.panel_url = v;
              draft.api_url = apiUrl.value = '';
            },
            { type: 'url', required: true },
          ),
          '可粘贴登录页地址，保存时提取域名。',
        ),
        draft.adapter !== 'airport' &&
          K.field(
            '账户鉴权方式',
            select(
              [
                ['password', '账号密码'],
                ['token', '登录 Token'],
                ['cookie', 'Cookie'],
              ],
              draft.auth_mode,
              (v) => {
                draft.auth_mode = v;
                renderAuth();
              },
            ),
          ),
        auth,
        el(
          'details',
          { class: 'full bridge-advanced' },
          el('summary', {}, '自动检查与轮换'),
          el(
            'div',
            { class: 'form' },
            el(
              'div',
              { class: 'full' },
              K.toggle('启用账户自动检查', draft.enabled, {
                onchange: (event) => set('enabled')(event.target.checked),
              }),
            ),
            choice(
              'check_interval',
              '检查间隔',
              [
                [3600, '1 小时'],
                [21600, '6 小时'],
                [43200, '12 小时'],
                [86400, '每天'],
              ],
              true,
            ),
            interval.field,
            el(
              'p',
              { class: 'subtle full' },
              '检查账户时会同步上游最新订阅地址。' +
                rotationPolicy +
                '修改间隔后，已过天数继续累计。',
            ),
            draft.adapter !== 'airport' &&
              choice('adapter', '面板适配', [
                ['auto', '自动识别兼容接口'],
                ['v2board', 'V2Board / XBoard'],
              ]),
            K.field('API 地址（留空自动生成）', apiUrl, null, 'full'),
          ),
        ),
        el('p', { class: 'subtle full' }, '凭据加密保存，不写入诊断文件。'),
      ];
      editModal(
        `${account.configured ? '编辑账户' : '关联账户'} · ${source.name}`,
        fields,
        async () => {
          const config = { ...draft, rotation_interval_days: interval.control.valueAsNumber };
          for (const [mode, key] of [
            ['password', 'password'],
            ['token', 'authorization'],
            ['cookie', 'cookie'],
          ]) {
            if (mode !== config.auth_mode) delete config[key];
          }
          await api('account-save', {
            source_id: source.id,
            config,
            revision: account.revision || null,
          });
          if (source.enabled && source.group_ids?.length) {
            try {
              const result = await syncAirport(source);
              notice(
                result.error
                  ? '账户已保存，节点同步失败。' + explain(result.error)
                  : '账户已保存，已同步 ' + result.count + ' 个节点。',
                !!result.error,
              );
            } catch (error) {
              if (error.presented) throw error;
              notice('账户已保存。' + error.message, true);
            }
          } else {
            notice('账户已保存，启用机场并分配权限组后即可同步节点。');
          }
        },
        reload,
        '保存并同步',
      );
    }

    function accountStatus(account) {
      return account.suspended
        ? K.status('bad', '暂停下发')
        : account.paused
          ? K.status('warn', '已暂停')
          : account.configured
            ? K.status(account.error ? 'warn' : 'ok', account.error ? '账户异常' : '已关联')
            : K.status('', '仅订阅');
    }

    function renderAccount(source, account, reload, expanded) {
      const config = account.config || {};
      const edit = () =>
        run(() => {
          requireSaved('请先保存配置，再编辑账户。');
          editAccount(source, account, reload);
        });
      if (!account.configured) return button('关联账户', edit, 'small');
      const meta = [
        ['面板', config.panel_url || '—'],
        ...(account.access_via
          ? [
              [
                '账户访问',
                (account.access_via === 'cf_helper' ? '经 Cloudflare 辅助容器' : '直接访问') +
                  (account.access_at ? ` · ${fmt.datetime(account.access_at)}` : ''),
              ],
            ]
          : []),
        ['最近检查', fmt.datetime(account.checked_at)],
        ...(account.error && account.last_step ? [['失败步骤', account.last_step]] : []),
        [
          '下次检查',
          !config.enabled
            ? '未启用'
            : account.paused || account.suspended
              ? '等待手动恢复'
              : fmt.datetime(account.next_check_at),
        ],
        [
          '自动轮换',
          config.enabled
            ? `授权组内用户套餐到期或满 ${config.rotation_interval_days ?? defaultRotationDays} 天`
            : '自动检查已关闭',
        ],
      ];
      const perform = (action, confirm = false) =>
        run(async () => {
          requireSaved('请先保存配置，再执行账户操作。');
          const result = await api('account-action', { source_id: source.id, action, confirm });
          try {
            await reload();
          } catch (error) {
            if (error.presented) throw error;
            throw new Error('账户操作已有响应，但页面状态刷新失败；请重新检查状态，不要重复重置。');
          }
          notice(
            result.ok
              ? action === 'rotate'
                ? '轮换结果已保存，调度器会刷新新节点。'
                : '账户操作完成。'
              : explain(result.account?.error, '操作失败'),
            !result.ok,
          );
        });
      const confirmAction = async (action, title, message) => {
        if (await K.confirm({ title, message, danger: true, confirmText: title }))
          await perform(action, true);
      };
      return el(
        'details',
        { class: 'bridge-airport-maintenance', open: expanded },
        el('summary', {}, '账户维护'),
        el(
          'dl',
          { class: 'bridge-account-meta' },
          meta.map(([label, value]) =>
            el('div', {}, el('dt', { class: 'subtle' }, label), el('dd', {}, value)),
          ),
        ),
        account.suspended
          ? K.banner(
              'warn',
              '轮换尚未确认完成，暂停下发该来源，其他来源继续运行。重新检测只核对结果，不会再次重置。',
            )
          : null,
        !account.checked_at
          ? el('p', { class: 'subtle' }, '账户配置已保存，点「立即同步」验证登录并获取节点。')
          : null,
        account.rotation_at
          ? el(
              'p',
              { class: 'subtle' },
              `最近轮换：${fmt.datetime(account.rotation_at)} · ${account.credential_changed ? '检测到 UUID 变更' : '未证实节点凭据变更'}`,
            )
          : null,
        account.rotation_phase
          ? el(
              'p',
              { class: 'subtle' },
              '轮换阶段：' + (phases[account.rotation_phase] || '等待检查'),
            )
          : null,
        account.refresh_pending?.length
          ? el('p', { class: 'subtle' }, '节点等待刷新，点「立即同步」获取新节点。')
          : account.rotation_phase === 'complete'
            ? el('p', { class: 'subtle' }, '服务端缓存刷新已完成；客户端仍需更新订阅。')
            : null,
        el(
          'div',
          { class: 'actions' },
          button('编辑账户', edit, 'small'),
          button('检测面板', () => perform('probe'), 'small'),
          account.paused || account.suspended
            ? button('重新检测并恢复', () => perform('resume'), 'small')
            : null,
          button(
            '重置上游订阅',
            () =>
              confirmAction(
                'rotate',
                '重置上游订阅',
                `重置「${source.name}」的整个上游账户订阅？所有共享该来源的有效用户都需要更新订阅。此操作无法撤销。`,
              ),
            'small danger',
          ),
          button(
            '解除账户关联',
            () =>
              confirmAction(
                'remove',
                '解除账户关联',
                '清除已保存的上游账户凭据？当前订阅地址保留。',
              ),
            'small danger',
          ),
        ),
      );
    }

    function renderNotifications(notification, update) {
      function edit() {
        const draft = {
          enabled: !!notification.enabled,
          chat_id: notification.chat_id || '',
          bot_token: '',
        };
        editModal(
          'Telegram 通知设置',
          [
            el(
              'div',
              { class: 'full' },
              K.toggle('启用 Telegram 通知', draft.enabled, {
                onchange: (e) => {
                  draft.enabled = e.target.checked;
                },
              }),
            ),
            K.field(
              '机器人 Token',
              input(
                '',
                (v) => {
                  draft.bot_token = v;
                },
                { type: 'password' },
              ),
              notification.has_token ? '已保存，留空保留。' : null,
            ),
            K.field(
              '接收提醒的 Chat ID',
              input(draft.chat_id, (v) => {
                draft.chat_id = v;
              }),
            ),
          ],
          async () => {
            const result = await api('notifications', { action: 'save', config: draft });
            update(result.notifications);
            notice('Telegram 通知设置已保存。');
          },
        );
      }
      return el(
        'section',
        { class: 'card' },
        el(
          'div',
          { class: 'heading' },
          el('h2', {}, 'Telegram 通知'),
          el(
            'div',
            { class: 'actions' },
            button('编辑通知', edit, 'small'),
            button(
              '发送测试消息',
              () =>
                run(async () => {
                  await api('notifications', { action: 'test' });
                  notice('测试消息已发送。');
                }),
              'small',
              !notification.enabled,
            ),
          ),
        ),
        el(
          'p',
          { class: 'subtle' },
          (notification.enabled ? '已启用' : '未启用') + ' · 接收账户检查异常和订阅轮换通知。',
        ),
      );
    }

    return { accountStatus, renderAccount, renderNotifications };
  }
  window.BridgeAccounts = { create, explain, rotationInterval, rotationPolicy };
})();
