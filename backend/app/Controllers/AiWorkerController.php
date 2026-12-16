<?php
declare(strict_types=1);

final class AiWorkerController
{
    /** Called every ~15 s by the Windows AI worker. Authenticated with HMAC (no session / CSRF). */
    public static function heartbeat(array $p): void
    {
        $d = json_decode(WorkerAuth::verifyIncoming('/ai/worker/heartbeat'), true);
        if (!is_array($d)) {
            throw new HttpException('Invalid heartbeat', 400);
        }
        $stopping = ($d['status'] ?? 'online') === 'stopping';
        $info = [
            'version' => mb_substr((string)($d['version'] ?? ''), 0, 40),
            'ollama' => (bool)($d['ollama'] ?? false),
            'models' => array_slice(array_map(static fn ($m) => mb_substr((string)$m, 0, 80), is_array($d['models'] ?? null) ? $d['models'] : []), 0, 50),
            'engines' => [
                'stt' => (bool)($d['engines']['stt'] ?? false),
                'tts' => (bool)($d['engines']['tts'] ?? false),
                'live' => (bool)($d['engines']['live'] ?? false),
            ],
            'voices' => self::cleanVoices($d['voices'] ?? []),
        ];
        SettingsService::set('ai.worker.heartbeat_at', $stopping ? '' : Database::now());
        SettingsService::set('ai.worker.info', json_encode($info));
        Response::ok(['server_time' => time(), 'chat_model' => AiService::model()]);
    }

    /** Only well-formed voice descriptions from the worker are stored (id/name/lang/engine/neural). */
    private static function cleanVoices($list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, 40) : [] as $v) {
            if (!is_array($v) || !preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', (string)($v['id'] ?? ''))) {
                continue;
            }
            $lang = (string)($v['lang'] ?? '');
            if (!in_array($lang, ['ur', 'ar', 'zh', 'en'], true)) {
                continue;
            }
            $out[] = [
                'id' => (string)$v['id'], 'name' => mb_substr((string)($v['name'] ?? $v['id']), 0, 60), 'lang' => $lang,
                'engine' => in_array($v['engine'] ?? '', ['espeak', 'piper'], true) ? $v['engine'] : 'other', 'neural' => !empty($v['neural']),
            ];
        }
        return $out;
    }

    /**
     * Short-lived token a browser presents to the worker's live-captions socket (ws /live).
     * Body: {call_id} for a real call, or {test:true} for the single-person microphone test in Settings.
     */
    public static function liveToken(array $p): void
    {
        $me = Auth::id();
        $d = Response::body();
        $test = !empty($d['test']);
        if ($test) {
            $room = 'test-' . $me;
        } else {
            $callId = (int)($d['call_id'] ?? 0);
            $call = CallService::get($callId, $me);
            if (!in_array($call['status'], ['ringing', 'active'], true)) {
                throw new HttpException('Call is not active', 409, 'call_gone');
            }
            $room = $callId;
        }
        $ai = AiService::status();
        if (!$ai['live_translation']) {
            throw new HttpException('AI translation is unavailable right now. Your call continues normally.', 503, 'ai_offline');
        }
        $s = UserService::settings($me);
        if (!$s['ai_speech_consent']) {
            throw new HttpException('Allow AI to process your speech in Settings first.', 403, 'ai_consent');
        }
        // Voice is allowed only when a voice engine really works on the worker AND the administrator switched it on.
        // The microphone test may try voice before the switch so the voices can be tested first. The browser can never override this:
        // the worker reads voice_ok from this signed token only.
        $voiceOk = !empty($ai['voice_engine']) && ($test || !empty($ai['voice_enabled']));
        // The address the BROWSER uses (a phone cannot reach 127.0.0.1 of the laptop). AI_WORKER_URL stays the address PHP itself uses.
        $url = (string)(Env::get('AI_WORKER_PUBLIC_URL', '') ?: Env::get('AI_WORKER_URL', ''));
        $url = preg_replace('#^http#', 'ws', rtrim($url, '/')) . '/live';
        $pageIsHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        if ($pageIsHttps && str_starts_with($url, 'ws://')) {
            // A secure page cannot open ws://... (browsers block it), so say why instead of reconnecting forever.
            throw new HttpException('Live captions need a public secure (https) address for the AI worker. Run start-demo.bat, or set AI_WORKER_PUBLIC_URL in .env.', 503, 'ai_unreachable');
        }
        $secret = hash_hmac('sha256', 'live-token', WorkerAuth::key());
        $token = Jwt::encode([
            'sub' => $me, 'name' => (string)(Auth::user()['display_name'] ?? ''), 'call' => $room, 'solo' => $test,
            'iat' => time(), 'exp' => time() + 600,
            'mode' => $s['ai_translation_mode'], 'spoken' => $s['spoken_language'], 'target' => $s['target_language'],
            'voice' => $s['tts_voice'], 'speed' => $s['tts_speed'], 'voice_ok' => $voiceOk,
        ], $secret);
        Response::ok(['url' => $url, 'token' => $token, 'expires_in' => 600, 'voice_ok' => $voiceOk]);
    }
}
