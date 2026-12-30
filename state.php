<?php
// state.php — Orimansi Church Timer backend
// Handles timer state, notices/alerts, PIN verification, and rate limiting

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$stateFile     = __DIR__ . '/state.json';
$pinFile       = __DIR__ . '/pin.json';   // stores the hashed PIN
$rateLimitFile = sys_get_temp_dir() . '/church_timer_rl_' . md5(__DIR__) . '.json';

// ── Default PIN is 1234 (change via Control UI or POST set-pin) ──
$defaultPin = password_hash('1234', PASSWORD_DEFAULT);

// ── Default state ──
$defaultState = [
    'minutes'         => 0,
    'command'         => 'idle',
    'setAt'           => 0,
    'endAt'           => 0,
    'totalSec'        => 0,
    'pausedRemaining' => 0,
    'label'           => '',
    'rev'             => '',
    'notice'          => null,
];

function strLength($str) {
    return function_exists('mb_strlen') ? mb_strlen($str, 'UTF-8') : strlen($str);
}

function makeRev() {
    return bin2hex(random_bytes(4));
}

function normalizeNotice($notice, $now) {
    if (!is_array($notice) || empty($notice['active'])) {
        return null;
    }
    $duration = intval($notice['duration'] ?? 0);
    $sentAt   = intval($notice['sentAt'] ?? 0);
    if ($duration > 0 && $sentAt > 0 && $now >= ($sentAt + $duration)) {
        return null;
    }
    return $notice;
}

function hydrateState($state, $default, $now) {
    $merged = array_merge($default, is_array($state) ? $state : []);
    $cmd = $merged['command'] ?? 'idle';
    $min = intval($merged['minutes'] ?? 0);
    $setAt = intval($merged['setAt'] ?? 0);

    if ($cmd === 'start' && $min > 0) {
        if (empty($merged['totalSec'])) {
            $merged['totalSec'] = $min * 60;
        }
        if (empty($merged['endAt']) && $setAt > 0) {
            $merged['endAt'] = $setAt + intval($merged['totalSec']);
        }
    }

    $merged['notice'] = normalizeNotice($merged['notice'] ?? null, $now);
    return $merged;
}

function readState($file, $default) {
    if (!file_exists($file)) return $default;
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : $default;
}

function writeState($file, $state) {
    file_put_contents($file, json_encode($state), LOCK_EX);
}

function getStoredHash($pinFile, $defaultPin) {
    if (!file_exists($pinFile)) return $defaultPin;
    $data = json_decode(file_get_contents($pinFile), true);
    return $data['hash'] ?? $defaultPin;
}

