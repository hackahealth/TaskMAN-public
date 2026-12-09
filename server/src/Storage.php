<?php
declare(strict_types=1);

namespace TaskMan;

final class Storage
{
    /**
     * Create a private directory. Drops a deny-all .htaccess and an empty index.html into it so files stay
     * unreachable and unlisted even if the host serves this folder directly.
     */
    public static function privateDir(string $dir): string
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new HttpError(500, 'cannot create storage dir');
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir;
    }
}
