<?php

namespace App\Http\Controllers\Site;

use App\Data\EducationMenuIcons;
use App\Http\Controllers\Controller;
use App\Http\Requests\Site\EducationMenuItemRequest;
use App\Http\Requests\Site\UpdateEducationMenuRequest;
use App\Models\SiteNavMenu;
use App\Models\SiteNavMenuItem;
use App\Services\Site\EducationMenuCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EducationMenuController extends Controller
{
    public function edit(): View
    {
        $menu = SiteNavMenu::education();
        $items = $menu->items()->get();
        $icons = EducationMenuIcons::all();

        return view('dashboard.site.education-menu.index', compact('menu', 'items', 'icons'));
    }

    public function update(UpdateEducationMenuRequest $request): RedirectResponse
    {
        $menu = SiteNavMenu::education();
        $menu->update($request->validated());

        return redirect()
            ->route('admin.site-menu.education.edit')
            ->with('success', 'عنوان منوی آموزش ذخیره شد.');
    }

    public function storeItem(EducationMenuItemRequest $request): RedirectResponse
    {
        $menu = SiteNavMenu::education();
        $data = $request->validated();
        $data['site_nav_menu_id'] = $menu->id;
        $data['sort_order'] = ((int) $menu->items()->max('sort_order')) + 1;

        SiteNavMenuItem::query()->create($data);

        return redirect()
            ->route('admin.site-menu.education.edit')
            ->with('success', 'آیتم جدید به منوی آموزش اضافه شد.');
    }

    public function updateItem(EducationMenuItemRequest $request, SiteNavMenuItem $item): RedirectResponse
    {
        $this->assertEducationItem($item);
        $item->update($request->validated());

        return redirect()
            ->route('admin.site-menu.education.edit')
            ->with('success', 'آیتم منو ویرایش شد.');
    }

    public function destroyItem(SiteNavMenuItem $item): RedirectResponse
    {
        $this->assertEducationItem($item);
        $item->delete();

        return redirect()
            ->route('admin.site-menu.education.edit')
            ->with('success', 'آیتم از منو حذف شد.');
    }

    public function reorder(Request $request): JsonResponse
    {
        $menu = SiteNavMenu::education();
        $data = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['integer', 'distinct'],
        ]);

        $ids = $menu->items()->pluck('id')->all();
        $incoming = array_map('intval', $data['order']);

        sort($ids);
        $sortedIncoming = $incoming;
        sort($sortedIncoming);

        if ($ids !== $sortedIncoming) {
            return response()->json([
                'success' => false,
                'message' => 'ترتیب آیتم‌ها نامعتبر است.',
            ], 422);
        }

        foreach ($incoming as $index => $id) {
            SiteNavMenuItem::query()->where('id', $id)->update(['sort_order' => $index + 1]);
        }

        EducationMenuCache::rebuild();

        return response()->json(['success' => true]);
    }

    private function assertEducationItem(SiteNavMenuItem $item): void
    {
        abort_unless($item->menu?->key === SiteNavMenu::EDUCATION_KEY, 404);
    }
}
