<?php

namespace Plugin\IpExits\Services;

use phpseclib3\Net\SFTP;
use RuntimeException;

class EgressAgentInstaller
{
    private const CONFIG = '/etc/sing-box/wafvpn-egress.json';
    public const PORT = 22999;

    public function connect(string $host, int $port, string $fingerprint, string $password): SFTP
    {
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            throw new RuntimeException('请输入出口机的公网 IPv4 地址。');
        }

        $ssh = new SFTP($host, $port, 8);
        $ssh->setPreferredAlgorithms(['hostkey' => ['ssh-ed25519']]);
        $serverKey = $ssh->getServerPublicHostKey();
        $key = is_string($serverKey) ? explode(' ', $serverKey, 3)[1] ?? '' : '';
        $decoded = base64_decode($key, true);
        $actual = $decoded ? 'SHA256:' . rtrim(base64_encode(hash('sha256', $decoded, true)), '=') : '';
        if (!hash_equals($fingerprint, $actual)) {
            throw new RuntimeException('SSH 主机指纹不匹配。');
        }
        if (!$ssh->login('root', $password)) {
            throw new RuntimeException('出口机 SSH 登录失败。');
        }
        return $ssh;
    }

    public function inspect(SFTP $ssh): array
    {
        $output = $ssh->exec('test -x /usr/bin/python3 && test -x /usr/bin/sing-box && '
            . 'test -f /etc/sing-box/wafvpn-egress.nft && systemctl is-active --quiet sing-box@wafvpn-egress.service && '
            . 'cat /etc/sing-box/wafvpn-egress.json');
        if ($ssh->getExitStatus() !== 0 || !is_string($output) || strlen($output) > 262144) {
            throw new RuntimeException('出口机缺少运行中的自营 sing-box 配置或 Python 3。');
        }

        $config = json_decode($output, true);
        $inbounds = $config['inbounds'] ?? [];
        $outbounds = array_column($config['outbounds'] ?? [], null, 'tag');
        $rules = array_column($config['route']['rules'] ?? [], null, 'inbound');
        $endpoints = [];
        foreach ($inbounds as $inbound) {
            $ip = $inbound['listen'] ?? '';
            $tag = $inbound['tag'] ?? '';
            $user = $inbound['users'][0] ?? [];
            $outbound = $outbounds[$rules[$tag]['outbound'] ?? ''] ?? [];
            if (($inbound['type'] ?? '') !== 'socks' || ($inbound['listen_port'] ?? 0) !== self::PORT
                || count($inbound['users'] ?? []) !== 1 || empty($user['username']) || empty($user['password'])
                || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || ($outbound['type'] ?? '') !== 'direct' || ($outbound['inet4_bind_address'] ?? '') !== $ip
                || isset($endpoints[$ip])) {
                throw new RuntimeException('现有 sing-box 配置与自营出口格式不兼容。');
            }
            $endpoints[$ip] = [
                'host' => $ip, 'port' => self::PORT,
                'username' => $user['username'], 'password' => $user['password'],
            ];
        }
        if (!isset($config['inbounds']) || count($endpoints) > EgressMachines::MAX_ADDRESSES
            || ($config['route']['rules'][0]['invert'] ?? false) !== true
            || empty($config['route']['rules'][0]['source_ip_cidr'])
            || end($config['route']['rules']) !== ['action' => 'reject']) {
            throw new RuntimeException('缺少可接管的 SOCKS5 出口或来源访问限制。');
        }

        return $endpoints;
    }

    public function install(SFTP $ssh, string $id, string $token, string $url): void
    {
        $stage = trim((string) $ssh->exec('mktemp -d /run/wafvpn-egress-install.XXXXXXXX'));
        if (!preg_match('#^/run/wafvpn-egress-install\.[a-zA-Z0-9]{8}$#D', $stage)) {
            throw new RuntimeException('无法创建出口代理的安装目录。');
        }

        try {
            $assets = dirname(__DIR__) . '/agent/';
            $settings = json_encode(['url' => rtrim($url, '/') . '/api/v1/ip-exits/agents/' . $id . '/sync', 'token' => $token], JSON_THROW_ON_ERROR);
            if (!$ssh->put("$stage/config.json", $settings)
                || !$ssh->put("$stage/agent.py", $assets . 'agent.py', SFTP::SOURCE_LOCAL_FILE)
                || !$ssh->put("$stage/wafvpn-egress-agent.service", $assets . 'wafvpn-egress-agent.service', SFTP::SOURCE_LOCAL_FILE)) {
                throw new RuntimeException('无法上传出口代理。');
            }
            $ssh->exec('cd ' . escapeshellarg($stage) . ' && '
                . '/usr/bin/python3 -m py_compile agent.py && '
                . 'install -d -m 0700 /etc/wafvpn-egress-agent /usr/local/lib/wafvpn-egress-agent && '
                . 'install -m 0600 config.json /etc/wafvpn-egress-agent/config.json && '
                . 'install -m 0755 agent.py /usr/local/lib/wafvpn-egress-agent/agent.py && '
                . 'install -m 0644 wafvpn-egress-agent.service /etc/systemd/system/ && '
                . 'systemctl daemon-reload && systemctl enable wafvpn-egress-agent.service && '
                . 'systemctl restart wafvpn-egress-agent.service && systemctl is-active --quiet wafvpn-egress-agent.service');
            if ($ssh->getExitStatus() !== 0) {
                throw new RuntimeException('出口代理安装失败，请查看出口机的系统日志。');
            }
        } finally {
            $ssh->exec('find ' . escapeshellarg($stage) . ' -depth -delete');
        }
    }
}
