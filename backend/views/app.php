<?php
declare(strict_types=1);
/** The single HTML shell of the application. All screens are rendered by assets/js (hash-routed). */
$v = static fn (string $f): string => (string)@filemtime(__DIR__ . '/../../frontend/' . $f);
// Content-Security-Policy: only this site's scripts (plus Bootstrap CSS/fonts from jsDelivr) may run; the one inline script is allowed by a per-request nonce.
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$nonce' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
    . "font-src 'self' https://cdn.jsdelivr.net data:; img-src 'self' data: blob:; media-src 'self' blob: mediastream:; connect-src 'self' https: wss: ws://localhost:* ws://127.0.0.1:*; "
    . "worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(self), geolocation=()');
header_remove('X-Powered-By');
?><!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#07080f">
<title>Synora – Free Video Calls, Chat &amp; Live Urdu Translation</title>
<meta name="description" content="Synora is a free online calling and chat app: HD video and voice calls, group chats, an AI assistant and live captions with real-time translation in Urdu, Roman Urdu, English, Arabic and Chinese.">
<meta name="keywords" content="Synora, video call app, free video calling, Urdu translation, live translation call, Roman Urdu, AI chat assistant, online chat Pakistan">
<meta name="robots" content="index, follow">
<link rel="canonical" href="https://synora.gt.tc/">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Synora">
<meta property="og:title" content="Synora – Free Video Calls, Chat & Live Urdu Translation">
<meta property="og:description" content="Video and voice calls, chat, an AI assistant and live translated captions in Urdu, English, Arabic and Chinese.">
<meta property="og:url" content="https://synora.gt.tc/">
<meta property="og:image" content="https://synora.gt.tc/assets/img/synora-logo.png">
<meta name="twitter:card" content="summary_large_image">
<meta name="application-name" content="Synora">
<link rel="apple-touch-icon" href="assets/img/synora-icon-256.png">
<script type="application/ld+json" nonce="<?= $nonce ?>">{"@context":"https://schema.org","@type":"WebApplication","name":"Synora","url":"https://synora.gt.tc/","applicationCategory":"CommunicationApplication","operatingSystem":"Any (web browser)","offers":{"@type":"Offer","price":"0","priceCurrency":"USD"},"description":"Free video and voice calls, chat, an AI assistant and live captions with real-time translation in Urdu, Roman Urdu, English, Arabic and Chinese.","inLanguage":["en","ur"]}</script>
<script nonce="<?= $nonce ?>">try{var p=localStorage.getItem("skype.theme")||"dark";var t=p==="system"?(matchMedia("(prefers-color-scheme: light)").matches?"light":"dark"):p;document.documentElement.dataset.theme=t;document.documentElement.dataset.bsTheme=t;}catch(e){}</script>
<link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link rel="stylesheet" href="assets/css/app.css?v=<?= $v('assets/css/app.css') ?>">
</head>
<body>
<div class="bg-orbs" aria-hidden="true"><i></i><i></i><i></i></div>
<div id="app"><div class="boot"><div class="loader-ring"></div></div></div>
<div id="call-root"></div>
<div id="toasts" aria-live="polite"></div>
<noscript><div style="padding:2rem;color:#fff;max-width:720px"><h1>Synora – free video calls, chat and live Urdu translation</h1>
<p>Synora is a free web app for HD video and voice calls, one-to-one and group chats, voice messages and file sharing. Its AI assistant can chat, translate, rewrite and summarise, and live captions translate calls in real time between Urdu, Roman Urdu, English, Arabic and Chinese.</p>
<p>Synora needs JavaScript enabled.</p></div></noscript>
<script type="module" src="assets/js/app.js?v=<?= $v('assets/js/app.js') ?>"></script>
</body>
</html>
