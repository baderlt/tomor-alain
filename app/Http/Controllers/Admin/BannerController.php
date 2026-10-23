<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\BannerRequest;
use App\Models\Banner;
use App\Services\ImageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class BannerController extends Controller
{
    public function index(): View
    {
        return view('admin.banners.index', ['banners' => Banner::orderBy('position')->orderBy('sort_order')->paginate(20)]);
    }

    public function create(): View
    {
        return view('admin.banners.form', ['banner' => new Banner]);
    }

    public function store(BannerRequest $request, ImageService $images): RedirectResponse
    {
        $data = $this->data($request, $images);
        try {
            Banner::create($data);
        } catch (\Throwable $exception) {
            $images->delete($data['desktop_image'] ?? null);
            $images->delete($data['mobile_image'] ?? null);
            throw $exception;
        }

        return redirect()->route('admin.banners.index')->with('success', __('admin.saved'));
    }

    public function edit(Banner $banner): View
    {
        return view('admin.banners.form', compact('banner'));
    }

    public function update(BannerRequest $request, Banner $banner, ImageService $images): RedirectResponse
    {
        $oldImages = $banner->only(['desktop_image', 'mobile_image']);
        $data = $this->data($request, $images);
        try {
            $banner->update($data);
        } catch (\Throwable $exception) {
            foreach (['desktop_image', 'mobile_image'] as $field) {
                if ($request->hasFile($field)) {
                    $images->delete($data[$field] ?? null);
                }
            }
            throw $exception;
        }
        foreach (['desktop_image', 'mobile_image'] as $field) {
            if ($request->hasFile($field)) {
                $images->delete($oldImages[$field]);
            }
        }

        return back()->with('success', __('admin.saved'));
    }

    public function destroy(Banner $banner, ImageService $images): RedirectResponse
    {
        $images->delete($banner->desktop_image);
        $images->delete($banner->mobile_image);
        $banner->delete();

        return back()->with('success', __('admin.deleted'));
    }

    private function data(BannerRequest $request, ImageService $images): array
    {
        $data = $request->safe()->except(['desktop_image', 'mobile_image']);
        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = $data['sort_order'] ?? 0;
        foreach (['desktop_image', 'mobile_image'] as $field) {
            if ($request->hasFile($field)) {
                $data[$field] = $images->store($request->file($field), 'banners');
            }
        }

        return $data;
    }
}
