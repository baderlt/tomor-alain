<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Services\ImageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CategoryController extends Controller
{
    public function index(): View
    {
        return view('admin.categories.index', ['categories' => Category::with('parent')->orderBy('sort_order')->paginate(20)]);
    }

    public function create(): View
    {
        return view('admin.categories.form', [
            'category' => new Category(['sort_order' => $this->nextSortOrder()]),
            'parents' => Category::orderBy('name_en')->get(),
        ]);
    }

    public function store(CategoryRequest $request, ImageService $images): RedirectResponse
    {
        $data = $this->data($request, $images);
        $data['sort_order'] ??= $this->nextSortOrder();
        try {
            Category::create($data);
        } catch (\Throwable $exception) {
            $images->delete($data['image'] ?? null);
            throw $exception;
        }

        return redirect()->route('admin.categories.index')->with('success', __('admin.saved'));
    }

    public function edit(Category $category): View
    {
        return view('admin.categories.form', ['category' => $category, 'parents' => Category::whereKeyNot($category->id)->orderBy('name_en')->get()]);
    }

    public function update(CategoryRequest $request, Category $category, ImageService $images): RedirectResponse
    {
        $oldImage = $category->image;
        $data = $this->data($request, $images);
        $data['sort_order'] ??= $category->sort_order;
        try {
            $category->update($data);
        } catch (\Throwable $exception) {
            if ($request->hasFile('image')) {
                $images->delete($data['image'] ?? null);
            }
            throw $exception;
        }
        if ($request->hasFile('image')) {
            $images->delete($oldImage);
        }

        return redirect()->route('admin.categories.index')->with('success', __('admin.saved'));
    }

    public function destroy(Category $category, ImageService $images): RedirectResponse
    {
        if ($category->products()->exists()) {
            return back()->withErrors(['category' => __('admin.category_has_products')]);
        }
        $images->delete($category->image);
        $category->delete();

        return back()->with('success', __('admin.deleted'));
    }

    private function data(CategoryRequest $request, ImageService $images): array
    {
        $data = $request->safe()->except('image');
        $data['slug'] = ($data['slug'] ?? null) ?: Str::slug(($data['name_en'] ?? null) ?: $data['name_fr']);
        $data['is_active'] = $request->boolean('is_active');
        if ($request->hasFile('image')) {
            $data['image'] = $images->store($request->file('image'), 'categories');
        }

        return $data;
    }

    private function nextSortOrder(): int
    {
        return ((int) Category::query()->max('sort_order')) + 10;
    }
}
