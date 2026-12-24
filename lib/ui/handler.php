<?php
/**
 * UI request handler.
 *
 * Routes UI requests to appropriate actions or dashboard.
 */

/**
 * Handle UI requests (browser-based management).
 *
 * @param array $config Configuration array
 * @return void
 */
function handle_ui_request(array $config): void {
    $action = $_GET['action'] ?? null;
    $path = $_GET['path'] ?? '/';

    // Handle UI actions
    if ($action) {
        handle_ui_action($config, $action, $path);
        return;
    }

    // Render dashboard
    render_dashboard($config, $path);
}

/**
 * Handle UI actions (upload, download, mkdir, delete, rename).
 *
 * @param array $config Configuration array
 * @param string $action Action to perform
 * @param string $path Resource path
 * @return void
 */
function handle_ui_action(array $config, string $action, string $path): void {
    // When the request body exceeds post_max_size PHP discards $_POST and
    // $_FILES, so the csrf_token disappears and the CSRF check below would give
    // a misleading error. Detect this early.
    $post_max = ini_get('post_max_size');
    // Shorthand such as "8M"; ini_parse_quantity() needs PHP 8.2
    $unit = stripos('kmg', substr($post_max, -1));
    $limit = (int) $post_max * ($unit === false ? 1 : 1024 ** ($unit + 1));
    if ($limit > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
        http_response_code(413);
        echo 'Upload failed: file exceeds server limit (' . $post_max . ' max). Increase post_max_size and upload_max_filesize in php.ini.';
        return;
    }

    // CSRF protection for all mutating actions
    if (in_array($action, ['upload', 'chunk-upload', 'mkdir', 'delete', 'rename', 'zip-download', 'unzip'])) {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!ui_csrf_validate($token)) {
            http_response_code(403);
            echo 'Invalid CSRF token';
            return;
        }
    }

    // Validate path via traversal protection
    $storage = rtrim($config['storage_path'], '/');
    $full_path = resolve_fs_path($path, $config['storage_path']);
    if ($full_path === false) {
        http_response_code(403);
        echo 'Forbidden';
        return;
    }

    if (in_array($action, ['delete', 'rename']) && is_storage_root($full_path, $storage)) {
        http_response_code(403);
        echo 'Forbidden';
        return;
    }

    // Downloads can run for a long time; release the session lock so the rest
    // of the dashboard is not blocked behind them
    if (in_array($action, ['download', 'zip-download'])) {
        session_write_close();
    }

    switch ($action) {
        case 'download':
            handle_download_action($full_path, $path, $config);
            break;
        case 'upload':
            handle_upload_action($full_path, $path, $config);
            break;
        case 'chunk-upload':
            handle_chunk_upload_action($full_path, $path, $config);
            break;
        case 'mkdir':
            handle_mkdir_action($full_path, $path, $config);
            break;
        case 'delete':
            handle_delete_action($full_path, $path, $config);
            break;
        case 'rename':
            handle_rename_action($full_path, $path, $config);
            break;
        case 'zip-download':
            handle_zip_download_action($full_path, $path, $config);
            break;
        case 'unzip':
            handle_unzip_action($full_path, $path, $config);
            break;
        case 'logout':
            handle_logout_action();
            break;
        default:
            http_response_code(400);
            echo 'Unknown action';
            break;
    }
}

