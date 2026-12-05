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
  $db->exec('CREATE TABLE IF NOT EXISTS receipt_map (store TEXT NOT NULL, key TEXT NOT NULL, code TEXT NOT NULL, text TEXT, uid INTEGER, created INTEGER, PRIMARY KEY (store,key))');
  $db->exec('CREATE TABLE IF NOT EXISTS push_subs (endpoint TEXT PRIMARY KEY, uid INTEGER, created INTEGER)');
  $db->exec('CREATE TABLE IF NOT EXISTS gvh_checked (code TEXT PRIMARY KEY, d TEXT NOT NULL, found INTEGER NOT NULL)');
  $cols = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
  if (!in_array('basket', $cols, true)) $db->exec('ALTER TABLE products ADD COLUMN basket INTEGER NOT NULL DEFAULT 0');
  $cols = array_column($db->query('PRAGMA table_info(prices)')->fetchAll(), 'name');
  if (!in_array('uid', $cols, true)) $db->exec('ALTER TABLE prices ADD COLUMN uid INTEGER');
  foreach (['pc' => 'TEXT', 'city' => 'TEXT', 'lat' => 'REAL', 'lon' => 'REAL', 'src' => 'TEXT'] as $c => $ty) if (!in_array($c, $cols, true)) $db->exec("ALTER TABLE prices ADD COLUMN $c $ty");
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

