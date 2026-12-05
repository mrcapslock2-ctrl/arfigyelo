<?php
// Árfigyelő – szerveroldal: termékek és árak tárolása (SQLite), GVH Árfigyelő lekérdezés, jelszavas belépés.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$DATA = getenv('ARF_DATA') ?: '/var/arfigyelo';
if (!is_dir($DATA)) @mkdir($DATA, 0770, true);

function out($o, int $code = 200): never { http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; }

try {
  $db = new PDO('sqlite:' . $DATA . '/arfigyelo.sqlite');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('PRAGMA journal_mode=WAL');
  $db->exec('CREATE TABLE IF NOT EXISTS products (code TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT "", img TEXT NOT NULL DEFAULT "")');
  $db->exec('CREATE TABLE IF NOT EXISTS prices (t INTEGER PRIMARY KEY, code TEXT NOT NULL, d TEXT NOT NULL, s TEXT NOT NULL DEFAULT "", p REAL NOT NULL)');
  $db->exec('CREATE INDEX IF NOT EXISTS prices_code ON prices(code)');
  $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
  $db->exec('CREATE TABLE IF NOT EXISTS tokens (tok TEXT PRIMARY KEY, created INTEGER NOT NULL)');
} catch (Throwable $e) { out(['error' => 'db'], 500); }

function setting(PDO $db, string $k): ?string { $s = $db->prepare('SELECT v FROM settings WHERE k=?'); $s->execute([$k]); $v = $s->fetchColumn(); return $v === false ? null : (string)$v; }
function newToken(PDO $db): string { $t = bin2hex(random_bytes(24)); $db->prepare('INSERT INTO tokens VALUES (?,?)')->execute([hash('sha256', $t), time()]); return $t; }
function validCode($c): bool { return is_string($c) && $c !== '' && strlen($c) <= 64 && preg_match('/^[\w\-.~:@+]+$/', $c); }
function cleanImg($s): string {
  if (!is_string($s)) return '';
  if (preg_match('#^https://cdnarfigyeloprodweu\.azureedge\.net/images/[\w.-]+$#', $s)) return $s;
  if (strlen($s) < 60000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $s)) return $s;
  return '';
}

$a = $_GET['a'] ?? '';
$body = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $body = json_decode(file_get_contents('php://input') ?: '', true) ?: []; $a = $body['a'] ?? $a; }

// --- belépés ---
$hash = setting($db, 'pass');
if ($a === 'status') out(['setup' => $hash === null]);
if ($a === 'setup') {
  if ($hash !== null) out(['error' => 'mar_beallitva'], 400);
  $pw = (string)($body['password'] ?? '');
  if (mb_strlen($pw) < 6) out(['error' => 'rovid'], 400);
  $db->prepare('INSERT INTO settings VALUES ("pass", ?)')->execute([password_hash($pw, PASSWORD_DEFAULT)]);
  out(['token' => newToken($db)]);
}
if ($a === 'login') {
  usleep(400000);
  if ($hash === null || !password_verify((string)($body['password'] ?? ''), $hash)) out(['error' => 'jelszo'], 401);
  out(['token' => newToken($db)]);
}
$tok = $_SERVER['HTTP_X_TOKEN'] ?? '';
$s = $db->prepare('SELECT 1 FROM tokens WHERE tok=?'); $s->execute([hash('sha256', (string)$tok)]);
if (!$tok || !$s->fetchColumn()) out(['error' => 'belepes'], 401);

// --- adatok ---
if ($a === 'all') {
  $items = [];
  foreach ($db->query('SELECT code,name,img FROM products') as $r) $items[$r['code']] = ['code' => $r['code'], 'name' => $r['name'], 'img' => $r['img'], 'entries' => []];
  foreach ($db->query('SELECT t,code,d,s,p FROM prices ORDER BY d,t') as $r) {
    $c = $r['code'];
    if (!isset($items[$c])) $items[$c] = ['code' => $c, 'name' => '', 'img' => '', 'entries' => []];
    $items[$c]['entries'][] = ['t' => (int)$r['t'], 'd' => $r['d'], 's' => $r['s'], 'p' => (float)$r['p']];
  }
  out(['items' => array_values($items)]);
}

