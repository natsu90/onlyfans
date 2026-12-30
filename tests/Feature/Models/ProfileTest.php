<?php

namespace Tests\Feature\Models;

use App\Models\Profile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_search_returns_profiles_matching_the_name(): void
    {
        config(['scout.driver' => 'database']);
        $match = Profile::factory()->create(['username' => 'first', 'name' => 'Madison Ivy', 'about' => null]);
        Profile::factory()->create(['username' => 'second', 'name' => 'Someone Else', 'about' => null]);

        $results = Profile::search('Madison')->get();

        $this->assertSame([$match->id], $results->modelKeys());
    }
}