function doBackup(PDO $db, string $DATA, bool $force = false): ?string {
  $dir = $DATA . '/backups'; if (!is_dir($dir)) @mkdir($dir, 0770, true);
  $f = $dir . '/arfigyelo-' . date('Y-m-d') . '.sqlite';
  if (is_file($f) && !$force) return $f;
  if (is_file($f)) @unlink($f);
  try { $db->exec('VACUUM INTO ' . $db->quote($f)); } catch (Throwable $e) { return null; }
  $all = glob($dir . '/arfigyelo-*.sqlite') ?: []; sort($all);
  while (count($all) > 30) @unlink(array_shift($all));   // 30 napi mentés marad
  return $f;
}
function refreshGvh(PDO $db, string $DATA, float $maxSec): int {
  $today = date('Y-m-d'); $start = microtime(true); $n = 0;
  $q = $db->prepare("SELECT p.code FROM products p LEFT JOIN gvh_checked g ON g.code=p.code WHERE (g.d IS NULL OR g.d<>?) AND (g.found IS NULL OR g.found=1 OR g.d < date('now','-7 day')) ORDER BY g.d");
  $q->execute([$today]);
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $c) {
    if (!preg_match('/^\d{8,14}$/', (string)$c)) { $db->prepare('INSERT OR REPLACE INTO gvh_checked (code,d,found) VALUES (?,?,0)')->execute([$c, $today]); continue; }
    if (microtime(true) - $start > $maxSec) break;
    gvhFetch($db, $DATA, (string)$c, false); $n++;
    if (PHP_SAPI === 'cli') usleep(300000);   // kíméletes tempó a GVH felé
  }
  return $n;
}
// ---------- blokk-felismerés ----------
function noAcc(string $s): string { return strtr(mb_strtoupper($s, 'UTF-8'), ['Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ö'=>'O','Ő'=>'O','Ú'=>'U','Ü'=>'U','Ű'=>'U']); }
// betű–szám tévesztésekre érzéketlen kulcs (O/0, I/1/L, S/5, G/6, B/8, Z/2), szóközök és írásjelek nélkül
function canonKey(string $s): string { $s = preg_replace('/[^A-Z0-9]/', '', noAcc($s)); return strtr($s, ['O'=>'0','D'=>'0','Q'=>'0','I'=>'1','L'=>'1','Z'=>'2','S'=>'5','G'=>'6','B'=>'8']); }
function simil(string $a, string $b): float { $m = max(strlen($a), strlen($b)); if (!$m) return 0; if ($m > 255) return $a === $b ? 1 : 0; return 1 - levenshtein($a, $b) / $m; }
const CHAINS = ['Interspar','Spar','Lidl','Aldi','Tesco','Auchan','Penny','CBA','Coop','dm','Rossmann','Müller'];
function parseReceipt(string $txt): array {
  $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $txt)), fn($l) => $l !== ''));
  $store = ''; $head = noAcc(implode(' ', array_slice($lines, 0, 10))); $all = noAcc(implode(' ', $lines));
  foreach ([$head, $all] as $hay) { foreach (CHAINS as $c) if (preg_match('/\b' . preg_quote(noAcc($c), '/') . '\b/', $hay)) { $store = $c; break 2; } }
  $date = ''; if (preg_match('/(20\d\d)\s*[.\-\/]\s*(\d\d)\s*[.\-\/]\s*(\d\d)/', $txt, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) $date = "$m[1]-$m[2]-$m[3]";
  $skip = '/(^\\d{4}\\s|\\bKFT\\b|\\bZRT\\b|\\bBT\\b|UTCA|\\bU\\.|\\bUT\\b|\\bTER\\b|OSSZES|OSSZEG|FIZETEND|KARTYA|KESZPENZ|VISSZAJAR|AFA|NYUGTA|ADOSZAM|KEREKIT|RESZOSSZ|TOTAL|SZEP|DIJ\b|BETETDIJ|VISSZAVALT|PENZTAR|EGYENLEG|CIB|OTP|VISA|MASTERCARD|TRANZ|ENGEDELY|DATUM|IDO\b|NAV\b|AP\s*\d)/';
  $items = []; $pendingQty = null;
  foreach ($lines as $l) {
    $u = noAcc($l);
    if (preg_match('/^(\d+(?:[.,]\d+)?)\s*[.,]?\s*[X×*]\s*(\d{1,3}(?:[ .]\d{3})*|\d+)\s*(FT)?$/u', $u, $q)) {   // "2 x 159"
      $qty = (float)str_replace(',', '.', $q[1]); $unit = (int)preg_replace('/\D/', '', $q[2]);
      $last = count($items) - 1;
      if ($last >= 0 && $items[$last]['qty'] == 1 && abs($items[$last]['total'] - round($qty * $unit)) <= 1) { $items[$last]['qty'] = $qty; $items[$last]['unit'] = $unit; }
      else $pendingQty = [$qty, $unit];
      continue;
    }
    $v = preg_replace('/\s+[A-E][0OQCEG]{0,3}\s*$/i', '', $l);          // ÁFA-kód (C00, B00…) levágása
    if (!preg_match('/^(.*?\S)\s+(-?\d{1,3}(?:[ .]\d{3})+|-?\d+)\s*(Ft)?$/iu', $v, $m)) { $pendingQty = null; continue; }
    $name = trim($m[1]); $amt = (int)str_replace([' ', '.'], '', $m[2]);
    if ($amt > 20000 && preg_match('/^(.*\S)[ .](\d{3})$/', $m[2], $sp)) { $name .= ' ' . $sp[1]; $amt = (int)$sp[2]; }   // "306 159": a név vége + ár
    if ($amt < 0) { $n = count($items) - 1; if ($n >= 0) $items[$n]['discount'] = true; continue; }   // kedvezmény az előző sorra
    if (preg_match($skip, noAcc($name)) || mb_strlen(preg_replace('/[^\p{L}]/u', '', $name)) < 3 || $amt <= 0 || $amt > 200000) { $pendingQty = null; continue; }
    $it = ['text' => $name, 'key' => canonKey($name), 'qty' => 1, 'unit' => $amt, 'total' => $amt, 'discount' => false];
    if ($pendingQty && abs($amt - round($pendingQty[0] * $pendingQty[1])) <= 1) { $it['qty'] = $pendingQty[0]; $it['unit'] = $pendingQty[1]; }
    $pendingQty = null; $items[] = $it;
  }
  return ['store' => $store, 'date' => $date, 'items' => $items, 'lines' => count($lines)];
}
function rcTokens(string $s): array { $o = []; foreach (preg_split('/[^A-Z0-9]+/', noAcc($s)) as $w) if (strlen($w) >= 3 && !ctype_digit($w)) $o[] = canonKey($w); return $o; }
function rcGuesses(string $key, string $text, array $maps, array $pn, array $pnTok): array {   // tippek egy bizonytalan blokksorhoz
  $sc = []; $tt = rcTokens($text);
  foreach ($maps as $k => $c) { $v = simil($key, $k); if ($v >= 0.6) $sc[$c] = max($sc[$c] ?? 0, $v); }
  if ($tt) foreach ($pnTok as $c => $nt) { $hit = 0; foreach ($tt as $w) foreach ($nt as $n) if (str_starts_with($n, $w) || str_starts_with($w, $n) && strlen($n) >= 4) { $hit++; break; }
    $v = 0.85 * $hit / count($tt); if ($hit && $v >= 0.4) $sc[$c] = max($sc[$c] ?? 0, $v); }
  arsort($sc); $o = []; foreach (array_slice($sc, 0, 3, true) as $c => $v) $o[] = ['code' => (string)$c, 'name' => $pn[$c] ?? (string)$c, 'score' => round($v, 2)];
  return $o;
}
function nearestPlace(string $DATA, float $la, float $lo): ?array {   // legközelebbi GVH-bolt települése (3 km-en belül)
  static $list = null; if ($list === null) { $j = json_decode((string)@file_get_contents($DATA . '/shops.json'), true); $list = $j['shops'] ?? []; }
  $best = null; $bd = 3.0;
  foreach ($list as $x) { $dy = ($x[1] - $la) * 111.2; $dx = ($x[2] - $lo) * 111.2 * cos(deg2rad($la)); $d = sqrt($dx * $dx + $dy * $dy); if ($d < $bd && preg_match('/^(\d{4})\s+(.+)$/u', (string)$x[3], $m)) { $bd = $d; $best = [$m[1], trim($m[2])]; } }
  return $best;
}
function receiptPlace(string $txt): ?array {   // irányítószám + település a blokk fejlécéből (a cég székhelye után jön a bolt címe)
  $hits = []; $lines = array_slice(preg_split('/\R/u', $txt), 0, 16);
  foreach ($lines as $l) if (preg_match('/(?<!\d)([1-9]\d{3})\s*,?\s+([A-ZÁÉÍÓÖŐÚÜŰ][\p{L}-]{2,}(?:\s[A-ZÁÉÍÓÖŐÚÜŰ][\p{L}-]{2,})?)/u', $l, $m)) $hits[] = [$m[1], mb_convert_case(mb_strtolower($m[2]), MB_CASE_TITLE)];
  if (!$hits) return null; return $hits[count($hits) > 1 ? 1 : 0];
}
function refPrice(PDO $db, string $code): ?array {   // elfogadható ársáv: utolsó saját ár, vagy a legutóbbi GVH-árak
  $s = $db->prepare('SELECT p FROM prices WHERE code=? ORDER BY d DESC,t DESC LIMIT 1'); $s->execute([$code]); $p = $s->fetchColumn();
  $s = $db->prepare('SELECT MIN(best),MAX(COALESCE(normal,best)) FROM gvh_snap WHERE code=? AND d=(SELECT MAX(d) FROM gvh_snap WHERE code=?)'); $s->execute([$code, $code]); $g = $s->fetch(PDO::FETCH_NUM);
  $lo = []; $hi = [];
  if ($p !== false) { $lo[] = (float)$p; $hi[] = (float)$p; }
  if ($g && $g[0] !== null) { $lo[] = (float)$g[0]; $hi[] = (float)$g[1]; }
  return $lo ? [min($lo), max($hi)] : null;
}

