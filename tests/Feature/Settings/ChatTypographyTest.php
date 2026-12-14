<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Platform\Identity\ChatTypography;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChatTypographyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_each_preset_persists_without_security_confirmation_or_profile_changes(): void
    {
        $user = User::factory()->create();
        $original = $user->fresh()->getAttributes();
        $this->assertSame('standard', $user->fresh()->chat_text_size);
        foreach (ChatTypography::SIZES as $size) {
            $this->actingAs($user)->from('/settings/appearance')->patch(route('appearance.chat-text-size'), [
                'chat_text_size' => $size,
            ])->assertSessionHasNoErrors()->assertRedirect('/settings/appearance');
            $this->assertSame($size, $user->fresh()->chat_text_size);
        }
        $after = $user->fresh()->getAttributes();
        unset($original['updated_at'], $original['chat_text_size'], $after['updated_at'], $after['chat_text_size']);
        ksort($original);
        ksort($after);
        $this->assertSame($original, $after);
        $this->assertNull(session('auth.password_confirmed_at'));
    }

    public function test_preferences_are_account_scoped_and_ignores_a_supplied_target(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first)->patch(route('appearance.chat-text-size'), [
            'chat_text_size' => 'large', 'user_id' => $second->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame('large', $first->fresh()->chat_text_size);
        $this->assertSame('standard', $second->fresh()->chat_text_size);
        $this->actingAs($second->fresh())->get(route('appearance.edit'))->assertInertia(fn ($page) => $page
            ->where('auth.user.chat_text_size', 'standard'));
        $this->actingAs($first->fresh())->get(route('appearance.edit'))->assertInertia(fn ($page) => $page
            ->where('auth.user.chat_text_size', 'large'));
    }

    public function test_json_updates_without_redirect_and_rejects_a_stale_account(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($owner)->patchJson(route('appearance.chat-text-size'), [
            'chat_text_size' => 'extra-large',
            'expected_account_id' => $owner->id,
            'user_id' => $other->id,
        ])->assertOk()->assertExactJson(['chat_text_size' => 'extra-large']);

        $this->actingAs($other)->patchJson(route('appearance.chat-text-size'), [
            'chat_text_size' => 'compact',
            'expected_account_id' => $owner->id,
        ])->assertConflict();

        $this->assertSame('extra-large', $owner->fresh()->chat_text_size);
        $this->assertSame('standard', $other->fresh()->chat_text_size);
    }

    public function test_unknown_or_non_scalar_presets_cannot_be_stored(): void
    {
        $user = User::factory()->create();
        foreach (['huge', 'constructor', '', ['large']] as $size) {
            $this->actingAs($user)->patch(route('appearance.chat-text-size'), [
                'chat_text_size' => $size,
            ])->assertSessionHasErrors('chat_text_size');
            $this->assertSame('standard', $user->fresh()->chat_text_size);
        }
    }

    public function test_guest_and_unverified_accounts_cannot_write(): void
    {
        $this->patch(route('appearance.chat-text-size'), ['chat_text_size' => 'large'])->assertRedirect(route('login'));
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->patch(route('appearance.chat-text-size'), ['chat_text_size' => 'large'])
            ->assertRedirect(route('verification.notice'));
        $this->assertSame('standard', $user->fresh()->chat_text_size);
    }

    public function test_service_cannot_change_another_account(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first);
        $this->expectException(HttpException::class);
        app(ChatTypography::class)->update($second, 'large');
    }
}