/**
 * Handle file download action.
 *
 * @param string $full_path Resolved filesystem path
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_download_action(string $full_path, string $path, array $config): void {
    if (!file_exists($full_path) || is_dir($full_path)) {
        http_response_code(404);
        echo 'File not found';
        return;
    }

    $mime = detect_mime($full_path);
    $size = @filesize($full_path);
    if ($size === false) { $size = 0; }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    $dl_name = rawurlencode(basename($full_path));
    header("Content-Disposition: attachment; filename*=UTF-8''{$dl_name}");
    header('X-Content-Type-Options: nosniff');

    log_request($config, 'DOWNLOAD', $path, 200);

    // Stream file in chunks to handle large files without memory exhaustion
    flush();
    if (ob_get_level()) { ob_end_flush(); }
    set_time_limit(0);

    $handle = fopen($full_path, 'rb');
    if (!$handle) {
        http_response_code(500);
        return;
    }
    while (!feof($handle)) {
        echo fread($handle, 8192);
        flush();
    }
    fclose($handle);
    exit;
}

/**
 * Handle file upload action.
 *
 * @param string $full_path Resolved filesystem path
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_upload_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    if (!isset($_FILES['file'])) {
        http_response_code(400);
        echo 'No file uploaded';
        return;
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        // Use 413 for size-related errors, 400 for others
        $is_size_error = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]);
        http_response_code($is_size_error ? 413 : 400);
        $msg = upload_error_message($file['error']);
        if ($is_size_error) {
            $msg .= ' (php.ini: upload_max_filesize=' . ini_get('upload_max_filesize') . ', post_max_size=' . ini_get('post_max_size') . ')';
        }
        echo $msg;
        return;
    }

    // Check file size
    if ($file['size'] > $config['max_upload_size']) {
        http_response_code(507);
        echo 'File too large';
        return;
    }

    // Append sanitized filename to path
    $safe_name = sanitize_name($file['name']);
    if ($safe_name === false || $safe_name === '') {
        http_response_code(400);
        echo 'Invalid filename';
        return;
    }
    // The path is always a folder. Anything else would write the upload over
    // an existing file, or create a file with the missing folder's name.
    if (!is_dir($full_path)) {
        http_response_code(409);
        echo 'Target folder does not exist';
        return;
    }
    $full_path = rtrim($full_path, '/') . '/' . $safe_name;

    if (refuse_if_locked($full_path, $config)) {
        return;
    }

    // Move uploaded file
    if (move_uploaded_file($file['tmp_name'], $full_path)) {
        log_request($config, 'UPLOAD', $path . '/' . $safe_name, 201);
        http_response_code(201);
        echo 'File uploaded successfully';
    } else {
        log_request($config, 'UPLOAD', $path . '/' . $safe_name, 500, 'Failed to move file');
        http_response_code(500);
        echo 'Failed to move uploaded file';
    }
}

/**
 * Handle chunked file upload. Receives individual chunks and assembles
 * them into the final file, bypassing PHP upload size limits entirely.
 */
