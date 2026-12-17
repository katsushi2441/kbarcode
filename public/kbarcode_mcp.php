<?php
/**
 * Kurage バーコード照合 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-09）。
 *
 * サーバーに置いた kbarcode.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：全体の数・番号ごとの登録と照合の履歴・月の照合の記録・製品のいまの置き場所と移動の履歴・置き場所ごとの製品・何度も照合された番号。
 * 番号の登録・削除、照合や移動の記録の追加・修正はできない。
 *
 * サーバー側の準備: kbarcode_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KB_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kbarcode \
 *     -e KBARCODE_URL=https://example.co.jp/barcode/kbarcode.php \
 *     -e KBARCODE_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kbarcode_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KBARCODE_URL') ?: '';
$TOKEN = getenv('KBARCODE_TOKEN') ?: '';
$AGENT = getenv('KBARCODE_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KBARCODE_URL と KBARCODE_TOKEN を環境変数で渡してください。\n例: claude mcp add kbarcode -e KBARCODE_URL=https://example.co.jp/barcode/kbarcode.php -e KBARCODE_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KBARCODE_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kb_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KBARCODE-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KBARCODE_URL が kbarcode.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$TOOLS = [
    ['name' => 'kb_summary', 'description' => '全体の数（登録した製品の番号の件数・今月の照合の結果ごとの件数・今月2回以上 YES になった番号の数・置き場所の数・今月の移動の件数）。最初にこれを読む。', 'inputSchema' => $S([])],
    ['name' => 'kb_lookup', 'description' => '1つの番号について、登録の有無・名前・メモと、照合の履歴（新しい順に50件）。', 'inputSchema' => $S(['code' => $str('番号（バーコードの中身）')], ['code'])],
    ['name' => 'kb_checks', 'description' => '月の照合の記録（日時・番号・形式・結果・照合した人・名前）を新しい順に最大1000件。', 'inputSchema' => $S(['month' => $str('YYYY-MM（省くと今月）'), 'result' => $str('yes・no・unread のどれかで絞る（省くと全部）')])],
    ['name' => 'kb_where', 'description' => '1つの番号（製品）の、いまの置き場所と移動の履歴（新しい順に50件・移す前→移した先・日時・移した人）。', 'inputSchema' => $S(['code' => $str('製品の番号（バーコードの中身）')], ['code'])],
    ['name' => 'kb_places', 'description' => '置き場所（棚・工程など）の一覧と、それぞれにいまある製品の数。place に置き場所の番号か名前を入れると、そこにいまある製品の一覧も返す。', 'inputSchema' => $S(['place' => $str('中身を見たい置き場所の番号か名前（省くと数だけ）')])],
    ['name' => 'kb_repeated', 'description' => '2回以上 YES になった番号（回数・初回・最後）。同じラベルの写しが出回っていないかを調べるときに使う。', 'inputSchema' => $S([])],
];
$MAP = ['kb_summary' => 'summary', 'kb_lookup' => 'lookup', 'kb_checks' => 'checks', 'kb_where' => 'where', 'kb_places' => 'places', 'kb_repeated' => 'repeated'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kbarcode', 'version' => '1.0.0'],
                'instructions' => 'Kurage バーコード照合（スマホでバーコードを撮って、登録した番号と照合するシステム）の記録を読むだけの窓口です。登録のない番号（NO）や何度も照合された番号を探して人に知らせる、製品がいまどこにあるか・置き場所ごとに何があるかを答える、月の照合と移動の報告をまとめる、といった使い方をします。番号の登録や記録の追加・修正はできません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || (false)) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kb_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
