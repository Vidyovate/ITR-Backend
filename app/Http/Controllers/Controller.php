<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Filing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Uniform success envelope: { success, message{en,hi}?, data } */
    protected function ok(mixed $data = null, ?array $message = null, int $status = 200): JsonResponse
    {
        return response()->json(array_filter([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], fn ($v) => $v !== null), $status);
    }

    protected function fail(array $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json(array_merge(['success' => false, 'message' => $message], $extra), $status);
    }

    /** Users can only touch their own filings (404 instead of 403 so ids are not leaked). */
    protected function own(Request $request, Filing $filing): Filing
    {
        abort_unless((int) $filing->user_id === (int) $request->user()->id, 404, 'Filing not found.');

        return $filing;
    }

    /** Steps 1, 3, 4, 5 of an individual return do not exist for company / firm returns. */
    protected function individualOnly(Filing $filing): void
    {
        abort_if($filing->isCorporate(), 409, 'This is a company / firm return — use /filings/{id}/business.');
    }

    protected function ownDoc(Request $request, Document $document): Document
    {
        abort_unless((int) $document->user_id === (int) $request->user()->id, 404, 'Document not found.');

        return $document;
    }
}
