<?php

namespace App\Support\IO;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * S7 section 4: a board's rows as an Excel file, the header in the reader's language. Each board
 * exports the rows its filters show (all pages), and only what its screen already shows that user.
 */
class ExcelDownload
{
    /**
     * @param  list<string>  $header
     * @param  iterable<array<int, scalar|null>>  $rows
     */
    public static function response(string $name, array $header, iterable $rows): Response
    {
        $data = [$header];
        foreach ($rows as $row) {
            $data[] = array_values($row);
        }

        return response(Spreadsheet::write($data), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'-'.Carbon::today()->toDateString().'.xlsx"',
        ]);
    }
}
