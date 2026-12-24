<?php
/**
 * LOCK/UNLOCK + garbage collection for WebDAV server.
 * 
 * File-based lock storage with JSON metadata.
 */

/**
 * Handle LOCK request.
 * 
 * @param array $config Configuration array
 * @param string $path Resource path
 * @return void
 */
function handle_lock(array $config, string $path): void {
    $body = file_get_contents('php://input');
    $if_header = $_SERVER['HTTP_IF'] ?? '';
    $lock_dir = $config['lock_dir'];
    $lock_file = $lock_dir . md5($path) . '.lock';
    $timeout = $config['lock_timeout'] ?? 600;

    $lock_data = null;
    if (file_exists($lock_file)) {
        $data = json_decode(file_get_contents($lock_file), true);
        if ($data && $data['expires'] > time()) {
            $lock_data = $data;
        }
    }

    // A request with the current token refreshes the lock. A refresh has no
    // body, so this has to come before the XML is parsed.
    if ($lock_data !== null && str_contains($if_header, $lock_data['token'])) {
        $lock_data['created'] = time();
        $lock_data['expires'] = time() + $timeout;
        file_put_contents($lock_file, json_encode($lock_data), LOCK_EX);
        send_lock_response($lock_data);
        return;
    }

    if (trim($body) === '' && $if_header !== '') {
        dav_error(412, 'Precondition Failed');
        return;
    }

    // Parse XML body
    $xml = @simplexml_load_string($body);
    if ($xml === false) {
        dav_error(400, 'Bad Request');
        return;
    }

    if ($lock_data !== null) {
        dav_error(423, 'Locked');
        return;
    }

    // Extract lock scope and type
    $xml->registerXPathNamespace('D', 'DAV:');
    $scope = 'exclusive';
    $type = 'write';

    $scope_elements = $xml->xpath('//D:lockscope/*');
    if ($scope_elements) {
        $scope = $scope_elements[0]->getName();
    }

    $type_elements = $xml->xpath('//D:locktype/*');
    if ($type_elements) {
        $type = $type_elements[0]->getName();
    }

    // Owner is kept as plain text, noting whether it was given as an href
    $owner = '';
    $owner_is_href = false;
    $owner_elements = $xml->xpath('//D:owner');
    if ($owner_elements) {
        $hrefs = $owner_elements[0]->children('DAV:')->href;
        $owner_is_href = isset($hrefs[0]);
        $source = $owner_is_href ? $hrefs[0] : $owner_elements[0];
        $owner = trim(dom_import_simplexml($source)->textContent);
    }

    // Locking an unmapped URL creates an empty file (RFC 4918 7.3)
    $created = false;
    if (!file_exists($path)) {
        if (!is_dir(dirname($path))) {
            dav_error(409, 'Conflict');
            return;
        }
        if (!is_valid_name($path)) {
            dav_error(400, 'Bad Request');
            return;
        }
        $handle = fopen($path, 'x');
        if ($handle === false) {
            dav_error(500, 'Internal Server Error');
            return;
        }
        fclose($handle);
        $created = true;
    }

    // Generate lock token
    $token = 'opaquelocktoken:' . sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );

    // Create lock data
    $lock_data = [
        'token' => $token,
        'path' => $path,
        // The URL path, so the response never shows the server's own path
        'root' => substr(
            $root = preg_replace('~^[a-z][a-z0-9+.-]*://[^/]*~i', '', $_SERVER['REQUEST_URI'] ?? '/'),
            0,
            strcspn($root, '?#')
        ),
        'scope' => $scope,
        'type' => $type,
        'owner' => $owner,
        'owner_is_href' => $owner_is_href,
        'created' => time(),
        'expires' => time() + $timeout,
    ];

    // Ensure lock directory exists
    if (!is_dir($lock_dir)) {
        mkdir($lock_dir, 0755, true);
    }

    // Build the response first, so a failure cannot leave a lock whose token
    // the client never received
    $response = build_lock_response($lock_data);
    file_put_contents($lock_file, json_encode($lock_data), LOCK_EX);
    send_lock_response($lock_data, $response, $created ? 201 : 200);
}

/**
 * Build the XML body of a LOCK response.
 *
 * @param array $lock_data Lock metadata
 * @return string XML
 */
function build_lock_response(array $lock_data): string {
    $xml = new XMLWriter();
    $xml->openMemory();
    $xml->startDocument('1.0', 'utf-8');
    $xml->startElementNS('D', 'prop', 'DAV:');

    $xml->startElementNS('D', 'lockdiscovery', null);
    $xml->startElementNS('D', 'activelock', null);

    $xml->startElementNS('D', 'lockscope', null);
    $xml->startElementNS('D', $lock_data['scope'], null);
    $xml->endElement();
    $xml->endElement();

    $xml->startElementNS('D', 'locktype', null);
    $xml->startElementNS('D', $lock_data['type'], null);
    $xml->endElement();
    $xml->endElement();

    $xml->startElementNS('D', 'lockroot', null);
    $xml->startElementNS('D', 'href', null);
    $xml->text($lock_data['root'] ?? '');
    $xml->endElement();
    $xml->endElement();

    $xml->startElementNS('D', 'locktoken', null);
    $xml->startElementNS('D', 'href', null);
    $xml->text($lock_data['token']);
    $xml->endElement();
    $xml->endElement();

    $xml->startElementNS('D', 'timeout', null);
    $xml->text('Second-' . ($lock_data['expires'] - $lock_data['created']));
    $xml->endElement();

    if (($lock_data['owner'] ?? '') !== '') {
        $xml->startElementNS('D', 'owner', null);
        if (!empty($lock_data['owner_is_href'])) {
            $xml->startElementNS('D', 'href', null);
            $xml->text($lock_data['owner']);
            $xml->endElement();
        } else {
            $xml->text($lock_data['owner']);
        }
        $xml->endElement();
    }

    $xml->endElement(); // activelock
    $xml->endElement(); // lockdiscovery
    $xml->endElement(); // prop
    $xml->endDocument();

    return $xml->outputMemory();
}

