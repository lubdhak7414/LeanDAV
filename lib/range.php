<?php
/**
 * HTTP Range request parsing and 206 responses.
 * 
 * Enables resumable downloads, video seeking, and bandwidth reduction.
 */

/**
 * Parse Range header and send partial content response.
 * 
 * @param string $filepath Path to file
 * @param int $filesize File size in bytes
 * @return bool True if range was handled, false if no Range header
 */
function handle_range_request(string $filepath, int $filesize, string $etag, int $mtime): bool {
    // Check for Range header
    $range_header = $_SERVER['HTTP_RANGE'] ?? '';
    if (empty($range_header)) {
        return false;
    }
    
    // If-Range: a resumed download whose file has changed gets the whole file
    $if_range = $_SERVER['HTTP_IF_RANGE'] ?? '';
    if ($if_range !== '' && $if_range !== $etag
        && $if_range !== gmdate('D, d M Y H:i:s', $mtime) . ' GMT') {
        return false;
    }

    // One range: start-end, start- or -suffix. Anything else (including
    // several ranges) is ignored and the whole file is sent.
    if (!preg_match('/^bytes=(\d*)-(\d*)$/', $range_header, $matches)
        || ($matches[1] === '' && $matches[2] === '')) {
        return false;
    }

    if ($matches[1] === '') {
        // The last N bytes
        $suffix = (int)$matches[2];
        $start = $suffix > 0 ? max(0, $filesize - $suffix) : $filesize;
        $end = $filesize - 1;
    } else {
        $start = (int)$matches[1];
        $end = $matches[2] !== '' ? (int)$matches[2] : $filesize - 1;
        if ($matches[2] !== '' && $end < $start) {
            return false;
        }
    }

    // Validate range
    if ($start >= $filesize) {
        // Range not satisfiable
        http_response_code(416);
        header('Content-Range: bytes */' . $filesize);
        header('Content-Length: 0');
        return true;
    }
    
    // Adjust end if it exceeds file size
    if ($end >= $filesize) {
        $end = $filesize - 1;
    }
    
    // Calculate content length
    $content_length = $end - $start + 1;
    
    // Set headers for partial content
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $filesize);
    header('Content-Length: ' . $content_length);
    header('Accept-Ranges: bytes');
    
    // Stream the requested range
    $fh = fopen($filepath, 'rb');
    if ($fh === false) {
        http_response_code(500);
        header('Content-Length: 0');
        return true;
    }
    
    fseek($fh, $start);
    
    $remaining = $content_length;
    while ($remaining > 0 && !feof($fh)) {
        $chunk_size = min(8192, $remaining);
        $chunk = fread($fh, $chunk_size);
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    
    fclose($fh);
    return true;
}