<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Page;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PageController extends Controller
{
    public function index(): View
    {
        return view('admin.pages.index', ['pages' => Page::orderBy('slug')->get()]);
    }

    public function edit(Page $page): View
    {
        return view('admin.pages.form', compact('page'));
    }

    public function update(Request $request, Page $page): RedirectResponse
    {
        $request->merge([
            'title_fr' => $request->input('title_en'),
            'content_fr' => $request->input('content_en'),
            'seo_title_fr' => $request->input('seo_title_en'),
            'seo_description_fr' => $request->input('seo_description_en'),
        ]);
        $data = $request->validate([
            'title_ar' => ['required', 'string', 'max:190'], 'title_fr' => ['required', 'string', 'max:190'], 'title_en' => ['required', 'string', 'max:190'],
            'content_ar' => ['nullable', 'string'], 'content_fr' => ['nullable', 'string'], 'content_en' => ['nullable', 'string'],
            'seo_title_ar' => ['nullable', 'string', 'max:190'], 'seo_title_fr' => ['nullable', 'string', 'max:190'], 'seo_title_en' => ['nullable', 'string', 'max:190'],
            'seo_description_ar' => ['nullable', 'string', 'max:320'], 'seo_description_fr' => ['nullable', 'string', 'max:320'], 'seo_description_en' => ['nullable', 'string', 'max:320'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $data['is_active'] = $request->boolean('is_active');
        $page->update($data);

        return back()->with('success', __('admin.saved'));
    }
}
