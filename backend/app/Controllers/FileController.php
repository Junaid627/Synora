<?php
declare(strict_types=1);

final class FileController
{
    public static function show(array $p): void
    {
        FileService::serve((int)$p['id'], Auth::id());
    }
}
