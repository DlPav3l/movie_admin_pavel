<?php
session_start();
error_reporting(E_ALL);

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

// Login
if (isset($_POST['login'])) {
  $pass = (string)($_POST['pass'] ?? '');
  if (hash_equals($password, $pass)) {
    session_regenerate_id(true);
    $_SESSION['logged'] = true;
  }
}
if (isset($_GET['logout'])) {
  session_destroy();
  header("Location: ?");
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

// Resolve dir
$currentDir = normalize_dir_param((string)($_GET['dir'] ?? ''));
$baseResolved = realpath($rootPath);
if ($baseResolved === false || !is_dir($baseResolved)) die("Config invalid: rootPath nu există.");

$resolved = realpath($rootPath . $currentDir);
if ($resolved === false || !is_dir($resolved) || !is_within_base($resolved, $baseResolved)) {
  $currentDir = '';
  $resolved = $baseResolved;
}
$fullPath = rtrim($resolved, "\\/") . DIRECTORY_SEPARATOR;
$parentDir = parent_dir($currentDir);

// Primary categories (adjust if you use different names)
$curKey = strtolower(trim($currentDir, '/'));
$parKey = strtolower(trim($parentDir, '/'));
$isCategoryList = in_array($curKey, ['seriale','filme','serial','film'], true); // listing of titles
$isTitleFolder = in_array($parKey, ['seriale','filme','serial','film'], true); // inside a title folder
$infoJsonPath = $fullPath . 'info.json';
$hasInfoJson = is_file($infoJsonPath);
$metaType = ($parKey === 'filme' || $parKey === 'film' || $curKey === 'filme' || $curKey === 'film') ? 'movie' : 'series';

// List files
$items = [];
$scan = @scandir($fullPath);
if ($scan !== false) $items = array_values(array_diff($scan, ['.', '..']));
// Hide internal temp folders
$items = array_values(array_filter($items, function($x){
  return !in_array($x, ['._upload_tmp', '.upload_tmp'], true);
}));
// TS segments collapse (HLS folders can contain thousands of .ts)
$tsCount = 0;
$renderItems = [];
foreach ($items as $it) {
  $p = $fullPath . $it;
  if (is_file($p) && strtolower(pathinfo($it, PATHINFO_EXTENSION)) === 'ts') { $tsCount++; continue; }
  $renderItems[] = $it;
}
$items = $renderItems;

$hasIndexM3U8 = is_file($fullPath . 'index.m3u8');
$isHlsFolder = ($hasIndexM3U8 || $tsCount > 0);



// Jobs
$existingJobs = [];
foreach (glob(__DIR__ . DIRECTORY_SEPARATOR . "job_*.txt") as $path) {
  $filename = basename($path);
  if (preg_match('/^job_(\d+)_([A-Za-z0-9\-_]+)\.txt$/', $filename, $m)) {
    $total = (int)$m[1];
    $name = base64url_decode($m[2]);
    if ($name === '') $name = '(nume indisponibil)';
    $existingJobs[] = ['log' => $filename, 'total' => $total, 'name'  => $name];
  }
}

// Breadcrumbs
$crumbs = [];
if ($currentDir !== '') {
  $tmp = rtrim($currentDir, '/');
  $parts = explode('/', $tmp);
  $acc = '';
  foreach ($parts as $p) {
    $acc .= $p . '/';
    $crumbs[] = ['name' => $p, 'dir' => $acc];
  }
}

// Move targets (static for modal)
$moveTargets = [];
$moveTargets[] = ['label' => 'Root', 'dir' => ''];
if ($parentDir !== $currentDir) $moveTargets[] = ['label' => 'Parent', 'dir' => $parentDir];
if ($currentDir !== '') $moveTargets[] = ['label' => 'Current', 'dir' => $currentDir];
foreach (list_subdirs($fullPath) as $d) {
  $moveTargets[] = ['label' => "↳ $d/", 'dir' => $currentDir . $d . '/'];
}

// Helper: safe json for datasets
function j($s){ return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="ro">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>HLS Admin Panel</title>

  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="assets/style.css" rel="stylesheet">
</head>

<body>
<div class="shell">

  <div class="topbar">
    <div class="brand">
      <div class="logo"></div>
      <div>
        <div class="brand-title">HLS Admin Panel</div>
        <div class="brand-sub">NVENC HLS • Subs → VTT • File Manager</div>
      </div>
    </div>
    <div class="disk" id="diskWidget" title="Spațiu pe disk (rootPath)">
      <div class="disk-row">
        <span class="disk-title">Disk</span>
        <span class="disk-text small-muted" id="diskText">—</span>
      </div>
      <div class="disk-bar"><div class="disk-fill" id="diskFill" style="width:0%"></div></div>
    </div>

</div>

    <div class="top-actions">
      <button class="btn btn-ghost btnx" id="btnNewFolder"><i class="bi bi-folder-plus"></i><span>Folder</span></button>
      <button class="btn btn-ghost btnx" id="btnUpload"><i class="bi bi-cloud-arrow-up"></i><span>Upload</span></button>
      <?php if (!empty($isHlsFolder)): ?>
        <button class="btn btn-cyan btnx" id="btnUploadSubs"><i class="bi bi-upload"></i><span>Încarcă subs</span></button>
      <?php endif; ?>
      <a class="btn btn-ghost btnx" href="?dir=<?php echo rawurlencode($currentDir); ?>"><i class="bi bi-arrow-clockwise"></i><span>Refresh</span></a>
      <a class="btn btn-danger-soft btnx" href="?logout=1"><i class="bi bi-box-arrow-right"></i><span>Logout</span></a>
    </div>
  </div>

  
  <?php if (!empty($isTitleFolder) && empty($hasInfoJson)): ?>
    <div class="metabanner">
      <div class="metabanner-left">
        <div class="metabanner-title"><i class="bi bi-info-circle"></i> Folder fără <code>info.json</code></div>
        <div class="metabanner-sub small-muted">Poți crea manual sau poți folosi “Fetch metadata” (TMDB) + poster în folder.</div>
      </div>
      <div class="metabanner-actions">
        <button class="btn btn-slate btnx" id="btnMetaCreateHere" type="button"><i class="bi bi-file-earmark-plus"></i><span>Creează info.json</span></button>
        <button class="btn btn-cyan btnx" id="btnMetaFetchHere" type="button"><i class="bi bi-cloud-download"></i><span>Fetch metadata</span></button>
      </div>
    </div>
  <?php endif; ?>

  <?php if (!empty($isTitleFolder) && !empty($hasInfoJson)): ?>
    <div class="metabanner">
      <div class="metabanner-left">
        <div class="metabanner-title"><i class="bi bi-info-circle"></i> Metadata găsită (<code>info.json</code>)</div>
        <div class="metabanner-sub small-muted">Poți edita informațiile sau re-face fetch din TMDB.</div>
      </div>
      <div class="metabanner-actions">
        <button class="btn btn-slate btnx" id="btnMetaEditHere" type="button"><i class="bi bi-pencil-square"></i><span>Editează info.json</span></button>
        <button class="btn btn-cyan btnx" id="btnMetaFetchHere" type="button"><i class="bi bi-cloud-download"></i><span>Re-Fetch metadata</span></button>
      </div>
    </div>
  <?php endif; ?>



<div class="cardx">
    <div class="cardx-header">
      <div class="loc">
        <div class="loc-title"><i class="bi bi-folder2-open"></i><span>Locație curentă</span></div>
        <div class="crumbs">
          <a href="?dir=">Root</a>
          <?php foreach ($crumbs as $c): ?>
            <span>/</span><a href="?dir=<?php echo rawurlencode($c['dir']); ?>"><?php echo j($c['name']); ?></a>
          <?php endforeach; ?>
        </div>
        <div class="hint">Shortcuts: <span class="kbd">/</span> search • <span class="kbd">N</span> folder • <span class="kbd">R</span> refresh • <span class="kbd">Del</span> delete</div>
      </div>

      <div class="controls">
        <input id="search" class="search" type="text" placeholder="Caută fișiere / foldere…" autocomplete="off">
        <label class="chip" id="chipVideos"><input type="checkbox" id="onlyVideos">doar video</label>
        <?php if (!empty($isCategoryList)): ?>
          <select id="relFilter" class="relfilter form-select" title="Filtru după an (release_date)">
            <option value="">Toți anii</option>
          </select>
        <?php endif; ?>

        <div class="dropdown">
          <button class="btn btn-slate btnx dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-sort-down"></i><span>Sort</span>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><button class="dropdown-item js-sort" data-sort="name" type="button">Nume <span class="small-muted">A→Z</span></button></li>
            <li><button class="dropdown-item js-sort" data-sort="type" type="button">Tip <span class="small-muted">A→Z</span></button></li>
            <li><button class="dropdown-item js-sort" data-sort="size" type="button">Mărime <span class="small-muted">mare→mic</span></button></li>
            <li><button class="dropdown-item js-sort" data-sort="release" type="button">Release date <span class="small-muted">nou→vechi</span></button></li>
            <li><button class="dropdown-item js-sort" data-sort="mtime" type="button">Modificat <span class="small-muted">nou→vechi</span></button></li>
          </ul>
        </div>

        <?php if ($currentDir !== ''): ?>
          <a class="btn btn-ghost btnx" href="?dir=<?php echo rawurlencode($parentDir); ?>"><i class="bi bi-arrow-left"></i><span>Înapoi</span></a>
        <?php endif; ?>
      </div>
    </div>

    
  <?php if (!empty($isTitleFolder) && !empty($hasInfoJson)):
      $metaPreview = null;
      $raw = @file_get_contents($infoJsonPath);
      $metaPreview = $raw ? json_decode($raw, true) : null;
      if (!is_array($metaPreview)) $metaPreview = null;
      $posterPath = '';
      if ($metaPreview && !empty($metaPreview['poster'])) {
        $posterPath = $currentDir . (string)$metaPreview['poster'];
      }
  ?>
    <div class="cardx meta-preview">
      <div class="meta-preview-left">
        <?php if ($posterPath): ?>
          <img class="meta-preview-img" src="<?php echo j('media.php?p=' . rawurlencode(base64url_encode($posterPath))); ?>" alt="">
        <?php else: ?>
          <div class="meta-preview-img placeholder"></div>
        <?php endif; ?>
      </div>
      <div class="meta-preview-body">
        <div class="meta-preview-title"><?php echo j((string)($metaPreview['title_ro'] ?? $metaPreview['title'] ?? '')); ?></div>
        <div class="small-muted meta-preview-sub">
          <?php
            $pieces = [];
            if (!empty($metaPreview['year'])) $pieces[] = (string)$metaPreview['year'];
            if (!empty($metaPreview['release_date'])) $pieces[] = (string)$metaPreview['release_date'];
            if (!empty($metaPreview['genres']) && is_array($metaPreview['genres'])) $pieces[] = implode(', ', $metaPreview['genres']);
            if (!empty($metaPreview['imdb_id'])) $pieces[] = 'IMDb: ' . (string)$metaPreview['imdb_id'];
            if (!empty($metaPreview['tmdb_id'])) $pieces[] = 'TMDB: ' . (string)$metaPreview['tmdb_id'];
            echo j(implode(' • ', $pieces));
          ?>
        </div>
        <?php if (!empty($metaPreview['title_original'])): ?>
          <div class="small-muted mt-1">Original: <?php echo j((string)$metaPreview['title_original']); ?></div>
        <?php endif; ?>
        <?php if (!empty($metaPreview['overview'])): ?>
          <div class="meta-preview-overview"><?php echo j((string)$metaPreview['overview']); ?></div>
        <?php endif; ?>
      </div>
      <div class="meta-preview-actions">
        <button class="btn btn-slate btnx" id="btnMetaEditHere2" type="button"><i class="bi bi-pencil-square"></i><span>Edit</span></button>
      </div>
    </div>
  <?php endif; ?>

<?php if (!empty($existingJobs)): ?>
      <div class="jobs">
        <div class="jobs-title"><i class="bi bi-cpu"></i><span>Conversii în curs</span></div>
        <div id="jobs">
          <?php foreach ($existingJobs as $job): ?>
            <div class="job-item" data-log="<?php echo j($job['log']); ?>" data-total="<?php echo (int)$job['total']; ?>">
              <div class="job-top">
                <div class="job-name"><?php echo j($job['name']); ?></div>
                <div class="job-actions"><div class="chip chip-active job-perc">0%</div><button class="job-del" type="button" title="Șterge job" style="display:none;">×</button></div>
              </div>
              <div class="progress">
                <div class="progress-bar progress-bar-striped progress-bar-animated" style="width:0%"></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="cardx-body">
      <div class="table-wrap">
        <table class="table table-borderless align-middle">
          <thead>
            <tr>
              <th style="width:44px;"><input class="form-check-input" type="checkbox" id="selAll"></th>
              <th>Nume</th>
              <th class="text-nowrap">Tip</th>
              <th class="text-nowrap">Mărime</th>
              <th class="text-nowrap">Modificat</th>
              <th class="text-end" style="width:210px;">Acțiuni</th>
            </tr>
          </thead>
          <tbody id="fileTable">
            <?php foreach ($items as $item): ?>
              <?php
                $path = $fullPath . $item;
                $isDir = is_dir($path);
                $ext = $isDir ? '' : strtolower(pathinfo($item, PATHINFO_EXTENSION));
                $isVideo = (!$isDir && in_array($ext, ['mkv','avi','mp4'], true));
                $isM3U8 = (!$isDir && $ext === 'm3u8');
                $isVtt = (!$isDir && $ext === 'vtt');

                $size = (!$isDir && is_file($path)) ? @filesize($path) : null;
                $mtime = file_exists($path) ? @filemtime($path) : null;

                $typeLabel = $isDir ? 'Folder' : (strtoupper($ext) ?: 'File');
                $sizeHuman = $isDir ? '-' : human_size($size);
                $mtimeHuman = $mtime ? date('Y-m-d H:i', $mtime) : '-';

                $openUrl = $isDir ? ('?dir=' . rawurlencode($currentDir . $item . '/')) : '';
                $relPath = $currentDir . $item;

                $icon = $isDir ? 'bi-folder2' : ($isM3U8 ? 'bi-play-btn' : ($isVtt ? 'bi-badge-cc' : ($isVideo ? 'bi-film' : 'bi-file-earmark')));
                $iconClass = $isDir ? 'folder' : ($isM3U8 ? 'video' : ($isVtt ? 'file' : ($isVideo ? 'video' : 'file')));
              ?>

              <tr class="file-row"
                  data-item="<?php echo j($item); ?>"
                  data-name="<?php echo j(strtolower($item)); ?>"
                  data-isdir="<?php echo $isDir ? '1' : '0'; ?>"
                  data-video="<?php echo $isVideo ? '1' : '0'; ?>"
                  data-m3u8="<?php echo $isM3U8 ? '1' : '0'; ?>"
                  data-vtt="<?php echo $isVtt ? '1' : '0'; ?>"
                  data-type="<?php echo j(strtolower($typeLabel)); ?>"
                  data-size="<?php echo $size !== null ? (int)$size : -1; ?>"
                  data-mtime="<?php echo $mtime !== null ? (int)$mtime : 0; ?>"
                  data-open-url="<?php echo j($openUrl); ?>"
                  data-relpath="<?php echo j($relPath); ?>"
                  data-meta="<?php echo ($isDir && $isCategoryList) ? '1' : '0'; ?>"
                  data-metatype="<?php echo j($metaType); ?>"
                  data-metadir="<?php echo j($currentDir . ($isDir ? ($item . '/') : '')); ?>"
                  data-release="<?php echo j(($isDir && !empty($isCategoryList)) ? $relDateAttr : ''); ?>"
                  data-relyear="<?php echo ($isDir && !empty($isCategoryList)) ? (int)$relYearAttr : 0; ?>"
                  data-hasinfo="<?php echo ($isDir && !empty($isCategoryList) && !empty($hasInfo)) ? '1' : '0'; ?>"
                  data-titlemeta="<?php echo j(($isDir && !empty($isCategoryList)) ? $titleAttr : ''); ?>">

                <td><input class="form-check-input selItem" type="checkbox" value="<?php echo j($item); ?>"></td>

                <td>
                  <div class="namecell">
                    <div class="ico <?php echo $iconClass; ?>"><i class="bi <?php echo $icon; ?>"></i></div>
                    <div class="min-w-0">
                      <div class="fname"><?php echo j($item); ?></div>
                      <div class="subline small-muted">
                        <?php if ($isDir): ?>
                          Folder local
                        <?php else: ?>
                          <?php echo j($typeLabel); ?><?php if ($isM3U8): ?> <span class="dot">•</span> playlist<?php elseif ($isVtt): ?> <span class="dot">•</span> subtitles<?php elseif ($isVideo): ?> <span class="dot">•</span> video<?php endif; ?>
                        <?php endif; ?>
                      </div>
                    </div>
                  </div>
                </td>

                <td class="text-nowrap small-muted"><?php echo j($typeLabel); ?></td>
                <td class="text-nowrap small-muted"><?php echo j($sizeHuman); ?></td>
                <td class="text-nowrap small-muted"><?php echo j($mtimeHuman); ?></td>

                <td class="text-end">
                  <div class="actions">

                    <?php if ($isVideo): ?>
                      <button class="btn btn-accent btnx js-hls" data-item="<?php echo j($item); ?>"><i class="bi bi-lightning-charge"></i><span>HLS</span></button>
                      <button class="btn btn-cyan btnx js-subs" data-item="<?php echo j($item); ?>"><i class="bi bi-badge-cc"></i><span>Subs</span></button>
                    <?php endif; ?>

                    <div class="dropdown">
                      <button class="btn btn-slate btnx btn-ellipsis dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-three-dots"></i>
                      </button>

                      <ul class="dropdown-menu dropdown-menu-end">
                        <?php if ($isDir): ?>
                          <li><a class="dropdown-item" href="<?php echo j($openUrl); ?>">Deschide <span class="small-muted">Enter</span></a></li>
                          <?php if (!empty($isCategoryList)): ?>
                          <?php if (!empty($hasInfo)): ?>
                            <li><button class="dropdown-item js-action" type="button" data-act="meta_edit" data-item="<?php echo j($item); ?>">Editează info.json <span class="small-muted"><i class="bi bi-pencil-square"></i></span></button></li>
                          <?php else: ?>
                            <li><button class="dropdown-item js-action" type="button" data-act="meta_create" data-item="<?php echo j($item); ?>">Creează info.json <span class="small-muted"><i class="bi bi-file-earmark-plus"></i></span></button></li>
                          <?php endif; ?>
                          <li><button class="dropdown-item js-action" type="button" data-act="meta_fetch" data-item="<?php echo j($item); ?>">Fetch metadata (TMDB) <span class="small-muted"><i class="bi bi-cloud-download"></i></span></button></li>
                          <?php endif; ?>                          <li><hr class="dropdown-divider"></li>
                        <?php endif; ?>

                        <?php if ($isM3U8): ?>
                          <li><button class="dropdown-item js-action" type="button" data-act="play" data-item="<?php echo j($item); ?>">Redă <span class="small-muted">▶</span></button></li>
                          <li><button class="dropdown-item js-action" type="button" data-act="copy_playlink" data-item="<?php echo j($item); ?>">Copiază link player <span class="small-muted"><i class=\"bi bi-clipboard\"></i></span></button></li>
                          <li><hr class="dropdown-divider"></li>
                        <?php endif; ?>

                        <li><button class="dropdown-item js-action" type="button" data-act="rename" data-item="<?php echo j($item); ?>">Redenumește <span class="small-muted">F2</span></button></li>
                        <li><button class="dropdown-item js-action" type="button" data-act="move" data-item="<?php echo j($item); ?>">Mută <span class="small-muted">M</span></button></li>

                        <li><hr class="dropdown-divider"></li>

                        <li><button class="dropdown-item js-action" type="button" data-act="copy_name" data-item="<?php echo j($item); ?>">Copiază nume <span class="small-muted"><i class="bi bi-clipboard"></i></span></button></li>
                        <li><button class="dropdown-item js-action" type="button" data-act="copy_path" data-item="<?php echo j($item); ?>">Copiază path <span class="small-muted"><i class="bi bi-clipboard"></i></span></button></li>

                        <?php if ($isVtt): ?>
                          <li><button class="dropdown-item js-action" type="button" data-act="edit_vtt" data-item="<?php echo j($item); ?>">Editează VTT <span class="small-muted"><i class="bi bi-pencil-square"></i></span></button></li>
                        <?php endif; ?>

                        <li><hr class="dropdown-divider"></li>
                        <li><button class="dropdown-item text-danger js-action" type="button" data-act="delete" data-item="<?php echo j($item); ?>">Șterge <span class="small-muted">Del</span></button></li>
                      </ul>
                    </div>

                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          
            <?php if (!empty($tsCount)): ?>
              <tr class="ts-group-row" data-tscount="<?php echo (int)$tsCount; ?>" data-dir="<?php echo j($currentDir); ?>">
                <td></td>
                <td colspan="4">
                  <div class="namecell">
                    <div class="ico file"><i class="bi bi-collection"></i></div>
                    <div class="min-w-0">
                      <div class="fname">TS segments</div>
                      <div class="subline small-muted">Ascunse implicit • <span><?php echo (int)$tsCount; ?></span> fișiere .ts</div>
                    </div>
                  </div>
                </td>
                <td class="text-end">
                  <div class="actions">
                    <button class="btn btn-slate btnx js-ts-toggle" type="button">
                      <i class="bi bi-eye"></i><span>Show segments (<?php echo (int)$tsCount; ?>)</span>
                    </button>
                    <button class="btn btn-slate btnx js-ts-more d-none" type="button">
                      <i class="bi bi-plus-lg"></i><span>+50</span>
                    </button>
                    <button class="btn btn-slate btnx js-ts-all d-none" type="button">
                      <i class="bi bi-layers"></i><span>All</span>
                    </button>
                  </div>
                </td>
              </tr>
            <?php endif; ?>
</tbody>
        </table>
      </div>

      <div class="bulkbar" id="bulkBar">
        <div class="bulk-inner">
          <div class="bulk-left">
            <div class="chip chip-active"><i class="bi bi-check2-square"></i><span id="bulkCount">0</span> selectate</div>
            <button class="btn btn-slate btnx" id="bulkClear"><i class="bi bi-x-lg"></i><span>Clear</span></button>
          </div>
          <div class="bulk-right">
            <button class="btn btn-accent btnx" id="bulkMove"><i class="bi bi-box-arrow-right"></i><span>Mută</span></button>
            <button class="btn btn-danger-soft btnx" id="bulkDelete"><i class="bi bi-trash3"></i><span>Șterge</span></button>
          </div>
        </div>
      </div>

    </div>
  </div>
</div>

<!-- Modals -->
<div class="modal fade" id="subsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Subtitrări (export VTT)</h5>
          <div class="small-muted">Fișier: <code id="subsFileName">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body pt-3">
        <div id="subsLoading" class="text-secondary small">Se încarcă lista…</div>
        <div id="subsList" class="list-group mt-2"></div>
        <div id="subsMsg" class="small mt-3"></div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Închide</button>
        <button type="button" class="btn btn-cyan btnx" id="btnExtractSubs" disabled><i class="bi bi-download"></i><span>Extrage VTT</span></button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="newFolderModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Folder nou</h5>
          <div class="small-muted">În: <code><?php echo j($currentDir ?: '/'); ?></code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body pt-3">
        <label class="form-label small-muted">Nume folder</label>
        <input id="newFolderName" class="form-control" type="text" placeholder="ex: ep1">
        <div id="newFolderMsg" class="small mt-3"></div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-accent btnx" id="btnDoNewFolder"><i class="bi bi-folder-plus"></i><span>Creează</span></button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="renameModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Redenumește</h5>
          <div class="small-muted">Item: <code id="renameOld">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body pt-3">
        <label class="form-label small-muted">Nume nou</label>
        <input id="renameNew" class="form-control" type="text">
        <div id="renameMsg" class="small mt-3"></div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-accent btnx" id="btnDoRename"><i class="bi bi-check2"></i><span>Salvează</span></button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="moveModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Mută</h5>
          <div class="small-muted">Item: <code id="moveItem">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body pt-3">
        <label class="form-label small-muted">Destinație rapidă</label>
        <select id="moveSelect" class="form-select">
          <?php foreach ($moveTargets as $t): ?>
            <option value="<?php echo j($t['dir']); ?>"><?php echo j($t['label'] . ' (' . ($t['dir'] ?: '/') . ')'); ?></option>
          <?php endforeach; ?>
        </select>
        <div class="small-muted mt-3">sau scrie manual (relativ la root):</div>
        <input id="moveManual" class="form-control mt-2" type="text" placeholder="ex: Movies/2026/">
        <div id="moveMsg" class="small mt-3"></div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-accent btnx" id="btnDoMove"><i class="bi bi-box-arrow-right"></i><span>Mută</span></button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title text-danger">Confirmă ștergerea</h5>
          <div class="small-muted" id="deleteCountText">-</div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body pt-3">
        <div class="small-muted">Se vor șterge definitiv:</div>
        <div id="deleteList" class="mt-2 delete-list"></div>
        <div id="deleteMsg" class="small mt-3"></div>
      </div>
      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-danger btnx" id="btnDoDelete"><i class="bi bi-trash3"></i><span>Șterge</span></button>
      </div>
    </div>
  </div>
</div>


<!-- HLS Options Modal -->
<div class="modal fade" id="hlsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">HLS NVENC</h5>
          <div class="small-muted">Fișier: <code id="hlsFileName">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-3">
        <label class="form-label small-muted">Destinație (relativ la root)</label>
        <select id="hlsDestSelect" class="form-select">
          <?php foreach ($moveTargets as $t): ?>
            <option value="<?php echo j($t['dir']); ?>"><?php echo j($t['label'] . ' (' . ($t['dir'] ?: '/') . ')'); ?></option>
          <?php endforeach; ?>
        </select>

        <div class="small-muted mt-3">sau scrie manual:</div>
        <input id="hlsDestManual" class="form-control mt-2" type="text" placeholder="ex: Output/HLS/Season1/">

        <label class="form-label small-muted mt-3">Nume folder output (poți pune orice)</label>
        <input id="hlsOutName" class="form-control" type="text" placeholder="ex: S01E01_1080p_hls">

        <div id="hlsMsg" class="small mt-3"></div>
      </div>

      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-accent btnx" id="btnDoHls"><i class="bi bi-lightning-charge"></i><span>Start</span></button>
      </div>
    </div>
  </div>
</div>

<!-- Player Modal (M3U8) -->
<div class="modal fade" id="playerModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Player</h5>
          <div class="small-muted">Playlist: <code id="playerFileName">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-3">
        <video id="playerVideo" controls playsinline style="width:100%;border-radius:14px;background:rgba(2,6,23,.55);"></video>

        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3">
          <div class="small-muted">Subtitrări: <span id="playerSubsInfo">se caută…</span></div>
          <div class="d-flex align-items-center gap-2">
            <select id="playerSubsSelect" class="form-select" style="min-width:220px;">
              <option value="auto">Auto</option>
              <option value="off">Off</option>
            </select>
          </div>
        </div>
        <div class="d-flex align-items-center gap-2 mt-2 flex-wrap">
          <input id="playerLink" class="form-control form-control-sm" type="text" readonly placeholder="link stabil (pentru SQL)..."
                 style="min-width:320px;flex:1 1 320px;">
          <button id="btnPlayerCopyLink" class="btn btn-slate btnx btn-sm" type="button"><i class="bi bi-clipboard"></i><span>Copy link</span></button>
        </div>
        <div class="small-muted mt-1">Link stabil (nu expiră). Tokenul se generează automat la acces prin play.php.</div>

        <div class="player-shift mt-3">
          <div class="small-muted mb-1">Shift subtitles live (ms) — aplică în timp ce rulează video, apoi salvează peste fișier</div>
          <div class="d-flex gap-2 flex-wrap align-items-center">
            <input id="playerShiftMs" class="form-control" type="number" placeholder="ex: 250 / -500" style="max-width:220px;">
            <button id="btnPlayerApplyShift" class="btn btn-slate btnx" type="button"><i class="bi bi-clock-history"></i><span>Apply</span></button>
            <button id="btnPlayerSaveShift" class="btn btn-accent btnx" type="button"><i class="bi bi-save2"></i><span>Save</span></button>
            <button id="btnPlayerResetShift" class="btn btn-ghost btnx" type="button"><i class="bi bi-arrow-counterclockwise"></i><span>Reset</span></button>
            <div id="playerShiftInfo" class="small-muted ms-auto"></div>
          </div>
        </div>


        <div id="playerMsg" class="small mt-3"></div>
      </div>
    </div>
  </div>
</div>



<!-- Upload Subs (SRT -> ro.vtt) -->
<div class="modal fade" id="uploadSubsModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Încarcă subtitrare</h5>
          <div class="small-muted">SRT → <code>ro.vtt</code> (în folderul curent)</div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-3">
        <label class="form-label small-muted">Alege fișier .srt</label>
        <input class="form-control" type="file" id="subsUploadFile" accept=".srt">
        <div class="small-muted mt-2">După conversie, .srt nu se păstrează. Se salvează direct ca <code>ro.vtt</code>.</div>
        <div id="subsUploadMsg" class="small mt-3"></div>
      </div>

      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Anulează</button>
        <button type="button" class="btn btn-cyan btnx" id="btnDoUploadSubs"><i class="bi bi-upload"></i><span>Upload + Convert</span></button>
      </div>
    </div>
  </div>
</div>


<!-- Upload Files (chunked) -->
<div class="modal fade" id="uploadModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Upload</h5>
          <div class="small-muted">Upload în folderul curent (chunked, fără limită practică).</div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-3">
        <div class="d-flex gap-2 flex-wrap align-items-center">
          <input type="file" id="uploadInput" class="form-control" multiple>
          <button type="button" class="btn btn-ghost btnx" id="btnUploadClear"><i class="bi bi-trash3"></i><span>Clear</span></button>
        </div>

        <div class="mt-3 p-3 rounded-4" id="uploadDropZone" style="border:1px dashed rgba(148,163,184,.35); background: rgba(15,23,42,.25);">
          <div class="small-muted">Drag & drop fișiere aici sau folosește selectorul de mai sus.</div>
        </div>

        <div class="mt-3" id="uploadList"></div>
      </div>

      <div class="modal-footer border-0">
        <div class="small-muted me-auto" id="uploadHint">Tip: pentru upload mai rapid, poți mări chunk-ul în api.php (dar să fie ≤ post_max_size).</div>
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Închide</button>
      </div>
    </div>
  </div>
</div>


<!-- Edit VTT -->
<div class="modal fade" id="vttModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Edit VTT</h5>
          <div class="small-muted">Fișier: <code id="vttFileName">-</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close" id="btnCloseVttModal"></button>
      </div>

      <div class="modal-body pt-3">
        <div class="vtt-tools">
          <div class="vtt-tool">
            <div class="small-muted mb-1">Shift timing (ms)</div>
            <div class="d-flex gap-2">
              <input class="form-control" type="number" id="vttShiftMs" placeholder="ex: 250 / -500">
              <button class="btn btn-slate btnx" type="button" id="btnApplyShift"><i class="bi bi-clock-history"></i><span>Apply</span></button>
            </div>
          </div>
          <div class="vtt-tool ms-auto">
            <div class="small-muted mb-1">Status</div>
            <div id="vttStatus" class="chip">loaded</div>
          </div>
        </div>

        <textarea id="vttText" class="vtt-editor" spellcheck="false"></textarea>
        <div id="vttMsg" class="small mt-3"></div>
      </div>

      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" id="btnReloadVtt"><i class="bi bi-arrow-clockwise"></i><span>Reload</span></button>
        <button type="button" class="btn btn-accent btnx" id="btnSaveVtt"><i class="bi bi-save2"></i><span>Save</span></button>
      </div>
    </div>
  </div>
</div>



<!-- Metadata (info.json) -->
<div class="modal fade" id="metaModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <div>
          <h5 class="modal-title">Metadata (info.json)</h5>
          <div class="small-muted">Folder: <code id="metaFolderPath">—</code></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body pt-3">
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label small-muted">Titlu (RO)</label>
            <input class="form-control" id="metaTitleRo" type="text" placeholder="ex: Robin Hood">
          </div>
          <div class="col-md-4">
            <label class="form-label small-muted">An</label>
            <input class="form-control" id="metaYear" type="number" placeholder="ex: 2025">
          </div>

          <div class="col-12">
            <label class="form-label small-muted">Titlu original</label>
            <input class="form-control" id="metaTitleOriginal" type="text" placeholder="ex: Robin Hood (original)">
          </div>

          <div class="col-md-6">
            <label class="form-label small-muted">Genuri (separate prin virgulă)</label>
            <input class="form-control" id="metaGenres" type="text" placeholder="Action, Adventure">
          </div>
          <div class="col-md-6">
            <label class="form-label small-muted">Data lansării</label>
            <input class="form-control" id="metaRelease" type="text" placeholder="YYYY-MM-DD">
          </div>

          <div class="col-md-6">
            <label class="form-label small-muted">IMDb ID</label>
            <input class="form-control" id="metaImdb" type="text" placeholder="tt1234567">
          </div>
          <div class="col-md-6">
            <label class="form-label small-muted">TMDb ID</label>
            <input class="form-control" id="metaTmdb" type="number" placeholder="12345">
          </div>

          <div class="col-12">
            <label class="form-label small-muted">Descriere</label>
            <textarea class="form-control" id="metaOverview" rows="5" placeholder="overview..."></textarea>
          </div>

          <div class="col-12">
            <label class="form-label small-muted">Poster (opțional)</label>
            <input class="form-control" id="metaPosterFile" type="file" accept="image/*">
            <input type="hidden" id="metaPosterKeep" value="">
            <div class="meta-poster-preview mt-2 d-flex gap-2 align-items-center">
              <img id="metaPosterPreview" alt="" style="width:64px;height:92px;border-radius:10px;object-fit:cover;display:none;">
              <div class="small-muted" id="metaPosterLabel"></div>
            </div>
            <div class="small-muted mt-1">La “Fetch metadata”, posterul se descarcă automat în folder (poster.jpg).</div>
          </div>
        </div>

        <div id="metaMsg" class="small mt-3"></div>
      </div>

      <div class="modal-footer border-0">
        <button type="button" class="btn btn-ghost btnx" data-bs-dismiss="modal">Închide</button>
        <button type="button" class="btn btn-cyan btnx" id="btnMetaFetch"><i class="bi bi-cloud-download"></i><span>Fetch metadata</span></button>
        <button type="button" class="btn btn-accent btnx" id="btnMetaSave"><i class="bi bi-save2"></i><span>Save info.json</span></button>
      </div>
    </div>
  </div>
</div>

<!-- Hover card -->
<div id="metaCard" class="meta-card d-none" aria-hidden="true">
  <div class="meta-card-inner">
    <div class="meta-card-poster"><img id="metaCardImg" alt=""></div>
    <div class="meta-card-body">
      <div class="meta-card-title" id="metaCardTitle">—</div>
      <div class="meta-card-sub small-muted" id="metaCardSub">—</div>
      <div class="meta-card-overview" id="metaCardOverview"></div>
    </div>
  </div>
</div>


<!-- Toasts -->
<div class="toast-container position-fixed bottom-0 end-0 p-3">
  <div id="toastOk" class="toast text-bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
    <div class="d-flex">
      <div class="toast-body" id="toastOkMsg">OK</div>
      <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
    </div>
  </div>
  <div id="toastErr" class="toast text-bg-danger border-0" role="alert" aria-live="assertive" aria-atomic="true">
    <div class="d-flex">
      <div class="toast-body" id="toastErrMsg">Eroare</div>
      <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
    </div>
  </div>
</div>

<script>
  window.HLS_PANEL = {
    dir: <?php echo json_encode($currentDir); ?>
  };
</script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/hls.js@1.5.15/dist/hls.min.js"></script>
<script src="assets/app.js"></script>
</body>
</html>