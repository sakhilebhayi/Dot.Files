<?php

namespace App\Http\Controllers;

use App\Services\PersonalDataExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The signed-in person downloads their own data (EA-4, POPIA s23): always their own, never anyone else's. */
class PersonalDataExportController extends Controller
{
    public function __invoke(Request $request, PersonalDataExport $export): Response
    {
        $json = json_encode($export->for($request->user()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return response((string) $json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="dot-files-my-data-'.now()->format('Y-m-d').'.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
