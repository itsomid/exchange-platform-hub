<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class AdminActivityExport implements FromCollection, WithHeadings
{
    public function __construct(private Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'زمان',
            'ادمین',
            'اکشن',
            'کاربر',
            'ارز',
            'مقدار',
            'توضیح',
            'وضعیت',
        ];
    }
}
