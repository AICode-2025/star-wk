#!/usr/bin/env bash
# 发布脚本自检：bash 语法、脚本可执行权限、Node 语法、密钥扫描。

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

# 1) bash -n 语法检查
sh_ok=0
while IFS= read -r f; do
  if bash -n "$f"; then
    sh_ok=$((sh_ok + 1))
  else
    fail "bash -n 失败: ${f#$REPO_ROOT/}"
  fi
done < <(find "$REPO_ROOT/scripts" -type f -name '*.sh' | sort)

if [ "$sh_ok" -gt 0 ]; then
  ok "bash -n 通过（$sh_ok 个脚本）"
fi

# 2) 可执行权限检查
perm_ok=0
while IFS= read -r f; do
  if [ -x "$f" ]; then
    perm_ok=$((perm_ok + 1))
  else
    fail "脚本缺少可执行权限: ${f#$REPO_ROOT/}"
  fi
done < <(find "$REPO_ROOT/scripts" "$REPO_ROOT/deploy" -type f -name '*.sh' 2>/dev/null | sort)
if [ "$perm_ok" -gt 0 ]; then
  ok "脚本可执行权限通过（$perm_ok 个脚本）"
fi

# 3) Node 辅助脚本语法
if command -v node >/dev/null 2>&1; then
  if node --check "$SCRIPT_DIR/lib/read-manifest.mjs"; then
    ok "read-manifest.mjs 语法通过"
  else
    fail "read-manifest.mjs 语法失败"
  fi
else
  fail "缺少 node，无法校验 read-manifest.mjs"
fi

# 4) 发布清单存在
if [ -f "$REPO_ROOT/deploy/RELEASE_CHECKLIST.md" ]; then
  ok "deploy/RELEASE_CHECKLIST.md 存在"
else
  fail "缺少 deploy/RELEASE_CHECKLIST.md"
fi

# 5) 无密钥泄露
if bash "$SCRIPT_DIR/check-secrets.sh"; then
  ok "check-secrets.sh 通过"
else
  fail "check-secrets.sh 未通过"
fi

if [ "$FAIL" -gt 0 ]; then
  echo "脚本自检未通过: $FAIL 项"
  exit 1
fi
echo "脚本自检全部通过"
exit 0