// ── PIN rate limiting (5 failures in 5 min => 5 min lockout per IP) ──
function getClientIp() {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function checkRateLimit($rateFile, $ip, $now) {
    $maxAttempts = 5;
    $windowSec   = 300;
    $data = readState($rateFile, []);
    $entry = $data[$ip] ?? null;
    if (!$entry) return [false, 0];

    if (!empty($entry['lockedUntil']) && $now < $entry['lockedUntil']) {
        return [true, $entry['lockedUntil'] - $now];
    }

    if (!empty($entry['firstAt']) && ($now - $entry['firstAt']) > $windowSec) {
        return [false, 0];
    }

    if (intval($entry['count'] ?? 0) >= $maxAttempts) {
        return [true, max(1, ($entry['firstAt'] + $windowSec) - $now)];
    }

    return [false, 0];
}

function recordPinFailure($rateFile, $ip, $now) {
    $maxAttempts = 5;
    $windowSec   = 300;
    $data = readState($rateFile, []);
    $entry = $data[$ip] ?? null;

    if (!$entry || ($now - intval($entry['firstAt'] ?? 0)) > $windowSec) {
        $entry = ['count' => 1, 'firstAt' => $now, 'lockedUntil' => 0];
    } else {
        $entry['count'] = intval($entry['count'] ?? 0) + 1;
        if ($entry['count'] >= $maxAttempts) {
            $entry['lockedUntil'] = $now + $windowSec;
        }
    }

    $data[$ip] = $entry;
    writeState($rateFile, $data);
}

function clearPinFailures($rateFile, $ip) {
    if (!file_exists($rateFile)) return;
    $data = readState($rateFile, []);
    if (isset($data[$ip])) {
        unset($data[$ip]);
        writeState($rateFile, $data);
    }
}

$method = $_SERVER['REQUEST_METHOD'];

// ── GET — timer page polls this (no auth needed) ──
if ($method === 'GET') {
    $now = time();
    $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
    $state['serverTime'] = $now;
    echo json_encode($state);
    exit;
}

// ── POST — all write operations ──
if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body || !isset($body['command'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request']);
        exit;
    }

    $command = $body['command'];
    $now     = time();
    $ip      = getClientIp();

    [$locked, $retryAfter] = checkRateLimit($rateLimitFile, $ip, $now);
    if ($locked) {
        $mins = max(1, (int)ceil($retryAfter / 60));
        http_response_code(429);
        echo json_encode([
            'ok'         => false,
            'error'      => "Too many failed PIN attempts. Try again in {$mins} min.",
            'retryAfter' => $retryAfter,
        ]);
        exit;
    }

    // ── PIN verification ──
    if ($command === 'verify-pin') {
        $pin = strval($body['pin'] ?? '');
        if ($pin === '') {
            http_response_code(400);
            echo json_encode(['error' => 'PIN required']);
            exit;
        }
        $hash = getStoredHash($pinFile, $defaultPin);
        if (password_verify($pin, $hash)) {
            clearPinFailures($rateLimitFile, $ip);
            echo json_encode(['ok' => true]);
        } else {
            recordPinFailure($rateLimitFile, $ip, $now);
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Incorrect PIN']);
        }
        exit;
    }

    // ── All other commands require valid PIN ──
    $pin = strval($body['pin'] ?? '');
    $hash = getStoredHash($pinFile, $defaultPin);

    if ($pin === '' || !password_verify($pin, $hash)) {
        recordPinFailure($rateLimitFile, $ip, $now);
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    clearPinFailures($rateLimitFile, $ip);

    // ── Change PIN ──
    if ($command === 'set-pin') {
        $newPin = strval($body['new_pin'] ?? '');
        $len = strlen($newPin);
        if ($len < 4 || $len > 8) {
            http_response_code(400);
            echo json_encode(['error' => 'PIN must be 4–8 characters']);
            exit;
        }
        writeState($pinFile, ['hash' => password_hash($newPin, PASSWORD_DEFAULT)]);
        echo json_encode(['ok' => true, 'message' => 'PIN updated']);
        exit;
    }

    // ── Send screen notice / alert (preserves running/paused timer) ──
    if ($command === 'send-notice') {
        $message = trim(strval($body['message'] ?? ''));
        $len = strLength($message);
        if ($len < 1 || $len > 240) {
            http_response_code(400);
            echo json_encode(['error' => 'Message must be 1–240 characters']);
            exit;
        }

        $type = ($body['type'] ?? 'notice') === 'alert' ? 'alert' : 'notice';
        $duration = max(0, min(600, intval($body['duration'] ?? 0)));

        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        $state['notice'] = [
            'id'       => makeRev(),
            'active'   => true,
            'message'  => $message,
            'type'     => $type,
            'sentAt'   => $now,
            'duration' => $duration,
        ];

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Clear screen notice / alert ──
    if ($command === 'clear-notice') {
        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        $state['notice'] = null;

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Pause active timer ──
    if ($command === 'pause') {
        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        if ($state['command'] !== 'start') {
            http_response_code(400);
            echo json_encode(['error' => 'No active timer to pause']);
            exit;
        }
        $state['pausedRemaining'] = intval($state['endAt']) - $now;
        $state['command'] = 'paused';
        $state['setAt']   = $now;
        $state['rev']     = makeRev();

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Resume paused timer ──
    if ($command === 'resume') {
        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        if ($state['command'] !== 'paused') {
            http_response_code(400);
            echo json_encode(['error' => 'Timer is not paused']);
            exit;
        }
        $rem = intval($state['pausedRemaining'] ?? 0);
        $state['command']         = 'start';
        $state['endAt']           = $now + $rem;
        $state['pausedRemaining'] = 0;
        $state['setAt']           = $now;
        $state['rev']             = makeRev();

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Adjust running/paused timer by +/- minutes ──
    if ($command === 'add-minutes') {
        $delta = intval($body['delta'] ?? 0);
        if ($delta === 0 || $delta < -60 || $delta > 60) {
            http_response_code(400);
            echo json_encode(['error' => 'Delta must be between -60 and +60 minutes']);
            exit;
        }

        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        if ($state['command'] !== 'start' && $state['command'] !== 'paused') {
            http_response_code(400);
            echo json_encode(['error' => 'No active timer to adjust']);
            exit;
        }

        $deltaSec = $delta * 60;
        $prevTotal = max(60, intval($state['totalSec'] ?? ($state['minutes'] * 60)));

        if ($state['command'] === 'start') {
            $curEnd = intval($state['endAt']);
            $newEnd = ($now > $curEnd && $deltaSec > 0) ? ($now + $deltaSec) : ($curEnd + $deltaSec);
            $newTotal = max(60, $prevTotal + $deltaSec, $newEnd - $now);
            $state['endAt'] = $newEnd;
        } else {
            $curRem = intval($state['pausedRemaining']);
            $newRem = ($curRem < 0 && $deltaSec > 0) ? $deltaSec : ($curRem + $deltaSec);
            $newTotal = max(60, $prevTotal + $deltaSec, $newRem);
            $state['pausedRemaining'] = $newRem;
        }

        $state['totalSec'] = $newTotal;
        $state['minutes']  = max(1, (int)ceil($newTotal / 60));
        $state['rev']      = makeRev();

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Update session label without restarting timer ──
    if ($command === 'set-label') {
        $label = trim(strval($body['label'] ?? ''));
        if (strLength($label) > 60) {
            http_response_code(400);
            echo json_encode(['error' => 'Label must be 60 characters or fewer']);
            exit;
        }
        $state = hydrateState(readState($stateFile, $defaultState), $defaultState, $now);
        $state['label'] = $label;
        $state['rev']   = makeRev();

        writeState($stateFile, $state);
        $state['serverTime'] = $now;
        echo json_encode(['ok' => true, 'state' => $state]);
        exit;
    }

    // ── Timer commands: start / reset / idle ──
    $minutes = intval($body['minutes'] ?? 0);

    if (!in_array($command, ['start', 'reset', 'idle'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid command']);
        exit;
    }
    if ($command === 'start' && ($minutes < 1 || $minutes > 600)) {
        http_response_code(400);
        echo json_encode(['error' => 'Minutes must be 1–600']);
        exit;
    }

    if ($command === 'start') {
        $label = trim(strval($body['label'] ?? ''));
        if (strLength($label) > 60) {
            http_response_code(400);
            echo json_encode(['error' => 'Label must be 60 characters or fewer']);
            exit;
        }
        $totalSec = $minutes * 60;
        $state = [
            'minutes'         => $minutes,
            'command'         => 'start',
            'setAt'           => $now,
            'endAt'           => $now + $totalSec,
            'totalSec'        => $totalSec,
            'pausedRemaining' => 0,
            'label'           => $label,
            'rev'             => makeRev(),
            'notice'          => null,
        ];
    } else {
        $state = [
            'minutes'         => 0,
            'command'         => $command,
            'setAt'           => $now,
            'endAt'           => 0,
            'totalSec'        => 0,
            'pausedRemaining' => 0,
            'label'           => '',
            'rev'             => makeRev(),
            'notice'          => null,
        ];
    }

    writeState($stateFile, $state);
    $state['serverTime'] = $now;
    echo json_encode(['ok' => true, 'state' => $state]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
