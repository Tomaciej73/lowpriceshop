<?php

namespace App\Support;

class BrandAssets
{
    public static function url(string $path): string
    {
        $path = ltrim($path, '/');
        $url = request()->getBasePath().'/'.$path;
        $file = public_path($path);

        return is_file($file)
            ? $url.'?v='.substr(hash_file('sha256', $file), 0, 16)
            : $url;
    }
}
