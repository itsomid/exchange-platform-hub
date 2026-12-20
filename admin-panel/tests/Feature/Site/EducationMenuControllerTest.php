<?php

namespace Tests\Feature\Site;

use App\Models\Admin;
use App\Models\SiteNavMenu;
use App\Models\SiteNavMenuItem;
use App\Services\Site\EducationMenuCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EducationMenuControllerTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(
            ['name' => 'site-menu', 'guard_name' => 'admin'],
            ['persian_name' => 'مدیریت منوی لندینگ'],
        );

        $this->admin = Admin::factory()->create(['is_active' => true])->fresh();
        $this->admin->givePermissionTo('site-menu');
    }

    public function test_guest_cannot_open_education_menu_builder(): void
    {
        $this->get(route('admin.site-menu.education.edit'))->assertRedirect();
    }

    public function test_admin_without_permission_cannot_open_builder(): void
    {
        $other = Admin::factory()->create(['is_active' => true]);

        $this->actingAs($other, 'admin')
            ->get(route('admin.site-menu.education.edit'))
            ->assertForbidden();

        $this->actingAs($other, 'admin')
            ->patch(route('admin.site-menu.education.update'), [
                'title' => 'آکادمی',
                'is_active' => 1,
            ])
            ->assertForbidden();
    }

    public function test_authorized_admin_can_view_seeded_menu(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.site-menu.education.edit'))
            ->assertOk()
            ->assertSee('مدیریت منوی لندینگ')
            ->assertSee('آموزش')
            ->assertSee('آموزش بیت کوین');
    }

    public function test_admin_can_rename_menu(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->patch(route('admin.site-menu.education.update'), [
                'title' => 'آکادمی',
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.site-menu.education.edit'));

        $this->assertSame('آکادمی', SiteNavMenu::education()->title);
        $this->assertSame('آکادمی', EducationMenuCache::get()['title']);
    }

    public function test_admin_can_add_edit_and_delete_item(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.site-menu.education.items.store'), [
                'title' => 'مرکز راهنما',
                'description' => 'راهنمای استفاده',
                'url' => 'https://bitexroom.com/help-center',
                'icon' => 'edu-help',
                'is_active' => 1,
                'open_in_new_tab' => 1,
            ])
            ->assertRedirect(route('admin.site-menu.education.edit'));

        $item = SiteNavMenuItem::query()->where('title', 'مرکز راهنما')->first();
        $this->assertNotNull($item);

        $this->actingAs($this->admin, 'admin')
            ->patch(route('admin.site-menu.education.items.update', $item), [
                'title' => 'راهنمای بیتکس‌روم',
                'description' => 'پاسخ سوال‌های رایج',
                'url' => 'https://bitexroom.com/help-center',
                'icon' => 'edu-book',
                'is_active' => 1,
                'open_in_new_tab' => 0,
            ])
            ->assertRedirect(route('admin.site-menu.education.edit'));

        $this->assertSame('راهنمای بیتکس‌روم', $item->fresh()->title);
        $this->assertFalse($item->fresh()->open_in_new_tab);

        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.site-menu.education.items.destroy', $item))
            ->assertRedirect(route('admin.site-menu.education.edit'));

        $this->assertNull($item->fresh());
    }

    public function test_admin_can_reorder_items(): void
    {
        $menu = SiteNavMenu::education();
        $ids = $menu->items()->orderBy('sort_order')->pluck('id')->all();
        $reversed = array_reverse($ids);

        $this->actingAs($this->admin, 'admin')
            ->postJson(route('admin.site-menu.education.items.reorder'), [
                'order' => $reversed,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(
            $reversed,
            $menu->items()->orderBy('sort_order')->pluck('id')->all(),
        );
        $this->assertSame(
            $reversed,
            array_column(EducationMenuCache::get()['items'], 'id'),
        );
    }

    public function test_unknown_icon_is_rejected(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->from(route('admin.site-menu.education.edit'))
            ->post(route('admin.site-menu.education.items.store'), [
                'title' => 'آیتم نامعتبر',
                'description' => 'توضیح',
                'url' => 'https://bitexroom.com/crypto-learning',
                'icon' => 'not-an-icon',
                'is_active' => 1,
                'open_in_new_tab' => 1,
            ])
            ->assertRedirect(route('admin.site-menu.education.edit'))
            ->assertSessionHasErrors('icon');
    }
}
