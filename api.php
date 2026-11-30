<?php
/* Safe Words backend for cPanel. Stores players and scores in a SQLite file.
   Developed by Data Governance Africa. */

require __DIR__ . '/config.php'; // sets $DATA_DIR

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// Allow the Android app (it runs from https://localhost inside the app) to call this API.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ['https://localhost', 'capacitor://localhost'], true)) {
  header('Access-Control-Allow-Origin: ' . $origin);
  header('Vary: Origin');
  header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type');
  header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function out($a, $code = 200) { http_response_code($code); echo json_encode($a); exit; }
function body() { $j = json_decode(file_get_contents('php://input'), true); return is_array($j) ? $j : []; }

$act = $_GET['a'] ?? '';
if ($act === 'ping') {
  out(['ok' => true, 'sqlite' => extension_loaded('pdo_sqlite'), 'writable' => is_writable($DATA_DIR)]);
}
if (!extension_loaded('pdo_sqlite')) out(['error' => 'setup', 'detail' => 'PDO SQLite is not enabled in this PHP version'], 500);
if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0750, true);

try {
  $db = new PDO('sqlite:' . $DATA_DIR . '/safewords.sqlite');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('PRAGMA busy_timeout = 5000');
  $db->exec("CREATE TABLE IF NOT EXISTS players(
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, name_key TEXT NOT NULL UNIQUE,
    token_hash TEXT NOT NULL, lv TEXT NOT NULL DEFAULT '{}',
    cleared INTEGER NOT NULL DEFAULT 0, pts INTEGER NOT NULL DEFAULT 0,
    epoch INTEGER NOT NULL DEFAULT 0,
    created INTEGER NOT NULL, updated INTEGER NOT NULL)");
  $cols = array_column($db->query('PRAGMA table_info(players)')->fetchAll(PDO::FETCH_ASSOC), 'name');
  if (!in_array('epoch', $cols)) $db->exec('ALTER TABLE players ADD COLUMN epoch INTEGER NOT NULL DEFAULT 0');
  $db->exec('CREATE INDEX IF NOT EXISTS ix_rank ON players(pts DESC, cleared DESC)');
  $db->exec('CREATE TABLE IF NOT EXISTS reg(ip TEXT NOT NULL, t INTEGER NOT NULL)');
} catch (Throwable $e) { out(['error' => 'setup', 'detail' => 'Database unavailable'], 500); }

const MAXLV = 100;      // levels in the game
const MAXPTS = 40;      // most points one level can give
const REG_PER_HOUR = 10; // new accounts allowed per IP per hour

function valid_name($n) { return is_string($n) && preg_match('/^[A-Za-z0-9_]{3,16}$/', $n); }
function player_by_token($db, $tok) {
  if (!is_string($tok) || strlen($tok) < 20) return null;
  $s = $db->prepare('SELECT * FROM players WHERE token_hash = ?');
  $s->execute([hash('sha256', $tok)]);
  return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}
function clean_lv($lv) {
  $o = [];
  if (!is_array($lv)) return $o;
  foreach ($lv as $k => $v) {
    $k = (int)$k; $v = (int)$v;
    if ($k >= 1 && $k <= MAXLV && $v > 0) $o[$k] = min($v, MAXPTS);
  }
  return $o;
}
function totals($lv) { // only unbroken levels from 1 count
  $n = 0; $p = 0;
  while (isset($lv[$n + 1])) { $n++; $p += $lv[$n]; }
  return [$n, $p];
}

try {
  if ($act === 'top') {
    $r = $db->query('SELECT name, cleared, pts FROM players WHERE pts > 0 ORDER BY pts DESC, cleared DESC, name COLLATE NOCASE ASC LIMIT 50');
    out(['rows' => $r->fetchAll(PDO::FETCH_ASSOC)]);
  }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'method'], 405);
  $b = body();

  if ($act === 'register') {
    $name = $b['name'] ?? '';
    if (!valid_name($name)) out(['error' => 'invalid'], 400);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $db->prepare('DELETE FROM reg WHERE t < ?')->execute([time() - 3600]);
    $c = $db->prepare('SELECT COUNT(*) FROM reg WHERE ip = ?'); $c->execute([$ip]);
    if ((int)$c->fetchColumn() >= REG_PER_HOUR) out(['error' => 'rate'], 429);
    $tok = bin2hex(random_bytes(24));
    try {
      $db->prepare('INSERT INTO players(name,name_key,token_hash,created,updated) VALUES(?,?,?,?,?)')
         ->execute([$name, strtolower($name), hash('sha256', $tok), time(), time()]);
    } catch (PDOException $e) {
      if ($e->getCode() == 23000) out(['error' => 'taken'], 409);
      throw $e;
    }
    $db->prepare('INSERT INTO reg(ip,t) VALUES(?,?)')->execute([$ip, time()]);
    out(['ok' => true, 'name' => $name, 'token' => $tok]);
  }

  $p = player_by_token($db, $b['token'] ?? '');
  if (!$p) out(['error' => 'unknown'], 401);

  if ($act === 'me') {
    $lv = json_decode($p['lv'], true) ?: [];
    out(['ok' => true, 'name' => $p['name'], 'epoch' => (int)$p['epoch'], 'lv' => (object)$lv]);
  }
  if ($act === 'rename') {
    $name = $b['name'] ?? '';
    if (!valid_name($name)) out(['error' => 'invalid'], 400);
    try {
      $db->prepare('UPDATE players SET name=?, name_key=?, updated=? WHERE id=?')
         ->execute([$name, strtolower($name), time(), $p['id']]);
    } catch (PDOException $e) {
      if ($e->getCode() == 23000) out(['error' => 'taken'], 409);
      throw $e;
    }
    out(['ok' => true, 'name' => $name]);
  }
  if ($act === 'score') {
    // An admin reset raises the player's epoch. Devices still on the old epoch cannot send old scores back.
    $e = isset($b['epoch']) ? (int)$b['epoch'] : 0;
    if ($e < (int)$p['epoch']) out(['error' => 'reset', 'epoch' => (int)$p['epoch']], 409);
    $old = json_decode($p['lv'], true) ?: [];
    $new = clean_lv($b['lv'] ?? []);
    // Levels can be replayed for practice. A level keeps its best score, which can never exceed MAXPTS.
    foreach ($old as $k => $v) if (!isset($new[(int)$k]) || $new[(int)$k] < $v) $new[(int)$k] = (int)$v;
    ksort($new);
    [$cl, $pts] = totals($new);
    $db->prepare('UPDATE players SET lv=?, cleared=?, pts=?, updated=? WHERE id=?')
       ->execute([json_encode((object)$new), $cl, $pts, time(), $p['id']]);
    out(['ok' => true, 'cleared' => $cl, 'pts' => $pts, 'epoch' => (int)$p['epoch']]);
  }
  out(['error' => 'unknown_action'], 400);
} catch (Throwable $e) {
  out(['error' => 'server'], 500);
}
