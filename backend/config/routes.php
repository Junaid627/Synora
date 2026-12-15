<?php
declare(strict_types=1);

/** The complete REST API surface. access: public | auth | staff (moderator or admin) | admin */
return static function (Router $r): void {
    // Auth
    $r->add('GET',  '/auth/csrf',     [AuthController::class, 'csrf'], 'public');
    $r->add('GET',  '/auth/me',       [AuthController::class, 'me'], 'public');
    $r->add('POST', '/auth/register', [AuthController::class, 'register'], 'public');
    $r->add('POST', '/auth/login',    [AuthController::class, 'login'], 'public');
    $r->add('POST', '/auth/logout',   [AuthController::class, 'logout'], 'public');
    $r->add('POST', '/auth/verify',   [AuthController::class, 'verify'], 'public');
    $r->add('POST', '/auth/resend',   [AuthController::class, 'resend'], 'public');
    $r->add('POST', '/auth/forgot',   [AuthController::class, 'forgot'], 'public');
    $r->add('POST', '/auth/reset',    [AuthController::class, 'reset'], 'public');

    // Users & settings
    $r->add('GET',  '/users/search',  [UserController::class, 'search']);
    $r->add('GET',  '/users/{id}',    [UserController::class, 'show']);
    $r->add('PUT',  '/profile',       [UserController::class, 'updateProfile']);
    $r->add('POST', '/profile/avatar', [UserController::class, 'avatar']);
    $r->add('POST', '/profile/password', [UserController::class, 'password']);
    $r->add('POST', '/profile/email',    [UserController::class, 'changeEmail']);
    $r->add('GET',  '/sessions',         [UserController::class, 'sessions']);
    $r->add('POST', '/sessions/revoke-others', [UserController::class, 'revokeOthers']);
    $r->add('DELETE', '/sessions/{id}',  [UserController::class, 'revokeSession']);
    $r->add('GET',  '/settings',      [UserController::class, 'getSettings']);
    $r->add('PUT',  '/settings',      [UserController::class, 'putSettings']);
    $r->add('POST', '/reports',       [UserController::class, 'report']);

    // Contacts
    $r->add('GET',  '/contacts',               [ContactController::class, 'index']);
    $r->add('POST', '/contacts/request',       [ContactController::class, 'request']);
    $r->add('POST', '/contacts/block',         [ContactController::class, 'block']);
    $r->add('POST', '/contacts/unblock',       [ContactController::class, 'unblock']);
    $r->add('POST', '/contacts/{id}/accept',   [ContactController::class, 'accept']);
    $r->add('POST', '/contacts/{id}/reject',   [ContactController::class, 'reject']);
    $r->add('DELETE', '/contacts/{id}',        [ContactController::class, 'remove']);

    // Chat
    $r->add('GET',  '/conversations',                 [ChatController::class, 'conversations']);
    $r->add('POST', '/conversations/direct',          [ChatController::class, 'createDirect']);
    $r->add('POST', '/conversations/group',           [ChatController::class, 'createGroup']);
    $r->add('GET',  '/conversations/{id}',            [ChatController::class, 'show']);
    $r->add('POST', '/conversations/{id}/members',    [ChatController::class, 'addMembers']);
    $r->add('POST', '/conversations/{id}/leave',      [ChatController::class, 'leave']);
    $r->add('GET',  '/conversations/{id}/messages',   [ChatController::class, 'messages']);
    $r->add('POST', '/conversations/{id}/messages',   [ChatController::class, 'send']);
    $r->add('POST', '/conversations/{id}/upload',     [ChatController::class, 'upload']);
    $r->add('POST', '/conversations/{id}/read',       [ChatController::class, 'read']);
    $r->add('POST', '/conversations/{id}/typing',     [ChatController::class, 'typing']);
    $r->add('PUT',  '/messages/{id}',                 [ChatController::class, 'edit']);
    $r->add('DELETE', '/messages/{id}',               [ChatController::class, 'delete']);
    $r->add('POST', '/messages/{id}/reactions',       [ChatController::class, 'react']);
    $r->add('GET',  '/search/messages',               [ChatController::class, 'search']);
    $r->add('GET',  '/files/{id}',                    [FileController::class, 'show']);

    // Calls (WebRTC signaling + history)
    $r->add('GET',  '/calls/ice',                [CallController::class, 'ice']);
    $r->add('POST', '/calls/start',              [CallController::class, 'start']);
    $r->add('GET',  '/calls',                    [CallController::class, 'history']);
    $r->add('GET',  '/calls/{id}',               [CallController::class, 'show']);
    $r->add('POST', '/calls/{id}/answer',        [CallController::class, 'answer']);
    $r->add('POST', '/calls/{id}/reject',        [CallController::class, 'reject']);
    $r->add('POST', '/calls/{id}/end',           [CallController::class, 'end']);
    $r->add('POST', '/calls/{id}/signal',        [CallController::class, 'signal']);
    $r->add('GET',  '/calls/{id}/poll',          [CallController::class, 'poll']);
    $r->add('POST', '/calls/{id}/translation',   [CallController::class, 'translation']);

    // AI assistant
    $r->add('GET',  '/ai/status',                [AiController::class, 'status']);
    $r->add('GET',  '/ai/conversations',         [AiController::class, 'conversations']);
    $r->add('POST', '/ai/conversations',         [AiController::class, 'create']);
    $r->add('DELETE', '/ai/conversations/{id}',  [AiController::class, 'delete']);
    $r->add('POST', '/ai/chat',                  [AiController::class, 'chat']);
    $r->add('POST', '/ai/chat/stream',           [AiController::class, 'stream']);
    $r->add('POST', '/ai/live/token',            [AiWorkerController::class, 'liveToken']);
    $r->add('POST', '/ai/live/translate',        [AiController::class, 'liveTranslate']);
    $r->add('POST', '/ai/live/stt',              [AiController::class, 'liveStt']);
    $r->add('POST', '/ai/voice/preview',         [AiController::class, 'voicePreview']);
    $r->add('POST', '/ai/assist',                [AiController::class, 'assist']);
    $r->add('POST', '/ai/worker/heartbeat',      [AiWorkerController::class, 'heartbeat'], 'public');

    // Notifications & sync
    $r->add('GET',  '/notifications',            [NotificationController::class, 'index']);
    $r->add('POST', '/notifications/read',       [NotificationController::class, 'read']);
    $r->add('GET',  '/sync',                     [SyncController::class, 'index']);

    // Admin
    $r->add('GET',  '/admin/stats',              [AdminController::class, 'stats'], 'staff');
    $r->add('GET',  '/admin/users',              [AdminController::class, 'users'], 'staff');
    $r->add('GET',  '/admin/users/{id}',         [AdminController::class, 'userDetail'], 'staff');
    $r->add('POST', '/admin/users/{id}/status',  [AdminController::class, 'setStatus'], 'staff');
    $r->add('POST', '/admin/users/{id}/role',    [AdminController::class, 'setRole'], 'admin');
    $r->add('POST', '/admin/users/{id}/signout', [AdminController::class, 'signOutUser'], 'admin');
    $r->add('POST', '/admin/users/{id}/verify',  [AdminController::class, 'verifyUser'], 'admin');
    $r->add('GET',  '/admin/reports',            [AdminController::class, 'reports'], 'staff');
    $r->add('POST', '/admin/reports/{id}',       [AdminController::class, 'resolveReport'], 'staff');
    $r->add('GET',  '/admin/settings',           [AdminController::class, 'getSettings'], 'admin');
    $r->add('PUT',  '/admin/settings',           [AdminController::class, 'putSettings'], 'admin');
    $r->add('GET',  '/admin/audit/export',       [AdminController::class, 'auditExport'], 'admin');
    $r->add('GET',  '/admin/audit',              [AdminController::class, 'audit'], 'admin');
    $r->add('GET',  '/admin/security',           [AdminController::class, 'security'], 'admin');
};