// ---------- web push (heti összefoglaló értesítés, tartalom nélkül) ----------
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function vapidKeys(PDO $db): array {
  $get = fn($k) => ($r = $db->query('SELECT v FROM settings WHERE k=' . $db->quote($k))->fetchColumn()) === false ? null : $r;
  if (!$get('vapid_priv')) {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($k, $pem); $d = openssl_pkey_get_details($k)['ec'];
    $pub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    $db->prepare('INSERT OR REPLACE INTO settings VALUES ("vapid_priv",?),("vapid_pub",?)')->execute([$pem, b64u($pub)]);
  }
  return [$get('vapid_priv'), $get('vapid_pub')];
}
function derToRaw(string $der): string {   // ECDSA DER aláírás -> 64 bájtos r||s
  $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f; $out = '';
  for ($i = 0; $i < 2; $i++) { $len = ord($der[$o + 1]); $v = substr($der, $o + 2, $len); $o += 2 + $len; $out .= str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT); }
  return $out;
}
function sendPush(PDO $db, string $endpoint): int {
  [$pem, $pub] = vapidKeys($db); $p = parse_url($endpoint); if (empty($p['host'])) return 0;
  $hdr = b64u('{"typ":"JWT","alg":"ES256"}');
  $cl = b64u(json_encode(['aud' => $p['scheme'] . '://' . $p['host'], 'exp' => time() + 43200, 'sub' => 'mailto:arfigyelo@mpszotar.hu']));
  openssl_sign("$hdr.$cl", $sig, openssl_pkey_get_private($pem), OPENSSL_ALGO_SHA256);
  $jwt = "$hdr.$cl." . b64u(derToRaw($sig));
  $ch = curl_init($endpoint);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: normal', 'Content-Length: 0', "Authorization: vapid t=$jwt, k=$pub"]]);
  curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($st === 404 || $st === 410) $db->prepare('DELETE FROM push_subs WHERE endpoint=?')->execute([$endpoint]);
  return $st;
}
function pushAll(PDO $db): int { $n = 0; foreach ($db->query('SELECT endpoint FROM push_subs')->fetchAll(PDO::FETCH_COLUMN) as $e) if (sendPush($db, $e) < 300) $n++; return $n; }

