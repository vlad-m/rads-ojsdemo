<?php

/**
 * Small fixes to bugs in the OJS core that break the demo. Each patch
 * replaces an exact snippet; it is skipped when the snippet is not there
 * (another OJS version, or already fixed upstream).
 *
 *   php core-patches.php apply OJS_DIR          patch the installation
 *   php core-patches.php expected REL_PATH FILE print FILE (a pristine copy of
 *                                               REL_PATH) with the patches
 *                                               applied; used by the security
 *                                               audit to tell our patches from
 *                                               foreign changes
 */

const PATCHES = [
    [
        'file' => 'lib/pkp/classes/user/Collector.php',
        'why' => 'Sorting users by name used MySQL backticks in raw SQL, so on PostgreSQL the Editorial Masthead page (and every user list sorted by name) failed with a syntax error (OJS 3.5.0-4).',
        'search' => '(SELECT `setting_value` FROM `user_settings` WHERE `user_id` = `u`.`user_id` AND `setting_name` = ? AND `locale` = ? LIMIT 1)',
        'replace' => '(SELECT setting_value FROM user_settings WHERE user_id = u.user_id AND setting_name = ? AND locale = ? LIMIT 1)',
    ],
];

function patched(string $contents, string $relPath, ?array &$applied = null): string
{
    $applied = [];
    foreach (PATCHES as $patch) {
        if ($patch['file'] === $relPath && str_contains($contents, $patch['search'])) {
            $contents = str_replace($patch['search'], $patch['replace'], $contents);
            $applied[] = $patch['why'];
        }
    }
    return $contents;
}

[$command, $a, $b] = array_pad(array_slice($argv, 1), 3, null);

if ($command === 'expected' && $a && $b) {
    echo patched((string) file_get_contents($b), $a);
    exit(0);
}

if ($command === 'apply' && $a) {
    foreach (array_unique(array_column(PATCHES, 'file')) as $relPath) {
        $path = rtrim($a, '/') . '/' . $relPath;
        if (!is_file($path)) {
            continue;
        }
        $old = file_get_contents($path);
        $new = patched($old, $relPath, $applied);
        if ($new !== $old) {
            file_put_contents($path, $new);
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($path, true);
            }
            foreach ($applied as $why) {
                echo "  patched $relPath: $why\n";
            }
        }
    }
    exit(0);
}

fwrite(STDERR, "Usage: php core-patches.php apply OJS_DIR | expected REL_PATH FILE\n");
exit(1);
