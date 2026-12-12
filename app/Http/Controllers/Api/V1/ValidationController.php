<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\Ai\AiCaService;
use App\Services\FilingService;
use App\Support\Bi;
use Illuminate\Http\Request;

/** Step 6: validation & reconciliation — health score, Fix / Why for every check. */
class ValidationController extends Controller
{
    public function __construct(private FilingService $filings, private AiCaService $ai)
    {
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $filing = $this->filings->refresh($filing);
        $val = $filing->validation;
        if ($request->filled('status')) {
            $val['checks'] = array_values(array_filter($val['checks'], fn ($c) => $c['status'] === $request->query('status')));
        }

        return $this->ok($val);
    }

    /** "Why?" button → AI CA explanation of one check. */
    public function explain(Request $request, Filing $filing, string $checkId)
    {
        $this->own($request, $filing);
        $res = $this->ai->explainCheck($filing, $checkId, app()->getLocale());
        if (!$res) {
            return $this->fail(Bi::t('Check not found. Run validation again.', 'जाँच नहीं मिली। वैलिडेशन दोबारा चलाएँ।'), 404);
        }

        return $this->ok($res);
    }
}
