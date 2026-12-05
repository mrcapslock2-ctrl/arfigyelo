<?php
// Árfigyelő – szerveroldal: közös termék- és árlista (SQLite), felhasználók (admin/felhasználó), GVH Árfigyelő lekérdezés.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$DATA = getenv('ARF_DATA') ?: '/var/arfigyelo';
if (!is_dir($DATA)) @mkdir($DATA, 0770, true);

function out($o, int $code = 200): never { http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; }

try {
  $db = new PDO('sqlite:' . $DATA . '/arfigyelo.sqlite');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $db->exec('PRAGMA journal_mode=WAL');
  $db->exec('CREATE TABLE IF NOT EXISTS products (code TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT "", img TEXT NOT NULL DEFAULT "")');
  $db->exec('CREATE TABLE IF NOT EXISTS prices (t INTEGER PRIMARY KEY, code TEXT NOT NULL, d TEXT NOT NULL, s TEXT NOT NULL DEFAULT "", p REAL NOT NULL)');
  $db->exec('CREATE INDEX IF NOT EXISTS prices_code ON prices(code)');
  $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
  $db->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE COLLATE NOCASE, pass TEXT NOT NULL, role TEXT NOT NULL DEFAULT "user", active INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, last_login INTEGER)');
  $db->exec('CREATE TABLE IF NOT EXISTS tokens (tok TEXT PRIMARY KEY, created INTEGER NOT NULL)');
  // régebbi változat frissítése
  $cols = array_column($db->query('PRAGMA table_info(tokens)')->fetchAll(), 'name');
  if (!in_array('uid', $cols, true)) $db->exec('ALTER TABLE tokens ADD COLUMN uid INTEGER');
  $db->exec('CREATE TABLE IF NOT EXISTS gvh_snap (code TEXT NOT NULL, d TEXT NOT NULL, chain TEXT NOT NULL, best REAL NOT NULL, normal REAL, PRIMARY KEY (code,d,chain))');
  $db->exec('CREATE TABLE IF NOT EXISTS gvh_checked (code TEXT PRIMARY KEY, d TEXT NOT NULL, found INTEGER NOT NULL)');
  $cols = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
  if (!in_array('basket', $cols, true)) $db->exec('ALTER TABLE products ADD COLUMN basket INTEGER NOT NULL DEFAULT 0');
  $cols = array_column($db->query('PRAGMA table_info(prices)')->fetchAll(), 'name');
  if (!in_array('uid', $cols, true)) $db->exec('ALTER TABLE prices ADD COLUMN uid INTEGER');
  $old = $db->query('SELECT v FROM settings WHERE k="pass"')->fetchColumn();
  if ($old !== false && !(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn()) {
    $db->prepare('INSERT INTO users (name,pass,role,created) VALUES ("admin",?,"admin",?)')->execute([$old, time()]);
    $db->exec('UPDATE tokens SET uid=(SELECT id FROM users WHERE name="admin") WHERE uid IS NULL');
    $db->exec('UPDATE prices SET uid=(SELECT id FROM users WHERE name="admin") WHERE uid IS NULL');
    $db->exec('DELETE FROM settings WHERE k="pass"');
  }
} catch (Throwable $e) { out(['error' => 'db'], 500); }

function newToken(PDO $db, int $uid): string { $t = bin2hex(random_bytes(24)); $db->prepare('INSERT INTO tokens (tok,created,uid) VALUES (?,?,?)')->execute([hash('sha256', $t), time(), $uid]); return $t; }
function validCode($c): bool { return is_string($c) && $c !== '' && strlen($c) <= 64 && preg_match('/^[\w\-.~:@+]+$/', $c); }
function validName($n): bool { return is_string($n) && preg_match('/^[\p{L}\p{N}._ -]{2,40}$/u', $n) && trim($n) === $n; }
function validPass($p): bool { return is_string($p) && mb_strlen($p) >= 6 && mb_strlen($p) <= 200; }
function cleanImg($s): string {
  if (!is_string($s)) return '';
  if (preg_match('#^https://cdnarfigyeloprodweu\.azureedge\.net/images/[\w.-]+$#', $s)) return $s;
  if (strlen($s) < 60000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $s)) return $s;
  return '';
}
function meOut(array $u): array { return ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role']]; }

$a = $_GET['a'] ?? '';
$body = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $body = json_decode(file_get_contents('php://input') ?: '', true) ?: []; $a = $body['a'] ?? $a; }

