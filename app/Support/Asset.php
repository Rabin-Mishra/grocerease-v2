<?php

namespace App\Support;

class Asset
{
    /**
     * URL of a file in public/, with its modification time so that browsers
     * fetch a new copy after a deployment (nginx lets them cache static files).
     */
    public static function url(string $path): string
    {
        return asset($path).'?v='.(@filemtime(public_path($path)) ?: 0);
    }
}
