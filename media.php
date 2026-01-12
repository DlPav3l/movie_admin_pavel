<?php
session_start();
error_reporting(E_ALL);

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

if (!isset($_SESSION['logged'])) {
  http_response_code(401);
  echo "Not logged in";
  exit;
}

$p = (string)($_GET['p'] ?? '');
$rel = base64url_decode($p);
$rel = str_replace(["\0", "\\", '..'], ['', '/', ''], $rel);
$rel = ltrim(preg_replace('#/+#','/',$rel), '/');

$baseResolved = realpath($rootPath);
if ($baseResolved === false || !is_dir($baseResolved)) { http_response_code(500); echo "Bad root"; exit; }

$abs = realpath($rootPath . $rel);
if ($abs === false || !file_exists($abs) || !is_within_base($abs, $baseResolved)) {
  http_response_code(404);
  echo "Not found";
  exit;
}

$ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
$mime = match($ext) {
  'm3u8' => 'application/vnd.apple.mpegurl',
  'ts'   => 'video/mp2t',
  'vtt'  => 'text/vtt; charset=utf-8',
  'mp4'  => 'video/mp4',
  default => 'application/octet-stream'
};

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Accept-Ranges: bytes');

if ($ext === 'm3u8') {
  // Rewrite relative URIs in playlist so they fetch through this endpoint too.
  $dirAbs = dirname($abs);
  $lines = @file($abs, FILE_IGNORE_NEW_LINES);
  if ($lines === false) { http_response_code(500); echo "Read error"; exit; }

  $out = [];
  foreach ($lines as $line) {
    $trim = trim($line);
    if ($trim === '' || str_starts_with($trim, '#')) { $out[] = $line; continue; }

    // If already absolute URL, keep it.
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $trim)) { $out[] = $line; continue; }

    // Build absolute file path and convert back to relative to root
    $targetAbs = realpath($dirAbs . DIRECTORY_SEPARATOR . $trim);
    if ($targetAbs === false || !is_within_base($targetAbs, $baseResolved)) {
      $out[] = $line; // fallback
      continue;
    }

    $targetRel = ltrim(str_replace(['\\', $baseResolved], ['/', $baseResolved], $targetAbs), '/');
    // safer: compute rel by stripping baseResolved path prefix
    $baseNorm = rtrim(str_replace('\\','/', $baseResolved), '/') . '/';
    $targetNorm = str_replace('\\','/', $targetAbs);
    if (str_starts_with(strtolower($targetNorm), strtolower($baseNorm))) {
      $targetRel = substr($targetNorm, strlen($baseNorm));
    } else {
      $targetRel = $trim;
    }

    $out[] = 'media.php?p=' . rawurlencode(base64url_encode($targetRel));
  }

  echo implode("\n", $out);
  exit;
}

// Range support for binary
$size = filesize($abs);
$start = 0;
$end = $size - 1;

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
  $start = (int)$m[1];
  if ($m[2] !== '') $end = (int)$m[2];
  if ($end > $size - 1) $end = $size - 1;
  if ($start > $end) { http_response_code(416); exit; }

  http_response_code(206);
  header("Content-Range: bytes $start-$end/$size");
  header("Content-Length: " . ($end - $start + 1));

  $fp = fopen($abs, 'rb');
  fseek($fp, $start);
  $chunk = 8192;
  while (!feof($fp) && ftell($fp) <= $end) {
    $remaining = $end - ftell($fp) + 1;
    $read = ($remaining > $chunk) ? $chunk : $remaining;
    echo fread($fp, $read);
    flush();
  }
  fclose($fp);
  exit;
}

header("Content-Length: $size");
readfile($abs);
?>