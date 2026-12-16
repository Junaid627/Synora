<?php
declare(strict_types=1);

final class AiController
{
    private static function botId(): int
    {
        return (int)Database::val("SELECT id FROM users WHERE role = 'bot' ORDER BY id LIMIT 1");
    }

    public static function status(array $p): void
    {
        Response::ok(['status' => AiService::status()]);
    }

    /** Plays a fixed sample sentence in the chosen voice so the user can hear it. The text cannot be chosen by the client. */
    public static function voicePreview(array $p): void
    {
        $d = Response::body();
        $lang = Validator::enum($d, 'lang', ['ur', 'ar', 'zh', 'en']);
        $voice = isset($d['voice']) && is_string($d['voice']) ? $d['voice'] : '';
        $known = array_column(AiService::worker()['voices'], 'id');
        if ($voice !== '' && !in_array($voice, $known, true)) {
            throw Validator::fail('voice', 'Unknown voice');
        }
        $ai = AiService::status();
        if (empty($ai['voice_engine'])) {
            throw new HttpException('No voice engine is working on the AI worker.', 503, 'voice_unavailable');
        }
        RateLimiter::check('voice_preview', (string)Auth::id(), 20, 60);
        $samples = ['ur' => 'یہ آپ کی آواز کا نمونہ ہے۔', 'ar' => 'هذه عينة من الصوت.', 'zh' => '这是语音示例。', 'en' => 'This is a sample of the voice.'];
        $speed = (float)UserService::settings(Auth::id())['tts_speed'];
        $payload = json_encode(['text' => $samples[$lang], 'lang' => $lang, 'voice' => $voice, 'speed' => $speed], JSON_UNESCAPED_UNICODE);
        $ch = curl_init(rtrim((string)Env::get('AI_WORKER_URL'), '/') . '/v1/tts');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], WorkerAuth::sign('POST', '/v1/tts', $payload)),
        ]);
        $wav = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($wav === false || $code !== 200 || substr((string)$wav, 0, 4) !== 'RIFF') {
            throw new HttpException('The voice could not be played right now.', 502, 'voice_failed');
        }
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
        header('Cache-Control: no-store');
        echo $wav;
        exit;
    }

    /**
     * Quick AI help inside a normal chat (Phase 9.3). Private to the caller: nothing is written into the conversation.
     * action: translate | rewrite | summarize | replies | ask. Works on a conversation the caller belongs to.
     */
    public static function assist(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('ai_assist', (string)$me, 30, 60);
        if (!SettingsService::bool('ai_enabled', true)) {
            throw new HttpException('AI features are disabled by the administrator', 503, 'ai_disabled');
        }
        $d = Response::body();
        $conv = ChatService::requireMember((int)($d['conversation_id'] ?? 0), $me);
        $action = Validator::enum($d, 'action', ['translate', 'rewrite', 'summarize', 'replies', 'ask']);
        $opts = [];
        $text = '';
        if (in_array($action, ['translate', 'rewrite', 'ask'], true)) {
            if (!empty($d['message_id']) && $action === 'translate') {
                $m = Database::one("SELECT body FROM messages WHERE id = ? AND conversation_id = ? AND type = 'text' AND deleted_at IS NULL", [(int)$d['message_id'], $conv['id']]);
                if (!$m || trim((string)$m['body']) === '') {
                    throw new HttpException('That message has no text to translate', 422);
                }
                $text = (string)$m['body'];
            } else {
                $text = Validator::str($d, 'text', 1, 4000);
            }
        }
        if ($action === 'translate') {
            $own = (string)(UserService::settings($me)['target_language'] ?? 'en');
            $opts['target_language'] = Validator::enum($d, 'target_language', SettingsService::languageCodes(), $own);
            $opts['source_language'] = 'auto';
        }
        if (in_array($action, ['summarize', 'replies', 'ask'], true)) {
            $limit = $action === 'summarize' ? 80 : 20;
            $rows = Database::all(
                "SELECT m.sender_id, p.display_name, m.body FROM messages m JOIN user_profiles p ON p.user_id = m.sender_id
                 WHERE m.conversation_id = ? AND m.type = 'text' AND m.deleted_at IS NULL ORDER BY m.id DESC LIMIT $limit",
                [$conv['id']]
            );
            $lines = array_map(static fn ($r) => ((int)$r['sender_id'] === $me ? 'Me' : $r['display_name']) . ': ' . $r['body'], array_reverse($rows));
            $opts['transcript'] = mb_substr(implode("\n", $lines), 0, 12000);
            if ($action !== 'ask' && $opts['transcript'] === '') {
                throw new HttpException('This chat has no text messages yet', 422);
            }
            if ($action === 'summarize') {
                $text = 'Summarize this chat';
            }
        }
        $messages = AiService::buildMessages([], $action, $text, $opts);
        $out = trim(AiService::chat($messages, static function (string $piece): void {
        }));
        if ($out === '') {
            throw new HttpException('The AI did not return an answer. Please try again.', 502, 'ai_empty');
        }
        $result = ['ok' => true, 'action' => $action, 'text' => $out];
        if ($action === 'replies') {
            $lines = array_values(array_filter(array_map(static fn ($l) => trim(preg_replace('/^[\-\*\d\.\)\s"“]+|["”]+$/u', '', $l) ?? ''), preg_split('/\R/u', $out) ?: [])));
            $result['replies'] = array_slice($lines, 0, 3);
        }
        Response::ok($result);
    }

    /**
     * Live captions in cloud mode: the browser recognises speech itself and sends the text here; this returns the translation.
     * Body: {text, source, target}. Short and rate-limited; nothing is stored.
     */
    public static function liveTranslate(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('ai_live', (string)$me, 240, 60);
        if (!SettingsService::bool('ai_enabled', true)) {
            throw new HttpException('AI features are disabled by the administrator', 503, 'ai_disabled');
        }
        $d = Response::body();
        $text = Validator::str($d, 'text', 1, 1500);
        $codes = SettingsService::languageCodes();
        $target = Validator::enum($d, 'target', $codes, 'en');
        $source = Validator::enum($d, 'source', array_merge(['auto'], $codes), 'auto');
        $t0 = microtime(true);
        $messages = AiService::buildMessages([], 'translate', $text, ['target_language' => $target, 'source_language' => $source]);
        $out = trim(AiService::chat($messages, static function (string $piece): void {
        }, AiService::fastModel(), 1500));
        if ($out === '') {
            throw new HttpException('Translation was empty.', 502, 'empty_translation');
        }
        Response::ok(['translation' => $out, 'translate_ms' => (int)((microtime(true) - $t0) * 1000)]);
    }

    /** Live captions: one spoken phrase (16 kHz WAV, max ~15 s) -> text, via Groq Whisper. Multipart: audio, lang. */
    public static function liveStt(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('ai_stt', (string)$me, 60, 60);
        if (!AiService::usesGroq()) {
            throw new HttpException('Cloud speech recognition is not configured', 503, 'stt_offline');
        }
        $f = $_FILES['audio'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] < 1000 || $f['size'] > 1_200_000) {
            throw new HttpException('Invalid audio', 422, 'stt_audio');
        }
        if (file_get_contents($f['tmp_name'], false, null, 0, 4) !== 'RIFF') {
            throw new HttpException('Invalid audio', 422, 'stt_audio');
        }
        $lang = (string)($_POST['lang'] ?? '');
        $lang = $lang === 'ur-Latn' ? 'ur' : $lang;
        $lang = in_array($lang, ['ur', 'ar', 'en', 'zh'], true) ? $lang : '';
        $t0 = microtime(true);
        $text = AiService::transcribe($f['tmp_name'], $lang);
        Response::ok(['text' => $text, 'stt_ms' => (int)((microtime(true) - $t0) * 1000)]);
    }

    public static function conversations(array $p): void
    {
        $rows = Database::all(
            "SELECT c.id, c.title, c.updated_at, c.last_message_at, c.created_at FROM conversations c
             JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? AND cm.left_at IS NULL
             WHERE c.type = 'ai' ORDER BY COALESCE(c.last_message_at, c.created_at) DESC, c.id DESC LIMIT 100",
            [Auth::id()]
        );
        Response::ok(['conversations' => array_map(static fn ($r) => ['id' => (int)$r['id'], 'title' => $r['title'] ?: 'New chat', 'updated_at' => Util::iso($r['last_message_at'] ?? $r['created_at'])], $rows)]);
    }

    public static function create(array $p): void
    {
        $me = Auth::id();
        $id = Database::transaction(static function () use ($me): int {
            $id = Database::insert("INSERT INTO conversations (type, title, created_by) VALUES ('ai', 'New chat', ?)", [$me]);
            Database::run('INSERT INTO conversation_members (conversation_id, user_id, role) VALUES (?,?,?)', [$id, $me, 'admin']);
            return $id;
        });
        Response::ok(['conversation' => ['id' => $id, 'title' => 'New chat']], 201);
    }

    public static function delete(array $p): void
    {
        $conv = ChatService::requireMember((int)$p['id'], Auth::id());
        if ($conv['type'] !== 'ai') {
            throw new HttpException('Not an AI chat', 400);
        }
        Database::run('DELETE FROM conversations WHERE id = ?', [$conv['id']]);
        Response::ok();
    }

    public static function chat(array $p): void
    {
        self::run(false);
    }

    public static function stream(array $p): void
    {
        self::run(true);
    }

    private static function run(bool $stream): void
    {
        $me = Auth::id();
        RateLimiter::check('ai_chat', (string)$me, 30, 60);
        $d = Response::body();
        $conv = ChatService::requireMember((int)($d['conversation_id'] ?? 0), $me);
        if ($conv['type'] !== 'ai') {
            throw new HttpException('Not an AI chat', 400);
        }
        if (!SettingsService::bool('ai_enabled', true)) {
            throw new HttpException('AI features are disabled by the administrator', 503, 'ai_disabled');
        }
        $action = Validator::enum($d, 'action', ['chat', 'translate', 'rewrite', 'summarize', 'email'], 'chat');
        $bot = self::botId();
        $retry = !empty($d['retry']);
        $opts = [];
        $userMsg = null;

        if ($retry) {
            $last = Database::one("SELECT * FROM messages WHERE conversation_id = ? AND sender_id <> ? AND type = 'text' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1", [$conv['id'], $bot]);
            if (!$last) {
                throw new HttpException('Nothing to retry', 400);
            }
            $text = (string)$last['body'];
            $afterLast = Database::val('SELECT 1 FROM messages WHERE conversation_id = ? AND id > ? AND sender_id = ? LIMIT 1', [$conv['id'], $last['id'], $bot]);
            if ($afterLast) {
                throw new HttpException('Nothing to retry', 400);
            }
        } else {
            $text = Validator::str($d, 'text', 1, 4000);
            if ($action === 'translate') {
                $opts['target_language'] = Validator::enum($d, 'target_language', SettingsService::languageCodes(), 'en');
                $opts['source_language'] = Validator::enum($d, 'source_language', array_merge(['auto'], SettingsService::languageCodes()), 'auto');
            }
            if ($action === 'summarize' && !empty($d['source_conversation_id'])) {
                $src = ChatService::requireMember((int)$d['source_conversation_id'], $me);
                $rows = Database::all(
                    "SELECT p.display_name, m.body FROM messages m JOIN user_profiles p ON p.user_id = m.sender_id
                     WHERE m.conversation_id = ? AND m.type = 'text' AND m.deleted_at IS NULL ORDER BY m.id DESC LIMIT 80",
                    [$src['id']]
                );
                $lines = array_map(static fn ($r) => $r['display_name'] . ': ' . $r['body'], array_reverse($rows));
                $opts['transcript'] = mb_substr(implode("\n", $lines), 0, 12000);
                if ($opts['transcript'] === '') {
                    throw new HttpException('That chat has no text messages to summarize', 422);
                }
            }
        }
        $history = [];
        foreach (array_reverse(Database::all(
            "SELECT sender_id, body FROM messages WHERE conversation_id = ? AND type = 'text' AND deleted_at IS NULL ORDER BY id DESC LIMIT 17",
            [$conv['id']]
        )) as $h) {
            $history[] = ['role' => (int)$h['sender_id'] === $bot ? 'assistant' : 'user', 'content' => mb_substr((string)$h['body'], 0, 3000)];
        }
        if (!$retry) {
            $userMsg = ChatService::send2($conv, $me, $text);
            if (($conv['title'] ?? '') === 'New chat') {
                Database::run('UPDATE conversations SET title = ? WHERE id = ?', [mb_substr($text, 0, 40), $conv['id']]);
            }
        } elseif ($history && end($history)['role'] === 'user') {
            array_pop($history);
        }
        $messages = AiService::buildMessages($history, $action, $text, $opts);
        $jobId = Database::insert("INSERT INTO ai_jobs (user_id, conversation_id, type, status, model, input_chars) VALUES (?,?,?,'running',?,?)", [$me, $conv['id'], $action === 'summarize' ? 'summary' : ($action === 'translate' ? 'translate' : 'chat'), AiService::model(), mb_strlen($text)]);
        $t0 = microtime(true);

        if ($stream) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            ini_set('zlib.output_compression', '0');
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-store');
            header('X-Accel-Buffering: no');
            header('X-Content-Type-Options: nosniff');
            $emit = static function (array $e): void {
                echo 'data: ' . json_encode($e, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
                echo str_repeat(' ', 0);
                flush();
            };
            if ($userMsg) {
                $emit(['type' => 'user', 'message' => $userMsg]);
            }
            echo ':' . str_repeat(' ', 2048) . "\n\n";
            flush();
        }
        try {
            $reply = AiService::chat($messages, $stream ? static function (string $delta) use ($emit): void {
                $emit(['type' => 'delta', 'text' => $delta]);
            } : static function (string $delta): void {
            });
            if ($reply === '') {
                throw new HttpException('The AI returned an empty answer. Please retry.', 502, 'ai_empty');
            }
            $id = Database::insert("INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'text', ?)", [$conv['id'], $bot, $reply]);
            Database::run('UPDATE conversations SET last_message_at = ? WHERE id = ?', [Database::now(), $conv['id']]);
            Database::run("UPDATE ai_jobs SET status = 'done', latency_ms = ?, finished_at = ? WHERE id = ?", [(int)((microtime(true) - $t0) * 1000), Database::now(), $jobId]);
            $botMsg = ChatService::one($id, $me);
            if ($stream) {
                $emit(['type' => 'done', 'message' => $botMsg]);
                return;
            }
            Response::ok(['user_message' => $userMsg, 'message' => $botMsg]);
        } catch (HttpException $e) {
            Database::run("UPDATE ai_jobs SET status = 'failed', error = ?, finished_at = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 250), Database::now(), $jobId]);
            if ($stream) {
                $emit(['type' => 'error', 'error' => $e->getMessage(), 'code' => $e->errorCode, 'retry' => true]);
                return;
            }
            throw $e;
        }
    }
}
