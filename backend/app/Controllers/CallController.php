<?php
declare(strict_types=1);

final class CallController
{
    public static function ice(array $p): void
    {
        Response::ok(['ice_servers' => CallService::iceServers(Auth::id())]);
    }

    public static function start(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('call_start', (string)$me, 20, 600);
        $d = Response::body();
        $type = Validator::enum($d, 'type', ['audio', 'video']);
        $call = CallService::start($me, (int)($d['conversation_id'] ?? 0), $type);
        Response::ok(['call' => $call, 'ice_servers' => CallService::iceServers($me)], 201);
    }

    public static function show(array $p): void
    {
        Response::ok(['call' => CallService::get((int)$p['id'], Auth::id())]);
    }

    public static function answer(array $p): void
    {
        $me = Auth::id();
        Response::ok(['call' => CallService::answer((int)$p['id'], $me), 'ice_servers' => CallService::iceServers($me)]);
    }

    public static function reject(array $p): void
    {
        CallService::reject((int)$p['id'], Auth::id());
        Response::ok();
    }

    public static function end(array $p): void
    {
        Response::ok(['call' => CallService::end((int)$p['id'], Auth::id())]);
    }

    public static function signal(array $p): void
    {
        $me = Auth::id();
        RateLimiter::check('call_signal', (string)$me, 600, 60);
        CallService::signal((int)$p['id'], $me, Response::body());
        Response::ok();
    }

    public static function poll(array $p): void
    {
        Response::ok(CallService::poll((int)$p['id'], Auth::id()));
    }

    public static function history(array $p): void
    {
        Response::ok(['calls' => CallService::history(Auth::id())]);
    }

    public static function translation(array $p): void
    {
        Response::ok(['settings' => CallService::setTranslation((int)$p['id'], Auth::id(), Response::body())]);
    }
}
