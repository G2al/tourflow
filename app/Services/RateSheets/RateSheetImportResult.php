<?php

namespace App\Services\RateSheets;

use App\Models\HotelRateSheet;

final readonly class RateSheetImportResult
{
    public function __construct(
        public HotelRateSheet $sheet,
        public bool $duplicate,
        public int $createdRoomTypes = 0,
        public int $bands = 0,
        public bool $createdHotel = false,
        public bool $createdDestination = false,
    ) {}
}
