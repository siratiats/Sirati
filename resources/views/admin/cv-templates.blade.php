@extends('admin.shell')

@section('admin_title', 'CV Templates')
@section('admin_active', 'templates')
@section('admin_eyebrow', 'Design management')
@section('admin_heading', 'CV templates')
@section('admin_description', 'Manage the trusted template records that mobile users can choose when exporting a generated CV.')

@section('admin_actions')
    <button class="button" type="button" data-open-dialog="cv-template-create-dialog">Create template</button>
    <a class="button button-secondary" href="{{ route('admin.index') }}">Back to overview</a>
@endsection

@section('admin_content')
    <x-admin.dialog
        id="cv-template-create-dialog"
        title="Create template"
        subtitle="The Blade renderers are trusted server templates. This page controls metadata, preview image, language support, and availability."
    >
        <form method="POST" action="{{ route('admin.cv-templates.store') }}" enctype="multipart/form-data" data-ajax-form data-ajax-target="#cv-template-tbody" data-ajax-dialog-target="#cv-template-dialogs" data-ajax-empty-target="#cv-template-empty" data-ajax-prepend="true" style="margin-top: 16px;">
            @csrf
            <div class="grid grid-3">
                <label>Arabic name<input name="name_ar" required placeholder="Classic"></label>
                <label>English name<input name="name_en" required placeholder="Classic"></label>
                <label>Slug<input name="slug" placeholder="classic-rtl"></label>
                <label>Renderer key
                    <select name="renderer_key" required>
                        @foreach ($cvTemplateRenderers as $renderer)
                            <option value="{{ $renderer }}">{{ $renderer }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Language direction
                    <select name="language_direction" required>
                        <option value="rtl">RTL</option>
                        <option value="ltr">LTR</option>
                        <option value="both">RTL + LTR</option>
                    </select>
                </label>
                <label>Sort order<input name="sort_order" type="number" value="0" min="0"></label>
                <label>Primary color<input name="primary_color" value="#1f2937" pattern="^#[0-9a-fA-F]{6}$"></label>
                <label>Accent color<input name="accent_color" value="#2563eb" pattern="^#[0-9a-fA-F]{6}$"></label>
                <label>Preview image<input type="file" name="preview_image" accept="image/png,image/jpeg,image/webp"></label>
            </div>
            <div class="filter-actions">
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_languages[]" value="ar" checked> Arabic</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_languages[]" value="en" checked> English</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_sections[]" value="summary" checked> Summary</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_sections[]" value="skills" checked> Skills</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_sections[]" value="experience" checked> Experience</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="supported_sections[]" value="education" checked> Education</label>
            </div>
            <div class="filter-actions">
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="is_active" value="1" checked> Active in app</label>
                <label style="display:flex; grid-template-columns:none; gap:8px; align-items:center;"><input class="table-check" type="checkbox" name="is_default" value="1"> Default template</label>
            </div>
            @include('admin.partials.cv-template-style-fields', ['template' => null])
            <button class="button" type="submit">Save template</button>
        </form>
    </x-admin.dialog>

    <section class="card">
        <div class="admin-section-header">
            <div>
                <h2>Template library</h2>
                <p class="muted">{{ $cvTemplates->total() }} templates found.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.cv-templates.index') }}" class="filter-panel">
            <div class="filter-row">
                <label>Search<input name="template_q" value="{{ $cvTemplateFilters['template_q'] ?? '' }}" placeholder="Name, slug, or renderer"></label>
                <label>Status<select name="template_status"><option value="">All statuses</option><option value="active" @selected(($cvTemplateFilters['template_status'] ?? '') === 'active')>Active</option><option value="inactive" @selected(($cvTemplateFilters['template_status'] ?? '') === 'inactive')>Inactive</option><option value="default" @selected(($cvTemplateFilters['template_status'] ?? '') === 'default')>Default</option></select></label>
                <label>Direction<select name="template_direction"><option value="">All directions</option><option value="rtl" @selected(($cvTemplateFilters['template_direction'] ?? '') === 'rtl')>RTL</option><option value="ltr" @selected(($cvTemplateFilters['template_direction'] ?? '') === 'ltr')>LTR</option><option value="both" @selected(($cvTemplateFilters['template_direction'] ?? '') === 'both')>RTL + LTR</option></select></label>
                <label>Renderer<select name="template_renderer"><option value="">All renderers</option>@foreach ($cvTemplateRenderers as $renderer)<option value="{{ $renderer }}" @selected(($cvTemplateFilters['template_renderer'] ?? '') === $renderer)>{{ $renderer }}</option>@endforeach</select></label>
            </div>
            <div class="filter-actions"><button class="button" type="submit">Apply filters</button><a class="button button-secondary" href="{{ route('admin.cv-templates.index') }}">Clear</a></div>
        </form>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Preview</th><th>Template</th><th>Slug</th><th>Status</th><th>Languages</th><th>Actions</th></tr></thead>
                <tbody id="cv-template-tbody">
                    @forelse ($cvTemplates as $template)
                        @include('admin.partials.cv-template-row', ['template' => $template])
                    @empty
                        <tr id="cv-template-empty">
                            <td colspan="6">
                                <x-admin.empty-state
                                    icon="+"
                                    title="No CV templates yet"
                                    description="Add the first template so users can choose a CV design when exporting."
                                >
                                    <button class="button" type="button" data-open-dialog="cv-template-create-dialog">Create template</button>
                                </x-admin.empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div id="cv-template-dialogs">
            @foreach ($cvTemplates as $template)
                @include('admin.partials.cv-template-edit-dialog', ['template' => $template, 'cvTemplateRenderers' => $cvTemplateRenderers])
            @endforeach
        </div>
        @if ($cvTemplates->hasPages())
            <div class="pagination-wrap">{{ $cvTemplates->links('admin.partials.pagination') }}</div>
        @endif
    </section>
@endsection
