<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\CareRequestShow;
use App\Livewire\Admin\CareRequestsIndex;
use App\Models\CareRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerSuccessCareRequestAccessTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('customerSuccessAccounts')]
    public function test_customer_success_can_open_requests_from_navigation_and_manage_them(array $attributes): void
    {
        $staff = User::factory()->create($attributes);
        $request = $this->createRequest();

        $this->actingAs($staff)->get(route('customer-care.index'))
            ->assertOk()->assertSeeHtml(route('admin.requests.index'));
        $this->get(route('admin.requests.index'))
            ->assertOk()->assertSee($request->title)
            ->assertSeeHtml(route('admin.requests.show', $request))
            ->assertDontSee('Record past visit');
        $this->get(route('admin.requests.show', $request))
            ->assertOk()->assertSee($request->title)
            ->assertSeeHtml(route('customer-care.customer', $request->family_user_id))
            ->assertDontSeeHtml(route('admin.users.show', $request->family_user_id));

        Livewire::actingAs($staff)->test(CareRequestsIndex::class)
            ->set('q', $request->title)->assertSee($request->title)
            ->call('forceRequestStatus', $request->id, CareRequest::STATUS_CANCELLED)
            ->assertHasNoErrors();
        $this->assertSame(CareRequest::STATUS_CANCELLED, $request->fresh()->status);
        Livewire::actingAs($staff)->test(CareRequestShow::class, ['careRequest' => $request])
            ->call('forceRequestStatus', CareRequest::STATUS_OPEN)->assertHasNoErrors();
        $this->assertSame(CareRequest::STATUS_OPEN, $request->fresh()->status);

        foreach (['admin.users.index', 'admin.payments.ops', 'admin.requests.record-past'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        $this->assertSame($attributes['role'], $staff->fresh()->role);
        if ($attributes['role'] === 'sdr') {
            $this->assertTrue($staff->canAccessCrm());
            $this->assertTrue($staff->canAccessCaregiverCrm());
        }
    }

    public static function customerSuccessAccounts(): array
    {
        return [
            'Customer Success role' => [['role' => 'customer_success']],
            'Existing Customer Success login' => [['role' => 'sdr', 'email' => 'customer-success@carelolo.com']],
        ];
    }

    public function test_named_customer_success_login_still_requires_an_active_staff_role(): void
    {
        $staff = User::factory()->create(['role' => 'sdr', 'email' => 'customer-success@carelolo.com']);
        $request = $this->createRequest();

        foreach (['family', 'caregiver', 'sales', 'partner', 'offboarded'] as $role) {
            $staff->update(['role' => $role]);
            $this->assertFalse($staff->canAccessCareRequests());
            $this->actingAs($staff)->get(route('admin.requests.index'))->assertForbidden();
            Livewire::actingAs($staff)->test(CareRequestShow::class, ['careRequest' => $request])->assertForbidden();
        }

        $staff->forceFill(['role' => 'sdr', 'access_revoked_at' => now()])->save();
        $this->assertFalse($staff->canAccessCareRequests());
        Livewire::actingAs($staff)->test(CareRequestShow::class, ['careRequest' => $request])->assertForbidden();
    }

    #[DataProvider('excludedRoles')]
    public function test_other_roles_cannot_open_request_pages_or_components(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $request = $this->createRequest();

        $this->actingAs($user)->get(route('admin.requests.index'))->assertForbidden();
        // Family route binding conceals requests belonging to another family.
        $this->get(route('admin.requests.show', $request))->assertStatus($role === 'family' ? 404 : 403);
        Livewire::actingAs($user)->test(CareRequestsIndex::class)->assertForbidden();
        Livewire::actingAs($user)->test(CareRequestShow::class, ['careRequest' => $request])->assertForbidden();
    }

    public static function excludedRoles(): array
    {
        return [['family'], ['caregiver'], ['sdr'], ['sales'], ['partner']];
    }

    #[DataProvider('requestComponents')]
    public function test_livewire_rechecks_access_after_customer_success_role_is_removed(string $component): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        $request = $this->createRequest();
        $page = Livewire::actingAs($staff)->test($component, $component === CareRequestShow::class ? ['careRequest' => $request] : []);
        User::query()->whereKey($staff->id)->update(['role' => 'sdr']);

        $page->call('forceRequestStatus', ...($component === CareRequestShow::class
            ? [CareRequest::STATUS_CANCELLED]
            : [$request->id, CareRequest::STATUS_CANCELLED]))->assertForbidden();
        $this->assertSame(CareRequest::STATUS_OPEN, $request->fresh()->status);
    }

    public static function requestComponents(): array
    {
        return [[CareRequestsIndex::class], [CareRequestShow::class]];
    }

    public function test_revoked_customer_success_account_cannot_access_requests(): void
    {
        $staff = User::factory()->create(['role' => 'customer_success']);
        User::query()->whereKey($staff->id)->update(['role' => 'offboarded', 'access_revoked_at' => now()]);
        $this->actingAs($staff)->get(route('admin.requests.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function createRequest(): CareRequest
    {
        return CareRequest::create([
            'family_user_id' => User::factory()->create(['role' => 'family'])->id,
            'title' => 'Customer Success request access', 'status' => CareRequest::STATUS_OPEN,
            'address_line1' => '100 Main Street', 'city' => 'Raleigh', 'state' => 'NC', 'zip' => '27601',
        ]);
    }
}
