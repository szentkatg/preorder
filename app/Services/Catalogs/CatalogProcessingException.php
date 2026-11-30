<?php

namespace App\Services\Catalogs;

// Only explicitly user-safe operational errors are exposed in the workbench.
class CatalogProcessingException extends \RuntimeException {}
