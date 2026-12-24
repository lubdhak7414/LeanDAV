<?php
/**
 * COPY request handler.
 *
 * Copies resources with recursive directory support.
 */

/**
 * Handle COPY request.
 *
 * @param array $config Configuration array
 * @param string $path Resolved filesystem path
 * @return void
 */
function handle_copy(array $config, string $path): void {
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

    // Copying a resource onto or into itself would recurse or do nothing
    // Replacing a folder that holds the source would destroy it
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

    // Check for locks on the destination or anything inside it
    if (!locks_permit($dest_path, $config['lock_dir'], $_SERVER['HTTP_IF'] ?? '')) {
        dav_error(423, 'Locked');
        return;
    }

    // A file never silently replaces a whole folder
    if (is_file($path) && is_dir($dest_path)) {
        dav_error(409, 'Conflict');
        return;
    }
    $parent = dirname($dest_path);
    if (!is_dir($parent)) {
        dav_error(409, 'Conflict');
        return;
    }

    // Perform copy. A client may delete the source after a success response,
    // so a failed copy must not be reported as one. Copy beside the target and
    // swap in only once complete, so the target is replaced, not merged into.
    $existed = file_exists($dest_path);
    $tmp = temp_upload_path($parent);
    $ok = is_dir($path) ? recursive_copy($path, $tmp) : copy($path, $tmp);
    if (!$ok || !replace_resource($tmp, $dest_path)) {
        if (is_dir($tmp)) {
            recursive_delete($tmp);
        } elseif (file_exists($tmp)) {
            unlink($tmp);
        }
        dav_error(500, 'Internal Server Error');
        return;
    }
    remove_gone_locks($dest_path, $config['lock_dir']);

    http_response_code($existed ? 204 : 201);
    header('Content-Length: 0');
}

/**
 * Recursively copy directory and all contents.
 *
 * @param string $source Source directory
 * @param string $dest Destination directory
 * @return bool True if everything was copied
 */
function recursive_copy(string $source, string $dest): bool {
    if (!is_dir($dest) && !mkdir($dest, 0755, true)) {
        return false;
    }
    $ok = true;

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($items as $item) {
        if ($item->isLink()) {
            continue;
        }

        $target = $dest . '/' . $items->getSubPathname();

        if ($item->isDir()) {
            if (!is_dir($target)) {
                $ok = mkdir($target, 0755, true) && $ok;
            }
        } else {
            $ok = copy($item->getPathname(), $target) && $ok;
        }
    }

    return $ok;
}
