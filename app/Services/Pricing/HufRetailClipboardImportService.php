<?php

namespace App\Services\Pricing;

use App\Models\PriceList;
use App\Models\PricingProject;

/** Compatibility entrypoint: HUF callers cannot accidentally import another currency. */
class HufRetailClipboardImportService
{
    public const MAX_ROWS = RetailClipboardImportService::MAX_ROWS;

    public const MAX_LENGTH = RetailClipboardImportService::MAX_LENGTH;

    public function __construct(private readonly RetailClipboardImportService $importer) {}

    public function import(PricingProject $project, PriceList $list, string $text): array
    {
        return $this->importer->import($project, $list, $text, 'HUF');
    }

    public static function normalizeModelCode(string $code): string
    {
        return RetailClipboardImportService::normalizeModelCode($code);
    }
}
