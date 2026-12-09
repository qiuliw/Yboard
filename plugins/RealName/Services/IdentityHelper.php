<?php

namespace Plugin\RealName\Services;

class IdentityHelper
{
    /**
     * @return array{0:string,1:string}
     */
    public static function normalize(string $realName, string $certNo): array
    {
        $name = trim($realName);
        $cert = strtoupper(trim($certNo));
        $nameLen = mb_strlen($name);
        if ($nameLen < 2 || $nameLen > 32) {
            throw new \InvalidArgumentException('请输入真实姓名（2–32 个字符）');
        }
        if (strlen($cert) !== 18
            || !ctype_digit(substr($cert, 0, 17))
            || !(ctype_digit($cert[17]) || $cert[17] === 'X')) {
            throw new \InvalidArgumentException('身份证号格式不正确');
        }

        return [$name, $cert];
    }

    public static function hash(string $cert): string
    {
        return hash('sha256', strtoupper(trim($cert)));
    }

    public static function mask(string $cert): string
    {
        $cert = strtoupper(trim($cert));
        return substr($cert, 0, 4) . '**********' . substr($cert, 14);
    }
}
