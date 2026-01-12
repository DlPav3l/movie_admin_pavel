<?php
session_start();
error_reporting(E_ALL);

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';


// Read JSON payload if sent as application/json (some proxies can strip form fields)
$__json_in = [];
$__ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($__ct, 'application/json') !== false) {
  $raw = file_get_contents('php://input');
  if (is_string($raw) && $raw !== '') {
    $tmp = json_decode($raw, true);
    if (is_array($tmp)) $__json_in = $tmp;
  }
}



// --- HTTP helpers (TMDB) ---
function http_get_json(string $url): ?array {
  // Use curl if available
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_CONNECTTIMEOUT => 8,
      CURLOPT_TIMEOUT => 15,
      CURLOPT_USERAGENT => 'HLSAdminPanel/1.0',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) return null;
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
  }

  $ctx = stream_context_create([
    'http' => [
      'method' => 'GET',
      'timeout' => 15,
      'header' => "User-Agent: HLSAdminPanel/1.0\r\n",
    ]
  ]);
  $body = @file_get_contents($url, false, $ctx);
  if ($body === false) return null;
  $data = json_decode($body, true);
  return is_array($data) ? $data : null;
}

function http_get_bin(string $url): ?string {
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_CONNECTTIMEOUT => 8,
      CURLOPT_TIMEOUT => 20,
      CURLOPT_USERAGENT => 'HLSAdminPanel/1.0',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) return null;
    return $body;
  }

  $ctx = stream_context_create([
    'http' => [
      'method' => 'GET',
      'timeout' => 20,
      'header' => "User-Agent: HLSAdminPanel/1.0\r\n",
    ]
  ]);
  $body = @file_get_contents($url, false, $ctx);
  return ($body === false) ? null : $body;
}

function parse_title_from_folder(string $folderName): array {
  $raw = $folderName;

  // normalize separators
  $s = str_replace(['.', '_'], ' ', $raw);
  $s = preg_replace('/\s+/', ' ', $s);

  // remove bracket groups
  $s = preg_replace('/\[[^\]]*\]|\([^\)]*\)|\{[^\}]*\}/', ' ', $s);

  // extract year (last occurrence)
  $year = null;
  if (preg_match_all('/\b(19|20)\d{2}\b/', $s, $m) && !empty($m[0])) {
    $year = (int)end($m[0]);
    $s = preg_replace('/\b' . $year . '\\b/', ' ', $s, 1);
  }

  // remove common release tags
  $tags = [
    '1080p','720p','2160p','4k','hdr','hdrip','webrip','web-dl','webdl','bluray','brrip','dvdrip',
    'x264','x265','h264','h265','hevc','aac','dts','ddp','atmos','proper','repack','extended','remux',
    'multi','dubbed','subbed'
  ];
  foreach ($tags as $t) {
    $s = preg_replace('/\b' . preg_quote($t, '/') . '\\b/i', ' ', $s);
  }
$s = preg_replace('/\s+/', ' ', $s);
  $s = trim($s);

  return ['title' => $s, 'year' => $year];
}


if (!isset($_SESSION['logged'])) {
  json_out(['error' => 'not_logged_in'], 401);
}

// Resolve current dir from request (same as index)
$currentDir = normalize_dir_param((string)($_GET['dir'] ?? ''));
$baseResolved = realpath($rootPath);
if ($baseResolved === false || !is_dir($baseResolved)) json_out(['error' => 'bad_root'], 500);

$resolved = realpath($rootPath . $currentDir);
if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) {
  $currentDir = '';
  $resolved = $baseResolved;
}
$fullPath = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR;

// Progress polling
if (isset($_GET['check_log'])) {
  $logName = basename((string)$_GET['check_log']);
  $total = (int)($_GET['total'] ?? 0);

  if (!preg_match('/^job_\d+_[A-Za-z0-9\-_]+\.txt$/', $logName)) json_out(['error' => 'invalid_log'], 400);

  $log = __DIR__ . DIRECTORY_SEPARATOR . $logName;
  if (!file_exists($log)) json_out(['error' => 'not_found'], 404);

  $content = '';
  $fp = @fopen($log, 'rb');
  if ($fp) {
    while (!feof($fp)) $content .= fread($fp, 8192);
    fclose($fp);
  }

  if (preg_match_all('/out_time_ms=(\d+)/', $content, $matches)) {
    $lastMicro = end($matches[1]);
    $currentSeconds = ((float)$lastMicro) / 1000000.0;
    $percent = ($total > 0) ? ($currentSeconds / $total) * 100.0 : 0.5;
    if ($percent > 100.0) $percent = 100.0;
    if ($percent < 0.0) $percent = 0.0;

    $finished = (strpos($content, 'progress=end') !== false);
    json_out(['percent' => round($percent, 2), 'finished' => $finished]);
  }
  json_out(['percent' => 0.1, 'finished' => false]);
}

// All other API actions are POST JSON or form-data
$action = trim((string)($_POST['action'] ?? ($_GET['action'] ?? ($__json_in['action'] ?? ''))));
if ($action === '') json_out(['error' => 'missing_action'], 400);



// Disk status for rootPath
if ($action === 'disk_status') {
  // Prefer real path if possible
  $p = $rootPath;
  $pReal = @realpath($p);
  if ($pReal !== false) $p = $pReal;

  // On Windows, disk_* can be picky — use drive root when available (e.g., F:\)
  $drive = '';
  if (preg_match('/^([A-Za-z]):/', $p, $mm)) {
    $drive = strtoupper($mm[1]) . ':';
    $p = $drive . DIRECTORY_SEPARATOR;
  }

  // If path still not valid, fallback to rootPath as-is
  $total = @disk_total_space($p);
  $free  = @disk_free_space($p);

  if ($total === false || $free === false || $total <= 0) {
    // one last fallback: try again with rootPath directory (in case of network paths)
    $total2 = @disk_total_space($rootPath);
    $free2  = @disk_free_space($rootPath);
    if ($total2 !== false && $free2 !== false && $total2 > 0) {
      $total = $total2; $free = $free2;
      $p = $rootPath;
      if ($drive === '' && preg_match('/^([A-Za-z]):/', $rootPath, $mm2)) $drive = strtoupper($mm2[1]) . ':';
    } else {
      json_out(['error' => 'disk_unavailable', 'path' => $p, 'rootPath' => $rootPath], 500);
    }
  }

  $used = $total - $free;
  $usedPct = ($used / $total) * 100.0;
  $freePct = ($free / $total) * 100.0;

  json_out([
    'status' => 'success',
    'drive'  => $drive,
    'path'   => $p,
    'rootPath' => $rootPath,
    'total'  => (int)$total,
    'free'   => (int)$free,
    'used'   => (int)$used,
    'used_percent' => round($usedPct, 2),
    'free_percent' => round($freePct, 2),
  ]);
}


