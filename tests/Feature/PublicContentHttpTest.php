<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Faq;
use App\Models\NewsArticle;
use App\Models\Page;
use App\Models\Partner;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The public site reads /pages, /news, /faqs, /banners and /partners without an
 * account. Search engines index what those return, so a draft must never leak.
 */
class PublicContentHttpTest extends TestCase
{
    use RefreshDatabase;

    private function article(string $slug, array $o = []): NewsArticle
    {
        $admin = User::factory()->create(['user_type_id' => UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true, 'is_driver' => false])->id]);

        return NewsArticle::create(array_merge([
            'slug' => $slug, 'title' => "Titre {$slug}", 'content' => '<p>Contenu</p>', 'excerpt' => 'Extrait',
            'meta_title' => "Meta {$slug}", 'meta_description' => 'Description SEO',
            'status' => 'published', 'published_at' => now()->subDay(), 'author_id' => $admin->id,
        ], $o));
    }

    private function admin(): User
    {
        return User::factory()->create(['user_type_id' => UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true, 'is_driver' => false])->id]);
    }

    public function test_the_public_news_list_shows_only_live_articles_with_their_seo_fields(): void
    {
        $this->article('en-ligne');
        $this->article('brouillon', ['status' => 'draft']);
        $this->article('programme', ['published_at' => now()->addWeek()]);

        $res = $this->getJson('/api/news')->assertOk();

        $this->assertSame(['en-ligne'], collect($res->json('data'))->pluck('slug')->all());
        $res->assertJsonPath('data.0.meta_title', 'Meta en-ligne')->assertJsonPath('data.0.meta_description', 'Description SEO');
    }

    public function test_an_article_page_loads_by_slug_but_a_draft_or_scheduled_one_is_a_404(): void
    {
        $this->article('en-ligne');
        $this->article('brouillon', ['status' => 'draft']);
        $this->article('programme', ['published_at' => now()->addWeek()]);

        $this->getJson('/api/news/en-ligne')->assertOk()->assertJsonPath('data.slug', 'en-ligne');
        $this->getJson('/api/news/brouillon')->assertNotFound();
        $this->getJson('/api/news/programme')->assertNotFound();
        $this->getJson('/api/news/inconnu')->assertNotFound();
    }

    public function test_an_administrator_still_sees_drafts_in_the_same_listing(): void
    {
        $this->article('en-ligne');
        $this->article('brouillon', ['status' => 'draft']);

        Passport::actingAs($this->admin());

        $this->getJson('/api/news')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/news?is_published=0')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/news/brouillon')->assertOk();
    }

    public function test_pages_faqs_banners_and_partners_hide_unpublished_entries_from_the_public(): void
    {
        Page::create(['slug' => 'en-ligne', 'title' => 'En ligne', 'status' => 'published']);
        Page::create(['slug' => 'brouillon', 'title' => 'Brouillon', 'status' => 'draft']);
        Faq::create(['question' => 'Visible ?', 'answer' => 'Oui', 'is_active' => true]);
        Faq::create(['question' => 'Caché ?', 'answer' => 'Oui', 'is_active' => false]);
        Banner::create(['title' => 'Active', 'image_url' => '/a.jpg', 'is_active' => true]);
        Banner::create(['title' => 'Inactive', 'image_url' => '/b.jpg', 'is_active' => false]);
        Partner::create(['name' => 'Actif', 'slug' => 'actif', 'logo_url' => '/a.png', 'is_active' => true]);
        Partner::create(['name' => 'Inactif', 'slug' => 'inactif', 'logo_url' => '/b.png', 'is_active' => false]);

        $this->getJson('/api/pages')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/faqs')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/banners')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/partners')->assertOk()->assertJsonCount(1, 'data');

        Passport::actingAs($this->admin());

        $this->getJson('/api/pages')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/faqs')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/banners')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/partners')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_admin_can_set_the_seo_fields_and_two_articles_with_one_title_get_distinct_slugs(): void
    {
        Passport::actingAs($this->admin());
        $payload = ['title' => 'Chauffeur après soirée', 'content' => 'Texte', 'meta_title' => 'Chauffeur après soirée | LCP', 'meta_description' => 'Rentrez en sécurité.', 'is_published' => true];

        $first = $this->postJson('/api/admin/content/news', $payload)->assertOk()
            ->assertJsonPath('data.slug', 'chauffeur-apres-soiree')->assertJsonPath('data.meta_title', 'Chauffeur après soirée | LCP');
        $second = $this->postJson('/api/admin/content/news', $payload)->assertOk()
            ->assertJsonPath('data.slug', 'chauffeur-apres-soiree-2');

        $this->assertNotSame($first->json('data.slug'), $second->json('data.slug'));

        $this->putJson('/api/admin/content/news/chauffeur-apres-soiree', ['meta_description' => 'Nouvelle description.'])->assertOk()
            ->assertJsonPath('data.meta_description', 'Nouvelle description.');
        $this->postJson('/api/admin/content/news', ['title' => 'X', 'content' => 'Y', 'meta_title' => str_repeat('a', 71)])->assertStatus(422);
    }

    public function test_a_signed_in_client_gets_the_public_view_not_the_admin_one(): void
    {
        $this->article('brouillon', ['status' => 'draft']);
        Passport::actingAs(User::factory()->create(['user_type_id' => UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false])->id]));

        $this->getJson('/api/news')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/news/brouillon')->assertNotFound();
    }
}