// ---------- heti összefoglaló ----------
function weekly(PDO $db): array {
  $codes = $db->query('SELECT code FROM products WHERE basket=1')->fetchAll(PDO::FETCH_COLUMN);
  $marked = (bool)$codes; if (!$codes) $codes = $db->query('SELECT code FROM products')->fetchAll(PDO::FETCH_COLUMN);
  $names = []; foreach ($db->query('SELECT code,name FROM products') as $r) $names[$r['code']] = $r['name'];
  $snap = $db->prepare('SELECT chain,best,normal FROM gvh_snap WHERE code=? AND d=?');
  $sumN = 0; $sumR = 0; $rows = []; $deals = []; $days = null;
  foreach ($codes as $c) {
    $s = $db->prepare('SELECT MAX(d) FROM gvh_snap WHERE code=?'); $s->execute([$c]); $dl = $s->fetchColumn(); if (!$dl) continue;
    $s = $db->prepare('SELECT MAX(d) FROM gvh_snap WHERE code=? AND d<=?'); $s->execute([$c, date('Y-m-d', strtotime("$dl -7 days"))]); $dr = $s->fetchColumn();
    if (!$dr) { $s = $db->prepare('SELECT MIN(d) FROM gvh_snap WHERE code=?'); $s->execute([$c]); $dr = $s->fetchColumn(); }
    $snap->execute([$c, $dl]); $now = $snap->fetchAll(); $snap->execute([$c, $dr]); $ref = $snap->fetchAll();
    if (!$now) continue;
    $avg = fn($a) => array_sum(array_column($a, 'best')) / count($a);
    $best = array_reduce($now, fn($m, $x) => $m === null || $x['best'] < $m['best'] ? $x : $m);
    if ($best['normal'] && $best['best'] < $best['normal'] * 0.97) $deals[] = ['code' => $c, 'name' => $names[$c] ?? $c, 'chain' => $best['chain'], 'price' => (float)$best['best'], 'normal' => (float)$best['normal']];
    if ($ref && $dr < $dl) { $a = $avg($now); $b = $avg($ref); $sumN += $a; $sumR += $b; $rows[] = ['code' => $c, 'name' => $names[$c] ?? $c, 'chg' => round(($a / $b - 1) * 100, 1), 'now' => round($a), 'cheapest' => $best['chain'], 'min' => (float)$best['best']];
      $dd = (strtotime($dl) - strtotime($dr)) / 86400; $days = $days === null ? $dd : max($days, $dd); }
  }
  usort($rows, fn($a, $b) => $b['chg'] <=> $a['chg']);
  usort($deals, fn($a, $b) => ($a['price'] / $a['normal']) <=> ($b['price'] / $b['normal']));
  $s = $db->query("SELECT COUNT(*) n, COUNT(DISTINCT uid) u FROM prices WHERE d >= date('now','-7 day')")->fetch();
  return ['basketChg' => $sumR > 0 ? round(($sumN / $sumR - 1) * 100, 1) : null, 'days' => $days, 'marked' => $marked,
    'up' => array_values(array_filter($rows, fn($r) => $r['chg'] >= 1)), 'down' => array_values(array_reverse(array_filter($rows, fn($r) => $r['chg'] <= -1))),
    'deals' => array_slice($deals, 0, 10), 'records' => (int)$s['n'], 'recorders' => (int)$s['u']];
}

