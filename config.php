<?php
// --- CONFIG ---
$rootPath    = 'F:/ServerData/'; 
$ffmpegPath  = 'C:\ffmpeg-5.1.2\bin\ffmpeg.exe';
$ffprobePath = preg_replace('/ffmpeg\.exe$/i', 'ffprobe.exe', $ffmpegPath);
$password    = 'admin123';

// TMDB (optional) - for Fetch Metadata feature
$TMDB_API_KEY = ''; // put your TMDB v3 API key here

// HLS Stream token (encrypts the real path; token is time-limited)
$STREAM_TOKEN_SECRET = 'CHANGE_ME_to_a_long_random_string_32+chars';
$STREAM_TOKEN_TTL_SECONDS = 3600; // 1 hour
$STREAM_TOKEN_BIND_IP = false; // true = token only works for the same IP

?>