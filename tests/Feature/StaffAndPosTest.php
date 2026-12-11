<?php

namespace Tests\Feature;

use App\Mail\StaffAccountCreatedMail;
use App\Models\ActivityLog;
use App\Models\BranchDocument;
use App\Models\Cafe;
use App\Models\CafeBranch;
use App\Models\CafeStaff;
use App\Models\Feature;
use App\Models\PosDevice;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Rules\BranchTin;
use App\Services\StaffPinService;
use App\Support\Tin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Employee management (owner vs manager) and POS register flow.
 *
 * Uses real Sanctum tokens (not actingAs) so the POS device token is
 * exercised through the actual guard.
 */
class StaffAndPosTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private CafeBranch $mainBranch;
    private CafeBranch $otherBranch;
    private User $manager;      // assigned to main branch only
    private User $cashier;      // assigned to main branch
    private User $otherCashier; // assigned to other branch

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        foreach (['Admin', 'Cafe Owner', 'Manager', 'Cashier', 'Staff'] as $name) {
            Role::create(['role_name' => $name]);
        }

        $this->owner = $this->makeUser('Cafe Owner', ['email' => 'owner@test.local', 'password_hash' => Hash::make('secret')]);

        $cafe = Cafe::create(['user_id' => $this->owner->user_id, 'cafe_name' => 'Test Cafe']);

        $this->mainBranch  = $this->makeBranch($cafe, 'Main Branch');
        $this->otherBranch = $this->makeBranch($cafe, 'Second Branch');

        $plan = SubscriptionPlan::create(['sub_name' => 'Pro', 'price' => 0, 'max_branches' => 5, 'is_active' => true]);
        foreach (['staff_management', 'pos_system'] as $key) {
            $plan->features()->attach(Feature::create(['key' => $key, 'name' => $key, 'is_active' => true])->feature_id);
        }
        Subscription::create([
            'uuid'        => (string) Str::uuid(),
            'user_id'     => $this->owner->user_id,
            'sub_plan_id' => $plan->sub_plan_id,
            'start_date'  => now()->subDay(),
            'end_date'    => now()->addMonth(),
            'status'      => 'active',
        ]);

        $this->manager      = $this->makeStaff('Manager', $this->mainBranch, ['email' => 'manager@test.local', 'password_hash' => Hash::make('secret')]);
        $this->cashier      = $this->makeStaff('Cashier', $this->mainBranch);
        $this->otherCashier = $this->makeStaff('Cashier', $this->otherBranch);

        app(StaffPinService::class)->setPin($this->manager, '9999');
        app(StaffPinService::class)->setPin($this->cashier, '123456');
        app(StaffPinService::class)->setPin($this->otherCashier, '432101');
    }

    // ── Branch access ────────────────────────────────────────────────────

    public function test_manager_can_only_open_branches_they_are_assigned_to(): void
    {
        $token = $this->tokenFor($this->manager);

        $this->api('GET', "/api/manager/branches/{$this->mainBranch->uuid}/staff", $token)->assertOk();
        $this->api('GET', "/api/manager/branches/{$this->otherBranch->uuid}/staff", $token)->assertForbidden();

        $this->api('GET', '/api/manager/branches', $token)
            ->assertOk()
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.uuid', $this->mainBranch->uuid);
    }

    public function test_owner_cannot_open_another_owners_branch(): void
    {
        $stranger       = $this->makeUser('Cafe Owner', ['email' => 'other@test.local']);
        $strangerCafe   = Cafe::create(['user_id' => $stranger->user_id, 'cafe_name' => 'Other Cafe']);
        $strangerBranch = $this->makeBranch($strangerCafe, 'Elsewhere');

        $this->api('GET', "/api/owner/branches/{$strangerBranch->uuid}/staff", $this->tokenFor($this->owner))
            ->assertForbidden();
    }

    // ── Pending / rejected branches can't be operated ────────────────────

    public function test_rejected_and_pending_branches_refuse_branch_features(): void
    {
        $token = $this->tokenFor($this->owner);

        foreach (['rejected' => 'rejected by an administrator', 'pending_approval' => 'waiting for admin approval'] as $status => $phrase) {
            $this->otherBranch->update(['status' => $status]);

            $this->api('GET', "/api/owner/branches/{$this->otherBranch->uuid}/staff", $token)
                ->assertForbidden()
                ->assertJsonPath('branch_status', $status)
                ->assertJsonFragment(['success' => false])
                ->assertSee($phrase);
        }
    }

    public function test_an_inactive_branch_is_still_usable(): void
    {
        // Inactive is the owner's own pause, not an admin decision
        $this->otherBranch->update(['status' => 'inactive']);

        $this->api('GET', "/api/owner/branches/{$this->otherBranch->uuid}/staff", $this->tokenFor($this->owner))
            ->assertOk();
    }

    public function test_a_stranger_gets_the_generic_refusal_for_a_rejected_branch(): void
    {
        // The status is only revealed to someone who owns the branch
        $this->otherBranch->update(['status' => 'rejected']);
        $stranger = $this->makeUser('Cafe Owner', ['email' => 'nosy@test.local']);

        $this->api('GET', "/api/owner/branches/{$this->otherBranch->uuid}/staff", $this->tokenFor($stranger))
            ->assertForbidden()
            ->assertJsonMissingPath('branch_status');
    }

    public function test_staff_cannot_be_assigned_to_a_rejected_branch(): void
    {
        $this->otherBranch->update(['status' => 'rejected']);

        $this->api('POST', '/api/owner/staff', $this->tokenFor($this->owner), [
            'firstname'    => 'Rae',
            'lastname'     => 'Lim',
            'email'        => 'rae@test.local',
            'phone_number' => '+639171112222',
            'address'      => 'Davao City',
            'role'         => 'Staff',
            'branch_uuids' => [$this->otherBranch->uuid],
        ])->assertJson(['success' => false]);

        $this->assertDatabaseMissing('users', ['email' => 'rae@test.local']);
    }

    // ── Employees tab list + stats ───────────────────────────────────────

    public function test_employee_list_filters_sorts_and_counts(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = "/api/owner/branches/{$this->mainBranch->uuid}/staff";

        $this->cashier->update(['firstname' => 'Ana', 'lastname' => 'Reyes']);
        $gone = $this->makeStaff('Cashier', $this->mainBranch, ['firstname' => 'Aaron', 'lastname' => 'Gone']);
        CafeStaff::where('user_id', $gone->user_id)->update(['employment_status' => 'terminated']);
        $away = $this->makeStaff('Cashier', $this->mainBranch, ['firstname' => 'Abby', 'lastname' => 'Away']);
        CafeStaff::where('user_id', $away->user_id)->update(['employment_status' => 'suspended']);

        // Active first, terminated last — regardless of alphabetical order.
        $statuses = collect($this->api('GET', $url, $token)->assertOk()->json('staff.data'))
            ->pluck('assignment.employment_status')->all();
        $this->assertSame('active', $statuses[0]);
        $this->assertSame('terminated', end($statuses));

        $this->api('GET', "$url?search=ana reyes", $token)
            ->assertJsonCount(1, 'staff.data')->assertJsonPath('staff.data.0.uuid', $this->cashier->uuid);
        $this->api('GET', "$url?status=terminated", $token)
            ->assertJsonCount(1, 'staff.data')->assertJsonPath('staff.data.0.uuid', $gone->uuid);
        $this->api('GET', "$url?role=Manager", $token)
            ->assertJsonCount(1, 'staff.data')->assertJsonPath('staff.data.0.uuid', $this->manager->uuid);
        $this->api('GET', "$url?status=fired", $token)->assertStatus(422);

        $this->api('GET', "$url/stats", $token)->assertOk()->assertJson(['stats' => [
            'total' => 4, 'active' => 2, 'inactive' => 0, 'suspended' => 1, 'terminated' => 1,
        ]]);
    }

    public function test_employee_list_shows_other_branches(): void
    {
        CafeStaff::create(['user_id' => $this->cashier->user_id, 'branch_id' => $this->otherBranch->branch_id, 'employment_status' => 'active']);

        $row = collect($this->api('GET', "/api/owner/branches/{$this->mainBranch->uuid}/staff", $this->tokenFor($this->owner))->json('staff.data'))
            ->firstWhere('uuid', $this->cashier->uuid);

        $this->assertSame([['uuid' => $this->otherBranch->uuid, 'branch_name' => 'Second Branch']], $row['other_branches']);
    }

    // ── Creating staff ───────────────────────────────────────────────────

    public function test_owner_adds_cashier_and_no_setup_email_is_sent(): void
    {
        $response = $this->api('POST', "/api/owner/branches/{$this->mainBranch->uuid}/staff", $this->tokenFor($this->owner), [
            'firstname' => 'Ana',
            'lastname'  => 'Reyes',
            'email'     => 'ana@test.local',
            'role'      => 'Cashier',
            'pin'       => '246802',
            'hired_at'  => '2026-01-20',
            ...$this->contact(),
        ]);

        // Email is stored for contact only; cashiers get no password setup mail.
        $response->assertCreated()
            ->assertJsonPath('staff.role', 'Cashier')
            ->assertJsonPath('staff.email', 'ana@test.local')
            ->assertJsonPath('staff.pin_set', true)
            ->assertJsonPath('staff.account_status', 'active')
            ->assertJsonPath('staff.assignment.hired_at', '2026-01-20');

        Mail::assertNothingOutgoing();
    }

    public function test_email_phone_address_are_required_and_pin_only_for_cashiers(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = "/api/owner/branches/{$this->mainBranch->uuid}/staff";

        $this->api('POST', $url, $token, ['firstname' => 'A', 'lastname' => 'B', 'role' => 'Cashier'])
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'pin', 'phone_number', 'address']);

        // Managers choose their own PIN during password setup.
        $this->api('POST', $url, $token, ['firstname' => 'A', 'lastname' => 'B', 'role' => 'Manager'])
            ->assertStatus(422)->assertJsonValidationErrors('email')->assertJsonMissingValidationErrors('pin');

        $this->api('POST', $url, $token, ['firstname' => 'A', 'lastname' => 'B', 'role' => 'Staff'])
            ->assertStatus(422)->assertJsonMissingValidationErrors('pin');
    }

    public function test_phone_must_be_a_ph_mobile_number_and_is_stored_as_plus_63(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = "/api/owner/branches/{$this->mainBranch->uuid}/staff";
        $base  = ['firstname' => 'A', 'lastname' => 'B', 'role' => 'Staff', 'email' => 'phone@test.local', 'address' => 'Davao City'];

        foreach (['0917123456', '+6391712345678', '0827123456', '+63 817 123 4567'] as $bad) {
            $this->api('POST', $url, $token, [...$base, 'phone_number' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('phone_number');
        }

        // Pasted "09…" numbers are normalised before validation.
        $this->api('POST', $url, $token, [...$base, 'phone_number' => '0917 123 4567'])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'phone@test.local', 'phone_number' => '+639171234567']);
    }

    public function test_add_branch_contact_check_rejects_a_phone_used_by_a_user_or_branch(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = '/api/owner/branches/check-contact';

        $this->owner->update(['phone_number' => '09181234567']); // older 09… storage
        $this->mainBranch->update(['cafe_phonenumber' => '+639191234567']);

        $this->api('POST', $url, $token, ['cafe_email' => 'new1@test.local', 'cafe_phonenumber' => '+639181234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.cafe_phonenumber.0', 'This phone number is already used by another account.');

        $this->api('POST', $url, $token, ['cafe_email' => 'new2@test.local', 'cafe_phonenumber' => '+639191234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.cafe_phonenumber.0', 'This phone number is already used by a cafe branch.');

        $this->api('POST', $url, $token, ['cafe_email' => 'new3@test.local', 'cafe_phonenumber' => '+639201234567'])
            ->assertOk();

        // Editing a branch keeps its own number but cannot take another branch's.
        $patch = "/api/owner/branches/{$this->mainBranch->uuid}";
        $this->api('PATCH', $patch, $token, ['cafe_phonenumber' => '+639191234567'])->assertJsonMissingValidationErrors('cafe_phonenumber');

        $this->otherBranch->update(['cafe_phonenumber' => '+639211234567']);
        $this->api('PATCH', $patch, $token, ['cafe_phonenumber' => '+639211234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.cafe_phonenumber.0', 'This phone number is already used by a cafe branch.');
    }

    public function test_branch_tin_must_share_the_main_tin_and_use_its_own_branch_code(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = '/api/owner/branches';

        $this->otherBranch->update(['branch_type' => 'side']); // makeBranch() creates every branch as main
        BranchDocument::create(['branch_id' => $this->mainBranch->branch_id, 'doc_type' => 'BIR', 'file' => 'x.pdf', 'tin_number' => '123-456-789-00000']);
        BranchDocument::create(['branch_id' => $this->otherBranch->branch_id, 'doc_type' => 'BIR', 'file' => 'y.pdf', 'tin_number' => '123-456-789-00002']);

        $cases = [
            ['123-456-789-000',   Tin::FORMAT_MESSAGE], // old 3-digit branch code
            ['999-456-789-00001', 'TIN must start with your main branch TIN (123-456-789).'],
            ['123-456-789-00000', 'Branch code 00000 is reserved for the main branch. Use this branch\'s own code (e.g. 00001).'],
            ['123-456-789-00002', 'Another one of your branches already uses this TIN branch code.'],
        ];
        foreach ($cases as [$tin, $message]) {
            $this->api('POST', $url, $token, ['tin_number' => $tin])
                ->assertStatus(422)
                ->assertJsonPath('errors.tin_number.0', $message);
        }

        // Spaces are fine; it is normalised to XXX-XXX-XXX-XXXXX.
        $this->api('POST', $url, $token, ['tin_number' => '123 456 789 00003'])
            ->assertStatus(422)->assertJsonMissingValidationErrors('tin_number');

        // Editing: the main branch keeps 00000, a side branch may keep its own code.
        $this->api('PATCH', "$url/{$this->mainBranch->uuid}", $token, ['tin_number' => '123-456-789-00001'])
            ->assertStatus(422)
            ->assertJsonPath('errors.tin_number.0', 'The main branch TIN must end in 00000 (head office branch code).');
        $this->api('PATCH', "$url/{$this->otherBranch->uuid}", $token, ['tin_number' => '123-456-789-00002'])
            ->assertJsonMissingValidationErrors('tin_number');

        // Registration (main branch) must end in 00000.
        $this->assertTrue(Validator::make(['t' => '123-456-789-00001'], ['t' => [BranchTin::forMainBranch()]])->fails());
        $this->assertTrue(Validator::make(['t' => '123-456-789-00000'], ['t' => [BranchTin::forMainBranch($this->mainBranch->branch_id)]])->passes());
    }

    public function test_tin_must_not_be_registered_to_another_cafes_branch(): void
    {
        $stranger       = $this->makeUser('Cafe Owner', ['email' => 'other@test.local']);
        $strangerCafe   = Cafe::create(['user_id' => $stranger->user_id, 'cafe_name' => 'Other Cafe']);
        $strangerBranch = $this->makeBranch($strangerCafe, 'Elsewhere');
        $strangerDoc    = BranchDocument::create(['branch_id' => $strangerBranch->branch_id, 'doc_type' => 'BIR', 'file' => 'z.pdf', 'tin_number' => '555-555-555-00000']);
        BranchDocument::create(['branch_id' => $this->mainBranch->branch_id, 'doc_type' => 'BIR', 'file' => 'x.pdf', 'tin_number' => '123-456-789-00000']);

        $taken = 'This TIN is already registered to another cafe branch.';

        // Registration and editing the main branch both reject another cafe's TIN...
        $this->assertSame([$taken], Validator::make(['t' => '555-555-555-00000'], ['t' => [BranchTin::forMainBranch()]])->errors()->get('t'));
        $this->api('PATCH', "/api/owner/branches/{$this->mainBranch->uuid}", $this->tokenFor($this->owner), ['tin_number' => '555-555-555-00000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.tin_number.0', $taken);

        // ...but a branch may keep its own TIN.
        $this->assertTrue(Validator::make(['t' => '123-456-789-00000'], ['t' => [BranchTin::forMainBranch($this->mainBranch->branch_id)]])->passes());

        // Once the other branch's document is archived, the TIN is free again.
        $strangerDoc->delete();
        $this->assertTrue(Validator::make(['t' => '555-555-555-00000'], ['t' => [BranchTin::forMainBranch()]])->passes());

        // The database enforces it too.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        BranchDocument::create(['branch_id' => $strangerBranch->branch_id, 'doc_type' => 'BIR', 'file' => 'w.pdf', 'tin_number' => '123-456-789-00000']);
    }

    public function test_email_and_phone_must_not_be_used_by_another_user_or_a_branch(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = "/api/owner/branches/{$this->mainBranch->uuid}/staff";
        $base  = ['firstname' => 'A', 'lastname' => 'B', 'role' => 'Staff', 'address' => 'Davao City'];

        // An older user row stored the 09… way still counts as the same number.
        $this->owner->update(['phone_number' => '09181234567']);
        $this->mainBranch->update(['cafe_phonenumber' => '+639191234567']);

        $this->api('POST', $url, $token, [...$base, 'email' => 'fresh1@test.local', 'phone_number' => '+63 918 123 4567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone_number.0', 'This phone number is already used by another account.');

        $this->api('POST', $url, $token, [...$base, 'email' => 'fresh2@test.local', 'phone_number' => '09191234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.phone_number.0', 'This phone number is already used by a cafe branch.');

        // Emails: other users and branch emails, ignoring case.
        $this->api('POST', $url, $token, [...$base, 'email' => 'OWNER@test.local', 'phone_number' => '09201234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This email is already used by another account.');

        $this->api('POST', $url, $token, [...$base, 'email' => strtoupper($this->otherBranch->cafe_email), 'phone_number' => '09201234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This email is already used by a cafe branch.');

        // Owner-level create (several branches) has the same rules.
        $this->api('POST', '/api/owner/staff', $token, [...$base, 'email' => $this->mainBranch->cafe_email,
            'phone_number' => '09191234567', 'branch_uuids' => [$this->mainBranch->uuid]])
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'phone_number']);

        // Editing: another person's details are refused, keeping your own is fine.
        $this->cashier->update(['phone_number' => '+639211234567']);
        $edit = "$url/{$this->cashier->uuid}";

        $this->api('PATCH', $edit, $token, ['phone_number' => '09181234567'])
            ->assertStatus(422)->assertJsonValidationErrors('phone_number');
        $this->api('PATCH', $edit, $token, ['email' => 'manager@test.local'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->api('PATCH', $edit, $token, ['phone_number' => '09211234567', 'email' => strtoupper($this->cashier->email)])
            ->assertOk();
    }

    public function test_phone_can_be_changed_but_not_cleared_on_update(): void
    {
        $token = $this->tokenFor($this->owner);
        $url   = "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}";

        foreach ([null, '', '12345'] as $bad) {
            $this->api('PATCH', $url, $token, ['phone_number' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('phone_number');
        }

        $this->api('PATCH', $url, $token, ['phone_number' => '+639181112222'])->assertOk();
        $this->assertSame('+639181112222', $this->cashier->fresh()->phone_number);
    }

    public function test_staff_are_records_only(): void
    {
        $response = $this->api('POST', "/api/manager/branches/{$this->mainBranch->uuid}/staff", $this->tokenFor($this->manager), [
            'firstname' => 'Bea',
            'lastname'  => 'Barista',
            'email'     => 'bea@test.local',
            'role'      => 'Staff',
            'pin'       => '111111', // ignored for staff
            ...$this->contact(),
        ])->assertCreated()
            ->assertJsonPath('staff.role', 'Staff')
            ->assertJsonPath('staff.pin_set', false)
            ->assertJsonPath('staff.can_manage', true);

        Mail::assertNothingOutgoing();
        $staffUuid = $response->json('staff.uuid');

        // Not on the register, and can't be given a PIN.
        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->assertNotContains($staffUuid, collect($this->api('GET', '/api/pos/device/staff', $device)->json('staff'))->pluck('uuid'));
        $this->api('PUT', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$staffUuid}/pin", $this->tokenFor($this->owner), ['pin' => '222222'])
            ->assertStatus(422);

        // Listed and counted with everyone else.
        $this->api('GET', "/api/owner/branches/{$this->mainBranch->uuid}/staff?role=Staff", $this->tokenFor($this->owner))
            ->assertJsonCount(1, 'staff.data');
    }

    public function test_changing_a_cashier_to_staff_removes_their_pin(): void
    {
        $this->api('PATCH', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}", $this->tokenFor($this->owner), ['role' => 'Staff'])
            ->assertOk()->assertJsonPath('staff.role', 'Staff')->assertJsonPath('staff.pin_set', false);
    }

    public function test_owner_adds_manager_without_pin_and_setup_email_is_sent(): void
    {
        $this->api('POST', "/api/owner/branches/{$this->mainBranch->uuid}/staff", $this->tokenFor($this->owner), [
            'firstname' => 'Sofia',
            'lastname'  => 'Miles',
            'email'     => 'sofia@test.local',
            'role'      => 'Manager',
            'pin'       => '135792', // ignored: the manager picks their own
            ...$this->contact(),
        ])->assertCreated()
            ->assertJsonPath('staff.account_status', 'pending_setup')
            ->assertJsonPath('staff.pin_set', false);

        Mail::assertQueued(StaffAccountCreatedMail::class);
    }

    public function test_manager_sets_password_and_own_pin_during_setup(): void
    {
        $uuid = $this->api('POST', "/api/owner/branches/{$this->mainBranch->uuid}/staff", $this->tokenFor($this->owner), [
            'firstname' => 'Sofia',
            'lastname'  => 'Miles',
            'email'     => 'sofia@test.local',
            'role'      => 'Manager',
            ...$this->contact(),
        ])->json('staff.uuid');

        $password = ['password' => 'Secret#123', 'password_confirmation' => 'Secret#123'];

        $this->postJson("/api/auth/setup-password/{$uuid}", $password)
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson("/api/auth/setup-password/{$uuid}", [...$password, 'pin' => '135792', 'pin_confirmation' => '753192'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->postJson("/api/auth/setup-password/{$uuid}", [...$password, 'pin' => '13579', 'pin_confirmation' => '13579'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');

        $this->postJson("/api/auth/setup-password/{$uuid}", [...$password, 'pin' => '135792', 'pin_confirmation' => '135792'])
            ->assertOk()->assertJsonPath('success', true);

        $manager = User::where('uuid', $uuid)->first();
        $this->assertSame('active', $manager->status);
        $this->assertTrue(Hash::check('135792', $manager->pin_hash));
        $this->assertFalse($manager->mustChangePin());
    }

    public function test_promoted_cashier_replaces_shared_pin_during_setup(): void
    {
        $this->api('PATCH', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}", $this->tokenFor($this->owner), [
            'role'  => 'Manager',
            'email' => 'promo@test.local',
        ])->assertOk();

        $this->postJson("/api/auth/setup-password/{$this->cashier->uuid}", [
            'password' => 'Secret#123', 'password_confirmation' => 'Secret#123',
            'pin'      => '864203',       'pin_confirmation'      => '864203',
        ])->assertOk();

        $cashier = $this->cashier->fresh();
        $this->assertTrue(Hash::check('864203', $cashier->pin_hash));
        $this->assertFalse($cashier->mustChangePin());
    }

    public function test_cashier_pin_set_by_owner_or_manager_is_not_temporary(): void
    {
        $this->api('PUT', "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}/pin", $this->tokenFor($this->manager), ['pin' => '222222'])
            ->assertOk();

        $this->assertFalse($this->cashier->fresh()->mustChangePin());
    }

    public function test_manager_can_add_cashier_but_not_manager(): void
    {
        $token = $this->tokenFor($this->manager);
        $url   = "/api/manager/branches/{$this->mainBranch->uuid}/staff";

        $this->api('POST', $url, $token, ['firstname' => 'New', 'lastname' => 'Cashier', 'email' => 'new.cashier@test.local', 'role' => 'Cashier', 'pin' => '111111', ...$this->contact()])
            ->assertCreated();

        $this->api('POST', $url, $token, ['firstname' => 'New', 'lastname' => 'Boss', 'role' => 'Manager', 'email' => 'boss@test.local', 'pin' => '222222', ...$this->contact()])
            ->assertForbidden();
    }

    public function test_manager_adding_and_editing_employees_is_logged_for_the_owner(): void
    {
        $token = $this->tokenFor($this->manager);
        $url   = "/api/manager/branches/{$this->mainBranch->uuid}/staff";

        $uuid = $this->api('POST', $url, $token, [
            'firstname' => 'Lia', 'lastname' => 'Santos', 'email' => 'lia@test.local', 'role' => 'Cashier', 'pin' => '111111', ...$this->contact(),
        ])->assertCreated()->json('staff.uuid');

        $this->api('PATCH', "$url/$uuid", $token, ['employment_status' => 'suspended', ...$this->contact()])->assertOk();
        $this->api('PATCH', "$url/$uuid", $token, ['firstname' => 'Lia'])->assertOk(); // no change: not logged

        $week = [['day_of_week' => 1, 'is_day_off' => false, 'start_time' => '08:00', 'end_time' => '17:00']];
        $this->api('PUT', "$url/$uuid/schedule", $token, ['schedule' => $week])->assertOk();
        $this->api('PUT', "$url/$uuid/schedule", $token, ['schedule' => $week])->assertOk(); // same schedule: not logged

        $this->api('PUT', "$url/$uuid/pin", $token, ['pin' => '222222'])->assertOk();

        $logs = ActivityLog::where('category', ActivityLog::CATEGORY_EMPLOYEES)->orderBy('activity_log_id')->get();
        $this->assertSame([
            ActivityLog::EMPLOYEE_CREATED, ActivityLog::EMPLOYEE_UPDATED, ActivityLog::EMPLOYEE_SCHEDULE_UPDATED, ActivityLog::EMPLOYEE_PIN_RESET,
        ], $logs->pluck('action')->all());
        $this->assertSame('Added Lia Santos (Cashier)', $logs[0]->description);
        // contact() gives a new phone number but the same address, so only the phone is listed.
        $this->assertSame('Edited Lia Santos (Cashier): phone number, status active to suspended', $logs[1]->description);
        $this->assertSame(['Monday' => '08:00-17:00'], $logs[2]->meta['after']);
        $this->assertStringNotContainsString('222222', json_encode($logs[3]->toArray()));
        $this->assertTrue($logs->every(fn ($l) => $l->user_id === $this->manager->user_id && $l->meta['employee']['uuid'] === $uuid));

        $this->api('GET', '/api/owner/activity-logs?category=employees&search=Lia', $this->tokenFor($this->owner))
            ->assertOk()
            ->assertJsonPath('counts.employees', 4)
            ->assertJsonPath('logs.0.action', ActivityLog::EMPLOYEE_PIN_RESET)
            ->assertJsonPath('logs.0.actor.role', 'Manager');
    }

    // ── Managers vs managers ─────────────────────────────────────────────

    public function test_manager_sees_other_managers_read_only(): void
    {
        $peer  = $this->makeStaff('Manager', $this->mainBranch, ['email' => 'peer@test.local']);
        $token = $this->tokenFor($this->manager);
        $base  = "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$peer->uuid}";

        $this->api('GET', $base, $token)->assertOk()->assertJsonPath('staff.can_manage', false);
        $this->api('PATCH', $base, $token, ['firstname' => 'Changed'])->assertForbidden();
        $this->api('POST', "$base/terminate", $token)->assertForbidden();
        $this->api('PUT', "$base/pin", $token, ['pin' => '000000'])->assertForbidden();
        $this->api('PUT', "$base/schedule", $token, ['schedule' => [['day_of_week' => 1, 'is_day_off' => true]]])->assertForbidden();
    }

    public function test_only_owner_can_change_a_role(): void
    {
        $url = "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}";

        $this->api('PATCH', $url, $this->tokenFor($this->manager), ['role' => 'Manager', 'email' => 'promo@test.local'])
            ->assertForbidden();

        $this->api('PATCH', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}", $this->tokenFor($this->owner), [
            'role'  => 'Manager',
            'email' => 'promo@test.local',
        ])->assertOk()
            ->assertJsonPath('staff.role', 'Manager')
            ->assertJsonPath('staff.account_status', 'pending_setup')
            // Their cashier PIN was known to others, so it becomes temporary.
            ->assertJsonPath('staff.pin_must_change', true);

        Mail::assertQueued(StaffAccountCreatedMail::class);
    }

    // ── Temporary manager PIN ────────────────────────────────────────────

    public function test_manager_must_replace_temporary_pin_on_register_before_unlocking(): void
    {
        // Owner resets the manager's PIN → temporary.
        $this->api('PUT', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->manager->uuid}/pin", $this->tokenFor($this->owner), ['pin' => '444404'])
            ->assertOk();
        $this->assertTrue($this->manager->fresh()->mustChangePin());

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $base   = "/api/pos/device/staff/{$this->manager->uuid}";

        // Correct temporary PIN does not unlock.
        $this->api('POST', "$base/unlock", $device, ['pin' => '444404'])
            ->assertStatus(409)->assertJsonPath('must_change_pin', true);
        $this->api('GET', '/api/pos/device', $device)->assertJsonPath('device.active_staff', null);

        // Wrong current PIN, and reusing the temporary PIN, are rejected.
        $this->api('POST', "$base/change-pin", $device, ['current_pin' => '000000', 'new_pin' => '864203', 'new_pin_confirmation' => '864203'])
            ->assertStatus(422);
        $this->api('POST', "$base/change-pin", $device, ['current_pin' => '444404', 'new_pin' => '444404', 'new_pin_confirmation' => '444404'])
            ->assertStatus(422);

        // Replacing it unlocks the register and clears the flag.
        $this->api('POST', "$base/change-pin", $device, ['current_pin' => '444404', 'new_pin' => '864203', 'new_pin_confirmation' => '864203'])
            ->assertOk()->assertJsonPath('staff.uuid', $this->manager->uuid);

        $this->assertFalse($this->manager->fresh()->mustChangePin());
        $this->api('POST', "$base/unlock", $device, ['pin' => '864203'])->assertOk();
    }

    public function test_manager_can_replace_temporary_pin_from_dashboard(): void
    {
        app(StaffPinService::class)->setPin($this->manager, '444404', temporary: true);

        $token = $this->tokenFor($this->manager);

        $this->api('PUT', '/api/manager/pin', $token, ['current_password' => 'wrong', 'pin' => '864203'])->assertStatus(422);
        $this->api('PUT', '/api/manager/pin', $token, ['current_password' => 'secret', 'pin' => '864203'])->assertOk();

        $this->assertFalse($this->manager->fresh()->mustChangePin());
    }

    // ── Terminate ────────────────────────────────────────────────────────

    public function test_manager_can_edit_but_not_terminate_a_cashier(): void
    {
        $url   = "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}";
        $token = $this->tokenFor($this->manager);

        $this->api('GET', $url, $token)->assertOk()->assertJsonPath('staff.can_manage', true);
        $this->api('PATCH', $url, $token, ['firstname' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $this->cashier->fresh()->firstname);

        $this->api('POST', "$url/terminate", $token)
            ->assertForbidden()
            ->assertJsonPath('message', 'Only the owner can terminate an employee.');
        $this->assertSame('active', CafeStaff::where('user_id', $this->cashier->user_id)->value('employment_status'));
    }

    public function test_owner_terminates_cashier_which_revokes_access_and_ends_pos_session(): void
    {
        $device = $this->registerDevice($this->manager, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();

        $this->api('POST', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}/terminate", $this->tokenFor($this->owner))
            ->assertOk();

        $assignment = CafeStaff::where('user_id', $this->cashier->user_id)->first();
        $this->assertSame('terminated', $assignment->employment_status);
        $this->assertNotNull($assignment->terminated_at);
        $this->assertNull(PosDevice::first()->active_staff_id);

        // Gone from the lock screen, and can't unlock any more.
        $names = collect($this->api('GET', '/api/pos/device/staff', $device)->json('staff'))->pluck('uuid');
        $this->assertNotContains($this->cashier->uuid, $names);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertNotFound();
    }

    public function test_terminated_manager_loses_dashboard_access(): void
    {
        $token = $this->tokenFor($this->manager);

        $this->api('POST', "/api/owner/branches/{$this->mainBranch->uuid}/staff/{$this->manager->uuid}/terminate", $this->tokenFor($this->owner))
            ->assertOk();

        $this->api('GET', '/api/manager/branches', $token)->assertUnauthorized();
    }

    // ── Schedule ─────────────────────────────────────────────────────────

    public function test_schedule_validation_and_opening_hour_warnings(): void
    {
        $url   = "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}/schedule";
        $token = $this->tokenFor($this->manager);

        $this->api('PUT', $url, $token, ['schedule' => [
            ['day_of_week' => 1, 'is_day_off' => false, 'start_time' => '17:00', 'end_time' => '09:00'],
        ]])->assertStatus(422)->assertJsonValidationErrors('schedule.0.end_time');

        // Cafe::created seeds weekends as closed and weekdays 09:00-17:00.
        $response = $this->api('PUT', $url, $token, ['schedule' => [
            ['day_of_week' => 0, 'is_day_off' => false, 'start_time' => '10:00', 'end_time' => '14:00'],
            ['day_of_week' => 1, 'is_day_off' => false, 'start_time' => '09:00', 'end_time' => '17:00'],
            ['day_of_week' => 2, 'is_day_off' => false, 'start_time' => '08:00', 'end_time' => '12:00'],
            ['day_of_week' => 6, 'is_day_off' => true],
        ]])->assertOk();

        $response->assertJsonCount(4, 'staff.schedule')
            ->assertJsonPath('staff.schedule.1.start_time', '09:00')
            ->assertJsonCount(2, 'warnings'); // Sunday closed + Tuesday starts early
    }

    public function test_schedule_warnings_understand_24_hour_and_after_midnight_opening(): void
    {
        $cafeId = $this->mainBranch->cafe_id;
        \App\Models\CafeOpeningHour::where('cafe_id', $cafeId)->where('day_of_week', 'Monday')
            ->update(['is_closed' => false, 'is_24_hours' => true, 'open_time' => null, 'close_time' => null]);
        \App\Models\CafeOpeningHour::where('cafe_id', $cafeId)->where('day_of_week', 'Thursday')
            ->update(['open_time' => '18:00', 'close_time' => '02:00']); // closes Friday 2 AM
        \App\Models\CafeOpeningHour::where('cafe_id', $cafeId)->where('day_of_week', 'Friday')
            ->update(['open_time' => '09:00', 'close_time' => '17:00']);

        $url = "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}/schedule";

        $warnings = $this->api('PUT', $url, $this->tokenFor($this->manager), ['schedule' => [
            ['day_of_week' => 1, 'is_day_off' => false, 'start_time' => '03:00', 'end_time' => '23:00'], // 24h: fine
            ['day_of_week' => 4, 'is_day_off' => false, 'start_time' => '20:00', 'end_time' => '23:59'], // Thu evening: fine
            ['day_of_week' => 5, 'is_day_off' => false, 'start_time' => '00:30', 'end_time' => '01:30'], // Thu's late hours: fine
            ['day_of_week' => 3, 'is_day_off' => false, 'start_time' => '00:30', 'end_time' => '01:30'], // Wed: Tuesday doesn't run late
        ]])->assertOk()->json('warnings');

        $this->assertSame(['Wednesday: shift 00:30-01:30 is outside opening hours (09:00-17:00).'], $warnings);
    }

    // ── POS register ─────────────────────────────────────────────────────

    public function test_manager_registers_device_only_for_their_branch(): void
    {
        $token = $this->tokenFor($this->manager);

        $this->api('GET', '/api/pos/setup/branches', $token)->assertOk()->assertJsonCount(1, 'branches');

        $this->api('POST', '/api/pos/setup', $token, ['branch_uuid' => $this->otherBranch->uuid, 'name' => 'Counter'])
            ->assertForbidden();

        $this->api('POST', '/api/pos/setup', $token, ['branch_uuid' => $this->mainBranch->uuid, 'name' => 'Counter'])
            ->assertCreated()
            ->assertJsonStructure(['device_token', 'device' => ['uuid', 'branch_uuid']]);

        // The setup login is dropped after registering.
        $this->api('GET', '/api/manager/branches', $token)->assertUnauthorized();
    }

    public function test_cashier_unlocks_with_pin_without_manager_approval(): void
    {
        $device = $this->registerDevice($this->owner, $this->mainBranch);

        $this->api('GET', '/api/pos/device/staff', $device)->assertOk()->assertJsonCount(2, 'staff'); // manager + cashier

        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])
            ->assertOk()
            ->assertJsonPath('staff.uuid', $this->cashier->uuid);

        $this->api('GET', '/api/pos/device', $device)->assertJsonPath('device.active_staff.uuid', $this->cashier->uuid);

        $this->api('POST', '/api/pos/device/lock', $device)->assertOk();
        $this->api('GET', '/api/pos/device', $device)->assertJsonPath('device.active_staff', null);
    }

    // ── Opening hours ────────────────────────────────────────────────────

    public function test_register_only_works_during_opening_hours(): void
    {
        config(['pos.enforce_opening_hours' => true]);
        $monday = Carbon::now()->next('Monday'); // default hours: Mon-Fri 09:00-17:00
        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $unlock = "/api/pos/device/staff/{$this->cashier->uuid}/unlock";

        // Before opening: no unlocking, and the register says when it opens.
        Carbon::setTestNow($monday->copy()->setTime(8, 30));
        $this->api('POST', $unlock, $device, ['pin' => '123456'])
            ->assertStatus(423)
            ->assertJsonPath('closed', true)
            ->assertJsonPath('opens_at', $monday->copy()->setTime(9, 0)->toIso8601String());
        $this->api('GET', '/api/pos/device', $device)->assertOk()->assertJsonPath('hours.is_open', false);

        // Open: works as usual.
        Carbon::setTestNow($monday->copy()->setTime(10, 0));
        $this->api('POST', $unlock, $device, ['pin' => '123456'])->assertOk();
        $this->api('GET', '/api/pos/device', $device)
            ->assertJsonPath('hours.is_open', true)
            ->assertJsonPath('hours.closes_at', $monday->copy()->setTime(17, 0)->toIso8601String());

        // After closing: actions are refused and the cashier is signed out.
        Carbon::setTestNow($monday->copy()->setTime(17, 0));
        $this->api('GET', '/api/pos/device/menu', $device)->assertStatus(423);
        $this->api('GET', '/api/pos/device', $device)
            ->assertJsonPath('device.active_staff', null)
            ->assertJsonPath('hours.opens_at', $monday->copy()->addDay()->setTime(9, 0)->toIso8601String());
        $this->api('POST', '/api/pos/device/lock', $device)->assertOk(); // still allowed

        // Weekend: closed until Monday.
        Carbon::setTestNow($monday->copy()->addDays(5)->setTime(12, 0));
        $this->api('GET', '/api/pos/device/staff', $device)
            ->assertStatus(423)
            ->assertJsonPath('opens_at', $monday->copy()->addWeek()->setTime(9, 0)->toIso8601String());

        Carbon::setTestNow();
    }

    public function test_register_stays_open_past_midnight_and_on_24_hour_days(): void
    {
        config(['pos.enforce_opening_hours' => true]);
        $monday = Carbon::now()->next('Monday');
        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $cafe   = $this->mainBranch->cafe;

        $cafe->openingHours()->where('day_of_week', 'Monday')->update(['open_time' => '18:00', 'close_time' => '02:00']);
        $cafe->openingHours()->whereIn('day_of_week', ['Wednesday', 'Thursday'])
            ->update(['is_24_hours' => true, 'open_time' => null, 'close_time' => null]);

        Carbon::setTestNow($monday->copy()->addDay()->setTime(1, 30)); // Tuesday 01:30, Monday's late shift
        $this->api('GET', '/api/pos/device/staff', $device)->assertOk();

        Carbon::setTestNow($monday->copy()->addDay()->setTime(2, 0));
        $this->api('GET', '/api/pos/device/staff', $device)->assertStatus(423);

        Carbon::setTestNow($monday->copy()->addDays(2)->setTime(3, 0)); // Wednesday, 24 hours
        $this->api('GET', '/api/pos/device', $device)
            ->assertJsonPath('hours.is_open', true)
            ->assertJsonPath('hours.closes_at', $monday->copy()->addDays(4)->startOfDay()->toIso8601String()); // Wed + Thu 24h merge: closes Friday 00:00

        Carbon::setTestNow();
    }

    // ── Activity log ─────────────────────────────────────────────────────

    public function test_register_unlock_lock_and_switch_are_logged_for_the_owner(): void
    {
        $device = $this->registerDevice($this->owner, $this->mainBranch);

        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->api('POST', "/api/pos/device/staff/{$this->manager->uuid}/unlock", $device, ['pin' => '9999'])->assertOk(); // switches
        $this->api('POST', '/api/pos/device/lock', $device)->assertOk();
        $this->api('POST', '/api/pos/device/lock', $device)->assertOk(); // already locked: nothing logged

        // Setting up the register is logged first, by the owner who did it
        $setup = ActivityLog::orderBy('activity_log_id')->first();
        $this->assertSame(ActivityLog::POS_DEVICE_REGISTERED, $setup->action);
        $this->assertSame($this->owner->user_id, $setup->user_id);

        $logs = ActivityLog::where('action', '!=', ActivityLog::POS_DEVICE_REGISTERED)->orderBy('activity_log_id')->get();
        $this->assertSame(
            [ActivityLog::POS_UNLOCK, ActivityLog::POS_LOCK, ActivityLog::POS_UNLOCK, ActivityLog::POS_LOCK],
            $logs->pluck('action')->all()
        );
        $this->assertSame(
            [$this->cashier->user_id, $this->cashier->user_id, $this->manager->user_id, $this->manager->user_id],
            $logs->pluck('user_id')->all()
        );
        $this->assertSame('switched', $logs[1]->meta['reason']);
        $this->assertSame('Cashier', $logs[0]->actor_role);
        $this->assertSame($this->mainBranch->branch_id, $logs[0]->branch_id);

        $owner = $this->tokenFor($this->owner);
        $this->api('GET', '/api/owner/activity-logs', $owner)
            ->assertOk()
            ->assertJsonPath('counts.all', 5)
            ->assertJsonPath('counts.pos', 5)
            ->assertJsonPath('logs.0.action', ActivityLog::POS_LOCK) // newest first
            ->assertJsonPath('logs.0.device', 'Front Counter')
            ->assertJsonPath('logs.0.branch', 'Main Branch');

        $this->api('GET', '/api/owner/activity-logs?role=cashier', $owner)->assertJsonCount(2, 'logs');
        $this->api('GET', "/api/owner/activity-logs?branch={$this->otherBranch->uuid}", $owner)->assertJsonCount(0, 'logs');
        $this->api('GET', '/api/owner/activity-logs?category=nope', $owner)->assertStatus(422);
    }

    public function test_dashboard_sign_in_and_out_are_logged_and_only_the_owner_sees_their_cafe(): void
    {
        app(\App\Repository\VerificationCodeRepository::class)->createLoginCode($this->manager->user_id, '123123');

        $token = $this->postJson('/api/auth/verify-login-code', ['email' => 'manager@test.local', 'code' => '123123'])
            ->assertOk()->json('token');
        $this->api('POST', '/api/auth/logout', $token)->assertOk();

        $this->assertSame(
            [ActivityLog::AUTH_LOGIN, ActivityLog::AUTH_LOGOUT],
            ActivityLog::orderBy('activity_log_id')->pluck('action')->all()
        );

        $this->api('GET', '/api/owner/activity-logs?category=auth', $this->tokenFor($this->owner))
            ->assertOk()->assertJsonCount(2, 'logs')->assertJsonPath('logs.0.actor.role', 'Manager');

        $stranger = $this->makeUser('Cafe Owner', ['email' => 'other@test.local']);
        Cafe::create(['user_id' => $stranger->user_id, 'cafe_name' => 'Other Cafe']);
        $this->api('GET', '/api/owner/activity-logs', $this->tokenFor($stranger))->assertOk()->assertJsonCount(0, 'logs');

        $this->api('GET', '/api/owner/activity-logs', $this->tokenFor($this->manager))->assertForbidden();
    }

    public function test_cashier_from_another_branch_cannot_unlock(): void
    {
        $device = $this->registerDevice($this->owner, $this->mainBranch);

        $this->api('POST', "/api/pos/device/staff/{$this->otherCashier->uuid}/unlock", $device, ['pin' => '432101'])
            ->assertNotFound();
    }

    public function test_pin_locks_after_five_failures_and_reset_unlocks_it(): void
    {
        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $url    = "/api/pos/device/staff/{$this->cashier->uuid}/unlock";

        for ($i = 1; $i < StaffPinService::MAX_ATTEMPTS; $i++) {
            $this->api('POST', $url, $device, ['pin' => '000000'])->assertStatus(422);
        }
        $this->api('POST', $url, $device, ['pin' => '000000'])->assertStatus(423);

        // Correct PIN no longer works while locked.
        $this->api('POST', $url, $device, ['pin' => '123456'])->assertStatus(423);

        $this->api('PUT', "/api/manager/branches/{$this->mainBranch->uuid}/staff/{$this->cashier->uuid}/pin", $this->tokenFor($this->manager), ['pin' => '567890'])
            ->assertOk();

        $this->api('POST', $url, $device, ['pin' => '567890'])->assertOk();
    }

    public function test_device_and_user_tokens_cannot_cross_over(): void
    {
        $device = $this->registerDevice($this->owner, $this->mainBranch);

        // Device token can't reach dashboards or setup.
        $this->api('GET', "/api/owner/branches/{$this->mainBranch->uuid}/staff", $device)->assertForbidden();
        $this->api('GET', '/api/manager/branches', $device)->assertForbidden();
        $this->api('POST', '/api/pos/setup', $device, ['branch_uuid' => $this->mainBranch->uuid, 'name' => 'X'])->assertForbidden();

        // User token can't act as a register.
        $this->api('GET', '/api/pos/device/staff', $this->tokenFor($this->manager))->assertUnauthorized();
    }

    public function test_removed_device_must_be_set_up_again(): void
    {
        $device     = $this->registerDevice($this->owner, $this->mainBranch);
        $deviceUuid = PosDevice::first()->uuid;

        $this->api('GET', "/api/manager/branches/{$this->mainBranch->uuid}/pos-devices", $this->tokenFor($this->manager))
            ->assertOk()->assertJsonCount(1, 'devices');

        $this->api('DELETE', "/api/manager/branches/{$this->mainBranch->uuid}/pos-devices/{$deviceUuid}", $this->tokenFor($this->manager))
            ->assertOk();

        $this->api('GET', '/api/pos/device', $device)->assertUnauthorized();
    }

    public function test_activity_log_records_who_set_up_and_removed_a_register(): void
    {
        $this->registerDevice($this->manager, $this->mainBranch);
        $device = \App\Models\PosDevice::where('branch_id', $this->mainBranch->branch_id)->latest('device_id')->firstOrFail();

        $setup = \App\Models\ActivityLog::where('action', \App\Models\ActivityLog::POS_DEVICE_REGISTERED)->firstOrFail();
        $this->assertSame($this->manager->user_id, $setup->user_id);
        $this->assertSame('Manager', $setup->actor_role);
        $this->assertSame($this->mainBranch->branch_id, $setup->branch_id);
        $this->assertSame($device->device_id, $setup->device_id);
        $this->assertSame(\App\Models\ActivityLog::CATEGORY_POS, $setup->category);
        $this->assertSame('Set up register "Front Counter" on a device', $setup->description);

        $this->api('DELETE', "/api/owner/branches/{$this->mainBranch->uuid}/pos-devices/{$device->uuid}", $this->tokenFor($this->owner))
            ->assertOk();

        $removed = \App\Models\ActivityLog::where('action', \App\Models\ActivityLog::POS_DEVICE_REMOVED)->firstOrFail();
        $this->assertSame($this->owner->user_id, $removed->user_id);
        $this->assertSame('Removed register "Front Counter"', $removed->description);

        // Both show in the owner's activity log under the register category
        $this->api('GET', '/api/owner/activity-logs?category=pos', $this->tokenFor($this->owner))
            ->assertOk()
            ->assertSee('Set up register')
            ->assertSee('Removed register');
    }

    public function test_voiding_a_sale_puts_its_servings_back_on_sale(): void
    {
        // 20 planned, 1 sold = 19 left; after the void it is back to 20.
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 20]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $sale = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_tendered' => 200,
        ])->assertOk()->json('transaction_uuid');

        $serving = \App\Models\InventoryServing::sole();
        $this->assertSame(19, $serving->remaining());

        $this->api('POST', "/api/pos/device/transactions/{$sale}/void", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong item',
        ])->assertOk();

        $serving->refresh();
        $this->assertSame(20, $serving->remaining(), 'voiding puts the serving back on sale');
        $this->assertSame(0, $serving->servings_sold, 'a voided sale is not a sale');
        $this->assertSame(0, $serving->servings_voided, 'nothing stays used up');
        $this->assertSame('voided', \App\Models\Transaction::where('uuid', $sale)->value('status'));
        $this->assertTrue((bool) \App\Models\TransactionEvent::where('event', \App\Models\TransactionEvent::VOIDED)->value('restocked'));
    }

    public function test_a_void_needs_a_reason(): void
    {
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 5]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $sale = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_tendered' => 200,
        ])->assertOk()->json('transaction_uuid');

        foreach ([[], ['reason' => ''], ['reason' => '   ']] as $extra) {
            $this->api('POST', "/api/pos/device/transactions/{$sale}/void", $device, [
                'manager_uuid' => $this->manager->uuid, 'pin' => '9999', ...$extra,
            ])->assertStatus(422);
        }

        $this->assertSame('completed', \App\Models\Transaction::where('uuid', $sale)->value('status'));
    }

    public function test_checkout_works_out_the_discount_itself(): void
    {
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 10]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        // PWD with a made-up amount: the server charges 20% of 240, not 200.
        $pwd = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 2]], 'payment_method' => 'cash', 'amount_tendered' => 500,
            'discount_type' => 'PWD', 'discount_amount' => 200, 'discount_id_number' => 'PWD-123',
        ])->assertOk()->json('transaction_uuid');

        $tx = \App\Models\Transaction::where('uuid', $pwd)->sole();
        $this->assertEquals(48, (float) $tx->discount_amount);
        $this->assertEquals(192, (float) $tx->total_amount);

        // No discount type: any amount sent is ignored.
        $plain = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_tendered' => 500,
            'discount_type' => 'none', 'discount_amount' => 50,
        ])->assertOk()->json('transaction_uuid');

        $tx = \App\Models\Transaction::where('uuid', $plain)->sole();
        $this->assertEquals(0, (float) $tx->discount_amount);
        $this->assertEquals(120, (float) $tx->total_amount);
        $this->assertNull($tx->discount_type);
    }

    public function test_a_refund_needs_a_reason(): void
    {
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 5]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $sale = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_tendered' => 200,
        ])->assertOk()->json('transaction_uuid');

        foreach ([[], ['reason' => ''], ['reason' => '   ']] as $extra) {
            $this->api('POST', "/api/pos/device/transactions/{$sale}/refund", $device, [
                'manager_uuid' => $this->manager->uuid, 'pin' => '9999', ...$extra,
            ])->assertStatus(422);
        }
        $this->assertSame('completed', \App\Models\Transaction::where('uuid', $sale)->value('status'));

        $this->api('POST', "/api/pos/device/transactions/{$sale}/refund", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong order',
        ])->assertOk();
        $this->assertNotSame('completed', \App\Models\Transaction::where('uuid', $sale)->value('status'));
    }

    /** Two items with servings planned today, an unlocked register, and one sale of both. */
    private function saleOfTwoItems(array $checkout = []): array
    {
        $latte = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        $bagel = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Bagel', 'base_price' => 60, 'is_available' => true]);
        foreach ([$latte, $bagel] as $item) {
            \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 10]);
        }

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $sale = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $latte->uuid, 'quantity' => 2], ['uuid' => $bagel->uuid, 'quantity' => 1]],
            'payment_method' => 'cash', 'amount_tendered' => 500, ...$checkout,
        ])->assertOk()->json('transaction_uuid');

        $tx = \App\Models\Transaction::where('uuid', $sale)->with('items')->sole();

        return [
            $device, $tx,
            $tx->items->firstWhere('men_item_id', $latte->men_item_id),
            $tx->items->firstWhere('men_item_id', $bagel->men_item_id),
        ];
    }

    private function refundItems(string $device, string $sale, array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', "/api/pos/device/transactions/{$sale}/refund", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Customer changed mind', ...$extra,
        ]);
    }

    public function test_refunding_one_item_keeps_the_rest_of_the_sale(): void
    {
        [$device, $tx, $latteLine, $bagelLine] = $this->saleOfTwoItems();
        $this->assertSame(300.0, (float) $tx->total_amount); // 2 x 120 + 60

        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $latteLine->uuid, 'quantity' => 1]]])
            ->assertOk()
            ->assertJsonPath('refunded_amount', 120)
            ->assertJsonPath('transaction.status', 'partially_refunded')
            ->assertJsonPath('transaction.refunded_amount', 120);

        $tx->refresh();
        $this->assertSame('partially_refunded', $tx->status);
        $this->assertSame(1, $latteLine->fresh()->refunded_quantity);
        $this->assertSame(0, $bagelLine->fresh()->refunded_quantity);
        $this->assertNotSame('refunded', $tx->payments()->value('status'), 'payment stays until the whole sale is refunded');

        $event = \App\Models\TransactionEvent::where('transaction_id', $tx->transaction_id)->sole();
        $this->assertSame([[$latteLine->transaction_item_id, 1, 120.0]], $event->items->map(fn ($i) => [$i->transaction_item_id, $i->quantity, (float) $i->amount])->all());

        // Made and served: the refunded latte stays used up.
        $latteServing = \App\Models\InventoryServing::where('men_item_id', $latteLine->men_item_id)->sole();
        $this->assertSame(1, $latteServing->servings_sold);
        $this->assertSame(1, $latteServing->servings_refunded);

        // The register's day: 180 kept, 120 given back.
        $this->api('GET', '/api/pos/device/transactions', $device)
            ->assertOk()
            ->assertJsonPath('today_total', 180)
            ->assertJsonPath('today_count', 1)
            ->assertJsonPath('void_total', 120);

        // Refund the rest (no items: everything left) and the sale is refunded in full.
        $this->refundItems($device, $tx->uuid, ['restock' => true])
            ->assertOk()
            ->assertJsonPath('refunded_amount', 180)
            ->assertJsonPath('transaction.status', 'refunded');

        $tx->refresh();
        $this->assertSame(300.0, (float) $tx->refunded_amount);
        $this->assertSame('refunded', $tx->payments()->value('status'));
        $this->assertSame(2, $latteLine->fresh()->refunded_quantity);

        // Never made: the second refund put its servings back on sale.
        $this->assertSame(0, \App\Models\InventoryServing::where('men_item_id', $bagelLine->men_item_id)->value('servings_sold'));
    }

    public function test_item_refunds_take_their_share_of_the_discount_and_add_up_to_what_was_paid(): void
    {
        [$device, $tx, $latteLine, $bagelLine] = $this->saleOfTwoItems(['discount_type' => 'PWD', 'discount_id_number' => 'PWD-1']);
        $this->assertSame(240.0, (float) $tx->total_amount); // 300 less 20%

        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $latteLine->uuid, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('refunded_amount', 96); // 120 less 20%

        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $bagelLine->uuid, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('refunded_amount', 48);

        // The last one returns exactly what is left.
        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $latteLine->uuid, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('refunded_amount', 96)->assertJsonPath('transaction.status', 'refunded');

        $this->assertSame(240.0, (float) $tx->fresh()->refunded_amount);
    }

    public function test_cannot_refund_more_than_was_sold_or_void_a_partly_refunded_sale(): void
    {
        [$device, $tx, $latteLine, $bagelLine] = $this->saleOfTwoItems();

        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $latteLine->uuid, 'quantity' => 3]]])->assertStatus(422);
        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => 'not-on-this-sale', 'quantity' => 1]]])->assertStatus(422);
        $this->refundItems($device, $tx->uuid, ['items' => []])->assertStatus(422);

        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $bagelLine->uuid, 'quantity' => 1]]])->assertOk();
        $this->refundItems($device, $tx->uuid, ['items' => [['uuid' => $bagelLine->uuid, 'quantity' => 1]]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Bagel has already been refunded.');

        $this->api('POST', "/api/pos/device/transactions/{$tx->uuid}/void", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong order',
        ])->assertStatus(422);

        $this->assertSame('partially_refunded', $tx->fresh()->status);
        $this->assertSame(60.0, (float) $tx->fresh()->refunded_amount);
    }

    public function test_voiding_the_last_sale_of_a_sold_out_item_puts_it_back_on_sale(): void
    {
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Mocha', 'base_price' => 120, 'is_available' => true]);
        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today(), 'expected_servings' => 1]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $sale = $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_tendered' => 200,
        ])->assertOk()->json('transaction_uuid');

        $serving = \App\Models\InventoryServing::sole();
        $serving->forceFill(['is_sold_out' => true])->save(); // as when it ran out
        $this->assertSame(0, $serving->remaining());

        $this->api('POST', "/api/pos/device/transactions/{$sale}/void", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong item',
        ])->assertOk();

        $serving->refresh();
        $this->assertSame(1, $serving->remaining());
        $this->assertFalse((bool) $serving->is_sold_out);
    }

    public function test_checkout_finds_todays_serving_row_instead_of_duplicating_it(): void
    {
        // Rows can be created with a Carbon date (as the servings screen does) or a string.
        // Both must be stored as plain Y-m-d so checkout's exact-date lock finds them.
        $item = \App\Models\MenuItem::create(['cafe_id' => $this->mainBranch->cafe_id, 'menu_name' => 'Mocha', 'base_price' => 130, 'is_available' => true]);
        $serving = \App\Models\InventoryServing::create([
            'men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id,
            'date' => today(), 'expected_servings' => 5,
        ]);

        $this->assertSame(today()->toDateString(), \Illuminate\Support\Facades\DB::table('inventory_servings')
            ->where('servings_id', $serving->servings_id)->value('date'));

        $locked = \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Repository\PosSaleRepository::class)
            ->lockOrCreateServing($item->men_item_id, $this->mainBranch->branch_id, today()));

        $this->assertSame($serving->servings_id, $locked->servings_id);
        $this->assertSame(1, \App\Models\InventoryServing::where('men_item_id', $item->men_item_id)->count());
        $this->assertTrue($locked->date->isToday(), 'the date cast still returns a Carbon');
    }

    public function test_checkout_logs_ingredient_consumption_per_sold_line(): void
    {
        $cafeId = $this->mainBranch->cafe_id;
        $item   = \App\Models\MenuItem::create(['cafe_id' => $cafeId, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        $milk   = \App\Models\Ingredient::create(['cafe_id' => $cafeId, 'name' => 'Milk', 'normalized_name' => 'milk', 'unit' => 'ml', 'is_active' => true]);
        \App\Models\MenuRecipe::create(['men_item_id' => $item->men_item_id, 'ingredient_id' => $milk->ingredient_id, 'ingredient_name' => 'Milk', 'quantity' => 150, 'unit' => 'ml']);

        \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today()->toDateString(), 'expected_servings' => 10]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $this->api('POST', '/api/pos/device/checkout', $device, [
            'items'           => [['uuid' => $item->uuid, 'quantity' => 2]],
            'payment_method'  => 'cash',
            'amount_tendered' => 500,
        ])->assertOk()->assertJsonPath('success', true);

        $log = \App\Models\IngredientConsumptionLog::sole();
        $this->assertSame($milk->ingredient_id, $log->ingredient_id);
        $this->assertSame('Milk', $log->ingredient_name);
        $this->assertSame('ml', $log->unit);
        $this->assertEquals(300, $log->quantity_consumed); // 150 ml x 2 cups
    }

    public function test_pos_menu_and_checkout_respect_todays_servings(): void
    {
        $cafeId = $this->mainBranch->cafe_id;
        $mk = fn (string $n) => \App\Models\MenuItem::create(['cafe_id' => $cafeId, 'menu_name' => $n, 'base_price' => 100, 'is_available' => true]);
        $stocked = $mk('Latte');
        $noRow   = $mk('Caramel Macchiato');
        $usedUp  = $mk('Mocha');
        $hidden  = $mk('Hidden');

        $row = fn ($item, $sold = 0) => \App\Models\InventoryServing::create(['men_item_id' => $item->men_item_id, 'branch_id' => $this->mainBranch->branch_id, 'date' => today()->toDateString(), 'expected_servings' => 3, 'servings_sold' => $sold]);
        $row($stocked);
        $row($usedUp, 3);
        \App\Models\MenuBranch::create(['branch_id' => $this->mainBranch->branch_id, 'men_item_id' => $hidden->men_item_id, 'is_available' => false]);

        $device = $this->registerDevice($this->owner, $this->mainBranch);
        $this->api('POST', "/api/pos/device/staff/{$this->cashier->uuid}/unlock", $device, ['pin' => '123456'])->assertOk();
        $this->openDrawer($device);

        $items = collect($this->api('GET', '/api/pos/device/menu', $device)->assertOk()->json('items'))->keyBy('menu_name');
        $this->assertFalse($items['Latte']['sold_out']);
        $this->assertSame(3, $items['Latte']['available_stock']);
        $this->assertTrue($items['Caramel Macchiato']['sold_out']);
        $this->assertTrue($items['Mocha']['sold_out']);
        $this->assertArrayNotHasKey('Hidden', $items->all());

        $checkout = fn ($item, $qty) => $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $item->uuid, 'quantity' => $qty]], 'payment_method' => 'cash', 'amount_tendered' => 1000,
        ]);
        $checkout($noRow, 1)->assertStatus(422);
        $checkout($usedUp, 1)->assertStatus(422);
        $checkout($hidden, 1)->assertStatus(400);
        $checkout($stocked, 4)->assertStatus(422);
        $checkout($stocked, 3)->assertOk();
        $checkout($stocked, 1)->assertStatus(422);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** Sales need an open cash drawer on the register. */
    private function openDrawer(string $device, float $float = 1000): void
    {
        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => $float])->assertCreated();
    }

    private function api(string $method, string $uri, string $token, array $data = []): TestResponse
    {
        // Guards cache the resolved user per app instance; reset so each call
        // authenticates with the token it was given.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}")->json($method, $uri, $data);
    }

    // Phones must be unique across users and branches, so each call gets its own number.
    private function contact(): array
    {
        static $n = 0;

        return ['phone_number' => sprintf('0917%07d', 1000 + ++$n), 'address' => 'Ecoland, Davao City'];
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function registerDevice(User $by, CafeBranch $branch): string
    {
        return $this->api('POST', '/api/pos/setup', $this->tokenFor($by), [
            'branch_uuid' => $branch->uuid,
            'name'        => 'Front Counter',
        ])->assertCreated()->json('device_token');
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        return User::create([
            'firstname'         => fake()->firstName(),
            'lastname'          => fake()->lastName(),
            'email'             => fake()->unique()->safeEmail(),
            'status'            => 'active',
            'email_verified_at' => now(),
            'role_id'           => Role::where('role_name', $role)->value('role_id'),
            ...$overrides,
        ]);
    }

    private function makeStaff(string $role, CafeBranch $branch, array $overrides = []): User
    {
        $user = $this->makeUser($role, $overrides);

        CafeStaff::create([
            'user_id'           => $user->user_id,
            'branch_id'         => $branch->branch_id,
            'employment_status' => 'active',
        ]);

        return $user;
    }

    private function makeBranch(Cafe $cafe, string $name): CafeBranch
    {
        return CafeBranch::create([
            'cafe_id'          => $cafe->cafe_id,
            'branch_name'      => $name,
            'cafe_email'       => Str::slug($name) . '-' . Str::random(4) . '@test.local',
            'cafe_phonenumber' => '+639170000000',
            'address'          => 'Davao City',
            'branch_type'      => 'main',
            'status'           => 'active',
        ]);
    }
}
