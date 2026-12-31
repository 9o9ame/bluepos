<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PlatformAppearanceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_platform_appearance_is_personal_persistent_and_validated(): void
    {
        $other = $this->createPlatformAdmin('appearance-other');
        $user = $this->signInPlatformAdmin('appearance-admin');

        $this->getJson('/api/platform/auth/me')->assertOk()
            ->assertJsonPath('appearance.font', 'roboto-condensed')
            ->assertJsonPath('appearance.theme', 'system');

        $preferences = [
            'theme' => 'dark',
            'skin' => 'advanced',
            'font' => 'inter',
            'primaryTheme' => 'emerald',
            'density' => 'compact',
            'radius' => 'large',
            'shadow' => '3d',
            'animations' => false,
        ];

        // Extra identifiers must not change the identity from server context.
        $this->patchJson('/api/platform/auth/appearance', $preferences + ['user_ulid' => $other->ulid])
            ->assertOk()->assertJsonPath('appearance', $preferences);
        $this->assertEquals($preferences, $user->fresh()->appearance_preferences);
        $this->assertNull($other->fresh()->appearance_preferences);
        $this->getJson('/api/platform/auth/me')->assertOk()->assertJsonPath('appearance', $preferences);

        $invalid = array_replace($preferences, ['font' => 'invalid-font']);
        $this->patchJson('/api/platform/auth/appearance', $invalid)->assertUnprocessable();
        $this->assertEquals($preferences, $user->fresh()->appearance_preferences);

        $skinDefault = array_replace($preferences, ['font' => 'skin-default']);
        $this->patchJson('/api/platform/auth/appearance', $skinDefault)->assertOk();
        $this->getJson('/api/platform/auth/me')->assertOk()->assertJsonPath('appearance.font', 'skin-default');
    }

    public function test_platform_appearance_is_available_to_authenticated_staff_and_not_tenant_users(): void
    {
        $this->patchJson('/api/platform/auth/appearance', [])->assertUnauthorized();

        $this->signInOwner('appearance-tenant')->assertOk();
        $this->getJson('/api/platform/auth/me')->assertUnauthorized();
        $this->patchJson('/api/platform/auth/appearance', [])->assertUnauthorized();
    }

    public function test_platform_staff_without_global_settings_permission_can_save_personal_appearance(): void
    {
        $user = $this->signInPlatformUser($this->createPlatformStaff('appearance-staff', ['platform.dashboard.view']));
        $preferences = $user->resolvedAppearancePreferences();
        $preferences['font'] = 'tahoma';
        $this->patchJson('/api/platform/auth/appearance', $preferences)
            ->assertOk()->assertJsonPath('appearance.font', 'tahoma');
        $this->getJson('/api/platform/auth/me')->assertOk()->assertJsonPath('appearance.font', 'tahoma');
    }
}
