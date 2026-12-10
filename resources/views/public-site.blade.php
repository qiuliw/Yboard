<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="米粒AI加速器，面向 AI 工具、学术搜索和跨境工作的网络连接服务。">
    <title>{{ $download ? '客户端下载 · 米粒AI加速器' : '米粒AI加速器' }}</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/site/favicon.png') }}">
    @vite('src/main.tsx', 'assets/site')
    @unless($download)
        <style>
            #panel-login[open] {
                position: fixed;
                inset: 0;
                display: flex;
                flex-direction: column;
                width: min(32rem, calc(100% - 1.5rem));
                height: min(44rem, calc(100% - 1.5rem));
                margin: auto;
                border: 1px solid #dce2ed;
                border-radius: 1rem;
                background: #fff;
                color: #14182a;
            }

            #panel-login::backdrop { background: rgb(20 24 42 / 60%); }
            #panel-login form { display: flex; justify-content: flex-end; padding: .25rem; }
            #panel-login button { width: 2.75rem; height: 2.75rem; font-size: 1.5rem; cursor: pointer; }
            #panel-login iframe { flex: 1; width: 100%; border: 0; }
        </style>
    @endunless
</head>
<body>
    <div id="public-site"></div>
    @unless($download)
        <dialog id="panel-login" aria-label="Yboard 登录">
            <form method="dialog">
                <button type="submit" aria-label="关闭登录窗口" autofocus>×</button>
            </form>
            <iframe title="Yboard 登录"></iframe>
        </dialog>
        <script>
            const loginDialog = document.getElementById('panel-login');
            const loginFrame = loginDialog.querySelector('iframe');
            const isAuthPage = (hash) => /^#\/(login|register|forgetpassword)(\?|$)/.test(hash);
            let panelNavigation;

            function openSignedInPanel() {
                const panelLocation = loginFrame.contentDocument?.location;
                if (!loginDialog.open || !panelLocation || panelLocation.pathname !== '/panel') return;
                if (panelLocation.hash.startsWith('#/') && !isAuthPage(panelLocation.hash)) {
                    clearInterval(panelNavigation);
                    location.assign(panelLocation.href);
                }
            }

            function updateLoginDialog() {
                const { hash, search } = location;
                if (isAuthPage(hash)) {
                    loginFrame.src = '/panel' + search + hash;
                    if (!loginDialog.open) {
                        loginDialog.showModal();
                        panelNavigation = setInterval(openSignedInPanel, 200);
                    }
                } else if (hash.startsWith('#/')) {
                    location.replace('/panel' + search + hash);
                } else if (loginDialog.open) {
                    loginDialog.close();
                }
            }

            loginDialog.addEventListener('close', () => {
                if (loginDialog.open) return;
                clearInterval(panelNavigation);
                loginFrame.removeAttribute('src');
                if (isAuthPage(location.hash)) {
                    history.replaceState(history.state, '', location.pathname + location.search);
                }
            });

            window.addEventListener('hashchange', updateLoginDialog);
            updateLoginDialog();
        </script>
    @endunless
</body>
</html>
