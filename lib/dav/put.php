<?php
/**
 * PUT request handler.
 *
 * Handles file uploads with atomic write and lock checking.
 */

/**
 * Handle PUT request.
 *
 * @param array $config Configuration array
 * @param string $path Resolved filesystem path
 * @return void
 */
function handle_put(array $config, string $path): void {
    // A file cannot replace a collection
    if (is_dir($path)) {
        dav_error(405, 'Method Not Allowed');
        return;
    }

    // Check if resource is locked
    if (is_locked($path, $config['lock_dir'])) {
        // Check for valid If header
        $if_header = $_SERVER['HTTP_IF'] ?? '';
        if (empty($if_header)) {
            dav_error(423, 'Locked');
            return;
        }
        // Validate lock token
        if (!validate_lock_token($path, $if_header, $config['lock_dir'])) {
            dav_error(423, 'Locked');
            return;
        }
    }

    if (!put_preconditions_hold($path)) {
        dav_error(412, 'Precondition Failed');
        return;
    }

    // Ensure parent directory exists
    $parent = dirname($path);
    if (!is_dir($parent)) {
        dav_error(409, 'Conflict');
        return;
    }

    // Existing files with odd names can still be replaced
    if (!file_exists($path) && !is_valid_name($path)) {
        dav_error(400, 'Bad Request');
        return;
    }

    // Create temporary file for atomic write
    $tmpfile = temp_upload_path($parent);

    // Register cleanup function for connection abort
    register_shutdown_function(function () use ($tmpfile) {
        if (connection_aborted() && file_exists($tmpfile)) {
            unlink($tmpfile);
        }
    });

    $in = fopen('php://input', 'rb');
    $out = fopen($tmpfile, 'wb');

    if ($in === false || $out === false) {
        dav_error(500, 'Internal Server Error');
        return;
    }

    // Streaming byte counter — no size limit for WebDAV (php://input streams directly)
    $written = 0;
    $failed = false;

    while (!feof($in)) {
        $chunk = fread($in, 8192);
        if ($chunk === false || fwrite($out, $chunk) !== strlen($chunk)) {
            $failed = true;
            break;
        }
        $written += strlen($chunk);
    }

    fclose($in);
    $failed = !fclose($out) || $failed;

    // An interrupted upload or full disk must not replace the existing file.
    // macOS Finder sends chunked bodies with X-Expected-Entity-Length.
    $expected = $_SERVER['CONTENT_LENGTH'] ?? '';
    if ($expected === '') {
        $expected = $_SERVER['HTTP_X_EXPECTED_ENTITY_LENGTH'] ?? '';
    }
    if ($failed || ($expected !== '' && $written !== (int) $expected)) {
        unlink($tmpfile);
        dav_error($failed ? 507 : 400, $failed ? 'Insufficient Storage' : 'Bad Request');
        return;
    }

    // Atomic rename
    $existed = file_exists($path);
    if (!rename($tmpfile, $path)) {
        unlink($tmpfile);
        dav_error(500, 'Internal Server Error');
        return;
    }

    http_response_code($existed ? 204 : 201);
    header('Content-Length: 0');
}

/**
 * Check If-Match and If-None-Match, so a client does not overwrite a version
 * it has not seen.
 */
function put_preconditions_hold(string $path): bool {
    $etag = file_exists($path) ? sprintf('"%x-%x"', filemtime($path), filesize($path)) : null;
    // Compression in the web server marks the ETag it sends on GET ("...-gzip"
    // or W/"..."), and clients hand that value back
    $matches = function (string $header) use ($etag): bool {
        $tags = preg_replace('~^\s*W/|-(?:gzip|br|zstd)(?="\s*$)~', '', explode(',', $header));
        return $etag !== null
            && (trim($header) === '*' || in_array($etag, array_map('trim', $tags), true));
    };

    $if_match = $_SERVER['HTTP_IF_MATCH'] ?? '';
    if ($if_match !== '' && !$matches($if_match)) {
        return false;
    }
    $if_none_match = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    return $if_none_match === '' || !$matches($if_none_match);
}