// Delete finished job log (user clicks X)
if ($action === 'delete_job') {
  $log = basename((string)($_POST['log'] ?? ''));
  if (!preg_match('/^job_\d+_[A-Za-z0-9\-_]+\.txt$/', $log)) json_out(['error' => 'invalid_log'], 400);
  $path = __DIR__ . DIRECTORY_SEPARATOR . $log;
  if (!file_exists($path)) json_out(['error' => 'not_found'], 404);

  @clearstatcache(true, $path);
  $ok = @unlink($path);
  if (!$ok && file_exists($path)) json_out(['error' => 'delete_failed'], 500);

  json_out(['status' => 'success']);
}


// Make time-limited tokenized HLS URL for a playlist inside the current dir
if ($action === 'make_hls_token') {
  global $STREAM_TOKEN_SECRET, $STREAM_TOKEN_TTL_SECONDS, $STREAM_TOKEN_BIND_IP;

  if (empty($STREAM_TOKEN_SECRET) || $STREAM_TOKEN_SECRET === 'CHANGE_ME_to_a_long_random_string_32+chars') {
    json_out(['error' => 'token_secret_missing'], 500);
  }

  $dir = normalize_dir_param((string)($_POST['dir'] ?? ($_GET['dir'] ?? '')));
  $file = trim((string)($_POST['file'] ?? ''));

  if ($file === '' || !preg_match('/\.m3u8$/i', $file)) json_out(['error' => 'bad_file'], 400);

  $baseResolved = realpath($rootPath);
  if ($baseResolved === false) json_out(['error' => 'base_missing'], 500);

  $folderAbs = realpath($rootPath . $dir);
  if ($folderAbs === false || !is_dir($folderAbs) || !is_within_base($folderAbs, $baseResolved)) json_out(['error' => 'forbidden'], 403);

  $playlistAbs = realpath($folderAbs . DIRECTORY_SEPARATOR . $file);
  if ($playlistAbs === false || !is_file($playlistAbs) || !is_within_base($playlistAbs, $folderAbs)) json_out(['error' => 'not_found'], 404);

  $ttl = (int)($STREAM_TOKEN_TTL_SECONDS ?? 3600);
  if ($ttl <= 0) $ttl = 3600;

  $payload = [
    'dir' => $dir,
    'exp' => time() + $ttl,
  ];
  if (!empty($STREAM_TOKEN_BIND_IP)) $payload['ip'] = (string)($_SERVER['REMOTE_ADDR'] ?? '');

  $t = make_stream_token($payload, $STREAM_TOKEN_SECRET);
  if ($t === '') json_out(['error' => 'token_failed'], 500);

  $relUrl = 'stream.php?t=' . rawurlencode($t) . '&f=' . rawurlencode($file);
  $absUrl = get_base_url() . '/' . $relUrl;
  $relWatch = 'watch.php?t=' . rawurlencode($t) . '&f=' . rawurlencode($file);
  $absWatch = get_base_url() . '/' . $relWatch;

  json_out(['status' => 'success', 'token' => $t, 'expires' => $payload['exp'], 'url' => $relUrl, 'abs_url' => $absUrl, 'watch_url' => $relWatch, 'abs_watch_url' => $absWatch]);
}



// Upload subs (.srt) and convert to ro.vtt in current folder
if ($action === 'upload_subs') {
  if (!isset($_FILES['file'])) json_out(['error' => 'missing_file'], 400);
  $f = $_FILES['file'];

  if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) json_out(['error' => 'upload_error'], 400);
  $orig = (string)($f['name'] ?? '');
  $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
  if ($ext !== 'srt') json_out(['error' => 'only_srt_allowed'], 400);

  // Validate destination folder
  $destAbs = realpath($rootPath . $currentDir);
  if ($destAbs === false || !is_dir($destAbs) || !is_within_base($destAbs, $baseResolved)) json_out(['error' => 'invalid_dest'], 400);
  $destAbs = rtrim($destAbs, "\\/") . DIRECTORY_SEPARATOR;

  // Temp upload
  $tmpDir = __DIR__ . DIRECTORY_SEPARATOR . 'tmp_uploads' . DIRECTORY_SEPARATOR;
  if (!is_dir($tmpDir) && !mkdir($tmpDir, 0777, true)) json_out(['error' => 'mkdir_failed'], 500);

  $tmpFile = $tmpDir . 'upload_' . time() . '_' . bin2hex(random_bytes(6)) . '.srt';
  if (!move_uploaded_file($f['tmp_name'], $tmpFile)) json_out(['error' => 'move_failed'], 500);

  $outFile = $destAbs . 'ro.vtt';

  // Convert using ffmpeg
  $ff = $ffmpegPath;
  $cmd = "\"$ff\" -y -hide_banner -i \"$tmpFile\" -f webvtt \"$outFile\" 2>&1";
  $out = [];
  $code = 0;
  exec($cmd, $out, $code);

  @unlink($tmpFile);

  if ($code !== 0 || !is_file($outFile)) {
    json_out(['error' => 'ffmpeg_failed', 'ffmpeg_output' => implode("\n", $out)], 500);
  }

  json_out(['status' => 'success', 'output_file' => 'ro.vtt']);
}