// napi feladat a szerver időzítőjéből: docker exec arfigyelo-web-1 php /var/www/html/api.php daily
if (PHP_SAPI === 'cli') {
  $n = refreshGvh($db, $DATA, 1800); $b = doBackup($db, $DATA);
  $pushed = '';
  $wk = date('o-W'); $sent = $db->query('SELECT v FROM settings WHERE k="weekly_sent"')->fetchColumn();
  if (date('N') === '1' && $sent !== $wk) { $pushed = '; heti értesítés: ' . pushAll($db) . ' eszköz'; $db->prepare('INSERT OR REPLACE INTO settings VALUES ("weekly_sent",?)')->execute([$wk]); }
  echo date('c'), " GVH frissítve: $n termék; mentés: ", $b ?: 'HIBA', $pushed, "\n"; exit;
}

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
$me = $tok ? $s->fetch() : false; $s->closeCursor();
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
  foreach ($db->query('SELECT t,code,d,s,p,uid,pc,city FROM prices ORDER BY d,t') as $r) {
    $c = $r['code'];
    if (!isset($items[$c])) $items[$c] = ['code' => $c, 'name' => '', 'img' => '', 'entries' => []];
    $items[$c]['entries'][] = ['t' => (int)$r['t'], 'd' => $r['d'], 's' => $r['s'], 'p' => (float)$r['p'], 'u' => $names[(int)$r['uid']] ?? ''] + ($r['city'] ? ['c' => $r['city'], 'pc' => (string)$r['pc']] : []);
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
  $n = refreshGvh($db, $DATA, 15); doBackup($db, $DATA);
  out(['refreshed' => $n]);
}

// boltok a GVH listájából (helyadattal), naponta frissítve
if ($a === 'shops') {
  $cf = $DATA . '/shops.json';
  if (!is_file($cf) || filemtime($cf) < time() - 86400) {
    $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "Accept: application/json\r\nUser-Agent: Arfigyelo-szemelyes/1.0\r\n"]]);
    $sh = json_decode((string)@file_get_contents('https://arfigyelo.gvh.hu/api/shops', false, $ctx), true);
    $cs = json_decode((string)@file_get_contents('https://arfigyelo.gvh.hu/api/chain-stores', false, $ctx), true);
    if (!empty($sh['shops']) && !empty($cs['chainStores'])) {
      $names = []; foreach ($cs['chainStores'] as $c) $names[$c['uuid']] = $c['name'];
      $rows = [];
      foreach ($sh['shops'] as $x) {
        $la = $x['location']['latitude'] ?? null; $lo = $x['location']['longitude'] ?? null;
        if (!is_numeric($la) || !is_numeric($lo) || !isset($names[$x['chainStoreUuid'] ?? ''])) continue;
        $rows[] = [$names[$x['chainStoreUuid']], round((float)$la, 6), round((float)$lo, 6), trim(($x['postalCode'] ?? '') . ' ' . ($x['city'] ?? '')), (string)($x['address'] ?? '')];
      }
      if ($rows) @file_put_contents($cf, json_encode(['d' => date('Y-m-d'), 'shops' => $rows], JSON_UNESCAPED_UNICODE));
    }
  }
  if (!is_file($cf)) out(['error' => 'gvh'], 502);
  header('Cache-Control: private, max-age=86400');
  echo file_get_contents($cf); exit;
}

