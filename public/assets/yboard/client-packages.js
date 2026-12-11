(() => {
  const api = '/api/v1/admin/client-packages';
  const sizeLimit = 256 * 1024 * 1024;

  async function request(path, {method = 'GET', body, contentType} = {}) {
    const session = JSON.parse(localStorage.getItem('XBOARD_ACCESS_TOKEN') || 'null');
    if (!session?.value || (session.expire != null && session.expire <= Date.now())) {
      throw new Error('请先登录管理后台。');
    }
    const response = await fetch(api + path, {
      method, body,
      headers: {
        Accept: 'application/json',
        Authorization: session.value,
        ...(contentType ? {'Content-Type': contentType} : {}),
      },
    });
    const result = await response.json().catch(() => null);
    if (!response.ok || !result || result.status === 'fail') {
      throw new Error(result?.message || '上传失败，请重试。');
    }
    return result.data;
  }

  function PackageUpload({react, ui, onPublished}) {
    const h = react.createElement;
    const fileInput = react.useRef(null);
    const [data, setData] = react.useState(null);
    const [status, setStatus] = react.useState('');
    const [error, setError] = react.useState('');
    const [uploading, setUploading] = react.useState(false);
    const [platform, setPlatform] = react.useState('macos_arm64');
    const [version, setVersion] = react.useState('');
    const [notes, setNotes] = react.useState('');
    const [file, setFile] = react.useState(null);
    const [progress, setProgress] = react.useState(0);
    const type = data?.packages.find(item => item.platform === platform);
    const fieldClass = 'grid gap-2 text-sm font-medium';
    const inputClass = 'h-9 rounded-md border border-input bg-background px-3';

    react.useEffect(() => {
      let active = true;
      request('').then(current => {
        if (!active) return;
        setData(current);
        setNotes(current.notes || '');
      }).catch(error => {
        if (active) setError(error.message);
      });
      return () => { active = false; };
    }, []);

    async function publish(event) {
      event.preventDefault();
      if (!type || !file || uploading) return;
      const extension = file.name.toLowerCase().split('.').pop();
      if (!type.extensions.includes(extension) || !file.size || file.size > sizeLimit) {
        setError('请选择对应格式且不超过 256 MB 的安装包。');
        return;
      }
      setUploading(true);
      setStatus('');
      setError('');
      setProgress(0);
      let id;
      try {
        const started = await request('', {
          method: 'POST',
          contentType: 'application/json',
          body: JSON.stringify({platform, version, extension, size: file.size, notes}),
        });
        id = started.id;
        const {chunkSize} = started;
        for (let offset = 0; offset < file.size;) {
          const reply = await request('/' + id + '?offset=' + offset, {
            method: 'PUT', contentType: 'application/octet-stream',
            body: file.slice(offset, offset + chunkSize),
          });
          offset = reply.offset;
          setProgress(Math.floor(offset * 100 / file.size));
        }
        const release = await request('/' + id + '/publish', {method: 'POST'});
        id = null;
        setStatus('已发布 ' + version);
        setData(current => ({...current, notes, packages: current.packages.map(item =>
          item.platform === platform ? {...item, ...release} : item,
        )}));
        setFile(null);
        if (fileInput.current) fileInput.current.value = '';
        onPublished();
      } catch (error) {
        setError(error.message);
        if (id) await request('/' + id, {method: 'DELETE'}).catch(() => {});
      } finally {
        setUploading(false);
      }
    }

    return h('section', {className: 'space-y-4 border-b pb-6'},
      h('h4', {className: 'text-base font-semibold'}, '上传安装包'),
      h('form', {onSubmit: publish, className: 'max-w-xl space-y-4'},
        h('label', {className: fieldClass}, '平台',
          h('select', {className: inputClass, value: platform, disabled: uploading,
            onChange: event => { setPlatform(event.target.value); setFile(null); setError(''); setStatus(''); }},
          ...((data?.packages ?? []).map(item => h('option', {key: item.platform, value: item.platform}, item.label))))),
        h('label', {className: fieldClass}, '版本',
          h(ui.Input, {value: version, placeholder: type?.version || '2.6.4', required: true, pattern: '[0-9]+[.][0-9]+[.][0-9]+',
            disabled: uploading, onChange: event => setVersion(event.target.value)})),
        h('label', {className: fieldClass}, '安装包',
          h(ui.Input, {key: platform, ref: fileInput, type: 'file', required: true, accept: type?.extensions.map(ext => '.' + ext).join(','),
            disabled: uploading || !type, onChange: event => setFile(event.target.files[0] || null)}),
          type ? h('span', {className: 'text-xs text-muted-foreground'}, type.extensions.map(ext => '.' + ext).join('、') + ' · 最大 256 MB') : null),
        h('label', {className: fieldClass}, '更新说明',
          h('textarea', {className: 'rounded-md border border-input bg-background p-3', rows: 3, maxLength: 2000,
            value: notes, disabled: uploading, onChange: event => setNotes(event.target.value)})),
        h(ui.Button, {type: 'submit', disabled: uploading || !file || !type}, uploading ? '上传中 ' + progress + '%' : '上传并发布'),
        uploading ? h('progress', {className: 'block h-2 w-full accent-primary', value: progress, max: 100, 'aria-label': '安装包上传进度'}) : null,
        error ? h('p', {role: 'alert', className: 'text-sm text-destructive'}, error) : null,
        status ? h('p', {role: 'status', className: 'text-sm text-muted-foreground'}, status) : null),
      data ? h('table', {className: 'w-full text-sm'},
        h('thead', null, h('tr', {className: 'border-b text-left'},
          h('th', {className: 'py-3'}, '平台'), h('th', null, '已发布版本'), h('th', null, '下载'))),
        h('tbody', null, ...data.packages.map(item => h('tr', {key: item.platform, className: 'border-b'},
          h('td', {className: 'py-3'}, item.label), h('td', null, item.version || '—'),
          h('td', null, item.url ? h('a', {href: item.url, className: 'underline', download: true}, '下载') : '—'))))) : null);
  }

  window.yboardClientPackages = {PackageUpload};
})();
