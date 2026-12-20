<?php

use App\Models\SiteNavMenu;
use App\Models\SiteNavMenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns the public education menu without authentication', function () {
    $response = $this->getJson('/api/v1/education-menu');

    $response->assertOk()
        ->assertJsonPath('data.key', 'education')
        ->assertJsonPath('data.title', 'آموزش')
        ->assertJsonCount(8, 'data.items')
        ->assertJsonPath('data.items.0.title', 'آموزش بلاکچین و فناوری‌ها')
        ->assertJsonPath('data.items.0.url', 'https://bitexroom.com/cat/crypto-learning/blockchain-and-technology-guide');
});

it('omits inactive items and keeps the saved order', function () {
    $menu = SiteNavMenu::query()->where('key', 'education')->first();
    $first = $menu->items()->orderBy('sort_order')->first();
    $first->update(['is_active' => false]);

    $second = $menu->items()->orderBy('sort_order')->skip(1)->first();
    $second->update(['sort_order' => 0]);

    $response = $this->getJson('/api/v1/education-menu');

    $response->assertOk()
        ->assertJsonCount(7, 'data.items')
        ->assertJsonPath('data.items.0.id', $second->id);
});

it('hides the menu when it is inactive', function () {
    SiteNavMenu::query()->where('key', 'education')->first()->update(['is_active' => false]);

    $this->getJson('/api/v1/education-menu')
        ->assertOk()
        ->assertJsonPath('data.title', null)
        ->assertJsonCount(0, 'data.items');
});

it('serves the cached payload until the menu changes', function () {
    $this->getJson('/api/v1/education-menu')->assertOk();

    SiteNavMenu::query()->where('key', 'education')->update(['title' => 'بدون رویداد']);

    $this->getJson('/api/v1/education-menu')
        ->assertOk()
        ->assertJsonPath('data.title', 'آموزش');

    SiteNavMenu::query()->where('key', 'education')->first()->update(['title' => 'آکادمی']);

    $this->getJson('/api/v1/education-menu')
        ->assertOk()
        ->assertJsonPath('data.title', 'آکادمی');
});