// --- belépés ---
$noUsers = !(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($a === 'status') out(['setup' => $noUsers]);
if ($a === 'setup') {
  if (!$noUsers) out(['error' => 'mar_beallitva'], 400);
  $n = trim((string)($body['user'] ?? '')); $pw = (string)($body['password'] ?? '');
  if (!validName($n)) out(['error' => 'nev'], 400);
  if (!validPass($pw)) out(['error' => 'rovid'], 400);
  $db->prepare('INSERT INTO users (name,pass,role,created,last_login) VALUES (?,?,"admin",?,?)')->execute([$n, password_hash($pw, PASSWORD_DEFAULT), time(), time()]);
  $id = (int)$db->lastInsertId();
  out(['token' => newToken($db, $id), 'me' => ['id' => $id, 'name' => $n, 'role' => 'admin']]);
}
if ($a === 'login') {
  usleep(400000);
  $s = $db->prepare('SELECT * FROM users WHERE name=? AND active=1'); $s->execute([trim((string)($body['user'] ?? ''))]); $u = $s->fetch();
  if (!$u || !password_verify((string)($body['password'] ?? ''), $u['pass'])) out(['error' => 'jelszo'], 401);
  $db->prepare('UPDATE users SET last_login=? WHERE id=?')->execute([time(), $u['id']]);
  out(['token' => newToken($db, (int)$u['id']), 'me' => meOut($u)]);
}
$tok = (string)($_SERVER['HTTP_X_TOKEN'] ?? '');
$s = $db->prepare('SELECT u.* FROM tokens t JOIN users u ON u.id=t.uid WHERE t.tok=? AND u.active=1'); $s->execute([hash('sha256', $tok)]);
$me = $tok ? $s->fetch() : false;
if (!$me) out(['error' => 'belepes'], 401);
$isAdmin = $me['role'] === 'admin';
$uid = (int)$me['id'];

if ($a === 'me') out(['me' => meOut($me)]);
if ($a === 'logout') { $db->prepare('DELETE FROM tokens WHERE tok=?')->execute([hash('sha256', $tok)]); out(['ok' => true]); }
if ($a === 'passwd') {
  if (!password_verify((string)($body['old'] ?? ''), $me['pass'])) out(['error' => 'jelszo'], 400);
  if (!validPass($body['new'] ?? null)) out(['error' => 'rovid'], 400);
  $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash((string)$body['new'], PASSWORD_DEFAULT), $uid]);
  $db->prepare('DELETE FROM tokens WHERE uid=? AND tok<>?')->execute([$uid, hash('sha256', $tok)]);
  out(['ok' => true]);
}

