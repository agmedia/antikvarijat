<?php

namespace Tests\Feature;

use App\Http\Middleware\MobileJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class MobileJsonTest extends MobileTestCase
{
    public function test_unknown_get_paths_and_invalid_identifiers_never_reach_the_storefront(): void
    {
        config(['app.debug' => true]);
        foreach ([
            '', '/unknown', '/unknown/section/missing.json', '/books/not-an-id', '/books/-1',
            '/books/1234567890123456789', '/blog/article', '/blog/1234567890123456789',
            '/information/not-a-public-page', '/information/invalid/path',
        ] as $suffix) {
            $this->get('/api/mobile' . $suffix, ['Accept' => 'text/html'])
                ->assertNotFound()->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => 'Traženi sadržaj nije pronađen.']);
        }
    }

    public function test_invalid_parameters_return_json_instead_of_redirecting_without_an_api_accept_header(): void
    {
        config(['app.debug' => true]);
        $this->get('/api/mobile/books?q[]=abc&page=0&category=bad//path')
            ->assertStatus(422)->assertJsonValidationErrors(['q', 'page', 'category']);
        $this->get('/api/mobile/blog?page=invalid', ['Accept' => 'text/html'])
            ->assertStatus(422)->assertJsonValidationErrors(['page']);
    }

    public function test_existing_web_and_other_api_routes_do_not_use_the_mobile_middleware(): void
    {
        foreach (['/knjige/roman' => 'catalog.route', '/blog' => 'catalog.route.blog',
            '/api/v2/pretrazi' => 'api.front.search'] as $path => $name) {
            $route = Route::getRoutes()->match(Request::create($path));
            $this->assertSame($name, $route->getName());
            $this->assertNotContains(MobileJson::class, $route->gatherMiddleware());
        }
    }
}
