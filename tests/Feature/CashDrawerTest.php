<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Cafe;
use App\Models\CafeBranch;
use App\Models\CafeStaff;
use App\Models\CashDrawerSession;
use App\Models\CashMovement;
use App\Models\Feature;
use App\Models\InventoryServing;
use App\Models\MenuItem;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\StaffPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cash on hand: one drawer per register, opened with starting cash, counted at close,
 * with an optional count whenever a different cashier takes over.
 */
class CashDrawerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private CafeBranch $branch;
    private User $manager;
    private User $cashier;
    private User $secondCashier;
    private MenuItem $latte; // ₱120

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        foreach (['Admin', 'Cafe Owner', 'Manager', 'Cashier', 'Staff'] as $name) {
            Role::create(['role_name' => $name]);
        }

        $this->owner = $this->makeUser('Cafe Owner', ['email' => 'owner@test.local', 'password_hash' => Hash::make('secret')]);
        $cafe = Cafe::create(['user_id' => $this->owner->user_id, 'cafe_name' => 'Test Cafe']);
        $this->branch = CafeBranch::create([
            'cafe_id' => $cafe->cafe_id, 'branch_name' => 'Main', 'cafe_email' => 'main@test.local',
            'cafe_phonenumber' => '+639170000000', 'address' => 'Davao City', 'branch_type' => 'main', 'status' => 'active',
        ]);

        $plan = SubscriptionPlan::create(['sub_name' => 'Pro', 'price' => 0, 'max_branches' => 5, 'is_active' => true]);
        foreach (['staff_management', 'pos_system', 'advanced_analytics'] as $key) {
            $plan->features()->attach(Feature::create(['key' => $key, 'name' => $key, 'is_active' => true])->feature_id);
        }
        Subscription::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->owner->user_id, 'sub_plan_id' => $plan->sub_plan_id,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(), 'status' => 'active',
        ]);

        $this->manager       = $this->makeStaff('Manager', ['email' => 'manager@test.local', 'password_hash' => Hash::make('secret')]);
        $this->cashier       = $this->makeStaff('Cashier');
        $this->secondCashier = $this->makeStaff('Cashier');

        app(StaffPinService::class)->setPin($this->manager, '9999');
        app(StaffPinService::class)->setPin($this->cashier, '123456');
        app(StaffPinService::class)->setPin($this->secondCashier, '654321');

        $this->latte = MenuItem::create(['cafe_id' => $cafe->cafe_id, 'menu_name' => 'Latte', 'base_price' => 120, 'is_available' => true]);
        InventoryServing::create(['men_item_id' => $this->latte->men_item_id, 'branch_id' => $this->branch->branch_id, 'date' => today(), 'expected_servings' => 50]);
    }

    // ── Opening ──────────────────────────────────────────────────────────

    public function test_sales_need_an_open_drawer(): void
    {
        $device = $this->unlockedDevice();

        $this->api('GET', '/api/pos/device/cash-drawer', $device)->assertOk()->assertJsonPath('drawer.status', 'closed');
        $this->sell($device)->assertStatus(409)->assertJsonPath('message', 'Open the cash drawer first.');

        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => 1500])
            ->assertCreated()
            ->assertJsonPath('drawer.status', 'open')
            ->assertJsonPath('drawer.session.opening_float', 1500)
            ->assertJsonPath('drawer.session.expected_cash', 1500);

        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => 100])
            ->assertStatus(409)->assertJsonPath('message', 'The cash drawer is already open.');

        $sale = $this->sell($device)->assertOk()->json('transaction_uuid');
        $this->assertSame(CashDrawerSession::sole()->cash_drawer_session_id, \App\Models\Transaction::where('uuid', $sale)->value('cash_drawer_session_id'));
        $this->assertTrue(ActivityLog::where('action', ActivityLog::POS_DRAWER_OPENED)->exists());
    }

    public function test_a_locked_register_cannot_open_a_drawer(): void
    {
        $device = $this->registerDevice();

        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => 1000])->assertForbidden();
    }

    // ── Expected cash ────────────────────────────────────────────────────

    public function test_expected_cash_counts_cash_sales_movements_and_refunds_but_not_card_sales(): void
    {
        $device = $this->openDrawer(1000);

        $this->sell($device, 2);                                                        // cash +240
        $this->sell($device, 1, ['payment_method' => 'card', 'amount_tendered' => 120]); // card, not in the drawer
        $refunded = $this->sell($device)->json('transaction_uuid');                     // cash +120
        $voided = $this->sell($device)->json('transaction_uuid');                       // cash +120

        $this->api('POST', '/api/pos/device/cash-drawer/movements', $device, ['type' => 'cash_in', 'amount' => 200, 'reason' => 'More coins'])
            ->assertCreated();
        $this->api('POST', '/api/pos/device/cash-drawer/movements', $device, [
            'type' => 'cash_out', 'amount' => 300, 'reason' => 'Milk delivery',
            'manager_uuid' => $this->manager->uuid, 'manager_pin' => '9999',
        ])->assertCreated();

        $this->api('POST', "/api/pos/device/transactions/{$refunded}/refund", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong order',
        ])->assertOk();                                                                  // -120
        $this->api('POST', "/api/pos/device/transactions/{$voided}/void", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Rang twice',
        ])->assertOk();                                                                  // -120

        // 1000 + 240 + 120 + 120 + 200 - 300 - 120 - 120
        $this->api('GET', '/api/pos/device/cash-drawer', $device)
            ->assertJsonPath('drawer.session.expected_cash', 1140)
            ->assertJsonPath('drawer.session.totals.cash_sales', 480)
            ->assertJsonPath('drawer.session.totals.card_sales', 120)
            ->assertJsonPath('drawer.session.totals.refunds', 240)
            ->assertJsonPath('drawer.session.totals.cash_in', 200)
            ->assertJsonPath('drawer.session.totals.cash_out', 300);

        $this->assertSame(2, CashMovement::where('type', CashMovement::REFUND)->count());
    }

    public function test_cash_out_needs_a_manager_and_cannot_exceed_the_drawer(): void
    {
        $device = $this->openDrawer(500);

        $this->api('POST', '/api/pos/device/cash-drawer/movements', $device, ['type' => 'cash_out', 'amount' => 100, 'reason' => 'Supplies'])
            ->assertStatus(422)->assertJsonPath('requires_approval', true);

        $this->api('POST', '/api/pos/device/cash-drawer/movements', $device, [
            'type' => 'cash_out', 'amount' => 100, 'reason' => 'Supplies', 'manager_uuid' => $this->manager->uuid, 'manager_pin' => '0000',
        ])->assertStatus(422);

        $this->api('POST', '/api/pos/device/cash-drawer/movements', $device, [
            'type' => 'cash_out', 'amount' => 600, 'reason' => 'Safe', 'manager_uuid' => $this->manager->uuid, 'manager_pin' => '9999',
        ])->assertStatus(422)->assertJsonPath('message', 'That is more cash than the drawer should hold.');

        $this->assertSame(0, CashMovement::count());
    }

    public function test_a_card_sale_refund_does_not_touch_the_drawer(): void
    {
        $device = $this->openDrawer(1000);
        $sale = $this->sell($device, 1, ['payment_method' => 'card', 'amount_tendered' => 120])->json('transaction_uuid');

        $this->api('POST', "/api/pos/device/transactions/{$sale}/refund", $device, [
            'manager_uuid' => $this->manager->uuid, 'pin' => '9999', 'reason' => 'Wrong order',
        ])->assertOk();

        $this->assertSame(0, CashMovement::count());
        $this->api('GET', '/api/pos/device/cash-drawer', $device)
            ->assertJsonPath('drawer.session.expected_cash', 1000)
            ->assertJsonPath('drawer.session.totals.card_sales', 0);
    }

    // ── Closing ──────────────────────────────────────────────────────────

    public function test_closing_saves_the_count_and_the_difference(): void
    {
        $device = $this->openDrawer(1000);
        $this->sell($device, 2); // expected 1240

        $report = $this->api('POST', '/api/pos/device/cash-drawer/close', $device, [
            'counted_cash' => 1220, 'denominations' => ['1000' => 1, '100' => 2, '20' => 1, '5' => 0], 'note' => 'Short twenty',
        ])->assertOk()
            ->assertJsonPath('drawer.status', 'closed')
            ->assertJsonPath('report.expected_cash', 1240)
            ->assertJsonPath('report.counted_cash', 1220)
            ->assertJsonPath('report.variance', -20)
            ->assertJsonPath('report.close_reason', 'end_of_day')
            ->json('report');

        $this->assertSame(['1000' => 1, '100' => 2, '20' => 1], $report['denominations'], 'zero counts are dropped');
        $this->sell($device)->assertStatus(409);
        $this->assertTrue(ActivityLog::where('action', ActivityLog::POS_DRAWER_CLOSED)->exists());
    }

    public function test_a_difference_over_the_limit_needs_a_manager(): void
    {
        config(['pos.cash_variance_limit' => 50]);
        $device = $this->openDrawer(1000);

        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, ['counted_cash' => 900])
            ->assertStatus(422)
            ->assertJsonPath('requires_approval', true)
            ->assertJsonPath('variance', -100);
        $this->assertSame(CashDrawerSession::OPEN, CashDrawerSession::sole()->status);

        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, [
            'counted_cash' => 900, 'manager_uuid' => $this->manager->uuid, 'manager_pin' => '9999',
        ])->assertOk()->assertJsonPath('report.approved_by', trim("{$this->manager->firstname} {$this->manager->lastname}"));
    }

    public function test_drawer_can_be_closed_after_hours_with_the_counters_own_pin(): void
    {
        config(['pos.enforce_opening_hours' => true]);
        $monday = Carbon::now()->next('Monday'); // default hours: Mon-Fri 09:00-17:00

        Carbon::setTestNow($monday->copy()->setTime(10, 0));
        $device = $this->openDrawer(1000);

        // After closing the cashier is signed out; the drawer is still open.
        Carbon::setTestNow($monday->copy()->setTime(18, 0));
        $this->api('GET', '/api/pos/device/menu', $device)->assertStatus(423);
        $state = $this->api('GET', '/api/pos/device/cash-drawer', $device)->assertOk()->assertJsonPath('drawer.status', 'open');
        $this->assertContains($this->cashier->uuid, array_column($state->json('drawer.counters'), 'uuid'));

        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, ['counted_cash' => 1000])->assertStatus(422);
        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, [
            'counted_cash' => 1000, 'staff_uuid' => $this->cashier->uuid, 'staff_pin' => '000000',
        ])->assertStatus(422);
        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, [
            'counted_cash' => 1000, 'staff_uuid' => $this->cashier->uuid, 'staff_pin' => '123456',
        ])->assertOk()->assertJsonPath('report.variance', 0);

        // Opening and cash movements still wait for opening hours.
        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => 1000])->assertStatus(423);

        Carbon::setTestNow();
    }

    // ── Handover ─────────────────────────────────────────────────────────

    public function test_without_handover_counts_the_next_cashier_keeps_using_the_same_drawer(): void
    {
        $device = $this->openDrawer(1000);
        $this->unlock($device, $this->secondCashier, '654321');

        $this->api('GET', '/api/pos/device/cash-drawer', $device)->assertJsonPath('drawer.status', 'open');
        $this->sell($device)->assertOk();
        $this->assertSame(1, CashDrawerSession::count());
    }

    public function test_with_handover_counts_a_new_cashier_counts_the_drawer_to_take_over(): void
    {
        $this->branch->update(['cash_count_on_handover' => true]);
        $device = $this->openDrawer(1000);
        $this->sell($device); // first cashier's drawer expects 1120

        $this->unlock($device, $this->secondCashier, '654321');
        $this->api('GET', '/api/pos/device/cash-drawer', $device)->assertJsonPath('drawer.status', 'handover');
        $this->sell($device)->assertStatus(409);

        $this->api('POST', '/api/pos/device/cash-drawer/take-over', $device, ['counted_cash' => 1110])
            ->assertOk()
            ->assertJsonPath('report.variance', -10)
            ->assertJsonPath('report.close_reason', 'handover')
            ->assertJsonPath('drawer.status', 'open')
            ->assertJsonPath('drawer.session.opening_float', 1110);

        $first = CashDrawerSession::orderBy('cash_drawer_session_id')->first();
        $this->assertSame(CashDrawerSession::CLOSED, $first->status);
        $this->assertSame($this->staffId($this->cashier), $first->opened_by_staff_id, 'the short belongs to the first cashier');
        $this->assertSame($this->staffId($this->secondCashier), $first->closed_by_staff_id);

        $this->sell($device)->assertOk();
    }

    public function test_ending_a_shift_suggests_the_counted_cash_to_the_next_cashier(): void
    {
        $this->branch->update(['cash_count_on_handover' => true]);
        $device = $this->openDrawer(1000);

        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, ['counted_cash' => 1000, 'close_reason' => 'handover'])->assertOk();
        $this->unlock($device, $this->secondCashier, '654321');

        $this->api('GET', '/api/pos/device/cash-drawer', $device)
            ->assertJsonPath('drawer.status', 'closed')
            ->assertJsonPath('drawer.suggested_float', 1000);
    }

    // ── Dashboard ────────────────────────────────────────────────────────

    public function test_manager_sees_drawers_and_changes_the_handover_setting(): void
    {
        $device = $this->openDrawer(1000);
        $this->sell($device);
        $this->api('POST', '/api/pos/device/cash-drawer/close', $device, ['counted_cash' => 1120])->assertOk();

        $token = $this->manager->createToken('test')->plainTextToken;
        $base = "/api/manager/branches/{$this->branch->uuid}/cash-drawers";

        $uuid = $this->api('GET', $base, $token)
            ->assertOk()
            ->assertJsonPath('settings.count_on_handover', false)
            ->assertJsonPath('sessions.0.variance', 0)
            ->assertJsonPath('sessions.0.device_name', 'Front Counter')
            ->json('sessions.0.uuid');

        $this->api('GET', "{$base}/{$uuid}", $token)->assertOk()->assertJsonPath('session.expected_cash', 1120);

        $this->api('PUT', "{$base}/settings", $token, ['count_on_handover' => true])
            ->assertOk()->assertJsonPath('settings.count_on_handover', true);
        $this->assertTrue($this->branch->fresh()->cash_count_on_handover);
        $this->assertTrue(ActivityLog::where('action', ActivityLog::POS_DRAWER_SETTINGS)->exists());
    }

    public function test_owner_summary_shows_cash_on_hand_and_todays_cash_out_and_differences(): void
    {
        // Register A: still open. 1000 + 240 sale - 300 cash out = 940 on hand.
        $open = $this->openDrawer(1000);
        $this->sell($open, 2);
        $this->api('POST', '/api/pos/device/cash-drawer/movements', $open, [
            'type' => 'cash_out', 'amount' => 300, 'reason' => 'Safe', 'manager_uuid' => $this->manager->uuid, 'manager_pin' => '9999',
        ])->assertCreated();

        // Register B: counted 20 short and closed.
        $closed = $this->openDrawer(500);
        $this->api('POST', '/api/pos/device/cash-drawer/close', $closed, ['counted_cash' => 480])->assertOk();

        $this->api('GET', '/api/owner/cash-drawers/summary', $this->owner->createToken('test')->plainTextToken)
            ->assertOk()
            ->assertJsonPath('totals.cash_on_hand', 940)
            ->assertJsonPath('totals.open_drawers', 1)
            ->assertJsonPath('totals.cash_out_today', 300)
            ->assertJsonPath('totals.counts_today', 1)
            ->assertJsonPath('totals.short_today', 20)
            ->assertJsonPath('totals.over_today', 0)
            ->assertJsonPath('branches.0.uuid', $this->branch->uuid)
            ->assertJsonPath('branches.0.open_drawers.0.expected_cash', 940);

        // Managers don't get the cafe-wide view.
        $this->api('GET', '/api/owner/cash-drawers/summary', $this->manager->createToken('test')->plainTextToken)->assertForbidden();
    }

    public function test_owner_analytics_cash_tab_covers_the_range(): void
    {
        $token = $this->openDrawer(1000);
        $this->sell($token, 2); // 240 cash
        $this->api('POST', '/api/pos/device/cash-drawer/movements', $token, [
            'type' => 'cash_out', 'amount' => 300, 'reason' => 'Milk supplier', 'manager_uuid' => $this->manager->uuid, 'manager_pin' => '9999',
        ])->assertCreated();
        $this->api('POST', '/api/pos/device/cash-drawer/close', $token, ['counted_cash' => 930])->assertOk(); // expected 940, 10 short

        $owner = $this->owner->createToken('test')->plainTextToken;
        $today = now()->toDateString();

        $this->api('GET', "/api/owner/analytics/cash?from={$today}&to={$today}", $owner)
            ->assertOk()
            ->assertJsonPath('totals.cash_sales', 240)
            ->assertJsonPath('totals.cash_out', 300)
            ->assertJsonPath('totals.counts', 1)
            ->assertJsonPath('totals.short', 10)
            ->assertJsonPath('totals.difference', -10)
            ->assertJsonPath('days.0.cash_out', 300)
            ->assertJsonPath('counts.0.expected', 940)
            ->assertJsonPath('counts.0.counted', 930)
            ->assertJsonPath('cash_outs.0.reason', 'Milk supplier');

        // A range before any of it shows nothing.
        $this->api('GET', '/api/owner/analytics/cash?from=2026-01-01&to=2026-01-02', $owner)
            ->assertOk()
            ->assertJsonPath('totals.cash_sales', 0)
            ->assertJsonCount(0, 'counts');

        $this->api('GET', "/api/owner/analytics/cash?from={$today}&to={$today}&branch=not-mine", $owner)->assertNotFound();
    }

    public function test_manager_sees_their_branch_cash_today(): void
    {
        $this->openDrawer(800);

        $this->api('GET', "/api/manager/branches/{$this->branch->uuid}/cash-drawers/today", $this->manager->createToken('test')->plainTextToken)
            ->assertOk()
            ->assertJsonPath('totals.cash_on_hand', 800)
            ->assertJsonPath('totals.open_drawers', 1)
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.uuid', $this->branch->uuid);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function openDrawer(float $float): string
    {
        $device = $this->unlockedDevice();
        $this->api('POST', '/api/pos/device/cash-drawer/open', $device, ['opening_float' => $float])->assertCreated();

        return $device;
    }

    private function sell(string $device, int $quantity = 1, array $extra = []): TestResponse
    {
        return $this->api('POST', '/api/pos/device/checkout', $device, [
            'items' => [['uuid' => $this->latte->uuid, 'quantity' => $quantity]],
            'payment_method' => 'cash', 'amount_tendered' => 1000, ...$extra,
        ]);
    }

    private function unlockedDevice(): string
    {
        $device = $this->registerDevice();
        $this->unlock($device, $this->cashier, '123456');

        return $device;
    }

    private function unlock(string $device, User $user, string $pin): void
    {
        $this->api('POST', "/api/pos/device/staff/{$user->uuid}/unlock", $device, ['pin' => $pin])->assertOk();
    }

    private function registerDevice(): string
    {
        return $this->api('POST', '/api/pos/setup', $this->owner->createToken('test')->plainTextToken, [
            'branch_uuid' => $this->branch->uuid, 'name' => 'Front Counter',
        ])->assertCreated()->json('device_token');
    }

    private function staffId(User $user): int
    {
        return CafeStaff::where('user_id', $user->user_id)->value('staff_id');
    }

    private function api(string $method, string $uri, string $token, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}")->json($method, $uri, $data);
    }

    private function makeUser(string $role, array $overrides = []): User
    {
        return User::create([
            'firstname' => fake()->firstName(), 'lastname' => fake()->lastName(), 'email' => fake()->unique()->safeEmail(),
            'status' => 'active', 'email_verified_at' => now(),
            'role_id' => Role::where('role_name', $role)->value('role_id'), ...$overrides,
        ]);
    }

    private function makeStaff(string $role, array $overrides = []): User
    {
        $user = $this->makeUser($role, $overrides);
        CafeStaff::create(['user_id' => $user->user_id, 'branch_id' => $this->branch->branch_id, 'employment_status' => 'active']);

        return $user;
    }
}