// Read a .vtt file from current folder (for editor)
if ($action === 'read_vtt') {
  $file = basename((string)($_POST['file'] ?? ''));
  if ($file === '' || !validate_filename($file)) json_out(['error' => 'invalid_file'], 400);
  if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'vtt') json_out(['error' => 'only_vtt_allowed'], 400);

  $abs = $fullPath . $file;
  if (!is_file($abs) || !is_within_base(realpath($abs) ?: $abs, $baseResolved)) json_out(['error' => 'not_found'], 404);

  $size = @filesize($abs);
  if ($size !== false && $size > 5 * 1024 * 1024) json_out(['error' => 'too_large'], 400);

  $content = @file_get_contents($abs);
  if ($content === false) json_out(['error' => 'read_failed'], 500);

  json_out(['status' => 'success', 'file' => $file, 'content' => $content, 'mtime' => @filemtime($abs)]);
}



// Save a .vtt file in current folder (overwrite)
if ($action === 'save_vtt') {
  $file = basename((string)($_POST['file'] ?? ''));
  $content = (string)($_POST['content'] ?? '');

  if ($file === '' || !validate_filename($file)) json_out(['error' => 'invalid_file'], 400);
  if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'vtt') json_out(['error' => 'only_vtt_allowed'], 400);

  $abs = $fullPath . $file;

  // Ensure parent is within base (abs may not exist if creating new)
  if (!is_within_base($fullPath, $baseResolved)) json_out(['error' => 'forbidden'], 403);

  // Basic sanity: must start with WEBVTT
  if (stripos(ltrim($content), 'WEBVTT') !== 0) {
    // not fatal, but keep it strict so we don't save junk by mistake
    json_out(['error' => 'missing_webvtt_header'], 400);
  }

  $tmp = $abs . '.tmp_' . bin2hex(random_bytes(6));
  $ok = @file_put_contents($tmp, $content, LOCK_EX);
  if ($ok === false) json_out(['error' => 'write_failed'], 500);

  // Replace atomically-ish
  if (file_exists($abs)) @unlink($abs);
  if (!@rename($tmp, $abs)) {
    // fallback
    $copy = @copy($tmp, $abs);
    @unlink($tmp);
    if (!$copy) json_out(['error' => 'rename_failed'], 500);
  }

  json_out(['status' => 'success', 'file' => $file, 'mtime' => @filemtime($abs)]);
}



// Read info.json from a folder (for hover card)
if ($action === 'read_info') {
  $dir = normalize_dir_param((string)($_POST['dir'] ?? ($_GET['dir'] ?? '')));
  $baseResolved = realpath($rootPath);
  if ($baseResolved === false) json_out(['error' => 'base_missing'], 500);

  $resolved = realpath($rootPath . $dir);
  if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) json_out(['error' => 'forbidden'], 403);

  $abs = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR . 'info.json';
  if (!is_file($abs)) json_out(['error' => 'no_info'], 404);

  $raw = @file_get_contents($abs);
  if ($raw === false) json_out(['error' => 'read_failed'], 500);

  $data = json_decode($raw, true);
  if (!is_array($data)) json_out(['error' => 'invalid_json'], 400);

  json_out(['status' => 'success', 'info' => $data]);
}

// Create/overwrite info.json in a folder (manual)
if ($action === 'create_info') {
  $dir = normalize_dir_param((string)($_POST['dir'] ?? ($_GET['dir'] ?? '')));
  $baseResolved = realpath($rootPath);
  if ($baseResolved === false) json_out(['error' => 'base_missing'], 500);

  $resolved = realpath($rootPath . $dir);
  if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) json_out(['error' => 'forbidden'], 403);
  $folderAbs = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR;

  $titleRo = trim((string)($_POST['title_ro'] ?? ($_POST['title'] ?? '')));
  $titleOriginal = trim((string)($_POST['title_original'] ?? ''));
  $title = $titleRo;
  $year = (string)($_POST['year'] ?? '');
  $genres = trim((string)($_POST['genres'] ?? ''));
  $release = trim((string)($_POST['release_date'] ?? ''));
  $imdb = trim((string)($_POST['imdb_id'] ?? ''));
  $tmdb = (string)($_POST['tmdb_id'] ?? '');
  $overview = trim((string)($_POST['overview'] ?? ''));
  $type = (string)($_POST['type'] ?? 'movie');

  if ($titleRo === '') json_out(['error' => 'missing_title'], 400);
  if (!in_array($type, ['movie','series'], true)) $type = 'movie';

  $posterFileName = null;
  $posterKeep = trim((string)($_POST['poster_keep'] ?? ''));

  // optional poster upload
  if (!empty($_FILES['poster']) && isset($_FILES['poster']['tmp_name']) && $_FILES['poster']['error'] === UPLOAD_ERR_OK) {
    $tmp = $_FILES['poster']['tmp_name'];
    $name = (string)($_FILES['poster']['name'] ?? 'poster.jpg');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','webp'], true)) $ext = 'jpg';

    $posterFileName = 'poster.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    $dst = $folderAbs . $posterFileName;
    if (!move_uploaded_file($tmp, $dst)) json_out(['error' => 'poster_save_failed'], 500);
  }

  $payload = [
    'type' => $type,
    'title' => $titleRo,
    'title_ro' => $titleRo,
  ];
  if ($titleOriginal !== '') $payload['title_original'] = $titleOriginal;
  if ($year !== '' && is_numeric($year)) $payload['year'] = (int)$year;
  if ($genres !== '') $payload['genres'] = array_values(array_filter(array_map('trim', explode(',', $genres)), fn($x) => $x !== ''));
  if ($release !== '') $payload['release_date'] = $release;
  if ($imdb !== '') $payload['imdb_id'] = $imdb;
  if ($tmdb !== '' && is_numeric($tmdb)) $payload['tmdb_id'] = (int)$tmdb;
  if ($overview !== '') $payload['overview'] = $overview;
  if ($posterFileName) $payload['poster'] = $posterFileName;
  else if ($posterKeep !== '') $payload['poster'] = $posterKeep;

  $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json === false) json_out(['error' => 'json_encode_failed'], 500);

  $tmpFile = $folderAbs . 'info.json.tmp_' . bin2hex(random_bytes(4));
  if (@file_put_contents($tmpFile, $json, LOCK_EX) === false) json_out(['error' => 'write_failed'], 500);
  @rename($tmpFile, $folderAbs . 'info.json');

  json_out(['status' => 'success']);
}

