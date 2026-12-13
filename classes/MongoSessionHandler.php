<?php

class MongoSessionHandler implements SessionHandlerInterface {
    private $collection;

    public function __construct($collection) {
        $this->collection = $collection;
    }

    public static function logDiagnostic($event, $details = [], $failure = false) {
        global $cookie_secret, $hostname;

        // Routine tracing ends 2026-11-30 03:10 UTC; failures remain available.
        if (strncmp($_SERVER['REQUEST_URI'] ?? '', '/ccp', 4) !== 0 || (!$failure && time() >= 1796008240)) return;
        if (!is_string($cookie_secret) || strlen($cookie_secret) < 16) return;

        try {
            static $requestId = null;
            if ($requestId === null) $requestId = bin2hex(random_bytes(8));
            $cookie = $_COOKIE[session_name()] ?? null;
            $sessionId = session_id();
            $state = $_SESSION['oauth2State'] ?? null;
            $returnedState = $_GET['state'] ?? null;
            preg_match_all('/(?:^|;\s*)' . preg_quote(session_name(), '/') . '=/', $_SERVER['HTTP_COOKIE'] ?? '', $cookies);
            $record = [
                'event' => $event,
                'request_id' => $requestId,
                'server' => $hostname,
                'session_status' => session_status(),
                'cookie_present' => is_string($cookie) && $cookie !== '',
                'cookie_count' => count($cookies[0]),
                'cookie_hash' => is_string($cookie) && $cookie !== '' ? hash_hmac('sha256', $cookie, $cookie_secret) : null,
                'session_hash' => $sessionId !== '' ? hash_hmac('sha256', $sessionId, $cookie_secret) : null,
                'state_hash' => is_string($state) && $state !== '' ? hash_hmac('sha256', $state, $cookie_secret) : null,
                'returned_state_hash' => is_string($returnedState) && $returnedState !== '' ? hash_hmac('sha256', $returnedState, $cookie_secret) : null,
                'details' => $details,
            ];
            error_log('SESSION_DIAGNOSTIC ' . json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        } catch (\Throwable $e) {
            // Diagnostics must never interrupt authentication.
        }
    }

    public function open($savePath, $sessionName) { return true; }
    public function close() { return true; }

    public function create_sid(): string {
        return bin2hex(random_bytes(32));
    }

    public function validateId($id): bool {
        return $this->collection->findOne(['_id' => $id], ['projection' => ['_id' => 1]]) !== null;
    }

    public function read($id) {
        try {
            $doc = $this->collection->findOne(['_id' => $id]);
            $data = $doc['data'] ?? '';
            self::logDiagnostic('read', ['found' => $doc !== null, 'bytes' => strlen($data)]);
            return $data;
        } catch (\Throwable $e) {
            self::logDiagnostic('read_error', ['exception' => get_class($e), 'code' => $e->getCode()], true);
            throw $e;
        }
    }

    public function write($id, $data) {
        global $hostname, $ip;

        // An overlapping anonymous request must not erase a login's saved session.
        if ($data === '' || $data === 'slim.flash|a:0:{}') return true;

        try {
            $this->collection->updateOne(
                ['_id' => $id],
                ['$set' => [
                        'server' => $hostname,
                        'data' => $data,
                        'updatedAt' => new MongoDB\BSON\UTCDateTime(),
                        'characterID' => @$_SESSION['characterID'],
                        'characterName' => @$_SESSION['characterName'],
                        'ownerHash' => @$_SESSION['ownerHash'],
                    ]
                ],
                [
                    'upsert' => true,
                    'writeConcern' => new \MongoDB\Driver\WriteConcern('majority')
                ]
            );
            self::logDiagnostic('write', ['bytes' => strlen($data)]);
        } catch (\Throwable $e) {
            self::logDiagnostic('write_error', ['exception' => get_class($e), 'code' => $e->getCode()], true);
            throw $e;
        }
        //Util::zout("Session saved for $ip " . @$_SESSION['characterID'] . "\n" . print_r($data, true));
        return true;
    }

    public function destroy($id) {
        $this->collection->deleteOne(['_id' => $id]);
        return true;
    }

    public function gc($maxlifetime) {
        return true;
    }
}