function handle_chunk_upload_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }


    // Cleanup abandoned chunks older than 1 hour
    $chunks_base = $config['storage_path'] . '/.chunks';
    if (is_dir($chunks_base)) {
        $now = time();
        foreach (scandir($chunks_base) as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $dir = $chunks_base . '/' . $entry;
            if (is_dir($dir) && ($now - filemtime($dir)) > 3600) {
                foreach (scandir($dir) as $f) {
                    if ($f !== '.' && $f !== '..') unlink($dir . '/' . $f);
                }
                rmdir($dir);
            }
        }
    }

    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!ui_csrf_validate($token)) {
        http_response_code(403);
        echo 'Invalid CSRF token';
        return;
    }

    // Required fields: file name, chunk index, total chunks, total size
    $file_name  = $_POST['file_name'] ?? '';
    $chunk_idx  = isset($_POST['chunk_index']) ? (int) $_POST['chunk_index'] : -1;
    $total_chunks = isset($_POST['total_chunks']) ? (int) $_POST['total_chunks'] : 0;
    $total_size = isset($_POST['total_size']) ? (int) $_POST['total_size'] : 0;

    if ($file_name === '' || $chunk_idx < 0 || $total_chunks < 1
        || $chunk_idx >= $total_chunks || $total_chunks > 100000 || $total_size < 1) {
        http_response_code(400);
        echo 'Missing chunk parameters';
        return;
    }

    // Validate and sanitize filename
    $safe_name = sanitize_name($file_name);
    if ($safe_name === false || $safe_name === '') {
        http_response_code(400);
        echo 'Invalid filename';
        return;
    }



    // Resolve target path
    // The path is always a folder. Anything else would write the upload over
    // an existing file, or create a file with the missing folder's name.
    if (!is_dir($full_path)) {
        http_response_code(409);
        echo 'Target folder does not exist';
        return;
    }
    $full_path = rtrim($full_path, '/') . '/' . $safe_name;

    if (refuse_if_locked($full_path, $config)) {
        return;
    }

    // Use a temp directory for chunks: data/.chunks/<upload_id>/
    // Keyed on the target path so same-named files in other folders don't mix
    $upload_id = sha1($full_path . "\0" . $total_size);
    $chunk_dir = $config['storage_path'] . '/.chunks/' . $upload_id;

    if (!is_dir($chunk_dir)) {
        mkdir($chunk_dir, 0755, true);
    }

    // Save chunk
    if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo 'Chunk upload failed';
        return;
    }

    $chunk_path = $chunk_dir . '/' . $chunk_idx;
    if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $chunk_path)) {
        http_response_code(500);
        echo 'Failed to save chunk';
        return;
    }

    // Check if all chunks have arrived
    $saved_chunks = 0;
    for ($i = 0; $i < $total_chunks; $i++) {
        if (file_exists($chunk_dir . '/' . $i)) {
            $saved_chunks++;
        }
    }

    if ($saved_chunks < $total_chunks) {
        // More chunks expected
        http_response_code(206);
        echo json_encode(['status' => 'chunk', 'received' => $saved_chunks, 'total' => $total_chunks]);
        return;
    }

    // All chunks received — assemble final file
    // Assemble beside the target and swap in only once complete
    $tmp_path = temp_upload_path(dirname($full_path));
    $final = @fopen($tmp_path, 'wb');
    if (!$final) {
        http_response_code(500);
        echo 'Failed to create final file';
        return;
    }

    $written = 0;
    for ($i = 0; $i < $total_chunks; $i++) {
        $cf = @fopen($chunk_dir . '/' . $i, 'rb');
        if (!$cf) {
            break;
        }
        $written += (int) stream_copy_to_stream($cf, $final);
        fclose($cf);
    }
    fclose($final);

    $ok = $written === $total_size && rename($tmp_path, $full_path);

    // Not glob(): a storage path containing "[" would match nothing, and the
    // chunks left behind would be mixed into the next upload of this file.
    foreach (array_diff(scandir($chunk_dir), ['.', '..']) as $cname) {
        unlink($chunk_dir . '/' . $cname);
    }
    rmdir($chunk_dir);

    if (!$ok) {
        @unlink($tmp_path);
        http_response_code(500);
        echo 'Failed to assemble file';
        return;
    }

    log_request($config, 'UPLOAD', $path . '/' . $safe_name, 201);
    http_response_code(201);
    echo json_encode(['status' => 'complete', 'name' => $safe_name]);
}

