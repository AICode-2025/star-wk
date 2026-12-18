#!/usr/bin/env bash
# Android / 鸿蒙 外部条件与签名前置检查（HBuilderX / DevEco / 证书变量）。
# 只做检查与打印人工命令，不执行云打包、不上传、不发布。

check_and_require_file_env() {
  local key="$1" label="$2" file
  require_config "$key" "" "$label" || return 1
  file="$(config_get "$key" "" 2>/dev/null || true)"
  if [ ! -r "$file" ]; then
    fail_check "$label: $key 指向的文件不存在或不可读"
    return 1
  fi
  if ! path_outside_repo "$file"; then
    fail_check "$label: $key 指向的文件位于仓库内（证书/配置禁止入库，应放仓库外或 Vault 临时挂载）"
    return 1
  fi
  return 0
}

check_android() {
  local label="android"
  local start_fail="$FAIL_COUNT"
  local manifest="$REPO_ROOT/ZWXC-Star/manifest.json"

  echo "[$label] 发布前检查"
  cend_base_checks "$label"
  check_hbuilderx "$label"

  if command -v node >/dev/null 2>&1 && [ -f "$manifest" ]; then
    local pkg min_sdk target_sdk abi perms splash
    pkg="$(manifest_get "$manifest" app.distribute.android.packagename || true)"
    if [ "$pkg" = "com.xingchen.weiku" ]; then
      pass "$label: Android 包名=com.xingchen.weiku"
    else
      fail_check "$label: Android 包名必须为 com.xingchen.weiku（与开放平台/支付商户绑定核对）"
    fi
    min_sdk="$(manifest_get "$manifest" app-android.distribute.minSdkVersion || true)"
    target_sdk="$(manifest_get "$manifest" app-android.distribute.targetSdkVersion || true)"
    if [ "$min_sdk" = "23" ] && [ "$target_sdk" = "36" ]; then
      pass "$label: Android SDK min=23 / target=36"
    else
      fail_check "$label: Android SDK 必须为 minSdkVersion=23 / targetSdkVersion=36"
    fi
    abi="$(manifest_get "$manifest" app-android.distribute.abiFilters || true)"
    if printf '%s' "$abi" | grep -q '"arm64-v8a"'; then
      pass "$label: Android ABI 含 arm64-v8a"
    else
      fail_check "$label: Android abiFilters 必须含 arm64-v8a"
    fi
    perms="$(manifest_get "$manifest" app-android.distribute.permissions || true)"
    if printf '%s' "$perms" | grep -q 'android.permission.INTERNET'; then
      pass "$label: Android 含 INTERNET 权限"
    else
      fail_check "$label: Android 权限缺少 android.permission.INTERNET"
    fi
    local icon_key missing_icons=""
    for icon_key in hdpi xhdpi xxhdpi xxxhdpi; do
      if [ -z "$(manifest_get "$manifest" "app-android.distribute.icons.$icon_key" || true)" ]; then
        missing_icons="$missing_icons $icon_key"
      fi
    done
    if [ -z "$missing_icons" ]; then
      pass "$label: Android 图标素材已配置（四套）"
    else
      fail_check "$label: Android 图标素材未补齐（缺少:$missing_icons，运营素材见上线配置清单）"
    fi
    splash="$(manifest_get "$manifest" app-android.distribute.splashScreens.default || true)"
    if [ -n "$splash" ] && [ "$splash" != "{}" ]; then
      pass "$label: Android 启动图素材已配置"
    else
      fail_check "$label: Android 启动图素材未补齐（运营素材，见上线配置清单）"
    fi
  fi

  # 签名变量：只检查存在性，绝不输出值
  require_config ANDROID_CERT_FILE "" "$label" && check_and_require_file_env ANDROID_CERT_FILE "$label"
  require_config ANDROID_CERT_ALIAS "" "$label"
  require_config ANDROID_CERT_PASSWORD "" "$label"
  require_config ANDROID_STORE_PASSWORD "" "$label"

  manual_note "$label: 需人工确认 DCloud 账号已登录（HBuilderX CLI: cli open）"
  manual_note "$label: 需人工确认包名与微信开放平台/支付商户一致、运营图标/启动图已补齐"
  plan_note "$label: 资源编译命令 (\"\$HBUILDERX_CLI\" publish app-android --type appResource --project \"$REPO_ROOT/ZWXC-Star\")"
  plan_note "$label: 云打包命令（密码仅从环境变量读取，不写入命令历史/日志）："
  plan_note "$label:   cli pack --project \"<repo>/ZWXC-Star\" --platform android --android.packagename com.xingchen.weiku --android.androidpacktype 0 --android.certalias \"\$ANDROID_CERT_ALIAS\" --android.certfile \"\$ANDROID_CERT_FILE\" --android.certpassword \"\$ANDROID_CERT_PASSWORD\" --android.storepassword \"\$ANDROID_STORE_PASSWORD\""
  plan_note "$label: 产物归档路径：APK/AAB 由 cli pack artifact 下载后归入 $OUT_DIR/android/ 并记录 SHA-256"
  plan_note "$label: 回滚：分发渠道保留上一版 APK/AAB 并可回退；若服务端不兼容先回退服务端（见 deploy/RELEASE_CHECKLIST.md）"

  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: Android 外部条件与签名检查通过"
  fi
}