/**
 * Send LOCK response.
 *
 * @param array $lock_data Lock metadata
 * @param string|null $body Prebuilt XML body
 * @param int $status HTTP status
 * @return void
 */
function send_lock_response(array $lock_data, ?string $body = null, int $status = 200): void {
    $body ??= build_lock_response($lock_data);

    http_response_code($status);
    header('Content-Type: application/xml; charset=utf-8');
    header('Lock-Token: <' . $lock_data['token'] . '>');
    header('Timeout: Second-' . ($lock_data['expires'] - $lock_data['created']));
    echo $body;
}

/**
 * Handle UNLOCK request.
 * 
 * @param array $config Configuration array
 * @param string $path Resource path
 * @return void
 */
function handle_unlock(array $config, string $path): void {
    // Get Lock-Token header
    $lock_token = $_SERVER['HTTP_LOCK_TOKEN'] ?? '';
    if (empty($lock_token)) {
        dav_error(400, 'Bad Request');
        return;
    }
    
    $lock_dir = $config['lock_dir'];
    $lock_file = $lock_dir . md5($path) . '.lock';
    
    // Check if lock exists
    if (!file_exists($lock_file)) {
        dav_error(409, 'Conflict');
        return;
    }
    
    // Read lock data
    $lock_data = json_decode(file_get_contents($lock_file), true);
    if (!$lock_data || !isset($lock_data['token'])) {
        dav_error(409, 'Conflict');
        return;
    }
    
    // Verify token matches. The header is sent as <token>.
    if ($lock_data['token'] !== trim($lock_token, " \t<>")) {
        dav_error(409, 'Conflict');
        return;
    }
    
    // Delete lock
    unlink($lock_file);
    
    http_response_code(204);
    header('Content-Length: 0');
}

/**
 * Check if resource is locked.
 * 
 * @param string $path Resource path
 * @return bool True if locked
 */
function is_locked(string $path, string $lock_dir = ''): bool {
    if (empty($lock_dir)) {
        $lock_dir = dirname(__DIR__) . '/data/.locks/';
    }
    $lock_file = $lock_dir . md5($path) . '.lock';
    
    if (!file_exists($lock_file)) {
        return false;
    }
    
    // Read lock data
    $lock_data = json_decode(file_get_contents($lock_file), true);
    
    // Check if lock is expired
    if ($lock_data && $lock_data['expires'] < time()) {
        unlink($lock_file);
        return false;
    }
    
    return true;
}

/**
 * Find live locks on a path or anything below it.
 *
 * @param string $path Resource path
 * @param string $lock_dir Lock directory
 * @return array Lock data keyed by lock file
 */
function find_locks(string $path, string $lock_dir): array {
    $found = [];
    // Not glob(): a lock directory containing "[" would match nothing
    foreach (is_dir($lock_dir) ? scandir($lock_dir) : [] as $name) {
        if (!str_ends_with($name, '.lock')) {
            continue;
        }
        $file = $lock_dir . $name;
        $data = json_decode((string) @file_get_contents($file), true);
        if ($data && isset($data['path']) && $data['expires'] > time()
            && path_within($data['path'], $path)) {
            $found[$file] = $data;
        }
    }
    return $found;
}

/**
 * True if the If header holds the token of every lock at or below a path.
 */
function locks_permit(string $path, string $lock_dir, string $if_header): bool {
    foreach (find_locks($path, $lock_dir) as $data) {
        if (!str_contains($if_header, $data['token'])) {
            return false;
        }
    }
    return true;
}

/**
 * Drop the locks of resources that are gone, at or below a path.
 */
function remove_gone_locks(string $path, string $lock_dir): void {
    clearstatcache();
    foreach (find_locks($path, $lock_dir) as $file => $data) {
        if (!file_exists($data['path'])) {
            @unlink($file);
        }
    }
}

/**
 * Garbage collect expired locks.
 * 
 * @param string $lock_dir Lock directory
 * @return void
 */
function gc_locks(string $lock_dir): void {
    if (!is_dir($lock_dir)) {
        return;
    }
    
    $files = glob($lock_dir . '*.lock');
    if ($files === false) {
        return;
    }
    
    $now = time();
    
    foreach ($files as $file) {
        $lock_data = json_decode(file_get_contents($file), true);
        if ($lock_data && $lock_data['expires'] < $now) {
            unlink($file);
        }
    }
}

/**
 * Validate lock token from If header.
 * 
 * @param string $path Resource path
 * @param string $if_header If header value
 * @param string $lock_dir Lock directory
 * @return bool True if lock token is valid
 */
function validate_lock_token(string $path, string $if_header, string $lock_dir): bool {
    if (empty($if_header)) {
        return false;
    }
    
    $lock_file = $lock_dir . md5($path) . '.lock';
    
    if (!file_exists($lock_file)) {
        return false;
    }
    
    $lock_data = json_decode(file_get_contents($lock_file), true);
    if (!$lock_data) {
        return false;
    }
    
    // Check if lock is expired
    if ($lock_data['expires'] < time()) {
        unlink($lock_file);
        return false;
    }
    
    // Check if If header contains the lock token
    return str_contains($if_header, $lock_data['token']);
}