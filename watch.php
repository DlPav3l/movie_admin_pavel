<?php
require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';

$t = (string)($_GET['t'] ?? '');
$f = (string)($_GET['f'] ?? 'index.m3u8');
?><!doctype html>
<html lang="ro">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Player</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    body{background:#0b1220;color:#e5e7eb;}
    .wrap{max-width:1100px;margin:24px auto;padding:0 14px;}
    .cardx{background:rgba(2,6,23,.55);border:1px solid rgba(148,163,184,.18);border-radius:18px;box-shadow:0 10px 40px rgba(0,0,0,.35);}
    video{width:100%;border-radius:14px;background:rgba(2,6,23,.6);}
    .muted{color:rgba(226,232,240,.72);font-size:12px;}
  </style>
</head>
<body>
  <div class="wrap">
    <div class="cardx p-3 p-md-4">
      <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
        <div>
          <div class="h5 mb-1">Player</div>
          <div class="muted">Link tokenizat • expiră automat</div>
        </div>
        <a class="btn btn-sm btn-outline-light" href="./">Înapoi</a>
      </div>

      <div class="mt-3">
        <video id="v" controls playsinline></video>
        <div id="msg" class="muted mt-2"></div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/hls.js@1.5.15/dist/hls.min.js"></script>
  <script>
    const token = <?php echo json_encode($t, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); ?>;
    const file  = <?php echo json_encode($f, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); ?>;
    const video = document.getElementById('v');
    const msg   = document.getElementById('msg');

    function streamUrl(token, file){
      return 'stream.php?t=' + encodeURIComponent(token) + '&f=' + encodeURIComponent(file);
    }

    async function loadSubs(){
      try{
        const r = await fetch('subs.php?t=' + encodeURIComponent(token), { credentials:'omit' });
        const j = await r.json();
        const vtts = (j && j.vtts) ? j.vtts : [];
        for (const fn of vtts){
          const tr = document.createElement('track');
          tr.kind = 'subtitles';
          tr.label = fn;
          tr.srclang = (/\bro\b|_ro\b|\.ro\b/i.test(fn) ? 'ro' : (/\ben\b|_en\b|\.en\b/i.test(fn) ? 'en' : 'und'));
          tr.src = streamUrl(token, fn);
          tr.default = false;
          video.appendChild(tr);
        }
        if (vtts.length) msg.textContent = 'Subtitrări detectate: ' + vtts.join(', ');
        else msg.textContent = 'Nu există .vtt în acest folder.';
      }catch(e){
        msg.textContent = 'Nu pot încărca lista de VTT.';
      }
    }

    function start(){
      if (!token){
        msg.textContent = 'Lipsește tokenul.';
        return;
      }
      const url = streamUrl(token, file || 'index.m3u8');

      if (video.canPlayType('application/vnd.apple.mpegurl')) {
        video.src = url;
      } else if (window.Hls && Hls.isSupported()) {
        const hls = new Hls({ enableWorker:true, lowLatencyMode:false });
        hls.loadSource(url);
        hls.attachMedia(video);
      } else {
        msg.textContent = 'Browser-ul nu suportă HLS.';
      }
      loadSubs();
    }

    start();
  </script>
</body>
</html>
