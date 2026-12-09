(() => {
  const api = '/api/v1/ip-exits';
  const policyField = 'hooks.ip_fulfillment_policy_id';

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
    return element(ui.Field, {
      control: form.control,
      name: policyField,
      render: ({field}) => element(ui.Item, {'data-ip-plan-policy': ''},
        element(ui.Label, null, '绑定 IP 管理策略'),
        element(ui.Select, {
          disabled: policies === null,
          value: field.value == null ? 'none' : String(field.value),
          onValueChange: value => field.onChange(value === 'none' ? null : Number(value)),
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
    });
  }

  window.yboardIp = {request, PlanField};
})();