// --- felhasználók kezelése (csak admin) ---
if (in_array($a, ['users', 'userAdd', 'userUpdate', 'userDelete'], true)) {
  if (!$isAdmin) out(['error' => 'jogosultsag'], 403);
  $admins = fn() => (int)$db->query('SELECT COUNT(*) FROM users WHERE role="admin" AND active=1')->fetchColumn();
  if ($a === 'users') {
    $rows = $db->query('SELECT u.id,u.name,u.role,u.active,u.created,u.last_login,(SELECT COUNT(*) FROM prices p WHERE p.uid=u.id) AS n FROM users u ORDER BY u.name COLLATE NOCASE')->fetchAll();
    foreach ($rows as &$r) foreach (['id', 'active', 'created', 'last_login', 'n'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    out(['users' => $rows, 'me' => $uid]);
  }
  if ($a === 'userAdd') {
    $n = trim((string)($body['name'] ?? '')); $pw = (string)($body['password'] ?? ''); $role = ($body['role'] ?? '') === 'admin' ? 'admin' : 'user';
    if (!validName($n)) out(['error' => 'nev'], 400);
    if (!validPass($pw)) out(['error' => 'rovid'], 400);
    $s = $db->prepare('SELECT 1 FROM users WHERE name=?'); $s->execute([$n]); if ($s->fetchColumn()) out(['error' => 'foglalt'], 400);
    $db->prepare('INSERT INTO users (name,pass,role,created) VALUES (?,?,?,?)')->execute([$n, password_hash($pw, PASSWORD_DEFAULT), $role, time()]);
    out(['ok' => true]);
  }
  $id = (int)($body['id'] ?? 0);
  $s = $db->prepare('SELECT * FROM users WHERE id=?'); $s->execute([$id]); $u = $s->fetch();
  if (!$u) out(['error' => 'nincs'], 404);
  if ($a === 'userUpdate') {
    if (isset($body['role'])) {
      $role = $body['role'] === 'admin' ? 'admin' : 'user';
      if ($u['role'] === 'admin' && $role === 'user' && $u['active'] && $admins() <= 1) out(['error' => 'utolso_admin'], 400);
      $db->prepare('UPDATE users SET role=? WHERE id=?')->execute([$role, $id]);
    }
    if (isset($body['active'])) {
      $act = $body['active'] ? 1 : 0;
      if (!$act && $id === $uid) out(['error' => 'sajat'], 400);
      if (!$act && $u['role'] === 'admin' && $admins() <= 1) out(['error' => 'utolso_admin'], 400);
      $db->prepare('UPDATE users SET active=? WHERE id=?')->execute([$act, $id]);
      if (!$act) $db->prepare('DELETE FROM tokens WHERE uid=?')->execute([$id]);
    }
    if (isset($body['password'])) {
      if (!validPass($body['password'])) out(['error' => 'rovid'], 400);
      $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash((string)$body['password'], PASSWORD_DEFAULT), $id]);
      if ($id !== $uid) $db->prepare('DELETE FROM tokens WHERE uid=?')->execute([$id]);
    }
    if (isset($body['name'])) {
      $n = trim((string)$body['name']);
      if (!validName($n)) out(['error' => 'nev'], 400);
      $s = $db->prepare('SELECT 1 FROM users WHERE name=? AND id<>?'); $s->execute([$n, $id]); if ($s->fetchColumn()) out(['error' => 'foglalt'], 400);
      $db->prepare('UPDATE users SET name=? WHERE id=?')->execute([$n, $id]);
    }
    out(['ok' => true]);
  }
  if ($a === 'userDelete') {
    if ($id === $uid) out(['error' => 'sajat'], 400);
    if ($u['role'] === 'admin' && $admins() <= 1) out(['error' => 'utolso_admin'], 400);
    $db->prepare('DELETE FROM tokens WHERE uid=?')->execute([$id]);
    $db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);   // a rögzített árak megmaradnak
    out(['ok' => true]);
  }
}

// --- adatok ---
if ($a === 'all') {
  $names = []; foreach ($db->query('SELECT id,name FROM users') as $r) $names[(int)$r['id']] = $r['name'];
  $items = [];
  foreach ($db->query('SELECT code,name,img,basket FROM products') as $r) $items[$r['code']] = ['code' => $r['code'], 'name' => $r['name'], 'img' => $r['img'], 'basket' => (int)$r['basket'], 'entries' => []];
  foreach ($db->query('SELECT t,code,d,s,p,uid FROM prices ORDER BY d,t') as $r) {
    $c = $r['code'];
    if (!isset($items[$c])) $items[$c] = ['code' => $c, 'name' => '', 'img' => '', 'entries' => []];
    $items[$c]['entries'][] = ['t' => (int)$r['t'], 'd' => $r['d'], 's' => $r['s'], 'p' => (float)$r['p'], 'u' => $names[(int)$r['uid']] ?? ''];
  }
  out(['items' => array_values($items), 'me' => meOut($me)]);
}

