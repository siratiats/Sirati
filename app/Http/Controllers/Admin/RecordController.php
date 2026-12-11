<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Controller;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\LandingLead;
use Illuminate\Http\Request;

class RecordController extends Controller
{
    use AuthorizesAdmin;

    public function leads(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.leads', [
            'leads' => LandingLead::query()
                ->select(['id', 'full_name', 'email', 'phone', 'role_interest', 'target_job_title', 'created_at'])
                ->latest()
                ->paginate(20, ['*'], 'leads_page')
                ->withQueryString(),
        ]);
    }

    public function analyses(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.analyses', [
            'analyses' => CvAnalysis::query()
                ->select(['id', 'target_job_title', 'score_total', 'grade', 'job_match', 'ai_status', 'created_at'])
                ->latest()
                ->paginate(20, ['*'], 'analyses_page')
                ->withQueryString(),
        ]);
    }

    public function generatedCvs(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.generated-cvs', [
            'generatedCvs' => GeneratedCv::query()
                ->select(['id', 'full_name', 'target_job_title', 'score_total', 'grade', 'ai_status', 'created_at'])
                ->latest()
                ->paginate(20, ['*'], 'generated_page')
                ->withQueryString(),
        ]);
    }
}
