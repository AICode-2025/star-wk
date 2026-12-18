#!/usr/bin/env bash
# 静态密钥泄露检查：仅本地 git 只读扫描。
# 发现疑似密钥/证书入库或脚本/清单中的硬编码凭据即返回非 0。

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"

FAIL=0
fail() {
  FAIL=$((FAIL + 1))
  printf '[FAIL] %s\n' "$*"
}
ok() {
  printf '[OK] %s\n' "$*"
}

cd "$REPO_ROOT" || exit 1

# 1) 已跟踪的敏感文件（.env.example 除外）
tracked_sensitive="$(git ls-files | grep -iE '(^|/)\.env($|\.)|\.(pem|key|p12|pfx|jks|keystore|p7b|cer|crt|csr)$' | grep -vE '(^|/)\.env\.example$' || true)"
if [ -n "$tracked_sensitive" ]; then
  fail "发现被 git 跟踪的敏感文件:"
  printf '%s\n' "$tracked_sensitive"
else
  ok "无被跟踪的 .env / 证书 / 私钥文件"
fi

# 2) 仓库内私钥块（仅匹配行尾为 ----- 的真实 PEM 头，排除本检查脚本自身）
if git grep -nIE -- '-----BEGIN (RSA |EC |OPENSSH |DSA |PKCS8 )?PRIVATE KEY-----[[:space:]]*$' -- . ':(exclude)scripts/check-secrets.sh' 2>/dev/null; then
  fail "仓库内发现私钥块标记"
else
  ok "仓库内无私钥块标记"
fi

# 3) scripts/ deploy/ 内疑似硬编码凭据赋值（变量名 + 非占位值）
#    扫描前排除本脚本与占位符文本；只报告 文件:行号，不回显匹配值。
if git grep -nIE '(password|passwd|secret|token|api[_-]?key|app[_-]?secret|private[_-]?key|cert[_-]?password|store[_-]?password)\s*[:=]\s*["'\''][^"'\'' ]{10,}["'\'']' -- scripts deploy ':(exclude)scripts/check-secrets.sh' 2>/dev/null | grep -viE 'placeholder|replace-with|change-me|CHANGE_ME|example|\<your|YOUR_|需要配置|变量' ; then
  fail "scripts/ 或 deploy/ 内疑似硬编码凭据赋值"
else
  ok "scripts/ 与 deploy/ 无硬编码凭据赋值"
fi

# 4) 常见云厂商/平台密钥格式（只输出文件:行号）
if git grep -nIE '(AKIA[0-9A-Z]{16}|LTAI[0-9A-Za-z]{12,}|sk-[A-Za-z0-9]{20,}|ghp_[A-Za-z0-9]{30,})' -- . ':(exclude)scripts/check-secrets.sh' 2>/dev/null; then
  fail "仓库内发现疑似云厂商/平台密钥格式"
else
  ok "仓库内无常见云厂商/平台密钥格式"
fi

# 5) 签名配置不得入库（manifest / harmony-configs）
if git ls-files ZWXC-Star | grep -iE '(^|/)harmony-configs/(build-profile\.json5|SigningConfig/)|\.(keystore|jks|p12|pfx|p7b)$'; then
  fail "ZWXC-Star 内发现被跟踪的签名/证书文件"
else
  ok "ZWXC-Star 无被跟踪的签名/证书文件"
fi

if [ "$FAIL" -gt 0 ]; then
  echo "密钥扫描未通过: $FAIL 项"
  exit 1
fi
echo "密钥扫描通过"
exit 0
