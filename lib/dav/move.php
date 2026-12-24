<?php
/**
 * MOVE request handler.
 *
 * Moves or renames resources with lock and overwrite checking.
 */

/**
 * Handle MOVE request.
 *
 * @param array $config Configuration array
 * @param string $path Resolved filesystem path
 * @return void
 */
function handle_move(array $config, string $path): void {
    // Check if resource exists
    if (!file_exists($path)) {
        dav_error(404, 'Not Found');
        return;
    }

    // Get Destination header
    $destination = $_SERVER['HTTP_DESTINATION'] ?? '';
    if (empty($destination)) {
        dav_error(400, 'Bad Request');
        return;
    }

    // Resolve destination path
    $dest_path = resolve_path($destination, $config['storage_path']);
    if ($dest_path === false) {
        is_missing_parent($destination, $config['storage_path'])
            ? dav_error(409, 'Conflict')
            : dav_error(403, 'Forbidden');
        return;
    }

    if (is_storage_root($path, $config['storage_path'])
        || is_storage_root($dest_path, $config['storage_path'])) {
        dav_error(403, 'Forbidden');
        return;
    }

    // Check if destination already exists
    $overwrite = $_SERVER['HTTP_OVERWRITE'] ?? 'T';
    if (file_exists($dest_path) && strtoupper($overwrite) !== 'T') {
        dav_error(412, 'Precondition Failed');
        return;
    }

    if (!file_exists($dest_path) && !is_valid_name($dest_path)) {
        dav_error(400, 'Bad Request');
        return;
    }

    // Check for locks on either side, including files inside folders
    $if_header = $_SERVER['HTTP_IF'] ?? '';
    if (!locks_permit($path, $config['lock_dir'], $if_header)
        || !locks_permit($dest_path, $config['lock_dir'], $if_header)) {
        dav_error(423, 'Locked');
        return;
    }

    // Perform move
    if (rename($path, $dest_path)) {
        remove_gone_locks($path, $config['lock_dir']);
        remove_gone_locks($dest_path, $config['lock_dir']);
        http_response_code(201);
        header('Content-Length: 0');
    } else {
        dav_error(500, 'Internal Server Error');
    }
}