resolve_deveco() {
  local cand
  if [ -n "${DEVECO_STUDIO_HOME:-}" ] && [ -d "$DEVECO_STUDIO_HOME" ]; then
    printf '%s' "$DEVECO_STUDIO_HOME"
    return 0
  fi
  if command -v deveco-studio >/dev/null 2>&1; then
    command -v deveco-studio
    return 0
  fi
  for cand in "/Applications/DevEco-Studio.app" "/opt/deveco-studio" "$HOME/DevEcoStudio"; do
    if [ -d "$cand" ]; then
      printf '%s' "$cand"
      return 0
    fi
  done
  return 1
}

check_harmony() {
  local label="harmony"
  local start_fail="$FAIL_COUNT"
  local manifest="$REPO_ROOT/ZWXC-Star/manifest.json"
  local harmony_dir="$REPO_ROOT/ZWXC-Star/harmony-configs"

  echo "[$label] 发布前检查"
  cend_base_checks "$label"
  check_hbuilderx "$label"

  if ! resolve_deveco >/dev/null 2>&1; then
    fail_check "$label: 未找到 DevEco Studio（设置 DEVECO_STUDIO_HOME 或安装 deveco-studio）"
  else
    pass "$label: DevEco Studio 外部条件可用（需 5.x + 鸿蒙 SDK，由打包机复核）"
  fi

  if command -v node >/dev/null 2>&1 && [ -f "$manifest" ]; then
    local bundle archs
    bundle="$(manifest_get "$manifest" app-harmony.distribute.bundleName || true)"
    if [ "$bundle" = "com.xingchen.weiku" ]; then
      pass "$label: 鸿蒙 bundleName=com.xingchen.weiku"
    else
      fail_check "$label: 鸿蒙 bundleName 必须为 com.xingchen.weiku（需与签名证书一致）"
    fi
    archs="$(manifest_get "$manifest" app-harmony.distribute.deviceArchs || true)"
    if printf '%s' "$archs" | grep -q '"arm64-v8a"'; then
      pass "$label: 鸿蒙 deviceArchs 含 arm64-v8a"
    else
      fail_check "$label: 鸿蒙 deviceArchs 必须含 arm64-v8a"
    fi
  fi

  # 本地生成/注入的鸿蒙配置：不得入库
  local build_profile="$harmony_dir/build-profile.json5"
  local module_json="$harmony_dir/entry/src/main/module.json5"
  if [ ! -f "$build_profile" ]; then
    fail_check "$label: 缺少本地 harmony-configs/build-profile.json5（由 DevEco/HBuilderX 生成或 Vault 注入，不入库）"
  elif git_tracked "ZWXC-Star/harmony-configs/build-profile.json5"; then
    fail_check "$label: harmony-configs/build-profile.json5 已被 git 跟踪（含签名配置，禁止入库）"
  else
    pass "$label: harmony-configs/build-profile.json5 本地存在且未入库"
  fi
  if [ ! -f "$module_json" ]; then
    fail_check "$label: 缺少本地 harmony-configs/entry/src/main/module.json5"
  elif ! grep -q 'ohos.permission.INTERNET' "$module_json"; then
    fail_check "$label: harmony-configs/entry/src/main/module.json5 缺少 ohos.permission.INTERNET"
  else
    pass "$label: 鸿蒙 module.json5 含 INTERNET 权限"
  fi
  if git -C "$REPO_ROOT" ls-files 'ZWXC-Star/harmony-configs/*' | grep -qE 'build-profile\.json5$|(/SigningConfig/)|\.(cer|p12|p7b|csr)$'; then
    fail_check "$label: harmony-configs 下签名/证书文件已被 git 跟踪"
  fi
  local appscope="$harmony_dir/AppScope/app.json5"
  if [ -f "$appscope" ] && ! grep -q 'com\.xingchen\.weiku' "$appscope"; then
    fail_check "$label: harmony-configs/AppScope/app.json5 bundleName 与 com.xingchen.weiku 不一致"
  fi

  # 签名变量
  require_config HARMONY_STORE_FILE "" "$label" && check_and_require_file_env HARMONY_STORE_FILE "$label"
  require_config HARMONY_STORE_PASSWORD "" "$label"
  require_config HARMONY_KEY_ALIAS "" "$label"
  require_config HARMONY_KEY_PASSWORD "" "$label"
  require_config HARMONY_CERTPATH "" "$label" && check_and_require_file_env HARMONY_CERTPATH "$label"
  require_config HARMONY_PROFILE "" "$label" && check_and_require_file_env HARMONY_PROFILE "$label"

  manual_note "$label: 需人工确认华为开发者账号登录、DevEco Studio 5.x + 鸿蒙 SDK、发布证书/描述文件与 bundleName 一致"
  plan_note "$label: 资源编译命令 (\"\$HBUILDERX_CLI\" publish app-harmony --type appResource --project \"$REPO_ROOT/ZWXC-Star\")"
  plan_note "$label: 本地打包命令 (\"\$HBUILDERX_CLI\" pack app-harmony --project \"$REPO_ROOT/ZWXC-Star\")（需 HBuilderX 5.39 + DevEco Studio 5.x）"
  plan_note "$label: 产物归档路径：.hap 由打包输出取得后归入 $OUT_DIR/harmony/ 并记录 SHA-256"
  plan_note "$label: 回滚：华为应用市场回退/下架新版本并保留上一版 HAP（见 deploy/RELEASE_CHECKLIST.md）"

  if [ "$FAIL_COUNT" -eq "$start_fail" ]; then
    pass "$label: 鸿蒙外部条件与签名检查通过"
  fi
}
