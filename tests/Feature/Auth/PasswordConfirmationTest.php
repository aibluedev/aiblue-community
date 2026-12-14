<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered()
    {
        $this->withoutVite();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('password.confirm'));

        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('auth/confirm-password'),
        );
    }

    public function test_password_confirmation_requires_authentication()
    {
        $response = $this->get(route('password.confirm'));

        $response->assertRedirect(route('login'));
    }

    public function test_inertia_password_confirmation_opens_intended_document_as_a_full_page(): void
    {
        $user = User::factory()->create();
        $catalog = url('/official-store/administration/catalog');

        $this->actingAs($user)->withSession(['url.intended' => $catalog])
            ->post(route('password.confirm.store'), ['password' => 'password'], ['X-Inertia' => 'true'])
            ->assertConflict()->assertHeader('X-Inertia-Location', $catalog)
            ->assertSessionHas('auth.password_confirmed_at')->assertSessionMissing('url.intended');
    }

    public function test_password_confirmation_does_not_return_to_a_legacy_branding_url(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['url.intended' => url('/branding/favicon/'.str_repeat('a', 64))])
            ->post(route('password.confirm.store'), ['password' => 'password'], ['X-Inertia' => 'true'])
            ->assertConflict()->assertHeader('X-Inertia-Location', url('/chat'))
            ->assertSessionMissing('url.intended');
    }
}
