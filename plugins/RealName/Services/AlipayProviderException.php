<?php

namespace Plugin\RealName\Services;

class AlipayProviderException extends \RuntimeException
{
    public function __construct(
        public readonly string $alipayCode,
        public readonly string $subCode,
    ) {
        parent::__construct($this->userMessage());
    }

    public function userMessage(): string
    {
        return match ($this->subCode) {
            'isv.invalid-signature', 'isv.missing-signature' => '支付宝应用签名配置有误，请联系管理员',
            'isv.insufficient-isv-permissions' => '支付宝应用未开通实人认证权限',
            default => '支付宝人脸认证服务暂不可用，请稍后重试或联系管理员',
        };
    }
}
