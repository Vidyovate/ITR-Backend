<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FilingResource;
use App\Models\Filing;
use App\Services\FilingService;
use App\Support\Bi;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FilingController extends Controller
{
    public function __construct(private FilingService $filings)
    {
    }

    public function index(Request $request)
    {
        $list = $request->user()->filings()->orderByDesc('tax_year')->get();

        return $this->ok(FilingResource::collection($list));
    }

    /** Start (or reopen) the return for a tax year. Body: { tax_year: 2025 } (FY start year). */
    public function store(Request $request)
    {
        $allowed = array_column($this->filings->calc()->years()->available(), 'start');
        $v = $request->validate(['tax_year' => ['nullable', 'integer', Rule::in($allowed)]], [
            'tax_year.in' => 'Only these tax years can be filed now: ' . implode(', ', $allowed),
        ]);
        $filing = $this->filings->create($request->user(), $v['tax_year'] ?? null);

        return $this->ok(new FilingResource($filing->load('documents')), Bi::t('Return ready.', 'रिटर्न तैयार है।'), $filing->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);

        return $this->ok(new FilingResource($filing->load('documents')));
    }

    public function destroy(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $filing->documents()->get()->each->delete();   // removes stored files
        $filing->forceDelete();

        return $this->ok(null, Bi::t('Return deleted.', 'रिटर्न हटा दिया गया।'));
    }

    /** Dashboard for one filing: progress, recommended ITR, regime, refund / payable. */
    public function dashboard(Request $request, Filing $filing)
    {
        $this->own($request, $filing);

        return $this->ok($this->filings->dashboard($this->filings->refresh($filing)));
    }

    /** Dashboard for the default (latest open) year — what the app shows after login. */
    public function home(Request $request)
    {
        $user = $request->user();
        $year = $request->integer('tax_year') ?: $this->filings->calc()->years()->defaultYear();
        $filing = $user->filings()->where('tax_year', $year)->first() ?? $this->filings->create($user, $year);

        return $this->ok([
            'user' => ['name' => $user->name, 'preferred_language' => $user->preferred_language],
            'tax_years' => $this->filings->calc()->years()->available(),
            'filings' => $user->filings()->orderByDesc('tax_year')->get(['id', 'tax_year', 'itr_form', 'status', 'current_step', 'health_score']),
            'current' => $this->filings->dashboard($this->filings->refresh($filing)),
        ]);
    }

    /** Mark a step as done. Returns 422 with the blocking checks when something must be fixed first. */
    public function completeStep(Request $request, Filing $filing, int $step)
    {
        $this->own($request, $filing);
        abort_unless($step >= 1 && $step <= $filing->lastStep(), 404, 'Unknown step.');
        [$ok, $blocking] = $this->filings->completeStep($filing, $step);
        $filing->refresh();
        if (!$ok) {
            return $this->fail(Bi::t('Please fix these before moving on.', 'आगे बढ़ने से पहले इन्हें ठीक करें।'), 422, [
                'blocking' => $blocking,
                'current_step' => (int) $filing->current_step,
            ]);
        }

        return $this->ok([
            'current_step' => (int) $filing->current_step,
            'completed_steps' => $filing->completed_steps,
            'next' => $filing->steps()[min($filing->lastStep(), $step + 1)],
            'dashboard' => $this->filings->dashboard($filing),
        ], Bi::t("Step $step completed.", "चरण $step पूरा हुआ।"));
    }

    public function activity(Request $request, Filing $filing)
    {
        $this->own($request, $filing);

        return $this->ok($filing->activities()->latest('id')->limit(100)->get(['action', 'meta', 'created_at']));
    }
}