// Fetch metadata from TMDB based on folder name, download poster, create info.json
if ($action === 'fetch_metadata') {
  global $TMDB_API_KEY;
  if (empty($TMDB_API_KEY)) json_out(['error' => 'tmdb_key_missing'], 400);

  $dir = normalize_dir_param((string)($_POST['dir'] ?? ($_GET['dir'] ?? '')));
  $type = (string)($_POST['type'] ?? 'movie');
  if (!in_array($type, ['movie','series'], true)) $type = 'movie';

  $baseResolved = realpath($rootPath);
  if ($baseResolved === false) json_out(['error' => 'base_missing'], 500);

  $resolved = realpath($rootPath . $dir);
  if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) json_out(['error' => 'forbidden'], 403);
  $folderAbs = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR;

  $trim = rtrim($dir, '/');
  $seg = ($trim === '') ? '' : basename($trim);
  if ($seg === '') json_out(['error' => 'invalid_dir'], 400);

  $parsed = parse_title_from_folder($seg);
  $qTitle = $parsed['title'] ?: $seg;
  $qYear = $parsed['year'];

  $apiBase = 'https://api.themoviedb.org/3';
  $searchPath = ($type === 'series') ? '/search/tv' : '/search/movie';

  $params = [
    'api_key' => $TMDB_API_KEY,
    'query' => $qTitle,
    'language' => 'en-US',
    'include_adult' => 'false',
  ];
  if ($qYear) {
    if ($type === 'series') $params['first_air_date_year'] = (string)$qYear;
    else $params['year'] = (string)$qYear;
  }

  $url = $apiBase . $searchPath . '?' . http_build_query($params);
  $search = http_get_json($url);
  if (!is_array($search) || empty($search['results'])) json_out(['error' => 'tmdb_not_found', 'query' => $qTitle], 404);

  $results = $search['results'];
  $pick = $results[0];

  if ($qYear) {
    foreach ($results as $r) {
      $d = ($type === 'series') ? ($r['first_air_date'] ?? '') : ($r['release_date'] ?? '');
      if (is_string($d) && str_starts_with($d, (string)$qYear)) { $pick = $r; break; }
    }
  }

  $tmdbId = (int)($pick['id'] ?? 0);
  if ($tmdbId <= 0) json_out(['error' => 'tmdb_invalid'], 500);

  // Fetch details in RO, fallback to EN for overview if missing
  $detailPath = ($type === 'series') ? ('/tv/' . $tmdbId) : ('/movie/' . $tmdbId);

  $detailRoUrl = $apiBase . $detailPath . '?' . http_build_query([
    'api_key' => $TMDB_API_KEY,
    'language' => 'ro-RO',
    'append_to_response' => 'external_ids'
  ]);
  $detailRo = http_get_json($detailRoUrl);
  if (!is_array($detailRo)) json_out(['error' => 'tmdb_detail_failed'], 500);

  $detailEn = null;

  $titleRo = ($type === 'series') ? (string)($detailRo['name'] ?? '') : (string)($detailRo['title'] ?? '');
  $titleOriginal = ($type === 'series') ? (string)($detailRo['original_name'] ?? '') : (string)($detailRo['original_title'] ?? '');

  $release = ($type === 'series') ? (string)($detailRo['first_air_date'] ?? '') : (string)($detailRo['release_date'] ?? '');
  $overview = (string)($detailRo['overview'] ?? '');
  $overviewLang = 'ro';

  if (trim($overview) === '') {
    $detailEnUrl = $apiBase . $detailPath . '?' . http_build_query([
      'api_key' => $TMDB_API_KEY,
      'language' => 'en-US',
      'append_to_response' => 'external_ids'
    ]);
    $detailEn = http_get_json($detailEnUrl);
    if (is_array($detailEn)) {
      $overview = (string)($detailEn['overview'] ?? '');
      if (trim($overview) !== '') $overviewLang = 'en';
      if ($titleRo === '') $titleRo = ($type === 'series') ? (string)($detailEn['name'] ?? $qTitle) : (string)($detailEn['title'] ?? $qTitle);
      if ($titleOriginal === '') $titleOriginal = ($type === 'series') ? (string)($detailEn['original_name'] ?? '') : (string)($detailEn['original_title'] ?? '');
      if ($release === '') $release = ($type === 'series') ? (string)($detailEn['first_air_date'] ?? '') : (string)($detailEn['release_date'] ?? '');
    }
  }

  if ($titleRo === '') $titleRo = $qTitle;

  $genres = [];
  if (!empty($detailRo['genres']) && is_array($detailRo['genres'])) {
    foreach ($detailRo['genres'] as $g) {
      if (is_array($g) && !empty($g['name'])) $genres[] = (string)$g['name'];
    }
  }
  if (empty($genres) && $detailEn && !empty($detailEn['genres']) && is_array($detailEn['genres'])) {
    foreach ($detailEn['genres'] as $g) {
      if (is_array($g) && !empty($g['name'])) $genres[] = (string)$g['name'];
    }
  }

  $imdbId = '';
  if ($type === 'series') $imdbId = (string)($detailRo['external_ids']['imdb_id'] ?? '');
  else $imdbId = (string)($detailRo['imdb_id'] ?? '');

  // poster download
  $posterFile = null;
  $posterPath = (string)($detailRo['poster_path'] ?? '');
  if ($posterPath !== '') {
    $imgUrl = 'https://image.tmdb.org/t/p/w500' . $posterPath;
    $bin = http_get_bin($imgUrl);
    if ($bin !== null && strlen($bin) > 1000) {
      $posterFile = 'poster.jpg';
      @file_put_contents($folderAbs . $posterFile, $bin, LOCK_EX);
    }
  }

  $yearOut = null;
  if ($release !== '' && preg_match('/^(\\d{4})-/', $release, $mY)) $yearOut = (int)$mY[1];

  $payload = [
    'type' => $type,
    'title' => $titleRo,
    'title_ro' => $titleRo,
    'title_original' => $titleOriginal,
    'tmdb_id' => $tmdbId,
  ];
  if ($yearOut) $payload['year'] = $yearOut;
  if (!empty($genres)) $payload['genres'] = $genres;
  if ($release !== '') $payload['release_date'] = $release;
  if ($imdbId !== '') $payload['imdb_id'] = $imdbId;
  if (trim($overview) !== '') $payload['overview'] = $overview;
  $payload['overview_lang'] = $overviewLang;
  if ($posterFile) $payload['poster'] = $posterFile;

  $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json === false) json_out(['error' => 'json_encode_failed'], 500);

  $tmpFile = $folderAbs . 'info.json.tmp_' . bin2hex(random_bytes(4));
  if (@file_put_contents($tmpFile, $json, LOCK_EX) === false) json_out(['error' => 'write_failed'], 500);
  @rename($tmpFile, $folderAbs . 'info.json');

  json_out(['status' => 'success', 'info' => $payload]);
}


