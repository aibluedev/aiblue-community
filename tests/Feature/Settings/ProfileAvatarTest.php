<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Platform\Identity\ProfileFields;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ProfileAvatarTest extends TestCase
{
    use DatabaseMigrations;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['inertia.ssr.enabled' => false]);
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        DB::setDefaultConnection('pgsql');
        $this->actor = User::factory()->create(['name' => 'Synthetic Person']);
        $this->actingAs($this->actor);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function picture(int $red = 255): UploadedFile
    {
        $image = imagecreatetruecolor(48, 32);
        imagefill($image, 0, 0, imagecolorallocate($image, $red, 16, 64));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent('private-owner-photo.png', $bytes);
    }

    private function save(int $red = 255): string
    {
        $this->post('/settings/profile/avatar', ['action' => 'replace', 'management_version' => $this->actor->fresh()->management_version, 'avatar' => $this->picture($red)])
            ->assertSessionHasNoErrors()->assertRedirect('/settings/profile');
        $digest = $this->actor->fresh()->getAttribute('avatar_digest');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $digest);

        return $digest;
    }

    public function test_clean_profile_uses_initials_and_self_only_versioned_projection(): void
    {
        $p = app(ProfileFields::class)->presentation($this->actor);
        $this->assertSame(['schema', 'id', 'name', 'avatar'], array_keys($p));
        $this->assertSame('aiblue.profile-presentation.v1', $p['schema']);
        $this->assertNull($p['avatar']);
        $this->get('/settings/profile')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('avatarEditorAvailable', true)->where('auth.user.avatar', null)->missing('auth.user.avatar_digest'));
        Http::assertNothingSent();
    }

    public function test_upload_delivers_only_private_canonical_pixels_and_no_public_object(): void
    {
        $digest = $this->save();
        $path = 'profile-avatars/'.$this->actor->id.'/'.$digest.'.webp';
        Storage::disk('local')->assertExists($path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $response = $this->get('/settings/profile/avatar/'.$digest)->assertOk()
            ->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertContains('Cookie', array_map('trim', explode(',', $response->headers->get('Vary', ''))));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([256, 256], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
        $this->assertSame(hash('sha256', $response->getContent()), $digest);
        $this->assertNull($response->headers->get('ETag'));
        $this->get('/settings/profile')->assertInertia(fn (Assert $page) => $page->where('auth.user.avatar', '/settings/profile/avatar/'.$digest)->missing('auth.user.avatar_digest'));
        Http::assertNothingSent();
    }

    public function test_replace_remove_and_reentry_preserve_identity_and_return_to_initials(): void
    {
        $identityFields = array_flip(['id', 'email', 'email_verified_at', 'is_operator', 'account_status']);
        $before = array_intersect_key($this->actor->fresh()->getRawOriginal(), $identityFields);
        $old = $this->save();
        $new = $this->save(32);
        $this->assertNotSame($old, $new);
        Storage::disk('local')->assertMissing('profile-avatars/'.$this->actor->id.'/'.$old.'.webp');
        $this->get('/settings/profile/avatar/'.$old)->assertNotFound();
        $this->actingAs($this->actor->fresh())->get('/settings/profile/avatar/'.$new)->assertOk();
        $this->post('/settings/profile/avatar', ['action' => 'remove', 'management_version' => $this->actor->fresh()->management_version])->assertRedirect('/settings/profile');
        Storage::disk('local')->assertMissing('profile-avatars/'.$this->actor->id.'/'.$new.'.webp');
        $this->assertNull($this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertSame($before, array_intersect_key($this->actor->fresh()->getRawOriginal(), $identityFields));
        $this->get('/settings/profile/avatar/'.$new)->assertNotFound();
    }

    public function test_stale_version_and_failed_write_preserve_a_newer_picture(): void
    {
        $digest = $this->save();
        $version = $this->actor->fresh()->management_version - 1;
        $this->post('/settings/profile/avatar', ['action' => 'remove', 'management_version' => $version])->assertSessionHasErrors('avatar');
        $this->post('/settings/profile/avatar', ['action' => 'replace', 'management_version' => $version, 'avatar' => $this->picture(64)])->assertSessionHasErrors('avatar');
        $this->assertSame($digest, $this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertCount(1, Storage::disk('local')->allFiles('profile-avatars'));
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_contains(strtolower($sql), 'insert') && str_contains($sql, 'management_events')) {
                throw new \RuntimeException('synthetic_avatar_event_failure');
            }
        });
        try {
            app(ProfileFields::class)->avatar($this->actor, $this->picture(128), $this->actor->fresh()->management_version, false);
            $this->fail('Synthetic transactional failure was not raised');
        } catch (\RuntimeException $failure) {
            $this->assertSame('synthetic_avatar_event_failure', $failure->getMessage());
        }
        $this->assertSame($digest, $this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertCount(1, Storage::disk('local')->allFiles('profile-avatars'));
        $this->get('/settings/profile/avatar/'.$digest)->assertOk();
    }

    public function test_account_switch_and_conditional_headers_never_authorize_another_users_picture(): void
    {
        $digest = $this->save();
        auth()->logout();
        $this->get('/settings/profile/avatar/'.$digest)->assertRedirect('/login');
        $other = User::factory()->create();
        $this->actingAs($other)->withHeaders(['If-None-Match' => '"'.$digest.'"', 'If-Modified-Since' => 'Thu, 01 Jan 2099 00:00:00 GMT'])
            ->get('/settings/profile/avatar/'.$digest)->assertNotFound();
        $this->post('/settings/profile/avatar', ['action' => 'remove', 'management_version' => 1, 'user_id' => $this->actor->id])->assertSessionHasErrors('user_id');
        $this->assertSame($digest, $this->actor->fresh()->getAttribute('avatar_digest'));
    }

    public function test_current_tenant_membership_does_not_grant_cross_user_profile_projection(): void
    {
        $tenant = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Synthetic isolated tenant']);
        $other = User::factory()->create();
        DB::table('tenant_memberships')->insert([
            ['tenant_id' => $tenant, 'user_id' => $this->actor->id, 'role' => 'member'],
            ['tenant_id' => $tenant, 'user_id' => $other->id, 'role' => 'admin'],
        ]);
        $separateTenant = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $separateTenant, 'name' => 'Synthetic separate tenant']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $separateTenant, 'user_id' => $other->id, 'role' => 'admin']);
        $this->actingAs($other);
        foreach ([$tenant, $separateTenant] as $contextTenant) {
            app(TenantContext::class)->run($other->id, $contextTenant, function (): void {
                try {
                    app(ProfileFields::class)->presentation($this->actor);
                    $this->fail('Membership/admin role granted peer profile access');
                } catch (HttpException $failure) {
                    $this->assertSame(403, $failure->getStatusCode());
                }
            });
        }
    }

    public function test_delayed_cleanup_cannot_delete_a_digest_that_is_selected_again(): void
    {
        $first = $this->save();
        $alternate = $this->save(32);
        $selectedAgain = $this->save();
        $this->assertSame($first, $selectedAgain);
        $cleanup = new \ReflectionMethod(ProfileFields::class, 'discardAvatar');
        // Replay the first replace's old-F cleanup AFTER F -> A -> F.
        $cleanup->invoke(app(ProfileFields::class), $this->actor->id, $first);
        Storage::disk('local')->assertExists('profile-avatars/'.$this->actor->id.'/'.$first.'.webp');
        $this->get('/settings/profile/avatar/'.$first)->assertOk();
        $this->assertSame($first, $this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertNotSame($first, $alternate);
    }

    public function test_live_suspension_blocks_projection_and_private_delivery(): void
    {
        $digest = $this->save();
        DB::table('users')->where('id', $this->actor->id)->update(['account_status' => 'suspended']);
        try {
            app(ProfileFields::class)->presentation($this->actor);
            $this->fail('Stale active user bypassed suspension');
        } catch (HttpException $failure) {
            $this->assertSame(403, $failure->getStatusCode());
        }
        $this->get('/settings/profile/avatar/'.$digest)->assertForbidden();
    }

    public function test_missing_or_corrupt_private_image_falls_back_without_blocking_profile(): void
    {
        $digest = $this->save();
        $path = 'profile-avatars/'.$this->actor->id.'/'.$digest.'.webp';
        Storage::disk('local')->delete($path);
        $this->get('/settings/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->where('auth.user.avatar', null));
        $this->get('/settings/profile/avatar/'.$digest)->assertNotFound();
        Storage::disk('local')->put($path, '<svg>not a profile image</svg>');
        $this->get('/settings/profile/avatar/'.$digest)->assertNotFound();
    }

    public function test_same_picture_repairs_missing_and_corrupt_storage_without_changing_version_or_url(): void
    {
        $digest = $this->save();
        $version = $this->actor->fresh()->management_version;
        $path = 'profile-avatars/'.$this->actor->id.'/'.$digest.'.webp';
        foreach ([null, '<svg>not canonical pixels</svg>'] as $damaged) {
            if ($damaged === null) {
                Storage::disk('local')->delete($path);
            } else {
                Storage::disk('local')->put($path, $damaged);
            }
            $this->get('/settings/profile/avatar/'.$digest)->assertNotFound();
            $this->assertSame($digest, $this->save());
            $this->assertSame($version, $this->actor->fresh()->management_version);
            $this->get('/settings/profile/avatar/'.$digest)->assertOk();
        }
    }

    public function test_invalid_content_or_caller_scope_never_writes_profile_or_storage(): void
    {
        $old = $this->actor->fresh()->management_version;
        $this->post('/settings/profile/avatar', ['action' => 'replace', 'management_version' => $old, 'avatar' => UploadedFile::fake()->createWithContent('photo.png', '<svg><script>bad()</script></svg>')])->assertSessionHasErrors('avatar');
        $this->post('/settings/profile/avatar', ['action' => 'replace', 'management_version' => $old, 'avatar' => $this->picture(), 'path' => '../other-user', 'tenant_id' => (string) Str::uuid()])->assertSessionHasErrors(['path', 'tenant_id']);
        $this->assertNull($this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertSame($old, $this->actor->fresh()->management_version);
        $this->assertSame([], Storage::disk('local')->allFiles('profile-avatars'));
        $this->assertSame(0, DB::table('management_events')->where('type', 'profile.avatar.updated.v1')->count());
    }

    public function test_same_canonical_upload_is_idempotent_and_existing_profile_update_still_works(): void
    {
        $digest = $this->save();
        $version = $this->actor->fresh()->management_version;
        $this->assertSame($digest, $this->save());
        $this->assertSame($version, $this->actor->fresh()->management_version);
        $this->patch('/settings/profile', ['name' => 'Updated synthetic person', 'email' => $this->actor->email, 'management_version' => $version])->assertRedirect('/settings/profile');
        $this->assertSame($digest, $this->actor->fresh()->getAttribute('avatar_digest'));
        $this->assertSame('Updated synthetic person', app(ProfileFields::class)->presentation($this->actor)['name']);
        $this->get('/settings/profile/avatar/'.$digest)->assertOk();
        $event = DB::table('management_events')->where('type', 'profile.avatar.updated.v1')->value('data');
        $this->assertStringNotContainsString('private-owner-photo', $event);
        $this->assertStringNotContainsString($digest, $event);
    }
}
