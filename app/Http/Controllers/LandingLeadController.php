<?php

namespace App\Http\Controllers;

use App\Http\Requests\Landing\StoreLandingLeadRequest;
use App\Models\LandingLead;

class LandingLeadController extends Controller
{
    public function store(StoreLandingLeadRequest $request)
    {
        LandingLead::create([
            ...$request->leadAttributes(),
            'source' => 'landing_page',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        return redirect()
            ->route('landing')
            ->with('status', 'تم تسجيل اهتمامك بنجاح. سنرسل لك نسخة تجربة Siratie عند إطلاقها.');
    }
}