/**
 * Handle directory creation action.
 *
 * @param string $full_path Resolved filesystem path
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_mkdir_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    if (file_exists($full_path)) {
        http_response_code(409);
        echo 'Directory already exists';
        return;
    }

    if (!is_valid_name($full_path)) {
        http_response_code(400);
        echo 'Invalid name';
        return;
    }

    if (mkdir($full_path, 0755, true)) {
        log_request($config, 'MKDIR', $path, 201);
        http_response_code(201);
        echo 'Directory created';
    } else {
        log_request($config, 'MKDIR', $path, 500, 'mkdir failed');
        http_response_code(500);
        echo 'Failed to create directory';
    }
}

/**
 * Handle file/directory deletion action.
 *
 * @param string $full_path Resolved filesystem path
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_delete_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    if (!file_exists($full_path)) {
        http_response_code(404);
        echo 'File not found';
        return;
    }

    if (refuse_if_locked($full_path, $config)) {
        return;
    }

    if (!(is_file($full_path) ? @unlink($full_path) : recursive_delete($full_path))) {
        log_request($config, 'DELETE', $path, 500, 'delete failed');
        http_response_code(500);
        echo 'Failed to delete';
        return;
    }

    log_request($config, 'DELETE', $path, 204);
    http_response_code(204);
}

/**
 * Handle file/directory rename action.
 *
 * @param string $full_path Resolved filesystem path
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_rename_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    $raw_name = $_POST['new_name'] ?? '';
    if ($raw_name === '') {
        http_response_code(400);
        echo 'New name required';
        return;
    }
    $new_name = sanitize_name($raw_name);
    if ($new_name === false) {
        http_response_code(400);
        echo 'Invalid name';
        return;
    }
    // Prevent renaming to a path containing path separators
    if (str_contains($new_name, '/') || str_contains($new_name, '\\')) {
        http_response_code(400);
        echo 'Invalid name';
        return;
    }

    $new_path = dirname($full_path) . '/' . $new_name;
    if (file_exists($new_path)) {
        http_response_code(409);
        echo 'Target already exists';
        return;
    }

    if (refuse_if_locked($full_path, $config) || refuse_if_locked($new_path, $config)) {
        return;
    }

    if (rename($full_path, $new_path)) {
        log_request($config, 'RENAME', $path . ' → ' . $new_name, 200);
        http_response_code(200);
        echo 'Renamed successfully';
    } else {
        log_request($config, 'RENAME', $path, 500, 'rename failed');
        http_response_code(500);
        echo 'Failed to rename';
    }
}

/**
 * Handle zip-download action — creates a ZIP of selected files and streams it.
 *
 * @param string $full_path Resolved filesystem path (directory context)
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_zip_download_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    $paths = $_POST['paths'] ?? [];
    if (empty($paths) || !is_array($paths)) {
        http_response_code(400);
        echo 'No files selected';
        return;
    }

    $storage = rtrim($config['storage_path'], '/');
    $zip = new ZipArchive();
    $tmp = tempnam(sys_get_temp_dir(), 'webdav_zip_');

    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        echo 'Failed to create ZIP';
        @unlink($tmp);
        return;
    }

    $added = 0;
    foreach ($paths as $relPath) {
        $item_full = resolve_fs_path(trim($relPath, '/'), $config['storage_path']);
        if ($item_full === false) {
            continue;
        }

        if (is_file($item_full)) {
            $arc_name = basename($item_full);
            $zip->addFile($item_full, $arc_name);
            $added++;
        } elseif (is_dir($item_full)) {
            $dir_name = basename($item_full) . '/';
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($item_full, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $file) {
                if ($file->isLink()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($item_full) + 1);
                $zip->addFile($file->getPathname(), $dir_name . $relative);
                $added++;
            }
        }
    }

    $zip->close();

    if ($added === 0) {
        http_response_code(404);
        echo 'No valid files found';
        @unlink($tmp);
        return;
    }

    $size = @filesize($tmp);
    $zip_name = rawurlencode('files_' . date('Y-m-d_H-i-s') . '.zip');

    header('Content-Type: application/zip');
    header('Content-Length: ' . $size);
    header("Content-Disposition: attachment; filename*=UTF-8''{$zip_name}");
    header('X-Content-Type-Options: nosniff');

    log_request($config, 'ZIP-DOWNLOAD', $path . ' (' . $added . ' files)', 200);

    flush();
    if (ob_get_level()) { ob_end_flush(); }
    set_time_limit(0);

    $handle = fopen($tmp, 'rb');
    if ($handle) {
        while (!feof($handle)) {
            echo fread($handle, 8192);
            flush();
        }
        fclose($handle);
    }

    @unlink($tmp);
    exit;
}

/**
 * Handle unzip action — extracts a ZIP archive into its parent directory.
 *
 * @param string $full_path Resolved filesystem path to the ZIP file
 * @param string $path Request path
 * @param array $config Configuration array
 * @return void
 */
