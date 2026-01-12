HLS Admin Panel PRO (pack)

FILES:
- index.php      (UI)
- api.php        (AJAX actions + progress polling)
- config.php     (paths + password)
- lib.php        (helpers)
- assets/style.css
- assets/app.js

INSTALL:
1) Copiază folderul pe serverul XAMPP (ex: htdocs/hls/)
2) Editează config.php:
   - $rootPath
   - $ffmpegPath (și implicit $ffprobePath)
   - $password

3) Deschide în browser:
   http://localhost/hls/index.php

NOTE:
- job_*.txt log files se scriu lângă index.php/api.php.
- Dropdown actions sunt făcute cu event delegation (fără inline onclick), deci nu se mai “blochează”.
- Tabelul e full dark (nu mai folosește background alb).
- Nu am setat font-weight în CSS (folosește greutatea default a fontului).


NEW (v3):
- HLS button opens settings modal: choose destination folder + output folder name.
- Subs export: choose destination + output filename (auto suffix if exists).
- Click .m3u8 (or Play) opens Player modal (closes only via X) and plays HLS via hls.js.
- Player auto-scans current folder for .vtt and enables subtitles automatically (prefers ro, then en).
- media.php serves files from disk rootPath (rewrites m3u8 to make segments work).
- Optional htaccess_example.txt for Apache MIME types.


NEW (v4):
- Rename fix: no more 'forbidden' when destination doesn't exist.
- Jobs: when finished shows 'GATA' + X to delete the job log from UI.
- HLS folders: TS segments collapsed by default; row shows 'Show segments (N)' and loads 10 first, +50, or All.


NEW (v5):
- Fix: job delete X now appears when status becomes GATA.


NEW (v6):
- Upload subs: in HLS folders you can upload .srt and it converts to ro.vtt (no .srt kept).
- VTT Editor: edit any .vtt, shift timing (ms), save over the same file.


NEW (v7):
- Player: live subtitle shift while video plays (ms). Apply updates subtitles immediately, Save writes over the same .vtt, Reset restores original.


NEW (v8):
- Fix: subtitle shift now supports MM:SS.mmm timestamps (common in some VTT) and comma milliseconds.
- Added defensive try/catch for Apply/Save to surface errors in console.


NEW (v9):
- Disk monitor: shows free/total + usage bar for rootPath drive, updates every 30s (warn < 100GB, danger < 20GB).
- HLS Start: Start button disables and modal closes immediately; job starts, toast shown, then auto-refresh.


NEW (v10):
- Fix: disk widget polling now runs inside app.js IIFE (no ReferenceError).


NEW (v11):
- Metadata per title folder: add info.json + poster.jpg inside each Film/Serial folder.
- Hover on folders inside Seriale/Filme lists shows a meta card (poster, title, genres, date, IMDb/TMDB, overview).
- If info.json is missing in a title folder, a banner appears with: Create info.json / Fetch metadata (TMDB).
- Dropdown actions on title folders: Create info.json / Fetch metadata.
- Fetch metadata cleans folder name like "Robin.Hood.2025" -> "Robin Hood" and searches TMDB, then downloads poster.jpg and writes info.json.
- Configure TMDB key in config.php: $TMDB_API_KEY = '...';


NEW (v12):
- Fix: Disk monitor now uses drive root on Windows (e.g., F:\\) to avoid disk_*_space returning false.
- If disk status fails, API returns debug fields (path/rootPath).


NEW (v13):
- Fix: api.php parse error removed (TMDB title-clean regex). Disk + info.json features work again.


NEW (v14):
- Fixed metadata hover: bindMetaHover is now called; meta actions no longer crash (row defined).
- Meta actions: Edit info.json added (loads existing, preserves poster unless replaced).
- Title folder page: shows metadata preview card + Edit button when info.json exists.
- Filme/Seriale lists: release_date sorting + year filter (from info.json release_date).
- TMDB fetch: writes title_ro + title_original; overview is RO if available, otherwise EN (overview_lang field).


NEW (v15):
- Fixed PHP parse error in index.php (broken data-metadir attribute).
- Metadata modal now stores: title_ro + title_original (title mirrors title_ro).
- Added dedicated page meta.php for editing info.json + poster upload (pro editor screen).
- "Edit info.json" buttons now open meta.php.


---

[NEW v17]
- Multi-disk monitor: configure $DISKS in config.php. Add/remove drives there.
- Tokenized HLS links: stream.php serves m3u8/ts/vtt using encrypted time-limited token.
  * API action make_hls_token mints tokens (requires admin login).
  * watch.php is a public player page that plays using token + autoloads VTT via subs.php.

CONFIG:
1) Set $STREAM_TOKEN_SECRET in config.php (long random string).
2) Optionally tweak $STREAM_TOKEN_TTL_SECONDS and $STREAM_TOKEN_BIND_IP.

USAGE (share/play):
- In Admin: on an index.m3u8, use Actions → Copiază link player, or open Player and Copy link.
- The copied link is watch.php?t=...&f=index.m3u8.
- You can embed it anywhere as an iframe, or load the stream URL stream.php?t=...&f=index.m3u8 with Hls.js.

FILES NEEDED FOR PLAYBACK ON A WEB PAGE:
- stream.php (proxy), subs.php (optional subtitles list), and optionally watch.php (ready-made player page).
- Hls.js in the page (or Safari native HLS).


[NEW v19]
- Fix: make_hls_token now reads dir from GET (?dir=...) as well as POST, matching apiPost behavior.


[NEW v20]
- Debug: unknown_action now returns received_action + hint.
- Robust: api.php reads action from POST/GET/JSON and trims it.


[NEW v21]
- Fix: disks_status block was accidentally swallowing make_hls_token. Now make_hls_token works.


[NEW v25]
- Fix: make_hls_token works (no nested block).
- Player modal shows STABLE SQL-safe link (play.php?dir=...&file=...), not token.
- Dropdown action 'Copiază link player' still copies tokenized watch.php link.
- Added: Upload button in top bar (chunked upload, progress + speed + ETA, uploads into current folder).
  * Uses 2MB chunks by default; ensure php.ini post_max_size >= 4M for safety.
  * Temp chunks stored in ./.upload_tmp (denied via .htaccess).
