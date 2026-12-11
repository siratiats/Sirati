<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Concerns\EscapesLikeWildcards;
use App\Http\Controllers\Concerns\RendersAdminPartial;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreEducationContentRequest;
use App\Models\EducationContent;
use Illuminate\Http\Request;

class EducationController extends Controller
{
    use AuthorizesAdmin;
    use EscapesLikeWildcards;
    use RendersAdminPartial;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.education', [
            'educationContents' => $this->adminQuery($request)
                ->orderBy('language')
                ->orderBy('sort_order')
                ->latest()
                ->paginate(25, ['*'], 'education_page')
                ->withQueryString(),
            'educationFilters' => $request->only(['education_q', 'education_language', 'education_type', 'education_published', 'education_featured']),
        ]);
    }

    public function store(StoreEducationContentRequest $request)
    {
        $this->authorizeAdmin($request);

        $content = EducationContent::create($request->normalizedData());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Education content saved.',
                'item' => $content,
                'row_html' => $this->renderAdminPartial('admin.partials.education-row', [
                    'content' => $content,
                ]),
                'stats' => [
                    'education_total' => EducationContent::count(),
                ],
            ], 201);
        }

        return redirect()->route('admin.education.index')->with('status', 'Education content saved.');
    }

    public function destroy(Request $request, EducationContent $educationContent)
    {
        $this->authorizeAdmin($request);

        $educationContent->delete();

        return redirect()->route('admin.education.index')->with('status', 'Education content deleted.');
    }

    private function adminQuery(Request $request)
    {
        return EducationContent::query()
            ->when($request->filled('education_q'), fn ($query) => $this->whereAnyLike($query, ['title', 'body', 'target_role'], (string) $request->input('education_q')))
            ->when($request->filled('education_language'), fn ($query) => $query->where('language', $request->input('education_language')))
            ->when($request->filled('education_type'), fn ($query) => $query->where('type', $request->input('education_type')))
            ->when($request->filled('education_published'), fn ($query) => $query->where('is_published', $request->input('education_published') === '1'))
            ->when($request->filled('education_featured'), fn ($query) => $query->where('is_featured', $request->input('education_featured') === '1'));
    }
}
