<?php
/**
 * Shared utilities for WebDAV server.
 * 
 * Path sanitization, client detection, config loading.
 */

/**
 * Resolve a request URI or Destination header with traversal protection.
 *
 * @param string $uri Request URI (path or absolute URL, percent-encoded)
 * @param string $storage Storage path
 * @return string|false Real path or false if path escapes storage
 */
function resolve_path(string $uri, string $storage) {
    return resolve_fs_path(uri_path($uri), $storage);
}

/**
 * Decoded path of a request URI or Destination header.
 */
function uri_path(string $uri): string {
    // Not parse_url(): it reads "//folder/file" as host "folder", which
    // turns a request for a sub-folder into a request for the storage root.
    $path = preg_replace('~^[a-z][a-z0-9+.-]*://[^/]*~i', '', $uri);
    $path = substr($path, 0, strcspn($path, '?#'));

    return rawurldecode($path);
}

/**
 * True if a path that would not resolve is inside storage and only lacks a
 * parent folder, as opposed to escaping storage.
 */
function is_missing_parent(string $uri, string $storage): bool {
    $storage_real = realpath($storage);
    $path = uri_path($uri);
    if ($storage_real === false || str_contains($path, "\0")) {
        return false;
    }

    $full_path = rtrim($storage, '/') . '/' . ltrim($path, '/');
    while (realpath($full_path) === false) {
        if (basename($full_path) === '..' || is_link($full_path)) {
            return false;
        }
        $full_path = dirname($full_path);
    }

    return path_within(realpath($full_path), $storage_real);
}

/**
 * Resolve an already-decoded path relative to storage.
 *
 * @param string $path Decoded path
 * @param string $storage Storage path
 * @return string|false Real path or false if path escapes storage
 */
function resolve_fs_path(string $path, string $storage) {
    $storage_real = realpath($storage);
    if ($storage_real === false || str_contains($path, "\0")) {
        return false;
    }

    $full_path = rtrim($storage, '/') . '/' . ltrim($path, '/');

    // Normalize path (resolve . and ..)
    $real = realpath($full_path);

    if ($real !== false) {
        // Path exists — verify it's inside storage
        return path_within($real, $storage_real) ? $real : false;
    }

    // Path doesn't exist yet (new resource) — verify parent is inside storage
    $parent_real = realpath(dirname($full_path));
    $name = basename($full_path);
    if ($parent_real === false || !path_within($parent_real, $storage_real)
        || $name === '..' || is_link($full_path)) {
        return false;
    }

    return $parent_real . '/' . $name;
}

/**
 * True if $path is $dir or lies below it. Both must be normalized.
 */
function path_within(string $path, string $dir): bool {
    return $path === $dir || str_starts_with($path, rtrim($dir, '/') . '/');
}

/**
 * True if $path is the storage directory itself.
 */
function is_storage_root(string $path, string $storage): bool {
    $real = realpath($path);
    return $real !== false && $real === realpath($storage);
}

/**
 * Check if client is macOS Finder.
 * 
 * @return bool
 */
function is_macos_finder(): bool {
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return str_contains($ua, 'Darwin') || str_contains($ua, 'WebDAVFS');
}

/**
 * Check if client is Windows MiniRedir.
 * 
 * @return bool
 */
function is_windows_miniredir(): bool {
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return str_contains($ua, 'Microsoft-WebDAV-MiniRedir');
}

/**
 * Check if client is GVFS (Linux).
 * 
 * @return bool
 */
function is_gvfs(): bool {
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return str_contains($ua, 'GVFS');
}

/**
 * True for the server's own temp files (incomplete uploads). Files such as
 * "movie.part.1" belong to the user and must not match.
 */
function is_temp_upload_name(string $name): bool {
    return preg_match('/\.part\.(?:[a-f0-9]{14}\.\d{8}|[a-f0-9]{16})$/', $name) === 1;
}

/**
 * A new temp file path in a folder. Kept short so that any valid target name
 * can be uploaded without passing the filesystem's 255 byte limit.
 */
function temp_upload_path(string $dir): string {
    return rtrim($dir, '/') . '/.upload.part.' . bin2hex(random_bytes(8));
}

/**
 * True if the last segment of a path can be listed in XML: valid UTF-8 with no
 * control characters.
 */
function is_valid_name(string $path): bool {
    $name = substr(strrchr('/' . $path, '/'), 1);
    return preg_match('/^[^\x00-\x1F\x7F\x{FFFE}\x{FFFF}]*$/Du', $name) === 1;
}

/**
 * XML escape wrapper.
 * 
 * @param string $str String to escape
 * @return string Escaped string
 */
function xml_escape(string $str): string {
    return htmlspecialchars($str, ENT_XML1, 'UTF-8');
}

/**
 * Load and validate configuration.
 * 
 * @return array Configuration array
 */
function load_config(): array {
    $config_path = dirname(__DIR__) . '/config.php';
    
    if (!file_exists($config_path)) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo '500 Server Error: Configuration file not found';
        exit;
    }
    
    $config = require $config_path;
    
    // Validate required keys
    $required_keys = ['auth', 'storage_path', 'max_upload_size', 'lock_dir', 'lock_timeout'];
    foreach ($required_keys as $key) {
        if (!isset($config[$key])) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "500 Server Error: Missing required config key: {$key}";
            exit;
        }
    }
    
    // Validate auth credentials
    if (!isset($config['auth']['username']) || !isset($config['auth']['password'])) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo '500 Server Error: Missing auth credentials in config';
        exit;
    }
    
    return $config;
}