// Create folder
if ($action === 'create_folder') {
  $name = (string)($_POST['name'] ?? '');
  if (!validate_filename($name)) json_out(['error' => 'invalid_name'], 400);
  $dst = $fullPath . $name;
  if (file_exists($dst)) json_out(['error' => 'exists'], 409);
  if (!mkdir($dst, 0777, true)) json_out(['error' => 'mkdir_failed'], 500);
  json_out(['status' => 'success']);
}

// Rename
if ($action === 'rename_item') {
  $item = (string)($_POST['item'] ?? '');
  $new  = (string)($_POST['new_name'] ?? '');
  if (!validate_filename($item) || !validate_filename($new)) json_out(['error' => 'invalid_name'], 400);

  $src = $fullPath . $item;
  $dst = $fullPath . $new;

  if (!file_exists($src)) json_out(['error' => 'not_found'], 404);
  if (file_exists($dst)) json_out(['error' => 'exists'], 409);
  if (!is_within_base($src, $baseResolved)) json_out(['error' => 'forbidden'], 403);
  // $dst may not exist yet; validate parent dir instead
  if (!is_within_base(dirname($dst), $baseResolved)) json_out(['error' => 'forbidden'], 403);

  if (!@rename($src, $dst)) json_out(['error' => 'rename_failed'], 500);
  json_out(['status' => 'success']);
}

// Move single
if ($action === 'move_item') {
  $item = (string)($_POST['item'] ?? '');
  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? ''));

  if (!validate_filename($item)) json_out(['error' => 'invalid_name'], 400);

  $src = $fullPath . $item;
  if (!file_exists($src)) json_out(['error' => 'not_found'], 404);
  if (!is_within_base($src, $baseResolved)) json_out(['error' => 'forbidden'], 403);

  $destAbs = realpath($rootPath . $destRel);
  if ($destAbs === false || !is_dir($destAbs) || !is_within_base($destAbs, $baseResolved)) json_out(['error' => 'invalid_dest'], 400);
  $destAbs = rtrim($destAbs, "\\/") . DIRECTORY_SEPARATOR;

  $dst = $destAbs . $item;
  if (file_exists($dst)) json_out(['error' => 'exists'], 409);

  if (!@rename($src, $dst)) json_out(['error' => 'move_failed'], 500);
  json_out(['status' => 'success']);
}

// Delete single
if ($action === 'delete_item') {
  $item = (string)($_POST['item'] ?? '');
  if (!validate_filename($item)) json_out(['error' => 'invalid_name'], 400);

  $target = $fullPath . $item;
  if (!file_exists($target)) json_out(['error' => 'not_found'], 404);
  if (!is_within_base($target, $baseResolved)) json_out(['error' => 'forbidden'], 403);

  if (!delete_path($target)) json_out(['error' => 'delete_failed'], 500);
  json_out(['status' => 'success']);
}

// Bulk delete
if ($action === 'bulk_delete') {
  $items = $_POST['items'] ?? [];
  if (!is_array($items) || count($items) === 0) json_out(['error' => 'empty'], 400);

  $deleted = [];
  $failed = [];

  foreach ($items as $it) {
    $it = (string)$it;
    if (!validate_filename($it)) { $failed[] = ['item' => $it, 'error' => 'invalid_name']; continue; }
    $target = $fullPath . $it;
    if (!file_exists($target)) { $failed[] = ['item' => $it, 'error' => 'not_found']; continue; }
    if (!is_within_base($target, $baseResolved)) { $failed[] = ['item' => $it, 'error' => 'forbidden']; continue; }
    if (!delete_path($target)) { $failed[] = ['item' => $it, 'error' => 'delete_failed']; continue; }
    $deleted[] = $it;
  }

  json_out(['status' => 'success', 'deleted' => $deleted, 'failed' => $failed]);
}

// Bulk move
if ($action === 'bulk_move') {
  $items = $_POST['items'] ?? [];
  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? ''));
  if (!is_array($items) || count($items) === 0) json_out(['error' => 'empty'], 400);

  $destAbs = realpath($rootPath . $destRel);
  if ($destAbs === false || !is_dir($destAbs) || !is_within_base($destAbs, $baseResolved)) json_out(['error' => 'invalid_dest'], 400);
  $destAbs = rtrim($destAbs, "\\/") . DIRECTORY_SEPARATOR;

  $moved = [];
  $failed = [];

  foreach ($items as $it) {
    $it = (string)$it;
    if (!validate_filename($it)) { $failed[] = ['item' => $it, 'error' => 'invalid_name']; continue; }
    $src = $fullPath . $it;
    if (!file_exists($src)) { $failed[] = ['item' => $it, 'error' => 'not_found']; continue; }
    if (!is_within_base($src, $baseResolved)) { $failed[] = ['item' => $it, 'error' => 'forbidden']; continue; }

    $dst = $destAbs . $it;
    if (file_exists($dst)) { $failed[] = ['item' => $it, 'error' => 'exists']; continue; }

    if (!@rename($src, $dst)) { $failed[] = ['item' => $it, 'error' => 'move_failed']; continue; }
    $moved[] = $it;
  }

  json_out(['status' => 'success', 'moved' => $moved, 'failed' => $failed, 'dest_dir' => $destRel]);
}

