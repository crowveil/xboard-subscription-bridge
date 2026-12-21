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
    UPSTREAM_PQJC_TOTP_REQUIRED:
      '请在「账户维护 → 编辑账户」填写有效的 2FA 密钥（Base32）。六位动态码无法用于自动登录。',
    UPSTREAM_PQJC_SESSION_EXPIRED:
      '赔钱机场会话已失效，请检查账户密码、2FA 密钥及服务器时间，再重新检测。',
    UPSTREAM_PQJC_UNAVAILABLE: '无法读取赔钱机场的登录参数，或站点暂不可用，请稍后重试。',
    UPSTREAM_PQJC_OTP_REJECTED: '赔钱机场返回了两步验证错误，请核对 2FA 密钥和服务器时间。',
    UPSTREAM_PQJC_VERIFICATION_FAILED: '赔钱机场未通过验证码或人机验证，请检查官网的验证要求。',
    UPSTREAM_PQJC_CREDENTIALS_REJECTED: '赔钱机场返回了账户凭据错误，请核对邮箱和密码。',
    UPSTREAM_PQJC_LOGIN_ERROR: '赔钱机场登录接口返回错误，无法确认登录成功。',
    UPSTREAM_PQJC_RESET_UNSUPPORTED: '赔钱机场不支持重置上游订阅。',
    UPSTREAM_LOGIN_FAILED: '登录失败，请核对账号密码；不会连续尝试。',
    UPSTREAM_VERIFICATION_REQUIRED: '登录需要验证码或额外验证，自动账户任务已暂停。',
    UPSTREAM_LOGIN_INVALID:
      '未取得有效登录凭据，请核对邮箱和密码。使用赔钱机场时，请同时核对 2FA 密钥和服务器时间。',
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
  const pqjcSteps = {
    pqjc_page: '读取登录页',
    pqjc_login: '提交登录',
    pqjc_info: '查询账户信息',
  };
  function pqjcStep(step) {
    return Object.hasOwn(pqjcSteps, step) ? pqjcSteps[step] : '';
  }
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

  function setSecretVisible(control, toggle, visible) {
    control.type = visible ? 'text' : 'password';
    toggle.textContent = visible ? '隐藏' : '显示';
    toggle.setAttribute('aria-label', toggle.textContent + toggle.dataset.field);
  }

  function hideSecrets(root) {
    for (const field of root.querySelectorAll('.bridge-secret')) {
      const control = field.querySelector('input');
      if (control.type !== 'password')
        setSecretVisible(control, field.querySelector('button'), false);
    }
  }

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
    let secretId = 0;
    function secretField(label, control, help, cls = '') {
      control.id ||= 'bridge-secret-' + ++secretId;
      control.setAttribute('autocapitalize', 'off');
      control.setAttribute('autocorrect', 'off');
      control.setAttribute('spellcheck', 'false');
      const toggle = button(
        '',
        () => setSecretVisible(control, toggle, control.type === 'password'),
        'small',
        false,
        { 'aria-controls': control.id, dataset: { field: label.split('（')[0] } },
      );
      setSecretVisible(control, toggle, false);
      return el('div', { class: 'bridge-secret ' + cls }, K.field(label, control, help), toggle);
    }

    function connectionForm(account) {
      const adding = !account;
      const current = account?.config || {};
      const savedPqjc = current.adapter === 'pqjc';
      const generic = savedPqjc ? {} : current;
      const advanced = ['auto', 'v2board'].includes(generic.adapter);
      const interval = rotationInterval(generic.rotation_interval_days);
      const mode = select(
        [
          ['airport', '通用 XBoard / V2Board'],
          ['pqjc', '赔钱机场'],
        ],
        savedPqjc ? 'pqjc' : 'airport',
        () => {
          clearCredentials();
          panel.value = apiUrl.value = '';
          renderConnection();
        },
      );
      mode.setAttribute('aria-label', '接入方式');
      const endpoint = el('div');
      const auth = el('div', { class: 'form full' });
      const credentials = el('div', { class: 'form full' });
      const options = el('div', { class: 'form full' });
      const apiUrl = el('input', { type: 'url', value: generic.api_url, autocomplete: 'off' });
      const panel = el('input', {
        type: 'url',
        value: generic.panel_url,
        required: true,
        autocomplete: 'off',
        placeholder: 'https://',
        oninput: () => {
          apiUrl.value = '';
        },
      });
      const adapter = select(
        [
          ['auto', '自动识别兼容接口'],
          ['v2board', 'V2Board / XBoard'],
        ],
        generic.adapter,
      );
      const authMode = select(
        [
          ['password', '账号密码'],
          ['token', '登录 Token'],
          ['cookie', 'Cookie'],
        ],
        advanced ? generic.auth_mode || 'password' : 'password',
        () => {
          clearCredentials();
          renderAuth();
        },
      );
      const email = el('input', {
        type: 'email',
        value: generic.email,
        autocomplete: 'off',
        spellcheck: 'false',
        oninput: updateRequired,
      });
      const secret = el('input', {
        type: 'password',
        autocomplete: 'new-password',
        oninput: updateRequired,
      });
      const hasTotp = savedPqjc && current.has_totp_secret;
      const totp = el('input', {
        type: 'password',
        autocomplete: 'off',
        pattern: '(?:[ \\t\\-]*[A-Za-z2-7]){16,128}[ \\t\\-]*={0,6}[ \\t]*',
        maxlength: 256,
        title: '请输入绑定验证器时的 Base32 密钥，至少 16 个字符，支持空格分组。',
      });
      function updateRequired() {
        const pqjc = mode.value === 'pqjc';
        email.required = adding || (pqjc && !savedPqjc);
        secret.required = adding || (pqjc && (!savedPqjc || !!email.value.trim()));
        totp.required = pqjc && (!hasTotp || !!email.value.trim());
      }
      function clearCredentials() {
        hideSecrets(credentials);
        email.value = secret.value = totp.value = '';
        updateRequired();
      }
      function renderAuth() {
        updateRequired();
        const saved = '已保存，留空保留。更改域名或账户后需重新填写。';
        if (mode.value === 'pqjc') {
          K.clear(
            credentials,
            K.field(adding ? '登录邮箱' : '账户邮箱', email, savedPqjc ? '留空使用原邮箱。' : null),
            secretField(
              adding ? '登录密码' : '账户密码',
              secret,
              savedPqjc ? '留空保留原密码。更换邮箱时需填写密码。' : null,
            ),
            secretField(
              '2FA 密钥（Base32）',
              totp,
              hasTotp
                ? '已加密保存，留空保留。更换邮箱时请重新填写密钥。'
                : '粘贴绑定验证器时的手动设置密钥，请勿填写六位动态码。密钥和密码会在本站加密保存，会话过期后自动生成验证码重新登录。',
              'full',
            ),
          );
        } else if (authMode.value === 'token') {
          K.clear(
            credentials,
            secretField(
              '登录 Token（auth_data）',
              secret,
              generic.has_authorization
                ? saved
                : '使用登录接口的 auth_data，不是订阅地址中的 token。',
            ),
          );
        } else if (authMode.value === 'cookie') {
          K.clear(
            credentials,
            secretField(
              '登录 Cookie',
              secret,
              generic.has_cookie ? saved : '仅适用于 Cookie 登录；不能用于自动通过网站安全验证。',
            ),
          );
        } else {
          K.clear(
            credentials,
            K.field(adding ? '登录邮箱' : '账户邮箱', email),
            secretField(
              adding ? '登录密码' : '账户密码',
              secret,
              generic.has_password ? saved : null,
            ),
          );
        }
      }
      const enabled = K.toggle('启用账户自动检查', current.enabled ?? true);
      const checkInterval = select(
        [
          [3600, '1 小时'],
          [21600, '6 小时'],
          [43200, '12 小时'],
          [86400, '每天'],
        ],
        current.check_interval ?? 21600,
      );
      checkInterval.setAttribute('aria-label', '检查间隔');
      function renderConnection() {
        const pqjc = mode.value === 'pqjc';
        K.clear(
          endpoint,
          pqjc
            ? el('p', { class: 'subtle' }, '使用赔钱机场固定站点，无需填写网址。')
            : K.field(
                adding ? '机场网址' : '机场后台地址',
                panel,
                adding ? null : '可粘贴登录页地址，保存时提取域名。',
              ),
        );
        K.clear(
          auth,
          !pqjc && advanced && K.field('账户鉴权方式', authMode, null, 'full'),
          credentials,
        );
        renderAuth();
        if (adding) {
          K.clear(
            options,
            !pqjc && [interval.field, el('p', { class: 'subtle full' }, rotationPolicy)],
          );
          options.hidden = pqjc;
          return;
        }
        K.clear(
          options,
          el(
            'details',
            { class: 'full bridge-advanced' },
            el('summary', {}, pqjc ? '自动检查' : '自动检查与轮换'),
            el(
              'div',
              { class: 'form' },
              el('div', { class: 'full' }, enabled),
              K.field('检查间隔', checkInterval),
              !pqjc && interval.field,
              el(
                'p',
                { class: 'subtle full' },
                '检查账户时会同步上游最新订阅地址。' +
                  (pqjc
                    ? '会话过期时，使用已保存的 2FA 密钥自动重新登录。'
                    : rotationPolicy + '修改间隔后，已过天数继续累计。'),
              ),
              !pqjc && advanced && K.field('面板适配', adapter),
              !pqjc && K.field('API 地址（留空自动生成）', apiUrl, null, 'full'),
            ),
          ),
          el('p', { class: 'subtle full' }, '凭据加密保存，不写入诊断文件。'),
        );
      }
      renderConnection();
      function config() {
        const common = adding
          ? {}
          : {
              enabled: enabled.querySelector('input').checked,
              check_interval: Number(checkInterval.value || current.check_interval),
            };
        if (mode.value === 'pqjc') {
          const login = {
            ...common,
            adapter: 'pqjc',
            auth_mode: 'password',
            email: email.value.trim(),
            password: secret.value,
            totp_secret: totp.value,
          };
          clearCredentials();
          return login;
        }
        const settings = {
          ...common,
          panel_url: panel.value.trim(),
          rotation_interval_days: interval.control.valueAsNumber,
        };
        if (adding) return { ...settings, email: email.value.trim(), password: secret.value };
        const key = { password: 'password', token: 'authorization', cookie: 'cookie' }[
          authMode.value
        ];
        return {
          ...settings,
          adapter: advanced ? adapter.value : 'airport',
          api_url: apiUrl.value,
          auth_mode: authMode.value,
          email: email.value.trim(),
          [key]: secret.value,
        };
      }
      return {
        fields: [K.field('接入方式', mode), endpoint, auth, options],
        config,
      };
    }

    function editAccount(source, account, reload) {
      const connection = connectionForm(account);
      editModal(
        `${account.configured ? '编辑账户' : '关联账户'} · ${source.name}`,
        connection.fields,
        async () => {
          const config = connection.config();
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
      const pqjc = config.adapter === 'pqjc';
      const edit = () =>
        run(() => {
          requireSaved('请先保存配置，再编辑账户。');
          editAccount(source, account, reload);
        });
      if (!account.configured) return button('关联账户', edit, 'small');
      const meta = [
        ['面板', pqjc ? '赔钱机场' : config.panel_url || '—'],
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
        ...(account.error && account.last_step
          ? [['失败步骤', pqjcStep(account.last_step) || account.last_step]]
          : []),
        [
          '下次检查',
          !config.enabled
            ? '未启用'
            : account.paused || account.suspended
              ? '等待手动恢复'
              : fmt.datetime(account.next_check_at),
        ],
      ];
      if (pqjc) {
        meta.push(['自动重新登录', config.has_totp_secret ? '已配置' : '请编辑账户补填 2FA 密钥']);
      } else {
        meta.push([
          '自动轮换',
          config.enabled
            ? `授权组内用户套餐到期或满 ${config.rotation_interval_days ?? defaultRotationDays} 天`
            : '自动检查已关闭',
        ]);
      }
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
        !pqjc && account.suspended
          ? K.banner(
              'warn',
              '轮换尚未确认完成，暂停下发该来源，其他来源继续运行。重新检测只核对结果，不会再次重置。',
            )
          : null,
        !account.checked_at
          ? el('p', { class: 'subtle' }, '账户配置已保存，点「立即同步」验证登录并获取节点。')
          : null,
        !pqjc && account.rotation_at
          ? el(
              'p',
              { class: 'subtle' },
              `最近轮换：${fmt.datetime(account.rotation_at)} · ${account.credential_changed ? '检测到 UUID 变更' : '未证实节点凭据变更'}`,
            )
          : null,
        !pqjc && account.rotation_phase
          ? el(
              'p',
              { class: 'subtle' },
              '轮换阶段：' + (phases[account.rotation_phase] || '等待检查'),
            )
          : null,
        account.refresh_pending?.length
          ? el('p', { class: 'subtle' }, '节点等待刷新，点「立即同步」获取新节点。')
          : !pqjc && account.rotation_phase === 'complete'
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
          !pqjc &&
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
            secretField(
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

    return { connectionForm, accountStatus, renderAccount, renderNotifications };
  }
  window.BridgeAccounts = { create, explain, pqjcStep, hideSecrets };
})();
