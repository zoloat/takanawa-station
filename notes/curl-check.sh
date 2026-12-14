#!/usr/bin/env bash
# takanawa-station の MCP 入口を、claude.ai を触る前に、手元の curl で確かめる。
# 残置ハーケン: notes/mcp-on-lolipop.md の「6.5」と対応。ある1つの環境での実測にもとづく期待値なので、
# 環境が違えば、期待値のほうが違うこともある(特に Authorization の行は「情報」で、合否にしていない)。
#
# 使い方:
#   bash notes/curl-check.sh https://<自分のホスト>/<パス>/station/mcp
#   MCP_URL=... bash notes/curl-check.sh
#
# トークン(任意): 環境変数 TK、または、実行すると聞かれる(入力は表示されない。空のままなら、認証つきの確認を飛ばす)。
#   トークンは、画面にも、履歴にも、プロセス一覧にも出さない(curl の設定を標準入力から渡す)。
#
# 注意: 認証の失敗は、10回で15分ブロックになる(接続元IPごと)。このスクリプトが、わざと失敗させるのは、1回だけ。
set -u

URL="${1:-${MCP_URL:-}}"
if [ -z "$URL" ]; then
  echo "使い方: bash $0 https://<自分のホスト>/<パス>/station/mcp" >&2
  exit 2
fi
URL="${URL%/}"          # スラッシュなし
URLS="$URL/"            # スラッシュあり
TK="${TK:-}"
if [ -z "$TK" ] && [ -t 0 ]; then
  read -rs -p "トークン(空のままなら、認証つきの確認を飛ばす): " TK; echo
fi

PASS=0; FAIL=0
TMP="$(mktemp)"; HDR="$(mktemp)"
trap 'rm -f "$TMP" "$HDR"' EXIT

# 結果を出す。 judge <ラベル> <期待するステータス(空白区切り可)> <実際>
judge() {
  local label="$1" expect="$2" got="$3" mark="NG"
  for e in $expect; do [ "$got" = "$e" ] && mark="OK"; done
  [ "$mark" = "OK" ] && PASS=$((PASS+1)) || FAIL=$((FAIL+1))
  printf '%-4s %-46s 期待 %-8s 実際 %s  %s\n' "$mark" "$label" "$expect" "$got" "$(head -c 70 "$TMP" | tr '\n' ' ')"
}

# POST。 post <ラベル> <期待> <URL> <本文> [ヘッダー名 値]
post() {
  local label="$1" expect="$2" url="$3" body="$4" hn="${5:-}" hv="${6:-}" code
  if [ -n "$hn" ]; then
    code=$(printf 'header = "%s: %s"\n' "$hn" "$hv" | curl -s -m 25 -K - -o "$TMP" -D "$HDR" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d "$body" "$url")
  else
    code=$(curl -s -m 25 -o "$TMP" -D "$HDR" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d "$body" "$url")
  fi
  judge "$label" "$expect" "$code"
}

echo "== 対象: $URL"
echo "== A. 認証なしで通るはずのもの(claude.ai が最初に送る順番)"
post "server/discover(未対応→-32601)"      "200" "$URLS" '{"jsonrpc":"2.0","id":1,"method":"server/discover"}'
post "initialize"                             "200" "$URLS" '{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'
post "notifications/initialized"              "202" "$URLS" '{"jsonrpc":"2.0","method":"notifications/initialized"}'
post "tools/list"                             "200" "$URLS" '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
post "ping"                                   "200" "$URLS" '{"jsonrpc":"2.0","id":4,"method":"ping"}'
post "resources/list(未対応→-32601)"        "200" "$URLS" '{"jsonrpc":"2.0","id":5,"method":"resources/list"}'
post "クライアントからの応答"                "202" "$URLS" '{"jsonrpc":"2.0","id":6,"result":{}}'

echo "== B. スラッシュとメソッド"
post "POST スラッシュなし(301ならNG)"        "200" "$URL"  '{"jsonrpc":"2.0","id":7,"method":"ping"}'
post "POST スラッシュあり"                    "200" "$URLS" '{"jsonrpc":"2.0","id":8,"method":"ping"}'
code=$(curl -s -m 25 -o "$TMP" -w '%{http_code}' "$URLS");  judge "GET スラッシュあり" "405" "$code"
code=$(curl -s -m 25 -o "$TMP" -w '%{http_code}' "$URL");   judge "GET スラッシュなし(301ならNG)" "405" "$code"
code=$(curl -s -m 25 -o "$TMP" -w '%{http_code}' -X OPTIONS "$URL"); judge "OPTIONS スラッシュなし" "204" "$code"
post "不正なJSON"                             "400" "$URLS" '{bad'

echo "== C. CORS(ブラウザ発の確認に備えた分)"
curl -s -m 25 -o "$TMP" -D "$HDR" -X OPTIONS -H 'Origin: https://claude.ai' -H 'Access-Control-Request-Method: POST' "$URLS"
if grep -qi '^access-control-allow-origin: https://claude.ai' "$HDR"; then PASS=$((PASS+1)); echo "OK   OPTIONS Origin=claude.ai → 許可あり"; else FAIL=$((FAIL+1)); echo "NG   OPTIONS Origin=claude.ai → 許可なし"; fi
curl -s -m 25 -o "$TMP" -D "$HDR" -X OPTIONS -H 'Origin: https://example.invalid' "$URLS"
if grep -qi '^access-control-allow-origin' "$HDR"; then FAIL=$((FAIL+1)); echo "NG   OPTIONS Origin=他のサイト → 許可してしまっている"; else PASS=$((PASS+1)); echo "OK   OPTIONS Origin=他のサイト → 許可なし"; fi

echo "== D. 認証(tools/call だけが、トークン必須)"
CALL='{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"yt_quota","arguments":{}}}'
post "tools/call トークンなし(失敗を1回だけ記録)" "401" "$URLS" "$CALL"
if [ -n "$TK" ]; then
  post "tools/call x-api-token"            "200" "$URLS" "$CALL" "x-api-token" "$TK"
  # 以下は「情報」。サーバーが Authorization を捨てる環境では 401 になる(ロリポップで確認)。合否には数えない。
  for h in "x-api-key" "x-auth-token"; do
    code=$(printf 'header = "%s: %s"\n' "$h" "$TK" | curl -s -m 25 -K - -o "$TMP" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d "$CALL" "$URLS")
    printf '情報 tools/call %-30s 実際 %s\n' "$h" "$code"
  done
  code=$(printf 'header = "Authorization: Bearer %s"\n' "$TK" | curl -s -m 25 -K - -o "$TMP" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d "$CALL" "$URLS")
  printf '情報 tools/call %-30s 実際 %s  (401 なら、サーバーが Authorization を捨てている)\n' "Authorization: Bearer" "$code"
else
  echo "(トークン未入力: 認証つきの確認は飛ばした)"
fi

echo
echo "== 結果: OK $PASS / NG $FAIL"
[ "$FAIL" -eq 0 ]
