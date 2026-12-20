<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Concerns\EscapesLikeWildcards;
use App\Http\Controllers\Concerns\ReadsStringInput;
use App\Http\Controllers\Concerns\RendersAdminPartial;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCvTemplateRequest;
use App\Models\CvTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CvTemplateController extends Controller
{
    use AuthorizesAdmin;
    use EscapesLikeWildcards;
    use ReadsStringInput;
    use RendersAdminPartial;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.cv-templates', [
            'cvTemplates' => $this->adminQuery($request)
                ->ordered()
                ->paginate(12, ['*'], 'templates_page')
                ->withQueryString(),
            'cvTemplateRenderers' => array_keys(config('cv_templates.renderers', [])),
            'cvTemplateFilters' => $this->stringOnly($request, ['template_q', 'template_status', 'template_direction', 'template_renderer']),
        ]);
    }

    public function store(StoreCvTemplateRequest $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->normalizedData();
        $template = null;

        DB::transaction(function () use (&$template, $validated, $request): void {
            if ($validated['is_default']) {
                CvTemplate::query()->update(['is_default' => false]);
                $validated['is_active'] = true;
            }

            $template = CvTemplate::create($validated);
            $this->storePreview($request, $template);
        });

        if ($request->expectsJson()) {
            $template->refresh();

            return response()->json([
                'message' => 'CV template saved.',
                'item' => $template,
                'row_html' => $this->renderAdminPartial('admin.partials.cv-template-row', [
                    'template' => $template,
                ]),
                'dialog_html' => $this->renderAdminPartial('admin.partials.cv-template-edit-dialog', [
                    'template' => $template,
                    'cvTemplateRenderers' => array_keys(config('cv_templates.renderers', [])),
                ]),
                'stats' => [
                    'templates_total' => CvTemplate::count(),
                ],
            ], 201);
        }

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template saved.');
    }

    public function update(StoreCvTemplateRequest $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        $validated = $request->normalizedData($cvTemplate);

        DB::transaction(function () use ($cvTemplate, $validated, $request): void {
            if ($validated['is_default']) {
                CvTemplate::query()->whereKeyNot($cvTemplate->id)->update(['is_default' => false]);
                $validated['is_active'] = true;
            }

            $cvTemplate->update($validated);
            $this->storePreview($request, $cvTemplate);
        });

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template updated.');
    }

    public function setDefault(Request $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        DB::transaction(function () use ($cvTemplate): void {
            CvTemplate::query()->whereKeyNot($cvTemplate->id)->update(['is_default' => false]);
            $cvTemplate->forceFill([
                'is_active' => true,
                'is_default' => true,
            ])->save();
        });

        return redirect()->route('admin.cv-templates.index')->with('status', 'Default template set.');
    }

    public function destroy(Request $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        if ($cvTemplate->is_default && CvTemplate::query()->active()->whereKeyNot($cvTemplate->id)->count() === 0) {
            return redirect()->route('admin.cv-templates.index')
                ->with('jobs_import_error', 'Cannot archive the only active default template.');
        }

        if ($cvTemplate->is_default) {
            $replacement = CvTemplate::query()->active()->whereKeyNot($cvTemplate->id)->ordered()->first();
            $replacement?->forceFill(['is_default' => true])->save();
        }

        $cvTemplate->delete();

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template archived.');
    }

    private function adminQuery(Request $request)
    {
        return CvTemplate::query()
            ->when($this->hasStringInput($request, 'template_q'), fn ($query) => $this->whereAnyLike($query, ['name_en', 'name_ar', 'slug'], $this->stringInput($request, 'template_q')))
            ->when($this->stringInput($request, 'template_status') === 'active', fn ($query) => $query->where('is_active', true))
            ->when($this->stringInput($request, 'template_status') === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($this->stringInput($request, 'template_status') === 'default', fn ($query) => $query->where('is_default', true))
            ->when($this->hasStringInput($request, 'template_direction'), fn ($query) => $query->where('language_direction', $this->stringInput($request, 'template_direction')))
            ->when($this->hasStringInput($request, 'template_renderer'), fn ($query) => $query->where('renderer_key', $this->stringInput($request, 'template_renderer')));
    }

    private function storePreview(Request $request, CvTemplate $template): void
    {
        if (! $request->hasFile('preview_image')) {
            return;
        }

        if ($template->preview_image_path) {
            Storage::disk('public')->delete($template->preview_image_path);
        }

        $path = $request->file('preview_image')->store('cv-template-previews/'.$template->slug, 'public');
        $template->forceFill(['preview_image_path' => $path])->save();
    }
}