// biztonsági mentés letöltése (admin)
if ($a === 'backup') {
  if (!$isAdmin) out(['error' => 'jogosultsag'], 403);
  $f = doBackup($db, $DATA, true);
  if (!$f || !is_file($f)) out(['error' => 'mentes'], 500);
  header('Content-Type: application/octet-stream');
  header('Content-Disposition: attachment; filename="' . basename($f) . '"');
  header('Content-Length: ' . filesize($f));
  readfile($f); exit;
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

// blokk beolvasása: szövegfelismerés a szerveren, csak a biztosan azonosítható sorok kerülnek előre kijelölésre
if ($a === 'receipt') {
  $img = (string)($body['img'] ?? '');
  if (!preg_match('#^data:(image/(?:jpeg|png|webp)|application/pdf);base64,#', $img, $mm)) out(['error' => 'kep'], 400);
  $bin = base64_decode(substr($img, strpos($img, ',') + 1), true); if (!$bin || strlen($bin) > 8000000) out(['error' => 'kep'], 400);
  $tmp = tempnam(sys_get_temp_dir(), 'blokk'); file_put_contents($tmp, $bin);
  if ($mm[1] === 'application/pdf') {
    if (substr($bin, 0, 5) !== '%PDF-') { @unlink($tmp); out(['error' => 'kep'], 400); }
    // e-blokk: ha van szövegréteg, azt olvassuk ki (pontos); ha szkennelt, oldalanként OCR
    $txt = (string)shell_exec('timeout 30 pdftotext -layout -l 4 ' . escapeshellarg($tmp) . ' - 2>/dev/null');
    if (strlen(preg_replace('/\s+/', '', $txt)) < 40) {
      $txt = ''; $pre = $tmp . '-p';
      shell_exec('timeout 60 pdftoppm -r 300 -gray -png -l 4 ' . escapeshellarg($tmp) . ' ' . escapeshellarg($pre) . ' 2>/dev/null');
      foreach (glob($pre . '*.png') ?: [] as $pg) { $txt .= (string)shell_exec('timeout 60 tesseract ' . escapeshellarg($pg) . ' stdout -l hun --oem 1 --psm 6 2>/dev/null') . "\n"; @unlink($pg); }
    } else $txt = preg_replace('/[ \t]{2,}/', ' ', $txt);
    @unlink($tmp);
  } else { $txt = (string)shell_exec('timeout 60 tesseract ' . escapeshellarg($tmp) . ' stdout -l hun --oem 1 --psm 6 2>/dev/null'); @unlink($tmp); }
  if (trim($txt) === '') out(['error' => 'ocr'], 422);
  $r = parseReceipt($txt);
  $store = (string)($body['store'] ?? '') ?: $r['store'];
  $maps = []; $s = $db->prepare('SELECT key,code FROM receipt_map WHERE store=?'); $s->execute([$store]); foreach ($s->fetchAll() as $x) $maps[$x['key']] = $x['code'];
  $pn = []; $pnTok = []; foreach ($db->query('SELECT code,name FROM products') as $x) { $pn[$x['code']] = $x['name']; if ($x['name']) $pnTok[$x['code']] = rcTokens($x['name']); }
  foreach ($r['items'] as &$it) {
    $it['code'] = null; $it['status'] = 'new'; $it['why'] = ''; $it['guess'] = [];
    $junk = preg_match_all('/[^\p{L}\p{N}\s.,%\/-]/u', $it['text']);
    if (strlen($it['key']) < 4) { $it['why'] = 'alig olvasható sor'; continue; }
    $bestK = null; $bestS = 0; foreach ($maps as $k => $c) { $sc = $it['key'] === $k ? 1 : simil($it['key'], $k); if ($sc > $bestS) { $bestS = $sc; $bestK = $k; } }
    if ($bestK === null || $bestS < 0.88) { $it['guess'] = rcGuesses($it['key'], $it['text'], $maps, $pn, $pnTok); $it['why'] = $junk > 1 ? 'homályosan olvasható' : ''; continue; }
    $code = $maps[$bestK]; $it['code'] = $code; $it['name'] = $pn[$code] ?? $code; $it['score'] = round($bestS, 2);
    $ref = refPrice($db, $code);
    if ($it['discount']) { $it['status'] = 'check'; $it['why'] = 'kedvezmény tartozik hozzá'; }
    elseif ($ref && ($it['unit'] < $ref[0] * 0.6 || $it['unit'] > $ref[1] * 1.6)) { $it['status'] = 'check'; $it['why'] = 'szokatlan ár (eddig ' . round($ref[0]) . '–' . round($ref[1]) . ' Ft)'; }
    elseif ($bestS < 0.97 && $junk > 1) { $it['status'] = 'check'; $it['why'] = 'homályosan olvasható sor'; }
    else $it['status'] = 'ok';
    if ($it['status'] === 'check') $it['guess'] = array_values(array_filter(rcGuesses($it['key'], $it['text'], $maps, $pn, $pnTok), fn($g) => $g['code'] !== $code));
  }
  unset($it);
  out(['place' => receiptPlace($txt), 'store' => $store, 'detectedStore' => $r['store'], 'date' => $r['date'], 'items' => $r['items'], 'lines' => $r['lines']]);
}

if ($a === 'weekly') out(weekly($db));
if ($a === 'vapid') out(['key' => vapidKeys($db)[1]]);
if ($a === 'pushSub') {
  $e = (string)($body['endpoint'] ?? '');
  if (!preg_match('#^https://[\w.-]+/#', $e) || strlen($e) > 1000) out(['error' => 'endpoint'], 400);
  $db->prepare('INSERT OR REPLACE INTO push_subs (endpoint,uid,created) VALUES (?,?,?)')->execute([$e, $uid, time()]); out(['ok' => true]);
}
if ($a === 'pushUnsub') { $db->prepare('DELETE FROM push_subs WHERE endpoint=? AND uid=?')->execute([(string)($body['endpoint'] ?? ''), $uid]); out(['ok' => true]); }
if ($a === 'pushTest') { $s = $db->prepare('SELECT endpoint FROM push_subs WHERE uid=?'); $s->execute([$uid]); $r = []; foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $e) $r[] = sendPush($db, $e); out(['sent' => $r]); }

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
    fputcsv($f, ['Dátum', 'Vonalkód', 'Termék', 'Bolt', 'Ár (Ft)', 'Rögzítette', 'Kosárban', 'Irányítószám', 'Település', 'Térség'], ';');
    foreach ($db->query('SELECT x.d,x.code,p.name,x.s,x.p,u.name un,p.basket,x.pc,x.city FROM prices x LEFT JOIN products p ON p.code=x.code LEFT JOIN users u ON u.id=x.uid ORDER BY x.d,x.t') as $r)
      fputcsv($f, [$r['d'], $r['code'], $r['name'], $r['s'], $num($r['p']), $r['un'], $r['basket'] ? 'igen' : '', $r['pc'], $r['city'], $r['city'] ? ((($r['pc'][0] ?? '') === '1' || stripos($r['city'], 'budapest') !== false) ? 'Budapest' : 'vidék') : ''], ';');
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
$addPrice = function (string $code, $x, int $who) use ($db, $DATA) {
  $p = (float)($x['p'] ?? -1); $t = (int)($x['t'] ?? 0); $d = (string)($x['d'] ?? '');
  if ($p < 0 || $t <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return;
  // hol rögzítették: irányítószám + település (bolt, blokk vagy GPS alapján); a koordináta ~100 m-re kerekítve
  $pc = preg_match('/^[1-9]\d{3}$/', (string)($x['pc'] ?? '')) ? (string)$x['pc'] : null;
  $city = trim(mb_substr(preg_replace('/[^\p{L}\s.-]/u', '', (string)($x['city'] ?? '')), 0, 40)) ?: null;
  $la = is_numeric($x['lat'] ?? null) && abs((float)$x['lat']) <= 90 ? round((float)$x['lat'], 3) : null;
  $lo = is_numeric($x['lon'] ?? null) && abs((float)$x['lon']) <= 180 ? round((float)$x['lon'], 3) : null;
  $src = in_array($x['src'] ?? '', ['bolt', 'blokk', 'gps', 'kézi'], true) ? $x['src'] : null;
  if (!$city && $la !== null && $lo !== null && ($np = nearestPlace($DATA, $la, $lo))) { [$pc, $city] = $np; $src = $src ?: 'gps'; }
  if ($pc && !$city && $pc[0] === '1') $city = 'Budapest';
  $db->prepare('INSERT OR IGNORE INTO prices (t,code,d,s,p,uid,pc,city,lat,lon,src) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$t, $code, $d, mb_substr((string)($x['s'] ?? ''), 0, 60), $p, $who, $pc, $city, $la, $lo, $src]);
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
  case 'rmap':
    $st = mb_substr(trim((string)($body['store'] ?? '')), 0, 60); $k = (string)($body['key'] ?? '');
    if ($st === '' || !preg_match('/^[A-Z0-9]{4,200}$/', $k)) { $db->rollBack(); out(['error' => 'parositas'], 400); }
    $db->prepare('INSERT OR REPLACE INTO receipt_map (store,key,code,text,uid,created) VALUES (?,?,?,?,?,?)')->execute([$st, $k, $code, mb_substr((string)($body['text'] ?? ''), 0, 200), $uid, time()]); break;
  case 'restore': $it = $body['item'] ?? []; $up($code, $it['name'] ?? '', $it['img'] ?? ''); foreach ($it['entries'] ?? [] as $x) $addPrice($code, $x, $uid); break;
  default: $db->rollBack(); out(['error' => 'muvelet'], 400);
}
$db->commit();
out(['ok' => true]);
