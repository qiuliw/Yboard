(() => {
  const api = '/api/v1/ip-exits';
  const policyField = 'hooks.ip_fulfillment_policy_id';
  const countryField = 'hooks.ip_countries';
  const recurringPeriods = {
    monthly: '月付', quarterly: '季付', half_yearly: '半年付', yearly: '年付',
    two_yearly: '两年付', three_yearly: '三年付',
  };

  async function request(path, {method = "GET", body, signal} = {}) {
    let authorization;
    try {
      const stored = JSON.parse(localStorage.getItem('XBOARD_ACCESS_TOKEN'));
      if (stored && (stored.expire == null || stored.expire > Date.now())) authorization = stored.value;
    } catch {
      // A session is required to use the plugin's admin endpoints.
    }
    if (!authorization) throw new Error('请先登录管理后台。');

    const response = await fetch(`${api}${path}`, {
      method,
      body: body === undefined ? undefined : JSON.stringify(body),
      signal,
      headers: {
        Accept: 'application/json',
        Authorization: authorization,
        ...(body === undefined ? {} : {'Content-Type': 'application/json'}),
      },
    });
    const result = await response.json().catch(() => null);
    if (!response.ok || !result || result.status === 'fail') {
      throw new Error(result?.message || '操作失败，请重试。');
    }
    return result.data;
  }

  function PlanField({react, form, open, ui}) {
    const [policies, setPolicies] = react.useState(null);
    const [error, setError] = react.useState('');
    react.useEffect(() => {
      if (!open) return;
      const controller = new AbortController();
      setPolicies(null);
      setError('');
      request('/policies', {signal: controller.signal})
        .then(setPolicies)
        .catch(failure => {
          if (!controller.signal.aborted) setError(failure.message);
        });
      return () => controller.abort();
    }, [open]);

    const element = react.createElement;
    const policyId = form.watch(policyField);
    const policy = policies?.find(item => Number(item.id) === Number(policyId));
    const usesInventory = policy?.source === 'random_inventory';
    const basePrices = form.watch('prices') ?? {};
    const hasBasePrice = period => basePrices[period] != null && basePrices[period] !== '';
    return element(react.Fragment, null, element(ui.Field, {
      control: form.control,
      name: policyField,
      render: ({field}) => element(ui.Item, {'data-ip-plan-policy': ''},
        element(ui.Label, null, '绑定 IP 管理策略'),
        element(ui.Select, {
          disabled: policies === null,
          value: field.value == null ? 'none' : String(field.value),
          onValueChange: value => {
            field.onChange(value === 'none' ? null : Number(value));
            if (value === 'none') form.setValue(countryField, []);
          },
        },
        element(ui.Control, null, element(ui.Trigger, null, element(ui.Value))),
        element(ui.Options, null,
          element(ui.Option, {value: 'none'}, '无'),
          field.value != null && !policies?.some(policy => Number(policy.id) === Number(field.value))
            ? element(ui.Option, {value: String(field.value)}, policies ? '策略不可用' : '正在读取当前策略…') : null,
          ...(policies ?? []).map(policy => element(ui.Option, {key: policy.id, value: String(policy.id)}, policy.name)))),
        element(ui.Message),
        error ? element('p', {className: 'text-sm text-destructive', role: 'status'}, error) : null,
      ),
    }), policyId == null ? null : element(ui.Field, {
      control: form.control,
      name: countryField,
      render: ({field}) => {
        const countries = field.value ?? [];
        const update = (index, key, value) => field.onChange(countries.map(
          (country, position) => position === index ? {...country, [key]: value} : country,
        ));
        const inputClass = 'flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm';
        const renderPrice = (country, index, period, label) => {
          const enabled = hasBasePrice(period);
          return element('label', {key: period, className: 'block space-y-1 text-xs'},
            element('span', null, label),
            element('div', {className: 'relative'},
              element('span', {className: 'pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-muted-foreground', 'aria-hidden': true}, '¥'),
              element('input', {
                className: inputClass + ' pl-7 disabled:cursor-not-allowed disabled:opacity-50',
                type: 'number', min: '0.01', max: '21474836.47', step: '0.01', disabled: !enabled,
                'aria-label': `第 ${index + 1} 项${label}价格`,
                placeholder: enabled ? String(basePrices[period]) : '先填写套餐价',
                value: country.prices?.[period] ?? '',
                onChange: event => {
                  const prices = {...country.prices};
                  if (event.target.value === '') delete prices[period];
                  else prices[period] = event.target.value;
                  update(index, 'prices', prices);
                },
              })),
          );
        };
        return element(ui.Item, {className: 'md:col-span-2'},
          element('div', {className: 'flex items-center justify-between gap-2'},
            element(ui.Label, null, '可选国家或地区'),
            element(ui.Button, {type: 'button', variant: 'outline', size: 'sm', disabled: countries.length >= 50,
              onClick: () => field.onChange([...countries, {code: '', name: '', city: ''}])}, '添加国家或地区')),
          ...countries.map((country, index) => element('div', {key: index, className: 'space-y-2 rounded-md border p-3'},
            element('div', {className: 'grid grid-cols-[5rem_1fr_auto] gap-2 md:grid-cols-[6rem_1fr_1fr_auto]'},
            element('input', {className: inputClass, 'aria-label': `第 ${index + 1} 项国家代码`, placeholder: 'JP',
              maxLength: 2, value: country.code, onChange: event => update(index, 'code', event.target.value.toUpperCase())}),
            element('input', {className: inputClass, 'aria-label': `第 ${index + 1} 项显示名称`, placeholder: '显示名称（可选）',
              maxLength: 64, value: country.name ?? '', onChange: event => update(index, 'name', event.target.value)}),
            usesInventory ? null : element('input', {className: inputClass + ' col-start-1 col-span-2 md:col-auto', 'aria-label': `第 ${index + 1} 项采购城市`,
              placeholder: policy?.mode === 'automatic' ? '供应商城市（必填）' : '供应商城市（可选）',
              maxLength: 128, value: country.city ?? '', onChange: event => update(index, 'city', event.target.value)}),
            element(ui.Button, {className: 'col-start-3 row-start-1 md:col-auto md:row-auto', type: 'button', variant: 'ghost', size: 'sm',
              'aria-label': `移除第 ${index + 1} 项`,
              onClick: () => field.onChange(countries.filter((_, position) => position !== index))}, '移除')),
            element('fieldset', {className: 'space-y-3'},
              element('legend', {className: 'mb-1 text-xs text-muted-foreground'}, '国家或地区售价（元），留空沿用套餐价'),
              element('div', {className: 'grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4'},
                ...Object.entries(recurringPeriods).map(([period, label]) => renderPrice(country, index, period, label))),
              hasBasePrice('onetime') ? element('div', {className: 'grid grid-cols-1 gap-4 sm:grid-cols-2'},
                renderPrice(country, index, 'onetime', '流量包')) : null,
            ),
          )),
          element(ui.Message),
        );
      },
    }));
  }

  window.yboardIp = {request, PlanField};
})();