if ($a === 'gvh') {
  $code = (string)($_GET['code'] ?? '');
  if (!preg_match('/^\d{8,14}$/', $code)) out(['found' => false]);
  $cdir = $DATA . '/gvh'; if (!is_dir($cdir)) @mkdir($cdir, 0770, true);
  $cf = "$cdir/$code.json";
  if (is_file($cf) && filemtime($cf) > time() - 3600) { echo file_get_contents($cf); exit; }
  $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: Arfigyelo-szemelyes/1.0\r\n"]]);
  $raw = @file_get_contents('https://arfigyelo.gvh.hu/api/product/' . $code, false, $ctx);
  $st = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $st = (int)$m[1];
  $o = ['found' => false];
  if ($st === 200 && $raw && ($p = json_decode($raw, true))) {
    $map = function ($a) { $m = []; foreach ($a ?: [] as $x) if (isset($x['type'], $x['amount'])) $m[$x['type']] = (float)$x['amount']; return (object)$m; };
    $o = ['found' => true, 'name' => (string)($p['name'] ?? ''), 'imageUrl' => cleanImg($p['imageUrl'] ?? ''), 'packaging' => (string)($p['packaging'] ?? ''),
      'unit' => (string)($p['unit'] ?? ''), 'path' => (string)($p['categoryPath'] ?? ''),
      'chains' => array_map(fn($c) => ['name' => (string)($c['name'] ?? ''), 'prices' => $map($c['prices'] ?? []), 'max' => $map($c['pricesMax'] ?? []), 'same' => !empty($c['priceSameEverywhere'])], $p['chainStores'] ?? [])];
  }
  $json = json_encode($o, JSON_UNESCAPED_UNICODE);
  if ($st === 200 || $st === 404) @file_put_contents($cf, $json);
  echo $json; exit;
}

// --- módosítások ---
$code = (string)($body['code'] ?? ($body['item']['code'] ?? ''));
if (!validCode($code)) out(['error' => 'kod'], 400);
$up = function (string $code, $name, $img) use ($db) {
  $db->prepare('INSERT OR IGNORE INTO products (code) VALUES (?)')->execute([$code]);
  if (is_string($name) && trim($name) !== '') $db->prepare('UPDATE products SET name=? WHERE code=?')->execute([mb_substr(trim($name), 0, 200), $code]);
  $i = cleanImg($img); if ($i !== '') $db->prepare('UPDATE products SET img=? WHERE code=?')->execute([$i, $code]);
};
$addPrice = function (string $code, $x) use ($db) {
  $p = (float)($x['p'] ?? -1); $t = (int)($x['t'] ?? 0); $d = (string)($x['d'] ?? '');
  if ($p < 0 || $t <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return;
  $db->prepare('INSERT OR IGNORE INTO prices (t,code,d,s,p) VALUES (?,?,?,?,?)')->execute([$t, $code, $d, mb_substr((string)($x['s'] ?? ''), 0, 60), $p]);
};
$db->beginTransaction();
switch ($a) {
  case 'price': $up($code, $body['name'] ?? '', $body['img'] ?? ''); $addPrice($code, $body); break;
  case 'product': $up($code, $body['name'] ?? '', $body['img'] ?? ''); break;
  case 'delPrice': $db->prepare('DELETE FROM prices WHERE t=? AND code=?')->execute([(int)($body['t'] ?? 0), $code]); break;
  case 'delProduct': $db->prepare('DELETE FROM prices WHERE code=?')->execute([$code]); $db->prepare('DELETE FROM products WHERE code=?')->execute([$code]); break;
  case 'restore': $it = $body['item'] ?? []; $up($code, $it['name'] ?? '', $it['img'] ?? ''); foreach ($it['entries'] ?? [] as $x) $addPrice($code, $x); break;
  default: $db->rollBack(); out(['error' => 'muvelet'], 400);
}
$db->commit();
out(['ok' => true]);
