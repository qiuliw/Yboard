#!/usr/bin/env python3
"""Apply the small set of Yboard egress tasks to the managed sing-box instance."""
from concurrent.futures import ThreadPoolExecutor
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
from urllib.error import URLError
from urllib.request import HTTPRedirectHandler, Request, build_opener

CONFIG = Path("/etc/sing-box/wafvpn-egress.json")
FIREWALL = Path("/etc/sing-box/wafvpn-egress.nft")
STATE = Path("/var/lib/wafvpn-egress-agent")
SETTINGS = Path("/etc/wafvpn-egress-agent/config.json")
UNIT = "sing-box@wafvpn-egress.service"
PORT = 22999


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def run(*args, data=None, timeout=12):
    return subprocess.run(args, input=data, text=True, capture_output=True, check=True, timeout=timeout).stdout


def local_addresses():
    interfaces = json.loads(run("ip", "-j", "-4", "address", "show"))
    return sorted(
        v["local"] for iface in interfaces for v in iface.get("addr_info", [])
        if v.get("scope") == "global" and ipaddress.IPv4Address(v["local"]).is_global
    )


def read(path):
    return json.loads(path.read_text())


def replace(path, content):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stage:
        if path.exists():
            meta = path.stat()
            os.fchown(stage.fileno(), meta.st_uid, meta.st_gid)
            os.fchmod(stage.fileno(), meta.st_mode & 0o777)
        stage.write(content)
        stage.flush()
        os.fsync(stage.fileno())
    os.replace(stage.name, path)


def entries(config):
    return {item["listen"]: item for item in config.get("inbounds", [])}


def status():
    service = subprocess.run(["systemctl", "is-active", UNIT], capture_output=True, text=True, timeout=6)
    return {
        "service_active": service.returncode == 0,
        "addresses": local_addresses(),
        "listeners": sorted(entries(read(CONFIG))),
    }


def probe(config, selected=None):
    def check(pair):
        ip, inbound = pair
        user = inbound["users"][0]
        options = {
            "interface": ip, "socks5-hostname": f"{ip}:{PORT}",
            "proxy-user": user["username"] + ":" + user["password"],
            "noproxy": "", "url": "https://api.ipify.org",
        }
        data = "".join(key + " = " + json.dumps(value) + "\n" for key, value in options.items())
        try:
            observed = run("/usr/bin/curl", "--config", "-", "-fsS", "--max-time", "4", data=data, timeout=5).strip()
        except (subprocess.SubprocessError, OSError):
            observed = ""
        return ip, {"ok": observed == ip}

    targets = entries(config).items()
    if selected is not None:
        targets = ((ip, inbound) for ip, inbound in targets if ip in selected)
    with ThreadPoolExecutor(max_workers=16) as workers:
        return dict(workers.map(check, targets))


def build_change(config, action, endpoint, addresses):
    rules = config["route"]["rules"]
    gate = rules[0]
    current = entries(config)
    ip = str(ipaddress.IPv4Address(endpoint["host"]))
    if ip not in addresses or endpoint["port"] != PORT:
        raise ValueError("该地址未配置在出口机网卡上，或监听端口不受支持")
    if gate.get("invert") is not True or rules[-1] != {"action": "reject"}:
        raise ValueError("现有配置缺少自营出口的访问保护")

    if action == "enable":
        user = {"username": endpoint["username"], "password": endpoint["password"]}
        existing = current.get(ip)
        if existing:
            if existing["users"] != [user]:
                raise ValueError("目标地址的现有凭据不一致")
            return False
        tag = "owned-" + ip.replace(".", "-")
        outbound = "public-" + ip.replace(".", "-")
        config["inbounds"].append({
            "type": "socks", "tag": tag, "listen": ip, "listen_port": PORT, "users": [user],
        })
        config["outbounds"].append({"type": "direct", "tag": outbound, "inet4_bind_address": ip})
        rules.insert(-1, {"inbound": tag, "action": "route", "outbound": outbound})
        if ip + "/32" not in gate["source_ip_cidr"]:
            gate["source_ip_cidr"].append(ip + "/32")
    elif action == "disable" and ip in current:
        inbound = current[ip]
        route = next(rule for rule in rules if rule.get("inbound") == inbound["tag"])
        config["inbounds"].remove(inbound)
        config["outbounds"] = [item for item in config["outbounds"] if item.get("tag") != route["outbound"]]
        rules.remove(route)
    else:
        return False
    return True


