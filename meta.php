<?php
session_start();
error_reporting(E_ALL);

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

// Login (same as index.php)
if (isset($_POST['login'])) {
  $pass = (string)($_POST['pass'] ?? '');
  if (hash_equals($password, $pass)) {
    session_regenerate_id(true);
    $_SESSION['logged'] = true;
  }
}
if (isset($_GET['logout'])) {
  session_destroy();
  header("Location: index.php");
  exit;
}
if (!isset($_SESSION['logged'])) {
  die('<div style="text-align:center;margin-top:100px;font-family:system-ui,Segoe UI,Roboto,Arial;">
    <form method="post" style="display:inline-block;padding:26px;border:1px solid #ddd;border-radius:12px;background:#fff;max-width:340px;width:100%;box-sizing:border-box;">
      <div style="font-size:18px;margin:0 0 12px;">Admin Login</div>
      <input type="password" name="pass" style="padding:10px;width:100%;box-sizing:border-box;border-radius:10px;border:1px solid #ddd;"><br><br>
      <button type="submit" name="login" style="padding:10px 14px;width:100%;border-radius:10px;border:1px solid #ddd;background:#111;color:#fff;">Intră</button>
    </form></div>');
}

function j($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$currentDir = normalize_dir_param((string)($_GET['dir'] ?? ''));
$baseResolved = realpath($rootPath);
if ($baseResolved === false || !is_dir($baseResolved)) die("Config invalid: rootPath nu există.");

$resolved = realpath($rootPath . $currentDir);
if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) die("Forbidden.");

$fullPath = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR;
$parentDir = parent_dir($currentDir);
$parKey = strtolower(trim($parentDir, '/'));
$curKey = strtolower(trim($currentDir, '/'));

$isTitleFolder = in_array($parKey, ['seriale','filme','serial','film'], true);
$metaType = ($parKey === 'filme' || $parKey === 'film') ? 'movie' : 'series';

$infoPath = $fullPath . 'info.json';
$info = null;
if (is_file($infoPath)) {
  $raw = @file_get_contents($infoPath);
  $info = $raw ? json_decode($raw, true) : null;
  if (!is_array($info)) $info = null;
}
$titleRo = (string)($info['title_ro'] ?? ($info['title'] ?? ''));
$titleOriginal = (string)($info['title_original'] ?? '');
$year = (string)($info['year'] ?? '');
$genres = '';
if (!empty($info['genres']) && is_array($info['genres'])) $genres = implode(', ', $info['genres']);
$releaseDate = (string)($info['release_date'] ?? '');
$imdb = (string)($info['imdb_id'] ?? '');
$tmdb = (string)($info['tmdb_id'] ?? '');
$overview = (string)($info['overview'] ?? '');
$poster = (string)($info['poster'] ?? '');
$posterUrl = '';
if ($poster !== '') $posterUrl = 'media.php?p=' . rawurlencode(base64url_encode($currentDir . $poster));

$folderName = basename(rtrim($currentDir, '/'));
?>
<!doctype html>
<html lang="ro">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Edit info.json • <?php echo j($folderName); ?></title>

  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="assets/style.css" rel="stylesheet">
  <style>
    .meta-page{ padding: 18px 18px 26px; }
    .meta-grid{ display:grid; grid-template-columns: 280px 1fr; gap: 16px; }
    @media (max-width: 900px){ .meta-grid{ grid-template-columns: 1fr; } }
    .meta-poster-card{ padding: 14px; }
    .meta-poster{ width:100%; aspect-ratio: 2/3; border-radius: 16px; object-fit: cover; background: rgba(148,163,184,.12); border: 1px solid rgba(148,163,184,.18); }
    .meta-poster.placeholder{ display:flex; align-items:center; justify-content:center; color: rgba(226,232,240,.55); }
    .meta-actions{ display:flex; gap: 10px; flex-wrap: wrap; justify-content:flex-end; }
    .meta-actions .btnx{ height: 36px; }
    .meta-h{ display:flex; align-items:center; justify-content:space-between; gap: 12px; }
    .meta-h .ttl{ font-size: 18px; color: rgba(226,232,240,.95); }
    .meta-h .sub{ color: rgba(226,232,240,.68); font-size: 12px; }
    .meta-note{ color: rgba(226,232,240,.62); font-size: 12px; }
    .meta-msg{ margin-top: 10px; font-size: 13px; }
    .meta-fields .form-control{ border-radius: 14px; }
  </style>
</head>
<body>
<div class="shell">
  <div class="topbar">
    <div class="brand">
      <div class="logo"></div>
      <div>
        <div class="brand-title">Metadata Editor</div>
        <div class="brand-sub"><?php echo j($currentDir); ?></div>
      </div>
    </div>

    <div class="top-actions">
      <a class="btn btn-ghost btnx" href="index.php?dir=<?php echo urlencode($currentDir); ?>"><i class="bi bi-arrow-left"></i><span>Back</span></a>
      <a class="btn btn-ghost btnx" href="index.php?logout=1"><i class="bi bi-box-arrow-right"></i><span>Logout</span></a>
    </div>
  </div>

  <div class="meta-page">
    <div class="cardx">
      <div class="meta-h">
        <div>
          <div class="ttl"><?php echo j($folderName); ?></div>
          <div class="sub">Editare <code>info.json</code> • tip: <span class="badge-soft"><?php echo j($metaType); ?></span></div>
        </div>
        <div class="meta-actions">
          <button class="btn btn-cyan btnx" id="btnFetch" type="button"><i class="bi bi-cloud-download"></i><span>Fetch TMDB</span></button>
          <button class="btn btn-accent btnx" id="btnSave" type="button"><i class="bi bi-save2"></i><span>Save</span></button>
        </div>
      </div>
    </div>

    <div class="meta-grid mt-3">
      <div class="cardx meta-poster-card">
        <?php if ($posterUrl): ?>
          <img class="meta-poster" id="posterPreview" src="<?php echo j($posterUrl); ?>" alt="">
        <?php else: ?>
          <div class="meta-poster placeholder" id="posterPreview"><i class="bi bi-image" style="font-size:32px;"></i></div>
        <?php endif; ?>

        <div class="mt-3">
          <label class="form-label small-muted">Poster (opțional)</label>
          <input class="form-control" id="posterFile" type="file" accept="image/*">
          <div class="meta-note mt-2">Dacă nu urci alt poster, se păstrează cel existent.</div>
        </div>
      </div>

      <div class="cardx meta-fields">
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label small-muted">Titlu (RO)</label>
            <input class="form-control" id="titleRo" type="text" value="<?php echo j($titleRo); ?>" placeholder="ex: Robin Hood">
          </div>
          <div class="col-md-4">
            <label class="form-label small-muted">An</label>
            <input class="form-control" id="year" type="number" value="<?php echo j($year); ?>" placeholder="2025">
          </div>

          <div class="col-12">
            <label class="form-label small-muted">Titlu original</label>
            <input class="form-control" id="titleOriginal" type="text" value="<?php echo j($titleOriginal); ?>" placeholder="ex: Original Title">
          </div>

          <div class="col-md-6">
            <label class="form-label small-muted">Genuri (virgulă)</label>
            <input class="form-control" id="genres" type="text" value="<?php echo j($genres); ?>" placeholder="Action, Adventure">
          </div>
          <div class="col-md-6">
            <label class="form-label small-muted">Release date</label>
            <input class="form-control" id="releaseDate" type="text" value="<?php echo j($releaseDate); ?>" placeholder="YYYY-MM-DD">
          </div>

          <div class="col-md-6">
            <label class="form-label small-muted">IMDb ID</label>
            <input class="form-control" id="imdb" type="text" value="<?php echo j($imdb); ?>" placeholder="tt1234567">
          </div>
          <div class="col-md-6">
            <label class="form-label small-muted">TMDB ID</label>
            <input class="form-control" id="tmdb" type="number" value="<?php echo j($tmdb); ?>" placeholder="12345">
          </div>

          <div class="col-12">
            <label class="form-label small-muted">Overview (RO, fallback EN dacă e nevoie)</label>
            <textarea class="form-control" id="overview" rows="7" placeholder="Descriere..."><?php echo j($overview); ?></textarea>
          </div>
        </div>

        <div id="msg" class="meta-msg"></div>

        <input type="hidden" id="dir" value="<?php echo j($currentDir); ?>">
        <input type="hidden" id="type" value="<?php echo j($metaType); ?>">
        <input type="hidden" id="posterKeep" value="<?php echo j($poster); ?>">
      </div>
    </div>
  </div>
</div>

<script>
function $(sel){ return document.querySelector(sel); }

async function apiPostJson(payload){
  const res = await fetch('api.php', {
    method:'POST',
    headers:{ 'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8' },
    body: new URLSearchParams(payload).toString()
  });
  const txt = await res.text();
  let j;
  try{ j = JSON.parse(txt); }catch(e){ throw new Error('Bad JSON: ' + txt.slice(0,180)); }
  if (!res.ok || j.error) throw j;
  return j;
}

async function apiPostMultipart(fd){
  const res = await fetch('api.php', { method:'POST', body: fd });
  const txt = await res.text();
  let j;
  try{ j = JSON.parse(txt); }catch(e){ throw new Error('Bad JSON: ' + txt.slice(0,180)); }
  if (!res.ok || j.error) throw j;
  return j;
}

function showMsg(kind, text){
  const el = $('#msg');
  if (!el) return;
  const cls = (kind === 'ok') ? 'text-success' : (kind === 'warn') ? 'text-warning' : 'text-danger';
  el.innerHTML = '<div class="'+cls+'">'+text+'</div>';
}

$('#btnFetch').addEventListener('click', async () => {
  showMsg('warn', 'Caută TMDB…');
  $('#btnFetch').disabled = true;
  try{
    await apiPostJson({ action:'fetch_metadata', dir: $('#dir').value, type: $('#type').value });
    showMsg('ok', 'Metadata importat. Refresh…');
    setTimeout(() => window.location.reload(), 600);
  }catch(ex){
    if (ex && ex.error === 'tmdb_key_missing') showMsg('warn', 'TMDB key lipsește în config.php');
    else showMsg('err', 'Eroare la fetch.');
  }finally{
    $('#btnFetch').disabled = false;
  }
});

$('#btnSave').addEventListener('click', async () => {
  const titleRo = ($('#titleRo').value || '').trim();
  if (!titleRo){ showMsg('warn', 'Completează Titlu (RO).'); return; }

  $('#btnSave').disabled = true;
  showMsg('warn', 'Se salvează…');

  try{
    const fd = new FormData();
    fd.append('action', 'create_info');
    fd.append('dir', $('#dir').value);
    fd.append('type', $('#type').value);

    fd.append('title_ro', titleRo);
    fd.append('title_original', ($('#titleOriginal').value || '').trim());
    fd.append('title', titleRo);
    fd.append('year', ($('#year').value || '').trim());
    fd.append('genres', ($('#genres').value || '').trim());
    fd.append('release_date', ($('#releaseDate').value || '').trim());
    fd.append('imdb_id', ($('#imdb').value || '').trim());
    fd.append('tmdb_id', ($('#tmdb').value || '').trim());
    fd.append('overview', ($('#overview').value || '').trim());
    fd.append('poster_keep', ($('#posterKeep').value || '').trim());

    const pf = $('#posterFile');
    if (pf && pf.files && pf.files[0]) fd.append('poster', pf.files[0]);

    await apiPostMultipart(fd);
    showMsg('ok', 'Salvat ✅');
    setTimeout(() => { window.location.href = 'index.php?dir=' + encodeURIComponent($('#dir').value); }, 650);
  }catch(ex){
    showMsg('err', 'Eroare la salvare.');
  }finally{
    $('#btnSave').disabled = false;
  }
});

// Live preview for selected poster
$('#posterFile').addEventListener('change', (e) => {
  const f = e.target.files && e.target.files[0];
  if (!f) return;
  const url = URL.createObjectURL(f);
  const prev = $('#posterPreview');
  if (prev && prev.tagName.toLowerCase() === 'img') {
    prev.src = url;
  } else {
    const img = document.createElement('img');
    img.className = 'meta-poster';
    img.id = 'posterPreview';
    img.src = url;
    prev.replaceWith(img);
  }
});
</script>
</body>
</html>
