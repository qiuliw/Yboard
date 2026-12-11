<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>支付宝实名认证</title>
    <style>
        body { min-height: 100vh; margin: 0; display: grid; place-items: center; background: #fff; color: #161616; font-family: system-ui, sans-serif; }
        main { max-width: 26rem; padding: 24px; text-align: center; }
        h1 { font-size: 1.5rem; margin: 0 0 12px; }
        p { margin: 12px 0; line-height: 1.5; }
        img { display: block; width: 240px; height: 240px; max-width: 100%; object-fit: contain; margin: 16px auto; }
    </style>
</head>
<body>
    <main>
        <h1>支付宝实名认证</h1>
        <p>请用手机支付宝扫一扫</p>
        <img src="data:image/svg+xml;base64,{{ $qrCode }}" alt="支付宝实名认证二维码" width="240" height="240">
        <p>完成后回到客户端刷新认证状态。</p>
    </main>
</body>
</html>
