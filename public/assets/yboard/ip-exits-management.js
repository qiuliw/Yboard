(() => {
  const {request} = window.yboardIp;
  const sections = {
    inventory: '库存',
    egressMachines: '出口机器',
    policies: '履约策略',
    machines: '接入服务器',
    providers: '供应商',
    jobs: '履约任务',
    requests: '采购记录',
  };
  const egressActions = {probe: '连通性检查', reload: '重载 sing-box', enable: '启用出口', enable_range: '批量导入 IP', disable: '停用出口'};
  const modes = {
    manual: '手动开通',
    automatic: '自动开通',
  };
  const sources = {procurement: '供应商采购', random_inventory: '库存随机分配'};
  const products = {native: '原生 IP', broadcast: '广播 IP'};
  const states = {
    awaiting_payment: '待付款',
    paid: '已付款',
    fulfilling: '履约中',
    active: '已开通',
    expired: '已到期',
    pending: '待处理',
    running: '采购中',
    unknown: '失败 · 待核对',
    succeeded: '已采购',
    awaiting_resource: '等待资源',
    blocked: '暂缓',
    failed: '失败',
    partial: '部分成功',
    completed: '已完成',
    cancelled: '已取消',
    available: '在库',
    shared: '已加入共享池',
    bound: '已分配独享',
    reserved: '已预留',
    unavailable: '不可用',
  };
  const region = item => [item.country, item.city].filter(Boolean).join(' ') || '—';
  const requestNumber = item => item.inventory_purchase
    ? `库存采购 · ${item.id.slice(0, 8)}`
    : item.trade_no || item.id.slice(0, 8);
  const purchaseFailureText = failure => failure ? [
    failure.message,
    failure.vendor_code != null ? `供应商错误码 ${failure.vendor_code}` : null,
    failure.http_status && failure.http_status !== 200 ? `HTTP ${failure.http_status}` : null,
  ].filter(Boolean).join(' · ') : '';
  const providerOptions = data => data.providers.filter(provider =>
    Number(provider.enabled) === 1 && Object.hasOwn(data.providerTypes, provider.kind)
  );
  const matchingInventory = (data, item) => data.inventory.filter(ip =>
    ip.status === 'available' && ip.provider_id === item.purchase?.provider_id
  );
  const configuredMachines = data => data.machines.filter(machine => machine.ingress);
  const activeIngress = data => configuredMachines(data).filter(machine => machine.is_active);
  const entryLabel = item => [item.machine_name, item.node_port]
    .filter(Boolean).join(' · ');
  const endpoint = (prefix, id, suffix = '') => `${prefix}/${encodeURIComponent(id)}${suffix}`;
  const localDateTime = value => {
    const date = value.replace('T', ' ');
    return date.length === 16 ? date + ':00' : date;
  };

  function describeDialog(type, item, data) {
    const options = rows => rows.map(({id, name}) => [String(id), name]);
    switch (type) {
      case 'policy': {
        const machines = options(configuredMachines(data));
        const providers = options(providerOptions(data));
        const egressMachines = options(data.egressMachines);
        const random = values => values.source === 'random_inventory';
        const procurement = values => !random(values);
        return {
          title: item ? '编辑策略' : '新增策略', path: '/policies', success: '策略已保存', columns: 2,
          fields: [
            {name: 'name', label: '策略名称', required: true, maxLength: 128, fullWidth: true},
            {name: 'machine_id', label: '接入服务器', options: machines, required: true, placeholder: '选择接入服务器',
              hint: machines.length === 0 ? '请先在「接入服务器」配置端口池。' : undefined},
            {name: 'mode', label: '开通方式', options: Object.entries(modes), required: true},
            {name: 'source', label: '出口来源', options: Object.entries(sources), required: true},
            {name: 'egress_machine_id', label: '库存出口机器', options: egressMachines, required: true,
              placeholder: '选择出口机器', show: random},
            {name: 'provider_id', label: '采购供应商', options: providers, required: true, placeholder: '选择供应商', show: procurement,
              hint: providers.length === 0 ? '请先在「供应商」添加并启用账号。' : undefined},
            {name: 'product', label: '产品', options: Object.entries(products), required: true, show: procurement},
            {name: 'country', label: '默认国家或地区代码', maxLength: 8, placeholder: 'US'},
            {name: 'city', label: '城市', required: procurement, maxLength: 128},
            {name: 'days', label: '采购天数', type: 'number', min: 1, max: 366, required: true, show: procurement},
            {name: 'business', label: '业务场景', required: true, maxLength: 128, show: procurement},
          ],
          values: {
            name: item?.name ?? '', machine_id: machines.some(([id]) => id === String(item?.machine_id)) ? String(item.machine_id) : '',
            mode: item?.mode ?? 'manual', source: item?.source ?? 'procurement',
            egress_machine_id: item?.egress_machine_id ?? '',
            provider_id: providers.some(([id]) => id === item?.provider_id) ? item.provider_id : '',
            country: item?.country ?? '', city: item?.city ?? '', days: item?.days ?? 30,
            product: item?.product ?? 'native', business: item?.business ?? 'other',
          },
          payload: values => ({...values, id: item?.id ?? null, machine_id: Number(values.machine_id),
            days: random(values) ? null : Number(values.days)}),
        };
      }
      case 'machine-ingress': {
        const [start, end = start] = (item.ingress?.port ?? '').split('-');
        return {
          title: '配置服务器端口池', description: item.name,
          path: endpoint('/machines', item.id, '/ingress'), success: '服务器端口池已保存', columns: 2,
          fields: [
            {name: 'host', label: '对外连接地址', required: true, maxLength: 253, fullWidth: true},
            {name: 'port_start', label: '起始端口', type: 'number', min: 1, max: 65535, required: true},
            {name: 'port_end', label: '结束端口', type: 'number', min: 1, max: 65535, required: true},
          ],
          values: {host: item.ingress?.host ?? '', port_start: start, port_end: end},
          payload: values => ({host: values.host.trim(), port_start: Number(values.port_start), port_end: Number(values.port_end)}),
        };
      }
      case 'delete-policy':
        return {
          title: '删除策略', description: `确定删除「${item.name}」吗？`, success: '策略已删除',
          path: endpoint('/policies', item.id), method: 'DELETE', destructive: true, submitLabel: '删除',
        };
      case 'egress-deploy':
        return {
          title: '部署出口代理', method: 'POST', path: '/egress-machines', submitLabel: '部署代理', success: '代理已安装，等待心跳',
          description: '接管运行中的自营 sing-box。安装时保留现有监听和共享线路。',
          columns: 2,
          fields: [
            {name: 'name', label: '机器名称', required: true},
            {name: 'host', label: 'SSH 公网 IPv4', required: true},
            {name: 'ssh_port', label: 'SSH 端口', type: 'number', min: 1, max: 65535, required: true},
            {name: 'fingerprint', label: 'ED25519 主机指纹', placeholder: 'SHA256:…', required: true, fullWidth: true},
            {name: 'password', label: 'root SSH 密码', type: 'password', required: true, fullWidth: true,
              hint: '密码仅用于本次部署。'},
          ],
          values: {name: item?.name ?? '', host: item?.host ?? '', ssh_port: item?.ssh_port ?? '22', fingerprint: '', password: ''},
          payload: values => ({...values, ssh_port: Number(values.ssh_port)}),
        };
      case 'egress-probe':
      case 'egress-reload':
      case 'egress-enable':
      case 'egress-enable_range':
      case 'egress-disable': {
        const action = type.slice('egress-'.length);
        const configuring = action === 'enable' || action === 'disable';
        const enabling = action === 'enable' || action === 'enable_range';
        const listeners = item.agent?.listeners ?? [];
        const addresses = item.agent?.addresses ?? [];
        const candidates = action === 'enable' ? addresses.filter(ip => !listeners.includes(ip))
          : item.inventory.filter(ip => listeners.includes(ip.public_ip) && ['available', 'unavailable', 'expired'].includes(ip.status)).map(ip => ip.public_ip);
        return {
          title: egressActions[action], description: item.name,
          method: 'POST', path: endpoint('/egress-machines', item.id, '/tasks'),
          submitLabel: '提交任务', success: '出口任务已提交', destructive: action === 'disable',
          fields: [
            ...(configuring ? [{name: 'ip', label: '出口 IP', options: candidates.map(ip => [ip, ip]), required: true, placeholder: '选择已配置的地址',
              hint: candidates.length === 0 ? '没有符合条件的地址。' : undefined}] : []),
            ...(action === 'enable_range' ? [{name: 'ranges', label: 'IP 地址和号段', type: 'textarea', required: true,
              maxLength: 10000, placeholder: '204.202.12.1 - 204.202.12.253', hint: '每行一个 IP 或起止号段，也可用逗号分隔。'}] : []),
            ...(enabling ? [
              {name: 'country', label: '国家代码', required: true, placeholder: 'US', maxLength: 2},
              {name: 'expires_at', label: '库存有效期（面板时间）', type: 'datetime-local', step: 1, required: true},
            ] : []),
          ],
          values: {ip: '', ranges: item.retryRanges ?? '', country: item.retryCountry ?? '',
            expires_at: item.retryExpiry?.replace(' ', 'T') ?? ''},
          payload: values => enabling ? {action,
            ...(action === 'enable_range' ? {ranges: values.ranges} : {ip: values.ip}),
            country: values.country.trim().toUpperCase(), expires_at: localDateTime(values.expires_at)}
            : action === 'disable' ? {action, ip: values.ip} : {action},
        };
      }
      case 'egress-status':
        return {egressDetails: true, title: '出口机器状态', description: item.name, machineId: item.id};
      case 'job-history':
        return {
          title: '履约详情', description: item.trade_no || String(item.order_id),
          allocationDetails: [
            ['状态', states[item.status] ?? item.status],
            ['出口 IP', item.allocated_ip ?? '—'],
            ['最近更新', item.updated_at ?? '—'],
            ...(item.last_error ? [['当前失败原因', item.last_error]] : []),
            ...(item.attempts ?? []).map(attempt => [
              attempt.ended_at, `${attempt.error ?? states[attempt.status] ?? attempt.status}
${attempt.retried_at} 重试`,
            ]),
          ],
        };
      case 'provider': {
        const kinds = Object.entries(data.providerTypes);
        return {
          title: item ? '编辑供应商' : '新增供应商', path: '/providers', success: '供应商已保存',
          fields: [
            {name: 'name', label: '显示名称', required: true, maxLength: 128},
            {name: 'kind', label: '供应商类型', options: kinds, required: true, placeholder: '选择供应商类型'},
            {name: 'user_id', label: '账号 ID', required: true, maxLength: 128, autoComplete: 'off'},
            {name: 'token', label: 'API 密钥', type: 'password', required: !item, maxLength: 2000,
              autoComplete: 'new-password', placeholder: item ? '留空保留当前密钥' : undefined},
            {name: 'enabled', label: '启用供应商', type: 'checkbox'},
          ],
          values: {
            name: item?.name ?? '',
            kind: item ? (Object.hasOwn(data.providerTypes, item.kind) ? item.kind : '') : (kinds[0]?.[0] ?? ''),
            user_id: item?.user_id ?? '', token: '', enabled: item ? Number(item.enabled) === 1 : true,
          },
          payload: values => ({...values, id: item?.id ?? null}),
        };
      }
      case 'sync-provider':
        return {
          title: '同步供应商库存', description: item.name, success: '库存已同步', submitLabel: '同步库存',
          path: endpoint('/providers', item.id, '/sync'), method: 'POST',
          fields: [{name: 'product', label: '产品', options: Object.entries(products), required: true}],
          values: {product: 'native'},
          payload: values => values,
        };
      case 'purchase':
        return {
          title: item.purchase?.retryable ? '重新采购落地 IP' : '采购落地 IP',
          description: `订单 ${requestNumber(item)} · ${item.provider_name} · ${item.purchase_city} · ${item.purchase_days} 天`,
          path: endpoint('/requests', item.id, '/purchase'), method: 'POST', submitLabel: '确认采购', success: '采购完成',
          payload: () => item.purchase?.retryable ? {retry_attempt_id: item.purchase.id} : undefined,
        };
      case 'purchase-details':
        return {
          title: '采购详情',
          description: [requestNumber(item), item.provider_name].filter(Boolean).join(' · '),
          purchaseDetails: true,
          failure: purchaseFailureText(item.purchase.failure),
          resultUnconfirmed: item.purchase.status === 'unknown',
          creditSnapshots: item.purchase.channel_metadata?.credit_snapshots,
          previousAttempts: item.purchase.previous_attempts ?? [],
        };
      case 'inventory-purchase': {
        const providers = options(providerOptions(data));
        const purchaseId = crypto.randomUUID();
        return {
          title: '采购到库存', description: '采购后可分配给共享权限组或单个用户。',
          path: '/inventory/purchase', method: 'POST', submitLabel: '确认采购', success: '出口已加入库存', columns: 2,
          fields: [
            {name: 'provider_id', label: '采购供应商', options: providers, required: true, placeholder: '选择供应商',
              hint: providers.length === 0 ? '请先添加并启用采购供应商。' : undefined},
            {name: 'product', label: '产品', options: Object.entries(products), required: true},
            {name: 'country', label: '国家或地区代码', maxLength: 2, placeholder: 'JP'},
            {name: 'city', label: '供应商城市', required: true, maxLength: 128},
            {name: 'days', label: '采购天数', type: 'number', min: 1, max: 366, required: true},
            {name: 'business', label: '业务场景', required: true, maxLength: 128},
          ],
          values: {provider_id: providers.length === 1 ? providers[0][0] : '', product: 'native', country: '', city: '', days: 30, business: 'other'},
          payload: values => ({...values, purchase_id: purchaseId, country: values.country.trim().toUpperCase() || null, days: Number(values.days)}),
        };
      }
      case 'share-inventory':
      case 'edit-shared-inventory': {
        const editing = type === 'edit-shared-inventory';
        const entries = options(activeIngress(data));
        const groups = options(data.sharedGroups);
        const selectedGroups = editing ? (item.group_ids ?? []).map(String) : [];
        return {
          title: editing ? '编辑共享节点' : '加入共享池', description: `出口 IP ${item.public_ip}`,
          path: endpoint('/inventory', item.id, '/share'), method: editing ? 'PUT' : 'POST',
          submitLabel: editing ? '保存' : '加入共享池', success: editing ? '共享节点已更新' : '出口已加入共享池',
          fields: [
            {name: 'machine_id', label: '接入服务器', required: true,
              options: editing && item.node_name ? [['current', `保留当前入口 · ${entryLabel(item)}`], ...entries] : entries,
              placeholder: '选择接入服务器', hint: editing ? '换服务器后，用户刷新订阅即可获取新地址。' : undefined},
            {name: 'group_ids', label: '共享权限组', type: 'checkboxes', required: true, options: groups},
          ],
          values: {
            machine_id: editing && item.node_name ? 'current' : '',
            group_ids: groups.filter(([id]) => selectedGroups.includes(id)).map(([id]) => id),
          },
          payload: values => ({
            ...(editing ? {node_id: Number(item.node_id), revision: Number(item.revision)} : {}),
            machine_id: values.machine_id === 'current' ? null : Number(values.machine_id),
            group_ids: values.group_ids.map(Number),
          }),
        };
      }
      case 'assign-inventory-user':
        return {
          title: '分配给用户', description: `出口 IP ${item.public_ip} · 库存有效期至 ${item.expires_at ?? '—'}`,
          path: endpoint('/inventory', item.id, '/assign-user'), method: 'POST', submitLabel: '确认分配', success: '独享 IP 已分配',
          fields: [
            {name: 'email', label: '用户邮箱', type: 'email', required: true, maxLength: 254, autoComplete: 'off'},
            {name: 'machine_id', label: '接入服务器', required: true, options: options(activeIngress(data)), placeholder: '选择接入服务器'},
          ],
          values: {email: '', machine_id: ''},
          payload: values => ({email: values.email.trim(), machine_id: Number(values.machine_id)}),
        };
      case 'inventory-allocation-details':
        return {
          title: '独享分配详情', description: `出口 IP ${item.public_ip}`,
          allocationDetails: [
            ['状态', states[item.status] ?? item.status],
            ['用户', item.owner_email ?? (item.owner_id ? `用户 #${item.owner_id}` : null)],
            ['订单', item.trade_no],
            ['节点', item.node_name],
            ['入口', entryLabel(item)],
            ['授权到期', item.access_expires_at],
            ['库存到期', item.expires_at],
          ].filter(([, value]) => value != null && value !== ''),
        };
      case 'remove-shared-inventory':
        return {
          title: '移出共享池', description: `${item.public_ip} 将从用户订阅移除，未到期时可重新分配。`,
          path: endpoint('/inventory', item.id, '/share'), method: 'DELETE', destructive: true,
          submitLabel: '移出共享池', success: '出口已移出共享池',
          payload: () => ({node_id: Number(item.node_id), revision: Number(item.revision)}),
        };
      case 'resolve':
        return {
          title: '关联原采购', description: '选择已向供应商核对的本单出口。',
          path: endpoint('/requests', item.id, '/purchase/resolve'), method: 'POST', submitLabel: '关联', success: '已关联原采购',
          fields: [{
            name: 'resource_id', label: '已购资源', required: true, placeholder: '选择库存中的出口',
            options: matchingInventory(data, item).map(ip => [ip.id, [ip.public_ip, ip.city].filter(Boolean).join(' ')]),
          }],
          values: {resource_id: ''},
          payload: values => values,
        };
    }
  }

  function Editor({react, ui, dialog, busy, error, onClose, onSave}) {
    const h = react.createElement;
    const form = react.useRef(null);
    const prefix = react.useId();
    const [values, setValues] = react.useState(dialog.values ?? {});
    const [validationError, setValidationError] = react.useState('');
    const fields = (dialog.fields ?? []).filter(field => !field.show || field.show(values))
      .map(({show, required, ...field}) => ({...field, required: typeof required === 'function' ? required(values) : required}));

    function update(name, value) {
      setValidationError('');
      setValues(current => ({...current, [name]: value}));
    }

    function submit(event) {
      event.preventDefault();
      const missing = fields.find(field => field.required && !String(values[field.name] ?? '').trim());
      if (missing) {
        setValidationError(missing.options?.length === 0 && missing.hint ? missing.hint : `请填写或选择${missing.label}`);
        form.current.elements.namedItem(missing.name)?.focus();
        return;
      }
      onSave(dialog.payload?.(values));
    }

    return h(ui.Dialog, {open: true, onOpenChange: open => { if (!open) onClose(); }},
      h(ui.DialogPanel, {
        title: dialog.title, description: dialog.description, isDestructive: dialog.destructive,
        submitLabel: dialog.submitLabel ?? '保存', isSubmitting: busy,
        onCancel: onClose, onConfirm: () => form.current.requestSubmit(),
      },
      h('form', {ref: form, onSubmit: submit, className: 'space-y-4'},
        h('div', {className: dialog.columns === 2 ? 'grid gap-4 sm:grid-cols-2' : 'space-y-4'},
        fields.map(({name, label, options, placeholder, type, required, fullWidth, hint, ...attributes}) => {
          if (type === 'heading') {
            return h('h3', {key: name, className: 'border-t pt-4 text-sm font-semibold sm:col-span-2'}, label);
          }
          const id = `${prefix}-${name}`;
          let control;
          if (type === 'checkboxes') {
            return h('fieldset', {key: name, className: 'space-y-2'},
              h('legend', {className: 'text-sm font-medium'}, label),
              options.map(([key, text]) => h('div', {key, className: 'flex items-center gap-2'},
                h(ui.Checkbox, {id: `${id}-${key}`, name, checked: values[name].includes(key), disabled: busy,
                  onCheckedChange: checked => update(name, checked === true
                    ? [...values[name], key] : values[name].filter(value => value !== key))}),
                h(ui.Label, {htmlFor: `${id}-${key}`}, text))));
          } else if (options) {
            control = h(ui.Select, {
              value: values[name], disabled: busy || options.length === 0, onValueChange: value => update(name, value),
            }, h(ui.Trigger, {id, name, 'aria-required': required, 'aria-describedby': hint ? `${id}-hint` : undefined}, h(ui.Value, {placeholder})),
            h(ui.Options, null, options.map(([key, text]) => h(ui.Option, {key, value: key}, text))));
          } else if (type === 'checkbox') {
            return h('div', {key: name, className: 'flex items-center gap-2'},
              h(ui.Checkbox, {id, checked: values[name], disabled: busy, onCheckedChange: value => update(name, value === true)}),
              h(ui.Label, {htmlFor: id}, label));
          } else if (type === 'textarea') {
            control = h('textarea', {...attributes, id, name, value: values[name], placeholder, required, disabled: busy,
              rows: 6, 'aria-describedby': hint ? `${id}-hint` : undefined,
              className: 'w-full rounded-md border border-input bg-background px-3 py-2 text-sm',
              onChange: event => update(name, event.target.value)});
          } else {
            const Input = type === 'password' ? ui.PasswordInput : ui.Input;
            control = h(Input, {
              ...attributes, id, name, ...(Input === ui.Input ? {type} : {}), value: values[name], placeholder, required, disabled: busy,
              onChange: event => update(name, event.target.value),
            });
          }
          return h('div', {key: name, className: fullWidth ? 'space-y-2 sm:col-span-2' : 'space-y-2'},
            h(ui.Label, {htmlFor: id}, label), control,
            hint ? h('p', {id: `${id}-hint`, className: 'text-xs text-muted-foreground'}, hint) : null);
        })),
        validationError || error ? h('p', {role: 'alert', className: 'text-sm text-destructive'}, validationError || error) : null,
      )));
  }

  function PurchaseDetails({react, ui, dialog, onClose}) {
    const h = react.createElement;
    return h(ui.Dialog, {open: true, onOpenChange: opened => { if (!opened) onClose(); }},
      h(ui.DialogPanel, {title: dialog.title, description: dialog.description, showFooter: false},
        dialog.failure ? h('p', {className: 'text-sm text-destructive'}, dialog.failure) : null,
        dialog.resultUnconfirmed ? h('p', {className: 'text-sm text-muted-foreground'}, '上游扣款和采购结果尚未确认。') : null,
        ...dialog.previousAttempts.map(attempt => h('p', {className: 'text-sm text-muted-foreground', key: attempt.attempt + '-' + attempt.created_at},
          [attempt.created_at, states[attempt.status] ?? attempt.status, purchaseFailureText(attempt.failure)].filter(Boolean).join(' · '))),
        dialog.creditSnapshots ? h('h3', {className: 'text-sm font-medium'}, '渠道附加信息') : null,
        h('div', {className: 'grid gap-4 sm:grid-cols-2'},
          [['before', '采购前'], ['after', '采购后']].map(([phase, title]) => {
            const snapshot = dialog.creditSnapshots?.[phase];
            if (!snapshot) return null;
            const amount = snapshot.currency && new Intl.NumberFormat('zh-CN', {style: 'currency', currency: snapshot.currency});
            return h('section', {key: phase, className: 'space-y-1.5'},
              h('h4', {className: 'font-medium'}, title),
              h('p', {className: 'text-xs text-muted-foreground'}, new Date(snapshot.captured_at).toLocaleString('zh-CN')),
              amount ? h('dl', {className: 'grid grid-cols-2 gap-x-2 gap-y-1'},
                h('dt', null, '余额'), h('dd', {className: 'tabular-nums'}, amount.format(snapshot.balance_cents / 100)),
                h('dt', null, '累计消费'), h('dd', {className: 'tabular-nums'}, amount.format(snapshot.used_cents / 100)),
              ) : h('p', {className: 'text-muted-foreground'}, '采集失败'),
            );
          }),
        ),
        h('div', {className: 'flex justify-end'}, h(ui.Button, {variant: 'outline', size: 'sm', onClick: onClose}, '关闭')),
      ),
    );
  }

  function AllocationDetails({react, ui, dialog, onClose}) {
    const h = react.createElement;
    return h(ui.Dialog, {open: true, onOpenChange: opened => { if (!opened) onClose(); }},
      h(ui.DialogPanel, {title: dialog.title, description: dialog.description, showFooter: false},
        h('dl', {className: 'grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm'},
          dialog.allocationDetails.map(([label, value]) => h(react.Fragment, {key: label},
            h('dt', {className: 'text-muted-foreground'}, label), h('dd', {className: 'whitespace-pre-line break-words'}, value)))),
        h('div', {className: 'flex justify-end'}, h(ui.Button, {variant: 'outline', size: 'sm', onClick: onClose}, '关闭')),
      ),
    );
  }

  function EgressDetails({react, ui, dialog, machine, onClose, open}) {
    const h = react.createElement;
    const [page, setPage] = react.useState(1);
    const [history, setHistory] = react.useState(null);
    const [error, setError] = react.useState('');
    const recent = machine?.tasks?.[0]?.updated_at ?? '';
    react.useEffect(() => {
      const pending = new AbortController();
      setError('');
      request(endpoint('/egress-machines', dialog.machineId, '/tasks') + '?page=' + page, {signal: pending.signal})
        .then(result => { if (!pending.signal.aborted) setHistory(result); })
        .catch(failure => { if (!pending.signal.aborted) setError(failure.message); });
      return () => pending.abort();
    }, [page, recent, dialog.machineId]);

    function taskRow(task) {
      const outcome = task.result ?? {};
      const attempts = Object.entries(outcome.checks ?? {});
      const failed = attempts.filter(([, check]) => !check.ok).map(([ip]) => ip);
      const passed = attempts.length - failed.length;
      const target = outcome.target ?? {};
      const retry = failed.length > 0 && task.action === 'enable_range' && target.country;
      return h('li', {key: task.id, className: 'space-y-1 py-3'},
        h('div', {className: 'flex items-center justify-between gap-2'},
          h('span', {className: 'font-medium'}, egressActions[task.action]),
          h(ui.Badge, {variant: task.status === 'failed' ? 'destructive' : 'secondary'}, states[task.status] ?? task.status)),
        h('p', {className: 'text-muted-foreground'}, [task.created_at, outcome.count ? outcome.count + ' 个 IP' : null,
          outcome.operator_id ? '管理员 #' + outcome.operator_id : null].filter(Boolean).join(' · ')),
        attempts.length ? h('p', null, `${passed} 个通过 · ${failed.length} 个失败`) : null,
        outcome.error ? h('p', {className: 'text-destructive'}, outcome.error) : null,
        target.ranges || target.ip || failed.length ? h('details', {open: failed.length > 0},
          h('summary', {className: 'cursor-pointer text-muted-foreground'}, '任务明细'),
          target.ranges || target.ip ? h('p', {className: 'whitespace-pre-line break-words'}, target.ranges ?? target.ip) : null,
          target.expires_at ? h('p', {className: 'text-muted-foreground'}, [target.country, '有效期至 ' + target.expires_at].filter(Boolean).join(' · ')) : null,
          failed.length ? h('p', {className: 'break-words text-destructive'}, '失败 IP ' + failed.join('、')) : null,
        ) : null,
        retry ? h(ui.Button, {variant: 'outline', size: 'sm',
          disabled: !machine?.online || machine.tasks.some(item => item.status === 'pending'),
          onClick: () => open('egress-enable_range', {...machine, retryRanges: failed.join('\n'),
            retryCountry: target.country, retryExpiry: target.expires_at})}, '重试失败地址') : null);
    }

    const tasks = history?.items ?? machine?.tasks ?? [];
    return h(ui.Dialog, {open: true, onOpenChange: opened => { if (!opened) onClose(); }},
      h(ui.DialogPanel, {title: dialog.title, description: dialog.description, showFooter: false},
        h('div', {className: 'space-y-4 text-sm'},
          h('div', {className: 'flex flex-wrap items-center justify-between gap-2'},
            h('h3', {className: 'font-medium'}, '出口任务'),
            h(ui.Badge, {variant: 'outline'}, '监听 ' + (machine?.agent?.listeners?.length ?? 0))),
          error ? h('p', {role: 'alert', className: 'text-destructive'}, error) : null,
          tasks.length ? h('ul', {className: 'divide-y'}, tasks.map(taskRow))
            : h('p', {className: 'text-muted-foreground'}, '暂无任务'),
          history?.pages > 1 ? h('div', {className: 'flex items-center justify-end gap-2'},
            h(ui.Button, {variant: 'outline', size: 'sm', disabled: page === 1, onClick: () => setPage(page - 1)}, '上一页'),
            h('span', {className: 'tabular-nums'}, page + ' / ' + history.pages),
            h(ui.Button, {variant: 'outline', size: 'sm', disabled: page === history.pages, onClick: () => setPage(page + 1)}, '下一页')) : null)));
  }

  function describeTable(tab, data, open, run, {edit, remove, more, menu, badge, details}) {
    const cell = (name, get, filter = get) => ({name, get, filter});
    const actions = get => ({name: '操作', get, actions: true});
    const state = item => states[item.status] ?? item.status;
    const showStatus = item => badge(state(item), item.status === 'failed' ? 'destructive' : 'secondary');
    const enabled = item => Number(item.enabled) === 1;
    const providerKind = item => Object.hasOwn(data.providerTypes, item.kind) ? data.providerTypes[item.kind] : item.kind;
    const providers = new Map(data.providers.map(provider => [provider.id, provider.name]));
    const egressMachines = new Map(data.egressMachines.map(machine => [machine.id, machine.name]));

    switch (tab) {
      case 'policies':
        return {
          add: '新增策略', editor: 'policy',
          columns: [
            cell('策略名称', item => item.name),
            cell('接入服务器', item => item.machine?.name ?? '待配置'),
            cell('开通方式', item => modes[item.mode] ?? item.mode),
            cell('出口来源', item => item.source === 'random_inventory'
              ? [sources.random_inventory, egressMachines.get(item.egress_machine_id)].filter(Boolean).join(' · ')
              : providers.get(item.provider_id) ?? '待配置'),
            cell('默认地区', region),
            cell('绑定套餐', item => item.plan_options_count),
            actions(item => [
              edit(() => open('policy', item)),
              remove(() => open('delete-policy', item), Number(item.plan_options_count) > 0 ? '策略仍绑定套餐' : undefined),
            ]),
          ],
        };
      case 'egressMachines':
        return {
          add: '部署出口代理', editor: 'egress-deploy',
          columns: [
            cell('机器', item => item.name),
            cell('管理 IP', item => item.host),
            cell('代理状态', item => badge(item.online ? '在线' : item.setup_status === 'failed' ? '安装失败' : '等待心跳')),
            cell('sing-box', item => item.agent?.service_active === undefined ? '—' : item.agent.service_active ? '运行中' : '已停止'),
            cell('监听', item => details(String(item.agent?.listeners?.length ?? 0), () => open('egress-status', item)),
              item => (item.agent?.listeners ?? []).join(' ')),
            cell('最近心跳', item => item.last_seen_at ?? '—'),
            actions(item => menu([
              {label: '查看状态和任务', onSelect: () => open('egress-status', item), opensDialog: true},
              ...Object.entries(egressActions).map(([action, label]) => ({
                label, onSelect: () => open('egress-' + action, item), opensDialog: true,
                disabled: !item.online || item.tasks.some(task => task.status === 'pending'),
              })),
              ...(item.online ? [] : [{label: '重新部署代理', onSelect: () => open('egress-deploy', item), opensDialog: true}]),
            ])),
          ],
        };
      case 'providers':
        return {
          add: '新增供应商', editor: 'provider',
          columns: [
            cell('名称', item => item.name),
            cell('类型', providerKind),
            cell('账号 ID', item => item.user_id),
            cell('状态', item => badge(enabled(item) ? '已启用' : '已停用', enabled(item) ? 'secondary' : 'outline'),
              item => enabled(item) ? '已启用' : '已停用'),
            actions(item => [
              edit(() => open('provider', item)),
              more('同步库存', () => open('sync-provider', item), {
                opensDialog: true,
                disabled: !enabled(item) || !Object.hasOwn(data.providerTypes, item.kind),
              }),
            ]),
          ],
        };
      case 'requests':
        return {
          columns: [
            cell('订单 / 采购', requestNumber, item => [requestNumber(item), item.id].join(' ')),
            cell('用户', item => item.user_id),
            cell('履约策略', item => item.policy_name),
            cell('出口来源', item => item.renewal_resource_id ? '原 IP 续费'
              : (item.source === 'random_inventory' ? sources.random_inventory : item.provider_name ?? '待配置')),
            cell('地区', item => region({country: item.purchase_country, city: item.purchase_city})),
            cell('状态', showStatus, state),
            cell('采购结果', item => {
              const status = item.purchase && state(item.purchase);
              return item.purchase?.failure || item.purchase?.channel_metadata?.credit_snapshots || item.purchase?.previous_attempts?.length
                ? details(status, () => open('purchase-details', item))
                : status;
            }, item => item.purchase && [state(item.purchase), purchaseFailureText(item.purchase.failure)].join(' ')),
            actions(item => {
              if (item.inventory_purchase || item.source === 'random_inventory' || item.renewal_resource_id) return null;
              if ((!item.purchase || item.purchase.retryable) && !item.resource_id && ['paid', 'fulfilling'].includes(item.status)) {
                return more(item.purchase?.retryable ? '重试采购' : '采购', () => open('purchase', item), {
                  opensDialog: true, disabled: !item.can_purchase,
                  reason: item.can_purchase ? undefined : '请在履约策略中补齐采购设置',
                });
              }
              if (!item.resource_id && ['running', 'unknown'].includes(item.purchase?.status)) {
                return more('关联原采购', () => open('resolve', item), {
                  opensDialog: true, disabled: !matchingInventory(data, item).length,
                });
              }
              return null;
            }),
          ],
        };
      case 'inventory': {
        const groupNames = new Map(data.sharedGroups.map(group => [String(group.id), group.name]));
        const hasEntry = activeIngress(data).length > 0;
        return {
          add: '采购到库存', editor: 'inventory-purchase',
          columns: [
            cell('出口 IP', item => item.public_ip),
            cell('库存来源', item => egressMachines.get(item.egress_machine_id) ?? providers.get(item.provider_id) ?? '—'),
            cell('地区', region),
            cell('状态', showStatus, state),
            cell('使用者', item => item.owner_email ?? (item.owner_id ? `用户 #${item.owner_id}` : null)),
            cell('节点', item => item.node_name),
            cell('入口', item => entryLabel(item) || null),
            cell('共享权限组', item => item.group_ids?.map(id => groupNames.get(String(id))).filter(Boolean).join('、') || null),
            cell('到期时间', item => item.expires_at),
            actions(item => {
              if (item.status === 'available') return menu([
                {label: '加入共享池', onSelect: () => open('share-inventory', item), opensDialog: true,
                  disabled: !hasEntry || !data.sharedGroups.length},
                {label: '分配给用户', onSelect: () => open('assign-inventory-user', item), opensDialog: true,
                  disabled: !hasEntry, reason: !hasEntry ? '请先为接入服务器配置端口池。' : undefined},
              ]);
              if (item.owner_id) return more('查看分配', () => open('inventory-allocation-details', item), {opensDialog: true});
              if (!item.node_id || !item.can_manage_share) return null;
              return menu([
                {label: '编辑入口与权限组', onSelect: () => open('edit-shared-inventory', item), opensDialog: true},
                {label: '移出共享池', onSelect: () => open('remove-shared-inventory', item), opensDialog: true},
              ]);
            }),
          ],
        };
      }
      case 'machines':
        return {
          columns: [
            cell('服务器', item => item.name),
            cell('对外连接地址', item => item.ingress?.host),
            cell('端口池', item => item.ingress?.port),
            cell('状态', item => badge(item.is_active ? (item.ingress ? '已配置' : '待配置') : '已停用')),
            actions(item => edit(() => open('machine-ingress', item))),
          ],
        };
      case 'jobs':
        return {
          columns: [
            cell('订单', item => item.trade_no || item.order_id),
            cell('套餐', item => item.plan_name),
            cell('状态', showStatus, state),
            cell('出口 IP', item => item.allocated_ip),
            cell('处理结果', item => {
              const result = purchaseFailureText(item.purchase_failure) || item.last_error;
              return result || item.attempts?.length ? details(result ?? '查看重试记录', () => open('job-history', item)) : null;
            }, item => purchaseFailureText(item.purchase_failure) || item.last_error),
            actions(item => {
              if (!item.policy_id) return null;
              if (['failed', 'awaiting_resource', 'blocked'].includes(item.status)) {
                return more('重试履约', () => run(endpoint('/fulfillment/jobs', item.id, '/retry'), 'POST', undefined, '任务已重新排队'));
              }
              if (item.status === 'pending' && (item.resource_id || item.renewal_resource_id || item.source === 'random_inventory')) {
                const label = item.renewal_resource_id ? '续期原 IP' : '开通独享 IP';
                const success = item.renewal_resource_id ? '原 IP 已续期' : '独享 IP 已开通';
                return more(label, () => run(endpoint('/fulfillment/jobs', item.id, '/provision'), 'POST', undefined, success));
              }
              return null;
            }),
          ],
        };
    }
  }

  function ActionMenu({react, ui, items, busy}) {
    const h = react.createElement;
    const [open, setOpen] = react.useState(false);
    const openAfterClose = react.useRef(null);
    return h(ui.Menu, {modal: false, open, onOpenChange: setOpen},
      h(ui.MenuTrigger, {asChild: true}, h(ui.Button, {
        variant: 'ghost', size: 'icon', className: 'h-8 w-8 p-0 hover:bg-muted',
        disabled: busy, 'aria-label': '更多操作', title: '更多操作',
      }, h(ui.MoreIcon, {className: 'size-4', 'aria-hidden': true}))),
      h(ui.MenuContent, {
        align: 'end', className: 'w-40',
        onKeyDown: event => {
          if (event.key === 'Escape') setOpen(false);
        },
        onCloseAutoFocus: event => {
          if (!openAfterClose.current) return;
          event.preventDefault();
          const open = openAfterClose.current;
          openAfterClose.current = null;
          open();
        },
      },
        items.map(({label, onSelect, disabled, reason, opensDialog}) => h(react.Fragment, {key: label}, h(ui.MenuItem, {
          className: 'cursor-pointer', disabled: busy || disabled, 'aria-haspopup': opensDialog ? 'dialog' : undefined,
          onSelect: () => {
            if (opensDialog) openAfterClose.current = onSelect;
            else onSelect();
          },
        }, label),
        reason ? h('p', {className: 'px-2 pb-1 text-xs text-muted-foreground'}, reason) : null)),
      ),
    );
  }

  function SectionTable({react, ui, tab, data, loading, busy, open, run, refresh}) {
    const h = react.createElement;
    const [query, setQuery] = react.useState('');
    const title = sections[tab];
    const edit = onClick => h(ui.Button, {
      key: 'edit', variant: 'ghost', size: 'icon', className: 'h-8 w-8 hover:bg-muted',
      onClick, disabled: busy, 'aria-label': '编辑', 'aria-haspopup': 'dialog', title: '编辑',
    }, h(ui.EditIcon, {className: 'h-4 w-4 text-muted-foreground hover:text-foreground', 'aria-hidden': true}));
    const remove = (onClick, reason) => h('span', {key: 'delete', title: reason}, h(ui.Button, {
      variant: 'ghost', size: 'icon', className: 'h-8 w-8 hover:bg-red-100 dark:hover:bg-red-900',
      onClick, disabled: busy || Boolean(reason), 'aria-label': '删除', 'aria-haspopup': 'dialog', title: '删除',
    }, h(ui.DeleteIcon, {className: 'h-4 w-4 text-muted-foreground hover:text-red-600 dark:hover:text-red-400', 'aria-hidden': true})));
    const menu = items => h(ActionMenu, {react, ui, items, busy});
    const more = (label, onSelect, options) => menu([{label, onSelect, ...options}]);
    const badge = (label, variant = 'secondary') => h(ui.Badge, {variant}, label);
    const details = (label, onClick) => h(ui.Button, {
      variant: 'link', size: 'sm', className: 'h-auto px-0 underline', onClick, 'aria-haspopup': 'dialog',
      'aria-label': `${label}，查看详情`, title: '查看详情',
    }, label);
    const config = describeTable(tab, data, open, run, {edit, remove, more, menu, badge, details});
    const columns = config.columns.map(({name, get, filter, actions}) => actions ? {
      id: 'actions',
      size: 80,
      header: ({column}) => h(ui.DataTableColumnHeader, {column, className: 'justify-end', title: name}),
      cell: ({row}) => h('div', {className: 'flex items-center justify-center'}, get(row.original)),
    } : {
      id: name,
      accessorFn: filter,
      header: ({column}) => h(ui.DataTableColumnHeader, {column, title: name}),
      cell: ({row}) => get(row.original) ?? '—',
    });
    const table = ui.useReactTable({
      columns,
      data: data[tab],
      getRowId: row => String(row.id),
      getCoreRowModel: ui.getCoreRowModel(),
      getFilteredRowModel: ui.getFilteredRowModel(),
      getSortedRowModel: ui.getSortedRowModel(),
      getPaginationRowModel: ui.getPaginationRowModel(),
      getColumnCanGlobalFilter: () => true,
      globalFilterFn: (row, columnId, value) =>
        String(row.getValue(columnId) ?? '').toLocaleLowerCase().includes(value),
      state: {globalFilter: query.trim().toLocaleLowerCase()},
      initialState: {columnPinning: {right: ['actions']}},
    });

    return h(ui.DataTable, {
      table,
      isLoading: loading,
      showPagination: table.getRowCount() > 0,
      mobilePrimaryField: columns[0].id,
      toolbar: h('div', {className: 'flex flex-wrap items-center gap-2 sm:flex-nowrap'},
        config.add ? h(ui.Button, {
          variant: 'outline', size: 'sm', className: 'gap-2', disabled: busy,
          onClick: () => open(config.editor), 'aria-haspopup': 'dialog',
        }, h(ui.PlusIcon, {className: 'size-3.5', 'aria-hidden': true}), config.add) : null,
        h(ui.Input, {
          type: 'search', className: 'h-8 w-[150px] lg:w-[250px]',
          value: query, placeholder: `搜索${title}…`, 'aria-label': `搜索${title}`,
          onChange: event => setQuery(event.target.value),
        }),
        h(ui.Button, {variant: 'outline', size: 'sm', className: 'ml-auto gap-2', loading, disabled: busy, onClick: refresh},
          loading ? null : h(ui.RefreshIcon, {className: 'size-3.5', 'aria-hidden': true}), '刷新'),
      ),
    });
  }

  function Management({react, ui}) {
    const h = react.createElement;
    const controller = react.useRef(null);
    const mutation = react.useRef(false);
    const mounted = react.useRef(false);
    const [tab, setTab] = react.useState('inventory');
    const [data, setData] = react.useState(null);
    const [loading, setLoading] = react.useState(true);
    const [error, setError] = react.useState('');
    const [busy, setBusy] = react.useState(false);
    const [dialog, setDialog] = react.useState(null);
    const [dialogError, setDialogError] = react.useState('');

    const refresh = react.useCallback(async () => {
      controller.current?.abort();
      const next = new AbortController();
      controller.current = next;
      setError('');
      setLoading(true);
      try {
        const result = await request('/admin-data', {signal: next.signal});
        if (!next.signal.aborted) setData(result);
      } catch (failure) {
        if (!next.signal.aborted) setError(failure.message);
      } finally {
        if (!next.signal.aborted) setLoading(false);
      }
    }, []);

    react.useEffect(() => {
      mounted.current = true;
      refresh();
      return () => {
        mounted.current = false;
        controller.current?.abort();
      };
    }, [refresh]);

    react.useEffect(() => {
      if (tab !== 'egressMachines') return;
      const timer = setInterval(() => { if (!mutation.current) refresh(); }, 12000);
      return () => clearInterval(timer);
    }, [tab, refresh]);

    function open(type, item) {
      setDialogError('');
      setDialog(describeDialog(type, item, data));
    }

    function close() {
      if (!mutation.current) setDialog(null);
    }

    async function run(path, method, body, success) {
      if (mutation.current) return;
      mutation.current = true;
      setBusy(true);
      setDialogError('');
      try {
        await request(path, {method, body});
        if (mounted.current) {
          setDialog(null);
          ui.toast.success(success);
          await refresh();
        }
      } catch (failure) {
        if (mounted.current) {
          if (dialog) setDialogError(failure.message);
          else ui.toast.error(failure.message);
        }
      } finally {
        mutation.current = false;
        if (mounted.current) setBusy(false);
      }
    }

    return h('section', {className: 'min-w-0 space-y-4'},
      h('h2', {className: 'text-2xl font-bold tracking-tight'}, 'IP 管理'),
      error ? h('div', {className: 'flex flex-wrap items-center gap-2 rounded-md border p-4', role: 'alert'},
        h('span', {className: 'text-sm text-destructive'}, error),
        h(ui.Button, {variant: 'outline', size: 'sm', onClick: refresh}, '重试'),
      ) : null,
      data ? h(ui.Tabs, {value: tab, onValueChange: setTab, className: 'w-full'},
        h('div', {className: 'overflow-x-auto pb-1'},
          h(ui.TabsList, {'aria-label': 'IP 管理分类'}, Object.entries(sections).map(([key, title]) =>
            h(ui.Tab, {key, value: key}, title)
          )),
        ),
        Object.keys(sections).map(key =>
          h(ui.TabContent, {key, value: key},
            h(SectionTable, {react, ui, tab: key, data, loading, busy, open, run, refresh})
          )
        ),
      ) : loading ? h('div', {role: 'status', className: 'rounded-md border p-6 text-sm text-muted-foreground'}, '正在加载…') : null,
      dialog?.egressDetails ? h(EgressDetails, {react, ui, dialog, onClose: close, open,
        machine: data.egressMachines.find(item => item.id === dialog.machineId)})
        : dialog?.purchaseDetails ? h(PurchaseDetails, {react, ui, dialog, onClose: close})
        : dialog?.allocationDetails ? h(AllocationDetails, {react, ui, dialog, onClose: close}) : dialog ? h(Editor, {
        react, ui, dialog, busy, error: dialogError, onClose: close,
        onSave: body => run(dialog.path, dialog.method ?? 'PUT', body, dialog.success),
      }) : null,
    );
  }

  window.yboardIp.Management = Management;
})();
