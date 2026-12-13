<?php

namespace App\Services\Map;

use RuntimeException;

/**
 * Galat berkas KML yang bisa dijelaskan ke pengguna (kode diterjemahkan di frontend
 * lewat `map.kml_error_<kode>`).
 */
class KmlImportException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