function gvhFetch(PDO $db, string $DATA, string $code, bool $useCache = true): array {
  $cdir = $DATA . '/gvh'; if (!is_dir($cdir)) @mkdir($cdir, 0770, true);
  $cf = "$cdir/$code.json";
  if ($useCache && is_file($cf) && filemtime($cf) > time() - 3600) return json_decode((string)file_get_contents($cf), true) ?: ['found' => false];
  $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: Arfigyelo-szemelyes/1.0\r\n"]]);
  $raw = @file_get_contents('https://arfigyelo.gvh.hu/api/product/' . $code, false, $ctx);
  $st = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $st = (int)$m[1];
  $o = ['found' => false];
  if ($st === 200 && $raw && ($p = json_decode($raw, true))) {
    $map = function ($a) { $m = []; foreach ($a ?: [] as $x) if (isset($x['type'], $x['amount'])) $m[$x['type']] = (float)$x['amount']; return (object)$m; };
    $o = ['found' => true, 'name' => (string)($p['name'] ?? ''), 'imageUrl' => cleanImg($p['imageUrl'] ?? ''), 'packaging' => (string)($p['packaging'] ?? ''),
      'unit' => (string)($p['unit'] ?? ''), 'path' => (string)($p['categoryPath'] ?? ''),
      'chains' => array_map(fn($c) => ['name' => (string)($c['name'] ?? ''), 'prices' => $map($c['prices'] ?? []), 'max' => $map($c['pricesMax'] ?? []), 'same' => !empty($c['priceSameEverywhere'])], $p['chainStores'] ?? [])];
    // napi pillanatkép az ártörténethez
    $today = date('Y-m-d');
    $ins = $db->prepare('INSERT OR REPLACE INTO gvh_snap (code,d,chain,best,normal) VALUES (?,?,?,?,?)');
    foreach ($o['chains'] as $c) {
      $pr = (array)$c['prices']; $vals = array_filter([$pr['NORMAL'] ?? null, $pr['DISCOUNTED'] ?? null, $pr['LOYALTY'] ?? null], fn($v) => is_numeric($v));
      if ($vals && $c['name'] !== '') $ins->execute([$code, $today, $c['name'], min($vals), $pr['NORMAL'] ?? null]);
    }
  }
  if ($st === 200 || $st === 404) {
    @file_put_contents($cf, json_encode($o, JSON_UNESCAPED_UNICODE));
    $db->prepare('INSERT OR REPLACE INTO gvh_checked (code,d,found) VALUES (?,?,?)')->execute([$code, date('Y-m-d'), $o['found'] ? 1 : 0]);
  }
  return $o;
}

if ($a === 'gvh') {
  $code = (string)($_GET['code'] ?? '');
  if (!preg_match('/^\d{8,14}$/', $code)) out(['found' => false]);
  out(gvhFetch($db, $DATA, $code));
}

// a figyelt termékek GVH-árainak napi frissítése (a kliens hívja betöltéskor; egyszerre legfeljebb ~20 mp)
if ($a === 'refresh') {
  $today = date('Y-m-d'); $start = microtime(true); $n = 0;
  $q = $db->prepare("SELECT p.code FROM products p LEFT JOIN gvh_checked g ON g.code=p.code WHERE (g.d IS NULL OR g.d<>?) AND (g.found IS NULL OR g.found=1 OR g.d < date('now','-7 day')) ORDER BY g.d LIMIT 40");
  $q->execute([$today]);
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) {
    if (!preg_match('/^\d{8,14}$/', (string)$c)) { $db->prepare('INSERT OR REPLACE INTO gvh_checked (code,d,found) VALUES (?,?,0)')->execute([$c, $today]); continue; }
    if (microtime(true) - $start > 18) break;
    gvhFetch($db, $DATA, (string)$c, false); $n++;
  }
  out(['refreshed' => $n]);
}

// GVH ártörténet: egy termékre vagy minden termékre (napi átlag és minimum a láncok legjobb árából)
if ($a === 'gvhhist') {
  $code = (string)($_GET['code'] ?? '');
  $s = $db->prepare('SELECT d,chain,best FROM gvh_snap WHERE code=? ORDER BY d'); $s->execute([$code]);
  out(['rows' => array_map(fn($r) => [$r['d'], $r['chain'], (float)$r['best']], $s->fetchAll())]);
}
if ($a === 'gvhall') {
  $o = [];
  foreach ($db->query('SELECT code,d,AVG(best) av,MIN(best) mn FROM gvh_snap GROUP BY code,d ORDER BY d') as $r) $o[$r['code']][] = [$r['d'], round((float)$r['av'], 2), (float)$r['mn']];
  out(['series' => (object)$o]);
}

