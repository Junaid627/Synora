<?php
declare(strict_types=1);

final class ChatController
{
    public static function conversations(array $p): void
    {
        Response::ok(['conversations' => ChatService::listConversations(Auth::id())]);
    }

    public static function show(array $p): void
    {
        Response::ok(['conversation' => ChatService::details((int)$p['id'], Auth::id())]);
    }

    public static function createDirect(array $p): void
    {
        $me = Auth::id();
        $id = ChatService::directConversation($me, (int)(Response::body()['user_id'] ?? 0));
        Response::ok(['conversation_id' => $id]);
    }

    public static function createGroup(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('group_create', (string)$me, 10, 3600);
        $d = Response::body();
        $title = Validator::str($d, 'title', 2, 80);
        $ids = is_array($d['member_ids'] ?? null) ? $d['member_ids'] : [];
        Response::ok(['conversation_id' => ChatService::createGroup($me, $title, $ids)], 201);
    }

    public static function addMembers(array $p): void
    {
        $ids = Response::body()['user_ids'] ?? [];
        ChatService::addMembers((int)$p['id'], Auth::id(), is_array($ids) ? $ids : []);
        Response::ok(['conversation' => ChatService::details((int)$p['id'], Auth::id())]);
    }

    public static function leave(array $p): void
    {
        ChatService::leave((int)$p['id'], Auth::id());
        Response::ok();
    }

    public static function messages(array $p): void
    {
        Response::ok(ChatService::fetch((int)$p['id'], Auth::id(), $_GET));
    }

    public static function send(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('send_message', (string)$me, 90, 60);
        Response::ok(['message' => ChatService::send((int)$p['id'], $me, Response::body())], 201);
    }

    public static function upload(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('upload', (string)$me, 40, 600);
        $convId = (int)$p['id'];
        ChatService::requireMember($convId, $me);
        if (empty($_FILES['file'])) {
            throw new HttpException('Choose a file', 422);
        }
        $voice = !empty($_POST['voice']);
        $file = Uploader::store($_FILES['file'], $voice ? 'voice' : 'attachment', $me);
        try {
            $msg = ChatService::send($convId, $me, [
                'file_id' => $file['id'], 'type' => $voice ? 'voice' : 'file', 'body' => mb_substr(trim((string)($_POST['caption'] ?? '')), 0, 1000),
                'reply_to_message_id' => $_POST['reply_to_message_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            FileService::remove((int)$file['id']);
            throw $e;
        }
        Response::ok(['message' => $msg], 201);
    }

    public static function read(array $p): void
    {
        ChatService::markRead((int)$p['id'], Auth::id(), (int)(Response::body()['last_message_id'] ?? 0));
        Response::ok();
    }

    public static function typing(array $p): void
    {
        ChatService::typing((int)$p['id'], Auth::id());
        Response::ok();
    }

    public static function edit(array $p): void
    {
        $body = Validator::str(Response::body(), 'body', 1, 5000);
        Response::ok(['message' => ChatService::edit((int)$p['id'], Auth::id(), $body)]);
    }

    public static function delete(array $p): void
    {
        ChatService::delete((int)$p['id'], Auth::id());
        Response::ok();
    }

    public static function react(array $p): void
    {
        ChatService::toggleReaction((int)$p['id'], Auth::id(), (string)(Response::body()['emoji'] ?? ''));
        Response::ok();
    }

    public static function search(array $p): void
    {
        $q = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            Response::ok(['messages' => []]);
            return;
        }
        $me = Auth::id();
        RateLimiter::check('search', (string)$me, 60, 60);
        $conv = !empty($_GET['conversation_id']) ? (int)$_GET['conversation_id'] : null;
        Response::ok(['messages' => ChatService::search($me, $q, $conv)]);
    }
}
