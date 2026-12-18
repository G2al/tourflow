<?php

namespace App\Services\RateSheets;

use RuntimeException;

/**
 * Errore bloccante dell'import listino: il messaggio è mostrato all'admin.
 */
class RateSheetImportException extends RuntimeException {}