// HLS conversion
if ($action === 'start_convert') {
  $file = (string)($_POST['file'] ?? '');

  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? $currentDir));
  $outName = (string)($_POST['out_name'] ?? '');
  $outName = trim($outName);

  if (!validate_filename($file)) json_out(['error' => 'invalid_filename'], 400);

  $inputFile = $fullPath . $file;
  if (!is_file($inputFile) || !is_within_base($inputFile, $baseResolved)) json_out(['error' => 'not_found'], 404);

  if ($outName === '') {
    $outDirName = safe_dirname_for_output($file) . "_hls";
  } else {
    if (!validate_filename($outName)) json_out(['error' => 'invalid_out_name'], 400);
    $outDirName = $outName;
  }

  $destAbs = realpath($rootPath . $destRel);
  if ($destAbs === false || !is_dir($destAbs) || !is_within_base($destAbs, $baseResolved)) json_out(['error' => 'invalid_dest'], 400);
  $destAbs = rtrim($destAbs, "\\/") . DIRECTORY_SEPARATOR;

  $outputDir = unique_path($destAbs, $outDirName, '', 100) . DIRECTORY_SEPARATOR;
  if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true)) json_out(['error' => 'mkdir_failed'], 500);

  // duration (best effort)
  $totalSeconds = 0;
  $o = [];
  @exec("\"$ffmpegPath\" -i \"$inputFile\" 2>&1", $o);
  $outputStr = implode("\n", $o);
  if (preg_match("/Duration:\s*(\d+):(\d+):(\d+)/", $outputStr, $m)) {
    $totalSeconds = ((int)$m[1] * 3600) + ((int)$m[2] * 60) + (int)$m[3];
  }

  $safeName = base64url_encode($file);
  $finalLogName = "job_" . $totalSeconds . "_" . $safeName . ".txt";
  $finalLogFile = __DIR__ . DIRECTORY_SEPARATOR . $finalLogName;

  $cmd = "cmd /c start \"HLS: " . $file . "\" \"" . $ffmpegPath . "\" " .
    "-progress \"" . $finalLogFile . "\" " .
    "-hide_banner -y -fflags +genpts -avoid_negative_ts make_zero -i \"" . $inputFile . "\" " .
    "-map 0:v:0 -map 0:a:0? " .
    "-vf \"setpts=PTS-STARTPTS\" " .
    "-af \"asetpts=PTS-STARTPTS\" " .
    "-c:v h264_nvenc -preset fast -profile:v main -level 4.0 -pix_fmt yuv420p " .
    "-rc vbr -b:v 5000k -maxrate 5350k -bufsize 7500k " .
    "-g 150 -keyint_min 150 -sc_threshold 0 " .
    "-force_key_frames \"expr:gte(t,n_forced*6)\" " .
    "-c:a aac -b:a 160k -ac 2 -ar 48000 " .
    "-muxdelay 0 -muxpreload 0 " .
    "-f hls -hls_time 6 -hls_list_size 0 -hls_playlist_type vod " .
    "-hls_flags independent_segments " .
    "-hls_segment_filename \"" . $outputDir . "seg_%05d.ts\" " .
    "\"" . $outputDir . "index.m3u8\"";

  try {
    $WshShell = new COM("WScript.Shell");
    $WshShell->Run($cmd, 1, false);
    json_out(['status' => 'success', 'job' => ['log' => $finalLogName, 'total' => $totalSeconds, 'name' => $file], 'output_folder' => basename(rtrim($outputDir, DIRECTORY_SEPARATOR))]);
  } catch (Exception $e) {
    json_out(['error' => $e->getMessage()], 500);
  }
}



// List TS segments in a folder (pagination) - used by collapsed TS group UI
if ($action === 'list_segments') {
  $dir = normalize_dir_param((string)($_POST['dir'] ?? $currentDir));
  $offset = isset($_POST['offset']) ? max(0, (int)$_POST['offset']) : 0;
  $limit = isset($_POST['limit']) ? min(500, max(1, (int)$_POST['limit'])) : 50;

  $abs = realpath($rootPath . $dir);
  if ($abs === false || !is_dir($abs) || !is_within_base($abs, $baseResolved)) json_out(['error' => 'invalid_dir'], 400);

  $scan = @scandir($abs);
  $files = [];
  if ($scan !== false) {
    foreach ($scan as $it) {
      if ($it === '.' || $it === '..') continue;
      $p = $abs . DIRECTORY_SEPARATOR . $it;
      if (is_file($p) && strtolower(pathinfo($it, PATHINFO_EXTENSION)) === 'ts') $files[] = $it;
    }
  }

  $total = count($files);
  $slice = array_slice($files, $offset, $limit);

  $out = [];
  foreach ($slice as $name) {
    $p = $abs . DIRECTORY_SEPARATOR . $name;
    $out[] = ['name' => $name, 'size' => @filesize($p), 'mtime' => @filemtime($p)];
  }

  json_out(['status' => 'success', 'dir' => $dir, 'total' => $total, 'offset' => $offset, 'limit' => $limit, 'items' => $out]);
}

// List VTT files in current folder (for player auto-load)
if ($action === 'list_vtt') {
  $dir = normalize_dir_param((string)($_POST['dir'] ?? $currentDir));
  $abs = realpath($rootPath . $dir);
  if ($abs === false || !is_dir($abs) || !is_within_base($abs, $baseResolved)) json_out(['error' => 'invalid_dir'], 400);

  $vtts = [];
  foreach (glob($abs . DIRECTORY_SEPARATOR . '*.vtt') ?: [] as $p) {
    $bn = basename($p);
    if ($bn !== '' && is_file($p)) $vtts[] = $bn;
  }
  sort($vtts, SORT_NATURAL | SORT_FLAG_CASE);
  json_out(['status' => 'success', 'dir' => $dir, 'vtts' => $vtts]);
}

