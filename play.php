<?php
// Stable link (for SQL): generates a fresh token on each access and redirects to watch.php
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

$dir  = normalize_dir_param((string)($_GET['dir'] ?? ''));
$file = trim((string)($_GET['file'] ?? ($_GET['f'] ?? 'index.m3u8')));

if ($dir === '' || $file === '' || !preg_match('/\.m3u8$/i', $file)) {
  http_response_code(400);
  echo "Bad dir/file.";
  exit;
}

if (empty($STREAM_TOKEN_SECRET) || $STREAM_TOKEN_SECRET === 'CHANGE_ME_to_a_long_random_string_32+chars') {
  http_response_code(500);
  echo "Token secret not configured.";
  exit;
}

$baseResolved = realpath($rootPath);
$dirAbs = realpath(join_path($rootPath, $dir));
if ($baseResolved === false || $dirAbs === false || !is_dir($dirAbs) || !is_within_base($dirAbs, $baseResolved)) {
  http_response_code(404);
  echo "Not found.";
  exit;
}

$playlistAbs = realpath($dirAbs . DIRECTORY_SEPARATOR . $file);
if ($playlistAbs === false || !is_file($playlistAbs) || !is_within_base($playlistAbs, $dirAbs)) {
  http_response_code(404);
  echo "Playlist missing.";
  exit;
}

$ttl = (int)($STREAM_TOKEN_TTL_SECONDS ?? 3600);
if ($ttl <= 0) $ttl = 3600;

$payload = [
  'dir' => $dir,
  'exp' => time() + $ttl,
];

if (!empty($STREAM_TOKEN_BIND_IP)) {
  $payload['ip'] = (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

$t = make_stream_token($payload, $STREAM_TOKEN_SECRET);
if ($t === '') {
  http_response_code(500);
  echo "Token failed.";
  exit;
}

$watch = 'watch.php?t=' . rawurlencode($t) . '&f=' . rawurlencode($file);
header('Location: ' . $watch, true, 302);
exit;
?>
