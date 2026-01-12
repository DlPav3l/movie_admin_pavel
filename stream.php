<?php
// HLS proxy + tokenized access (no session required)
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

$token = (string)($_GET['t'] ?? '');
$file  = (string)($_GET['f'] ?? '');

if ($token === '' || $file === '') {
  http_response_code(400);
  echo "Missing token or file.";
  exit;
}

if (empty($STREAM_TOKEN_SECRET) || $STREAM_TOKEN_SECRET === 'CHANGE_ME_to_a_long_random_string_32+chars') {
  http_response_code(500);
  echo "Server token secret not configured.";
  exit;
}

$payload = read_stream_token($token, $STREAM_TOKEN_SECRET);
if (!$payload || !is_array($payload)) {
  http_response_code(403);
  echo "Invalid token.";
  exit;
}

$exp = (int)($payload['exp'] ?? 0);
if ($exp > 0 && time() > $exp) {
  http_response_code(403);
  echo "Token expired.";
  exit;
}

$dir = normalize_dir_param((string)($payload['dir'] ?? ''));
if ($dir === '') {
  http_response_code(403);
  echo "Invalid token dir.";
  exit;
}

if (!empty($STREAM_TOKEN_BIND_IP)) {
  $ip = (string)($payload['ip'] ?? '');
  $reqIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  if ($ip !== '' && $reqIp !== '' && $ip !== $reqIp) {
    http_response_code(403);
    echo "Token IP mismatch.";
    exit;
  }
}

// Sanitize requested file path (relative inside $dir)
$f = str_replace(["\0", "\\", '..'], ['', '/', ''], $file);
$f = ltrim($f, '/');
$f = preg_replace('#/+#', '/', $f);
if ($f === '' || str_contains($f, '..')) {
  http_response_code(400);
  echo "Bad file.";
  exit;
}

$baseResolved = realpath($rootPath);
$dirAbs = realpath(join_path($rootPath, $dir));
if ($baseResolved === false || $dirAbs === false || !is_within_base($dirAbs, $baseResolved)) {
  http_response_code(404);
  echo "Not found.";
  exit;
}

// Resolve file absolute path
$abs = realpath(join_path($dirAbs, $f));
if ($abs === false || !is_within_base($abs, $dirAbs)) {
  http_response_code(404);
  echo "Not found.";
  exit;
}

$ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));

// Content-type
if ($ext === 'm3u8') header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
else if ($ext === 'ts') header('Content-Type: video/mp2t');
else if ($ext === 'vtt') header('Content-Type: text/vtt; charset=utf-8');
else header('Content-Type: application/octet-stream');

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($ext !== 'm3u8') {
  // Simple file passthrough
  readfile($abs);
  exit;
}

// Rewrite playlist URIs so the browser never sees real paths.
$raw = @file_get_contents($abs);
if ($raw === false) {
  http_response_code(500);
  echo "Read failed.";
  exit;
}

$lines = preg_split("/\r\n|\n|\r/", $raw);
$out = [];
$pendingStreamInf = false;

function is_abs_uri(string $u): bool {
  return preg_match('#^(https?:)?//#i', $u) === 1 || str_starts_with($u, 'data:');
}

function rewrite_uri(string $uri, string $token): string {
  $u = trim($uri);
  if ($u === '' || is_abs_uri($u)) return $uri;
  // remove quotes for rewriting, then re-add outside if needed
  $u2 = $u;
  // If it's absolute-from-root, drop leading slash
  if (str_starts_with($u2, '/')) $u2 = ltrim($u2, '/');
  $q = rawurlencode($u2);
  return 'stream.php?t=' . rawurlencode($token) . '&f=' . $q;
}

foreach ($lines as $line) {
  $l = rtrim($line, "\r\n");

  // Handle EXT-X-STREAM-INF: next non-empty line is URI
  if ($pendingStreamInf) {
    if ($l !== '' && !str_starts_with($l, '#')) {
      $out[] = rewrite_uri($l, $token);
      $pendingStreamInf = false;
      continue;
    }
  }

  if (str_starts_with($l, '#EXT-X-STREAM-INF')) {
    $pendingStreamInf = true;
    $out[] = $l;
    continue;
  }

  // Rewrite URI="..."
  if (str_contains($l, 'URI="')) {
    $l = preg_replace_callback('/URI="([^"]+)"/', function($m) use ($token) {
      $u = $m[1];
      $r = rewrite_uri($u, $token);
      return 'URI="' . $r . '"';
    }, $l);
  }

  // Non-comment lines are URIs (segments, child playlists)
  if ($l !== '' && !str_starts_with($l, '#')) {
    $out[] = rewrite_uri($l, $token);
    continue;
  }

  $out[] = $l;
}

echo implode("\n", $out);
exit;
?>