// Subs list
if ($action === 'list_subs') {
  $file = (string)($_POST['file'] ?? '');

  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? $currentDir));
  $outName = (string)($_POST['out_name'] ?? '');
  $outName = trim($outName);

  if (!validate_filename($file)) json_out(['error' => 'invalid_filename'], 400);

  $inputFile = $fullPath . $file;
  if (!is_file($inputFile) || !is_within_base($inputFile, $baseResolved)) json_out(['error' => 'not_found'], 404);
  if (!is_file($ffprobePath)) json_out(['error' => 'ffprobe_not_found', 'ffprobePath' => $ffprobePath], 500);

  $cmd = "\"$ffprobePath\" -v error -select_streams s -show_entries stream=index,codec_name:stream_tags=language,title:stream_disposition=default,forced -of json \"$inputFile\"";
  $out = shell_exec($cmd);
  if ($out === null || trim($out) === '') json_out(['error' => 'ffprobe_failed'], 500);

  $data = json_decode($out, true);
  if (!is_array($data)) json_out(['error' => 'ffprobe_parse_failed'], 500);

  $subs = [];
  $streams = $data['streams'] ?? [];
  $subOrder = 0;

  foreach ($streams as $st) {
    $codec = (string)($st['codec_name'] ?? '');
    $tags = $st['tags'] ?? [];
    $disp = $st['disposition'] ?? [];

    $subs[] = [
      'sub_id' => $subOrder,
      'codec' => $codec,
      'language' => (string)($tags['language'] ?? ''),
      'title' => (string)($tags['title'] ?? ''),
      'default' => !empty($disp['default']),
      'forced' => !empty($disp['forced']),
      'vtt_ok' => is_text_sub_codec($codec),
    ];
    $subOrder++;
  }

  json_out(['status' => 'success', 'file' => $file, 'subs' => $subs]);
}

// Subs extract to VTT
if ($action === 'extract_sub') {
  $file = (string)($_POST['file'] ?? '');

  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? $currentDir));
  $outName = (string)($_POST['out_name'] ?? '');
  $outName = trim($outName);

  $subId = isset($_POST['sub_id']) ? (int)$_POST['sub_id'] : -1;

  $destRel = normalize_dir_param((string)($_POST['dest_dir'] ?? $currentDir));
  $outName = trim((string)($_POST['out_name'] ?? ''));

  if (!validate_filename($file)) json_out(['error' => 'invalid_filename'], 400);
  if ($subId < 0 || $subId > 500) json_out(['error' => 'invalid_sub_id'], 400);

  $inputFile = $fullPath . $file;
  if (!is_file($inputFile) || !is_within_base($inputFile, $baseResolved)) json_out(['error' => 'not_found'], 404);
  if (!is_file($ffprobePath)) json_out(['error' => 'ffprobe_not_found', 'ffprobePath' => $ffprobePath], 500);

  // Re-probe to validate codec
  $cmdProbe = "\"$ffprobePath\" -v error -select_streams s -show_entries stream=codec_name:stream_tags=language,title -of json \"$inputFile\"";
  $outProbe = shell_exec($cmdProbe);
  $data = json_decode((string)$outProbe, true);
  $streams = $data['streams'] ?? [];
  if (!is_array($streams) || !isset($streams[$subId])) json_out(['error' => 'sub_not_found'], 404);

  $codec = (string)($streams[$subId]['codec_name'] ?? '');
  if (!is_text_sub_codec($codec)) {
    json_out(['error' => 'cannot_convert_to_vtt', 'codec' => $codec, 'message' => 'Subtitrare imagine/nesuportată. Pentru VTT ai nevoie de subtitrări text.'], 400);
  }

  $tags = $streams[$subId]['tags'] ?? [];
  $lang  = (string)($tags['language'] ?? '');
  $title = (string)($tags['title'] ?? '');

  $baseName = safe_dirname_for_output($file);
  $destAbs = realpath($rootPath . $destRel);
  if ($destAbs === false || !is_dir($destAbs) || !is_within_base($destAbs, $baseResolved)) json_out(['error' => 'invalid_dest'], 400);
  $destAbs = rtrim($destAbs, "\\/") . DIRECTORY_SEPARATOR;

  $langSafe  = $lang ? preg_replace('/[^A-Za-z0-9]+/', '', $lang) : 'und';
  $titleSafe = $title ? preg_replace('/[^A-Za-z0-9._-]+/', '_', $title) : '';
  $titlePart = $titleSafe ? ("_" . $titleSafe) : '';

  $defaultName = $baseName . "_s" . $subId . "_" . $langSafe . $titlePart;

  if ($outName !== '') {
    if (!validate_filename($outName)) json_out(['error' => 'invalid_out_name'], 400);
    $finalName = $outName;
  } else {
    $finalName = $defaultName;
  }

  $outFile = unique_path($destAbs, $finalName, 'vtt', 100);

  $cmdExtract = "\"$ffmpegPath\" -hide_banner -y -i \"$inputFile\" -map 0:s:$subId -c:s webvtt \"$outFile\" 2>&1";
  $out = [];
  $ret = 0;
  exec($cmdExtract, $out, $ret);

  if ($ret !== 0 || !is_file($outFile)) {
    json_out(['error' => 'extract_failed', 'exit_code' => $ret, 'ffmpeg_output' => implode("\n", $out), 'codec' => $codec], 500);
  }

  json_out(['status' => 'success', 'saved_to_folder' => $destRel ?: '/', 'output_file' => basename($outFile), 'language' => $lang, 'title' => $title]);
}