def firewall(config, local):
    sources = [ipaddress.IPv4Network(value) for value in config["route"]["rules"][0]["source_ip_cidr"]]
    if not sources or any(value.prefixlen != 32 for value in sources):
        raise ValueError("配置必须限制到明确的来源 IP")
    # Keep protecting a port during reload even if the old listener still exists briefly.
    guarded = sorted({str(value.network_address) for value in sources} & set(local))
    if not guarded:
        raise ValueError("无法确定需要保护的出口 IP")
    return (
        "add table inet wafvpn_egress\n"
        "flush table inet wafvpn_egress\n"
        "add chain inet wafvpn_egress input { type filter hook input priority -10; policy accept; }\n"
        "add rule inet wafvpn_egress input ip daddr { " + ", ".join(guarded) + " } tcp dport "
        + str(PORT) + " ip saddr != { " + ", ".join(str(value.network_address) for value in sources) + " } counter drop\n"
    ).encode()


def restore():
    recovery = STATE / "recovery.json"
    if not recovery.exists():
        return
    old = read(recovery)
    replace(CONFIG, old["config"].encode())
    replace(FIREWALL, old["firewall"].encode())
    run("/usr/sbin/nft", "-f", str(FIREWALL))
    run("systemctl", "reload-or-restart", UNIT)
    recovery.unlink()


def probe_with_retry(config, selected=None):
    checks = probe(config, selected)
    for _ in range(2):
        pending = {ip for ip, check in checks.items() if not check["ok"]}
        if not pending:
            break
        time.sleep(1)
        checks.update(probe(config, pending))
    return checks


def apply(action, endpoints, selected=None, allow_partial=False):
    config = read(CONFIG)
    addresses = set(local_addresses())
    changed = [build_change(config, action, endpoint, addresses) for endpoint in endpoints]
    if not any(changed):
        return {"checks": probe_with_retry(config, selected), "changed": False}

    new_config = json.dumps(config, indent=2).encode()
    new_firewall = firewall(config, addresses)
    with tempfile.TemporaryDirectory() as dir_name:
        candidate = Path(dir_name) / "config.json"
        candidate.write_bytes(new_config)
        run("/usr/bin/sing-box", "-c", str(candidate), "check")
    run("/usr/sbin/nft", "-c", "-f", "-", data=new_firewall.decode())

    recovery = STATE / "recovery.json"
    replace(recovery, json.dumps({"config": CONFIG.read_text(), "firewall": FIREWALL.read_text()}).encode())
    try:
        replace(FIREWALL, new_firewall)
        run("/usr/sbin/nft", "-f", str(FIREWALL))
        replace(CONFIG, new_config)
        run("systemctl", "reload", UNIT)
        checks = probe_with_retry(config, selected)
        if not all(item["ok"] for item in checks.values()) and (
            not allow_partial or not any(item["ok"] for item in checks.values())
        ):
            raise ValueError("出口回测失败，已恢复上一版配置")
    except Exception:
        restore()
        raise
    recovery.unlink()
    return {"checks": checks, "changed": True}


def execute(task):
    action = task["action"]
    if action == "probe":
        return {"checks": probe(read(CONFIG))}
    if action == "reload":
        run("/usr/bin/sing-box", "-c", str(CONFIG), "check")
        run("systemctl", "reload", UNIT)
        return {"checks": probe(read(CONFIG))}
    if action in ("enable", "disable"):
        endpoint = task["endpoint"]
        selected = {endpoint["host"]} if action == "enable" else None
        return apply(action, [endpoint], selected)
    if action == "enable_range":
        endpoints = task["endpoints"]
        return apply("enable", endpoints, {endpoint["host"] for endpoint in endpoints}, allow_partial=True)
    raise ValueError("不支持该任务类型")


def sync(settings, heartbeat, result):
    payload = json.dumps({"status": heartbeat, "result": result}).encode()
    req = Request(settings["url"], data=payload, headers={
        "Authorization": "Bearer " + settings["token"], "Content-Type": "application/json",
        "Accept": "application/json",
    })
    with build_opener(NoRedirect).open(req, timeout=12) as response:
        return json.loads(response.read(262144))["data"]


def main():
    settings = read(SETTINGS)
    if not settings["url"].startswith("https://"):
        raise ValueError("HTTPS is required")
    result_path = STATE / "last-result.json"
    while True:
        try:
            restore()
            last = read(result_path) if result_path.exists() else None
            task = sync(settings, status(), last)
            if task and (not last or task["id"] != last["id"]):
                result = {"id": task["id"], "ok": False}
                try:
                    result.update(execute(task), ok=True)
                except (OSError, subprocess.SubprocessError, ValueError, KeyError):
                    result["error"] = "配置校验、服务操作或出口回测失败。"
                    print("Yboard egress task failed:", task["action"], flush=True)
                replace(result_path, json.dumps(result).encode())
                continue
        except (URLError, OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
            print("Yboard egress sync failed:", type(error).__name__, flush=True)
        time.sleep(15)


if __name__ == "__main__":
    main()
