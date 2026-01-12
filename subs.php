<?php
// Public: list .vtt files for a tokenized directory (no session required)
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

$token = (string)($_GET['t'] ?? '');
if ($token === '') json_out(['error' => 'missing_token'], 400);

if (empty($STREAM_TOKEN_SECRET) || $STREAM_TOKEN_SECRET === 'CHANGE_ME_to_a_long_random_string_32+chars') {
  json_out(['error' => 'token_secret_missing'], 500);
}

$payload = read_stream_token($token, $STREAM_TOKEN_SECRET);
if (!$payload) json_out(['error' => 'invalid_token'], 403);

$exp = (int)($payload['exp'] ?? 0);
if ($exp > 0 && time() > $exp) json_out(['error' => 'expired'], 403);

$dir = normalize_dir_param((string)($payload['dir'] ?? ''));
if ($dir === '') json_out(['error' => 'bad_dir'], 403);

if (!empty($STREAM_TOKEN_BIND_IP)) {
  $ip = (string)($payload['ip'] ?? '');
  $reqIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  if ($ip !== '' && $reqIp !== '' && $ip !== $reqIp) json_out(['error' => 'ip_mismatch'], 403);
}

$baseResolved = realpath($rootPath);
$dirAbs = realpath(join_path($rootPath, $dir));
if ($baseResolved === false || $dirAbs === false || !is_within_base($dirAbs, $baseResolved)) json_out(['error' => 'not_found'], 404);

$vtts = [];
$items = @scandir($dirAbs);
if (is_array($items)) {
  foreach ($items as $it) {
    if ($it === '.' || $it === '..') continue;
    if (!preg_match('/\.vtt$/i', $it)) continue;
    $p = $dirAbs . DIRECTORY_SEPARATOR . $it;
    if (is_file($p)) $vtts[] = $it;
  }
}

// Sort: ro first, then en, then alpha
usort($vtts, function($a, $b){
  $ar = preg_match('/\bro\b|_ro\b|\.ro\b/i', $a) ? 0 : (preg_match('/\ben\b|_en\b|\.en\b/i', $a) ? 1 : 2);
  $br = preg_match('/\bro\b|_ro\b|\.ro\b/i', $b) ? 0 : (preg_match('/\ben\b|_en\b|\.en\b/i', $b) ? 1 : 2);
  if ($ar !== $br) return $ar <=> $br;
  return strcasecmp($a, $b);
});

json_out(['status' => 'success', 'vtts' => $vtts]);
?>