// ---- Chunked Upload (no practical file size limit) ----
if ($action === 'upload_init') {
  $name = (string)($_POST['name'] ?? '');
  $size = (int)($_POST['size'] ?? 0);

  $name = trim($name);
  $name = str_replace(["\0", "/", "\\"], ['','_','_'], $name);
  if ($name === '' || $name === '.' || $name === '..') json_out(['error' => 'bad_name'], 400);

  // choose non-colliding filename
  $baseName = $name;
  $destAbs = $fullPath;

  $finalName = $baseName;
  $i = 1;
  while (file_exists($destAbs . $finalName)) {
    $pi = pathinfo($baseName);
    $stem = $pi['filename'] ?? $baseName;
    $ext  = isset($pi['extension']) ? ('.' . $pi['extension']) : '';
    $finalName = $stem . '_' . $i . $ext;
    $i++;
    if ($i > 5000) json_out(['error' => 'name_collision'], 500);
  }

  $uploadId = bin2hex(random_bytes(16));
  $tmpDir = rtrim($baseResolved, "\\/") . DIRECTORY_SEPARATOR . '._upload_tmp' . DIRECTORY_SEPARATOR;
  if (!is_dir($tmpDir)) @mkdir($tmpDir, 0777, true);

  $partPath = $tmpDir . $uploadId . '.part';
  $metaPath = $tmpDir . $uploadId . '.json';

  // create empty part file
  $fp = @fopen($partPath, 'wb');
  if (!$fp) json_out(['error' => 'tmp_create_failed'], 500);
  fclose($fp);

  $meta = [
    'upload_id' => $uploadId,
    'dest_dir'  => $destAbs,
    'final_name'=> $finalName,
    'size'      => $size,
    'next_index'=> 0,
    'bytes'     => 0,
    'started'   => time(),
  ];
  @file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));

  // Chunk size (must be <= post_max_size). Keep conservative.
  $chunkBytes = 2 * 1024 * 1024; // 2MB

  json_out(['status' => 'success', 'upload_id' => $uploadId, 'final_name' => $finalName, 'chunk_bytes' => $chunkBytes]);
}

if ($action === 'upload_chunk') {
  $uploadId = (string)($_POST['upload_id'] ?? '');
  $index = (int)($_POST['index'] ?? -1);
  $total = (int)($_POST['total'] ?? 0);

  if ($uploadId === '' || $index < 0 || $total <= 0) json_out(['error' => 'bad_params'], 400);

  $tmpDir = rtrim($baseResolved, "\\/") . DIRECTORY_SEPARATOR . '._upload_tmp' . DIRECTORY_SEPARATOR;
  $partPath = $tmpDir . $uploadId . '.part';
  $metaPath = $tmpDir . $uploadId . '.json';

  if (!is_file($metaPath) || !is_file($partPath)) json_out(['error' => 'upload_not_found'], 404);
  $meta = json_decode((string)@file_get_contents($metaPath), true);
  if (!is_array($meta)) json_out(['error' => 'meta_corrupt'], 500);

  $expected = (int)($meta['next_index'] ?? 0);
  if ($index !== $expected) json_out(['error' => 'out_of_order', 'expected' => $expected, 'got' => $index], 409);

  if (empty($_FILES['chunk']) || !is_uploaded_file($_FILES['chunk']['tmp_name'])) {
    json_out(['error' => 'missing_chunk'], 400);
  }

  $tmp = $_FILES['chunk']['tmp_name'];
  $in = @fopen($tmp, 'rb');
  $out = @fopen($partPath, 'ab');
  if (!$in || !$out) json_out(['error' => 'io_failed'], 500);

  $written = 0;
  while (!feof($in)) {
    $buf = fread($in, 1024 * 1024);
    if ($buf === false) break;
    $n = fwrite($out, $buf);
    if ($n === false) break;
    $written += $n;
  }
  fclose($in);
  fclose($out);

  @unlink($tmp);

  if ($written <= 0) json_out(['error' => 'write_failed'], 500);

  $meta['next_index'] = $expected + 1;
  $meta['bytes'] = (int)($meta['bytes'] ?? 0) + $written;
  @file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));

  json_out(['status' => 'success', 'index' => $index, 'written' => $written, 'bytes' => (int)$meta['bytes']]);
}

if ($action === 'upload_finish') {
  $uploadId = (string)($_POST['upload_id'] ?? '');
  $tmpDir = rtrim($baseResolved, "\\/") . DIRECTORY_SEPARATOR . '._upload_tmp' . DIRECTORY_SEPARATOR;
  $partPath = $tmpDir . $uploadId . '.part';
  $metaPath = $tmpDir . $uploadId . '.json';

  if ($uploadId === '' || !is_file($metaPath) || !is_file($partPath)) json_out(['error' => 'upload_not_found'], 404);
  $meta = json_decode((string)@file_get_contents($metaPath), true);
  if (!is_array($meta)) json_out(['error' => 'meta_corrupt'], 500);

  $destDir = (string)($meta['dest_dir'] ?? '');
  $finalName = (string)($meta['final_name'] ?? '');
  if ($destDir === '' || $finalName === '') json_out(['error' => 'meta_invalid'], 500);

  $destPath = rtrim($destDir, "\\/") . DIRECTORY_SEPARATOR . $finalName;

  // Move into destination
  if (file_exists($destPath)) json_out(['error' => 'dest_exists'], 409);

  $ok = @rename($partPath, $destPath);
  if (!$ok) {
    // fallback copy
    $ok = @copy($partPath, $destPath);
    if ($ok) @unlink($partPath);
  }
  if (!$ok || !is_file($destPath)) json_out(['error' => 'finalize_failed'], 500);

  @unlink($metaPath);
  json_out(['status' => 'success', 'saved_as' => $finalName]);
}

if ($action === 'upload_cancel') {
  $uploadId = (string)($_POST['upload_id'] ?? '');
  $tmpDir = rtrim($baseResolved, "\\/") . DIRECTORY_SEPARATOR . '._upload_tmp' . DIRECTORY_SEPARATOR;
  $partPath = $tmpDir . $uploadId . '.part';
  $metaPath = $tmpDir . $uploadId . '.json';

  if ($uploadId !== '') {
    if (is_file($partPath)) @unlink($partPath);
    if (is_file($metaPath)) @unlink($metaPath);
  }
  json_out(['status' => 'success']);
}


json_out(['error' => 'unknown_action', 'received_action' => $action, 'hint' => 'Check that api.php and assets/app.js are from the same version and clear cache/restart Apache if using OPcache.'], 400);
?>