<?php
/**
 * GET api/workspace_stream.php?id=<workspace_id>
 * Server-Sent Events stream: pushes a "version" event whenever the
 * workspace changes (expense/settlement/invite/member activity).
 *
 * Protocol:
 *   event: version   data: <new version>   -> client refetches workspace_state
 *   event: ping      data: <unix time>     -> keep-alive (15 s)
 *   event: closed    data: reason          -> membership ended, client should stop
 *   event: bye       data: reconnect       -> 30 min time-box ended, EventSource auto-reconnects
 *
 * Implementation notes:
 *  - session_write_close() before the loop so the user's other requests
 *    are never blocked by the open stream (file-based session locking).
 *  - set_time_limit(0): stream outlives the 30 s PHP web limit.
 *  - heartbeat every 15 s keeps Apache/proxies from timing the socket out.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/workspace_api.php';

wsMethod('GET');
$uid = wsAuth();

$wsId = wsId();
// must be an active member to receive the stream
$me = wsActiveMember($conn, $wsId, $uid);

// ── Prepare a non-blocking, long-lived response ─────────────────────
set_time_limit(0);
ignore_user_abort(true);
session_write_close();          // release the session lock immediately

if (function_exists('header_remove')) {
    @header_remove('X-RateLimit-Remaining');
    @header_remove('Retry-After');
}
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // disable proxy buffering (nginx etc.)

@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
while (ob_get_level() > 0) {
    @ob_end_flush();
}
ob_implicit_flush(true);

function sseSend(string $event, string $data): void {
    echo "event: $event\ndata: $data\n\n";
    flush();
}

$sentInitial = false;
$lastVersion = -1;
$lastBeat = time();
$started = time();

while ((time() - $started) < 1800) {   // 30 min time-box; client auto-reconnects
    // membership + version in one indexed query; kicked members get 'closed'
    $row = Security::fetchOne($conn,
        "SELECT w.version
         FROM workspace_members m
         JOIN workspaces w ON w.id = m.workspace_id
         WHERE m.workspace_id = ? AND m.user_id = ? AND m.status = 'active'",
        [$wsId, $uid], 'ii');

    if (!$row) {
        sseSend('closed', 'membership ended');
        exit();
    }

    $version = (int) $row['version'];

    if (!$sentInitial) {
        // first event: current version so the client can sync immediately
        sseSend('version', (string) $version);
        $lastVersion = $version;
        $sentInitial = true;
        $lastBeat = time();
    } elseif ($version !== $lastVersion) {
        sseSend('version', (string) $version);
        $lastVersion = $version;
        $lastBeat = time();
    } elseif ((time() - $lastBeat) >= 15) {
        sseSend('ping', (string) time());
        $lastBeat = time();
    }

    if (connection_aborted()) {
        break;
    }
    sleep(2);   // cheap poll of one indexed row every 2 s
}

sseSend('bye', 'reconnect');
