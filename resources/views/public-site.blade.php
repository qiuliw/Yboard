<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="米粒AI加速器，面向 AI 工具、学术搜索和跨境工作的网络连接服务。">
    <title>{{ $download ? '客户端下载 · 米粒AI加速器' : '米粒AI加速器' }}</title>
    <link rel="icon" href="{{ asset('assets/site/favicon.ico') }}">
    @unless($download)
        <script>
            if (location.hash.startsWith('#/')) {
                location.replace('/panel' + location.search + location.hash);
            }
        </script>
    @endunless
    @vite('src/main.tsx', 'assets/site')
</head>
<body>
    <div id="public-site"></div>
</body>
</html>
