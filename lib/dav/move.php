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

    // Replacing a folder that holds the source (or moving into the source)
    // would destroy it
    if (path_within($dest_path, $path) || path_within($path, $dest_path)) {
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

    // A file never silently replaces a whole folder
    if (is_file($path) && is_dir($dest_path)) {
        dav_error(409, 'Conflict');
        return;
    }

    // Perform move
    $existed = file_exists($dest_path);
    if (replace_resource($path, $dest_path)) {
        remove_gone_locks($path, $config['lock_dir']);
        remove_gone_locks($dest_path, $config['lock_dir']);
        http_response_code($existed ? 204 : 201);
        header('Content-Length: 0');
    } else {
        dav_error(500, 'Internal Server Error');
    }
}

/**
 * Rename $new over $dest, replacing whatever is there (Overwrite: T). The old
 * target is only deleted once the new one is in place.
 *
 * @param string $new Resource to move into place
 * @param string $dest Target path
 * @return bool True on success
 */
function replace_resource(string $new, string $dest): bool {
    // rename() swaps a file over a file in one step
    if (!file_exists($dest) || (is_file($new) && is_file($dest))) {
        return rename($new, $dest);
    }

    $old = temp_upload_path(dirname($dest));
    if (!rename($dest, $old)) {
        return false;
    }
    if (!rename($new, $dest)) {
        rename($old, $dest);
        return false;
    }
    is_dir($old) ? recursive_delete($old) : unlink($old);
    return true;
}
