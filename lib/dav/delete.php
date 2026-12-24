<?php
/**
 * DELETE request handler.
 *
 * Removes files and directories with lock checking.
 */

/**
 * Handle DELETE request.
 *
 * @param array $config Configuration array
 * @param string $path Resolved filesystem path
 * @return void
 */
function handle_delete(array $config, string $path): void {
    // Check if resource exists
    if (!file_exists($path)) {
        dav_error(404, 'Not Found');
        return;
    }

    // Never delete the storage root itself
    if (is_storage_root($path, $config['storage_path'])) {
        dav_error(403, 'Forbidden');
        return;
    }

    // Check for locks on the resource or anything inside it
    if (!locks_permit($path, $config['lock_dir'], $_SERVER['HTTP_IF'] ?? '')) {
        dav_error(423, 'Locked');
        return;
    }

    // Recursive delete
    if (!(is_file($path) ? @unlink($path) : recursive_delete($path))) {
        remove_gone_locks($path, $config['lock_dir']);
        dav_error(500, 'Internal Server Error');
        return;
    }

    remove_gone_locks($path, $config['lock_dir']);

    http_response_code(204);
    header('Content-Length: 0');
}

/**
 * Recursively delete directory and all contents.
 *
 * @param string $path Directory path
 * @return bool True if everything was removed
 */
function recursive_delete(string $path): bool {
    $ok = true;
    try {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            // Remove symlinks themselves, never what they point to
            if ($item->isDir() && !$item->isLink()) {
                $ok = @rmdir($item->getPathname()) && $ok;
            } else {
                $ok = @unlink($item->getPathname()) && $ok;
            }
        }
    } catch (UnexpectedValueException $e) {
        // A folder that cannot be read
        return false;
    }

    return @rmdir($path) && $ok;
}