// export Excelhez (CSV, pontosvessző, UTF-8 BOM)
if ($a === 'export') {
  $kind = $_GET['kind'] ?? 'prices';
  $f = fopen('php://temp', 'w+'); fwrite($f, "\xEF\xBB\xBF");
  $num = fn($v) => $v === null ? '' : str_replace('.', ',', (string)$v);
  if ($kind === 'gvh') {
    fputcsv($f, ['Dátum', 'Vonalkód', 'Termék', 'Lánc', 'Legjobb ár (Ft)', 'Normál ár (Ft)'], ';');
    foreach ($db->query('SELECT g.d,g.code,p.name,g.chain,g.best,g.normal FROM gvh_snap g LEFT JOIN products p ON p.code=g.code ORDER BY g.d,p.name,g.chain') as $r)
      fputcsv($f, [$r['d'], $r['code'], $r['name'], $r['chain'], $num($r['best']), $num($r['normal'])], ';');
  } else {
    fputcsv($f, ['Dátum', 'Vonalkód', 'Termék', 'Bolt', 'Ár (Ft)', 'Rögzítette', 'Kosárban'], ';');
    foreach ($db->query('SELECT x.d,x.code,p.name,x.s,x.p,u.name un,p.basket FROM prices x LEFT JOIN products p ON p.code=x.code LEFT JOIN users u ON u.id=x.uid ORDER BY x.d,x.t') as $r)
      fputcsv($f, [$r['d'], $r['code'], $r['name'], $r['s'], $num($r['p']), $r['un'], $r['basket'] ? 'igen' : ''], ';');
  }
  rewind($f);
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="arfigyelo-' . ($kind === 'gvh' ? 'gvh-arak' : 'arak') . '-' . date('Y-m-d') . '.csv"');
  echo stream_get_contents($f); exit;
}

// --- módosítások (közös lista) ---
$code = (string)($body['code'] ?? ($body['item']['code'] ?? ''));
if (!validCode($code)) out(['error' => 'kod'], 400);
$up = function (string $code, $name, $img) use ($db) {
  $db->prepare('INSERT OR IGNORE INTO products (code) VALUES (?)')->execute([$code]);
  if (is_string($name) && trim($name) !== '') $db->prepare('UPDATE products SET name=? WHERE code=?')->execute([mb_substr(trim($name), 0, 200), $code]);
  $i = cleanImg($img); if ($i !== '') $db->prepare('UPDATE products SET img=? WHERE code=?')->execute([$i, $code]);
};
$addPrice = function (string $code, $x, int $who) use ($db) {
  $p = (float)($x['p'] ?? -1); $t = (int)($x['t'] ?? 0); $d = (string)($x['d'] ?? '');
  if ($p < 0 || $t <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return;
  $db->prepare('INSERT OR IGNORE INTO prices (t,code,d,s,p,uid) VALUES (?,?,?,?,?,?)')->execute([$t, $code, $d, mb_substr((string)($x['s'] ?? ''), 0, 60), $p, $who]);
};
$db->beginTransaction();
switch ($a) {
  case 'price': $up($code, $body['name'] ?? '', $body['img'] ?? ''); $addPrice($code, $body, $uid); break;
  case 'product': $up($code, $body['name'] ?? '', $body['img'] ?? ''); if (isset($body['basket'])) $db->prepare('UPDATE products SET basket=? WHERE code=?')->execute([$body['basket'] ? 1 : 0, $code]); break;
  case 'delPrice':
    $s = $db->prepare('SELECT uid FROM prices WHERE t=? AND code=?'); $s->execute([(int)($body['t'] ?? 0), $code]); $owner = $s->fetchColumn();
    if ($owner !== false && !$isAdmin && (int)$owner !== $uid) { $db->rollBack(); out(['error' => 'jogosultsag'], 403); }
    $db->prepare('DELETE FROM prices WHERE t=? AND code=?')->execute([(int)($body['t'] ?? 0), $code]); break;
  case 'delProduct':
    if (!$isAdmin) { $db->rollBack(); out(['error' => 'jogosultsag'], 403); }
    $db->prepare('DELETE FROM prices WHERE code=?')->execute([$code]); $db->prepare('DELETE FROM products WHERE code=?')->execute([$code]); break;
  case 'restore': $it = $body['item'] ?? []; $up($code, $it['name'] ?? '', $it['img'] ?? ''); foreach ($it['entries'] ?? [] as $x) $addPrice($code, $x, $uid); break;
  default: $db->rollBack(); out(['error' => 'muvelet'], 400);
}
$db->commit();
out(['ok' => true]);