function handle_unzip_action(string $full_path, string $path, array $config): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo 'Method not allowed';
        return;
    }

    if (!file_exists($full_path) || !is_file($full_path)) {
        http_response_code(404);
        echo 'Archive not found';
        return;
    }

    $ext = strtolower(pathinfo($full_path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['zip', 'gz', 'tar', 'bz2'])) {
        http_response_code(400);
        echo 'Unsupported archive format';
        return;
    }

    if ($ext === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($full_path) !== true) {
            http_response_code(500);
            echo 'Failed to open ZIP archive';
            return;
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        if (refuse_if_locked_entries(dirname($full_path), $names, $config)) {
            $zip->close();
            return;
        }
        // Fails for password-protected archives, among other things
        $extracted = @$zip->extractTo(dirname($full_path));
        $zip->close();
        if (!$extracted) {
            http_response_code(422);
            echo 'Extraction failed: the archive is password-protected or damaged';
            return;
        }
    } else {
        $extract_to = dirname($full_path);
        // Links in an archive can point outside storage, so refuse them
        $listing = [];
        $return_code = 0;
        exec('tar -tvf ' . escapeshellarg($full_path) . ' 2>/dev/null', $listing, $return_code);
        if ($return_code !== 0) {
            http_response_code(500);
            echo 'Extraction failed: unreadable archive';
            return;
        }
        // tar lists nothing, and succeeds, for a .gz or .bz2 of a single file
        if (!$listing) {
            http_response_code(400);
            echo 'Not a tar archive: nothing to extract';
            return;
        }
        // Only files and folders: links can point outside storage, and reading
        // a named pipe never returns
        foreach ($listing as $line) {
            if ($line !== '' && $line[0] !== '-' && $line[0] !== 'd') {
                http_response_code(400);
                echo 'Archive contains links or special files and was not extracted';
                return;
            }
        }

        $names = [];
        exec('tar -tf ' . escapeshellarg($full_path) . ' 2>/dev/null', $names);
        if (refuse_if_locked_entries($extract_to, $names, $config)) {
            return;
        }

        // tar detects gzip and bzip2 by itself; -z broke plain .tar files
        $output = [];
        exec('tar -xf ' . escapeshellarg($full_path) . ' -C ' . escapeshellarg($extract_to) . ' 2>&1', $output, $return_code);
        if ($return_code !== 0) {
            http_response_code(500);
            echo 'Extraction failed';
            return;
        }
    }

    log_request($config, 'UNZIP', $path, 200);
    http_response_code(200);
    echo 'Archive extracted successfully';
}

/**
 * Answer 423 if a WebDAV client holds a lock at or below a path. The dashboard
 * has no lock token, so any live lock blocks it.
 */
function refuse_if_locked(string $path, array $config): bool {
    if (!find_locks($path, $config['lock_dir'])) {
        return false;
    }
    http_response_code(423);
    echo 'File is locked by another client';
    return true;
}

/**
 * Answer 423 if extracting these archive entries would overwrite a locked file.
 */
function refuse_if_locked_entries(string $dir, array $names, array $config): bool {
    $entries = [];
    foreach ($names as $name) {
        $parts = array_filter(explode('/', $name), fn($p) => !in_array($p, ['', '.', '..'], true));
        $entries[implode('/', $parts)] = true;
    }
    foreach (find_locks($dir, $config['lock_dir']) as $data) {
        $relative = substr($data['path'], strlen(rtrim($dir, '/')) + 1);
        if (isset($entries[$relative]) && is_file($data['path'])) {
            http_response_code(423);
            echo 'A file in this archive is locked by another client';
            return true;
        }
    }
    return false;
}

/**
 * Handle logout — clear HTTP Basic Auth session.
 *
 * Sends a 401 response with WWW-Authenticate header which prompts the browser
 * to clear cached credentials and show the login dialog.
 *
 * @return void
 */
function handle_logout_action(): void {
    do_logout();
    header('Location: /');
    exit;
}
