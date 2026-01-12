<?php
function json_out(array $data, int $statusCode = 200): void {
  http_response_code($statusCode);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

function base64url_encode(string $s): string {
  return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}
function base64url_decode(string $s): string {
  $b64 = strtr($s, '-_', '+/');
  $pad = strlen($b64) % 4;
  if ($pad) $b64 .= str_repeat('=', 4 - $pad);
  $out = base64_decode($b64, true);
  return ($out === false) ? '' : $out;
}

function normalize_dir_param(string $dir): string {
  $dir = str_replace(["\0", "\\", '..'], ['', '/', ''], $dir);
  $dir = preg_replace('#/+#', '/', $dir);
  $dir = ltrim($dir, '/');
  if ($dir !== '' && !str_ends_with($dir, '/')) $dir .= '/';
  return $dir;
}

function parent_dir(string $dir): string {
  $dir = rtrim($dir, '/');
  if ($dir === '') return '';
  $pos = strrpos($dir, '/');
  if ($pos === false) return '';
  return substr($dir, 0, $pos + 1);
}

function validate_filename(string $name): bool {
  // single segment only (no slashes/backslashes), reject Windows reserved characters
  return ($name !== '' && preg_match('/^[^\\\\\\/:"*?<>|]+$/', $name) === 1);
}

function safe_dirname_for_output(string $name): string {
  $name = preg_replace('/\.[^.]+$/', '', $name);
  $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
  $name = trim($name, '._-');
  return $name ?: 'output';
}

function human_size(?int $bytes): string {
  if ($bytes === null) return '-';
  $units = ['B','KB','MB','GB','TB'];
  $u = 0;
  $val = (float)$bytes;
  while ($val >= 1024 && $u < count($units)-1) { $val /= 1024; $u++; }
  return ($u === 0) ? (int)$val . ' ' . $units[$u] : number_format($val, 2) . ' ' . $units[$u];
}

function is_within_base(string $path, string $base): bool {
  $p = realpath($path);
  $b = realpath($base);
  if ($p === false || $b === false) return false;

  $pN = rtrim(str_replace('/', '\\', $p), "\\") . "\\";
  $bN = rtrim(str_replace('/', '\\', $b), "\\") . "\\";
  return (strtolower($pN) === strtolower($bN)) || (str_starts_with(strtolower($pN), strtolower($bN)));
}

function list_subdirs(string $absDir): array {
  $out = [];
  $scan = @scandir($absDir);
  if ($scan === false) return $out;
  foreach ($scan as $it) {
    if ($it === '.' || $it === '..') continue;
    $p = $absDir . DIRECTORY_SEPARATOR . $it;
    if (is_dir($p)) $out[] = $it;
  }
  sort($out, SORT_NATURAL | SORT_FLAG_CASE);
  return $out;
}

function is_text_sub_codec(string $codec): bool {
  $codec = strtolower($codec);
  return in_array($codec, ['subrip','srt','ass','ssa','webvtt','mov_text','text'], true);
}

function delete_path(string $absPath): bool {
  if (is_dir($absPath)) {
    $targetWin = str_replace('/', '\\', $absPath);
    @exec("cmd /c rd /s /q " . escapeshellarg($targetWin));
    return !file_exists($absPath);
  }
  if (is_file($absPath)) {
    @unlink($absPath);
    return !file_exists($absPath);
  }
  return false;
}

function unique_path(string $dir, string $baseName, string $ext = '', int $max=100): string {
  $baseName = trim($baseName);
  $ext = $ext ? ('.' . ltrim($ext, '.')) : '';
  $candidate = $dir . $baseName . $ext;
  if (!file_exists($candidate)) return $candidate;
  for ($i=1; $i<=$max; $i++) {
    $candidate = $dir . $baseName . "_" . $i . $ext;
    if (!file_exists($candidate)) return $candidate;
  }
  return $dir . $baseName . "_" . time() . $ext;
}
// --- Stream token (AES-256-GCM) ---
// Token payload example: ['dir' => 'seriale/Robin.Hood.2025/', 'exp' => 1700000000, 'ip' => '1.2.3.4']
function make_stream_token(array $payload, string $secret): string {
  if (!function_exists('openssl_encrypt')) return '';
  $key = hash('sha256', $secret, true);
  $iv  = random_bytes(12); // GCM recommended 96-bit IV
  $tag = '';
  $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json === false) return '';
  $cipher = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
  if ($cipher === false || $tag === '') return '';
  return base64url_encode($iv . $tag . $cipher);
}

function read_stream_token(string $token, string $secret): ?array {
  if (!function_exists('openssl_decrypt')) return null;
  $raw = base64url_decode($token);
  if ($raw === '' || strlen($raw) < (12 + 16 + 1)) return null;
  $iv  = substr($raw, 0, 12);
  $tag = substr($raw, 12, 16);
  $cipher = substr($raw, 28);
  $key = hash('sha256', $secret, true);
  $json = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
  if ($json === false) return null;
  $data = json_decode($json, true);
  return is_array($data) ? $data : null;
}

function get_base_url(): string {
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  $scheme = $https ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $script = $_SERVER['SCRIPT_NAME'] ?? '';
  $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
  return $scheme . '://' . $host . ($dir ? $dir : '');
}

function join_path(string $a, string $b): string {
  if ($a === '') return $b;
  if ($b === '') return $a;
  return rtrim($a, "\\/") . DIRECTORY_SEPARATOR . ltrim($b, "\\/");
}

