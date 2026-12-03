<?php

declare(strict_types=1);

/**
 * Point git at the committed `.githooks/` directory, so the pre-commit guard
 * (database dumps, `wp-config.php`, `.env` files, keys) runs in every clone.
 *
 * `.git/hooks/` is not tracked, so a committed hook takes effect only through
 * `core.hooksPath`, and a line in the README sets it only for people who read
 * it. Composer runs this from `post-install-cmd` and `post-update-cmd`.
 *
 * It does nothing outside the command line (it calls `exec()`, and the plugin
 * directory is web-reachable on a site), outside a git work tree (a zip
 * install), or where `.githooks/pre-commit` is missing, so Composer never
 * fails because of it. Setting the value again is harmless.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__);

if (! is_file($root.'/.githooks/pre-commit')) {
    return;
}

$inside = [];
exec('git -C '.escapeshellarg($root).' rev-parse --is-inside-work-tree 2>&1', $inside, $status);

if ($status !== 0 || trim(implode('', $inside)) !== 'true') {
    return;
}

$output = [];
exec('git -C '.escapeshellarg($root).' config core.hooksPath .githooks 2>&1', $output, $status);

if ($status === 0) {
    echo "Pre-commit guard enabled (core.hooksPath -> .githooks).\n";

    return;
}

fwrite(STDERR, "Warning: could not set core.hooksPath; run 'git config core.hooksPath .githooks' in this clone.\n");
