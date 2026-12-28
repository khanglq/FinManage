<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamFinanceSetting;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Modules\TeamFunds\Application\AdjustClosedObligation;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Brick\Math\BigDecimal;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamSettlementPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_existing_pending_payment_after_personal_currency_change(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['member'], 'p04c25a-pending-personal'
        );
        $this->assertSame('40.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('1.600', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('confirmed', $service->confirmPayment($payment->fresh(), $f['owner'])->status);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('confirmed', $service->confirmPayment($payment->fresh(), $f['owner'])->status);
        $issues = DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)->inspect($f['team']->fresh()));
        $this->assertSame([], $issues);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $next = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.05');
        $this->assertSame([], $next['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $next['preview_id'], $f['owner'], 'p04c25a-pending-team-second'
        );
        $this->assertSame('2.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('1.600', $payment->personalTransaction->fresh()->amount);
    }

    public function test_personal_obligation_displays_known_remaining_amount_after_team_currency_change(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class, new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        config(['finmanage.currency_change_enabled' => true]);
        $this->actingAs($f['owner'])->postJson('/scope-settings/'.$f['team']->id.'/currency/preview', ['currency' => 'USD', 'rate' => '0.04'])
            ->assertOk()->assertJsonPath('restricted_counts_hidden', true)
            ->assertJsonMissingPath('counts.team_settlement_payments')->assertJsonMissingPath('counts.team_contributions')
            ->assertJsonMissingPath('counts.team_member_settlements')->assertJsonMissingPath('obligation_issues');
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'personal-remaining-display');
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debt_summary_unavailable', false)
                ->where('debt_summary.currency', 'USD')->where('debt_summary.due', '4.000')
                ->where('debt_summary.paid', '1.600')->where('debt_summary.remaining', '2.400'));
        $this->actingAs($f['member'])->get('/personal/finance/team-payments')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('obligations.0.amount_available', '2.400')
                ->where('obligations.0.personal_amount_available', '60.000')->where('obligations.0.personal_currency', 'VND'));
        $service->submitPayment($f['settlement']->fresh(), '1.2', $f['member'], [...$this->paymentInput($f),
            'scope_settings_version' => $f['team']->fresh()->settings_version, 'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $this->actingAs($f['member'])->get('/personal/finance/team-payments')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('obligations.0.amount_available', '1.200')
                ->where('obligations.0.personal_amount_available', null));
    }

    public function test_review_converted_payment_rejects_altered_personal_amount_and_supports_rejection(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'p04c25a-pending-team');
        DB::table('transactions')->where('id', $payment->personal_transaction_id)->update(['amount' => '50']);
        try {
            $service->rejectPayment($payment->fresh(), $f['owner'], 'Not received');
            $this->fail('Review must reject modified conversion evidence.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        DB::table('transactions')->where('id', $payment->personal_transaction_id)->update(['amount' => '40']);
        $this->assertSame('rejected', $service->rejectPayment($payment->fresh(), $f['owner'], 'Not received')->status);
        $this->assertSame('rejected', $service->rejectPayment($payment->fresh(), $f['owner'], 'Not received')->status);
        $issues = DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)->inspect($f['team']->fresh()));
        $this->assertSame([], $issues);
    }

    public function test_submit_partial_payment_after_team_currency_change_uses_existing_basis(): void
    {
        $this->assertAdjustedBasisPayment(false);
    }

    public function test_currency_can_change_again_after_adjusted_basis_is_paid(): void
    {
        $this->assertAdjustedBasisPayment(true);
    }

    public function test_currency_can_change_again_after_adjusted_basis_is_partially_paid(): void
    {
        $this->assertAdjustedBasisPayment(true, partiallyPaid: true);
    }

    public function test_currency_can_change_again_with_adjusted_payment_pending(): void
    {
        $this->assertAdjustedBasisPayment(true, partiallyPaid: true, keepPending: true);
    }

    public function test_scoped_conversion_engine_routes_linked_team_and_personal_ledgers(): void
    {
        $this->assertAdjustedBasisPayment(true, partiallyPaid: true, keepPending: true, scopedEngine: true);
    }

    public function test_zero_rounded_team_component_remains_traceable_through_personal_conversion(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]);
        $f = $this->paymentFixture();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher->confirm($preview['preview_id'], $f['member'], 'zero-component-personal-initial');
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $f['settlement']->fresh(), '25', 'Extra after conversion', (string) Str::uuid());
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement']->fresh(), '100', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '25',
                'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $transactionCount = DB::table('transactions')->count();
        $this->assertSame('4.000', $payment->personalTransaction->fresh()->amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.00001');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'zero-component-team');
        $this->assertSame('0.000', $payment->teamTransaction->fresh()->amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'zero-component-personal-next');
        $this->assertSame('100000.000', $payment->personalTransaction->fresh()->amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'VND', '25000');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'zero-component-team-next');
        $this->assertSame('0.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame($transactionCount, DB::table('transactions')->count());
        $this->assertSame([], DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)
            ->inspect($f['team']->fresh())));
        $this->assertSame('confirmed', $service->confirmPayment($payment->fresh(), $f['owner'])->status);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debt_summary_unavailable', false)
                ->where('debt_summary.currency', 'VND')->where('debt_summary.due', '0.000')
                ->where('debt_summary.paid', '0.000')->where('debt_summary.remaining', '0.000'));
        DB::table('transactions')->where('id', $payment->personal_transaction_id)->update(['amount' => '100001']);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debt_summary', null)->where('debt_summary_unavailable', true));
    }

    public function test_rejecting_converted_pending_adjustment_releases_its_component(): void
    {
        $this->assertAdjustedBasisPayment(true, partiallyPaid: true, keepPending: true, rejectPending: true);
    }

    private function assertAdjustedBasisPayment(bool $changeAgain, bool $partiallyPaid = false, bool $keepPending = false,
        bool $rejectPending = false, bool $scopedEngine = false): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            $scopedEngine ? new \App\Services\Scopes\ScopedCurrencyChangeEngine() : new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['owner'], 'p04c25a-team-first'
        );
        $service = app(TeamSettlementPaymentService::class);
        $input = [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version];
        $first = $service->submitPayment($f['settlement']->fresh(), '1.20', $f['member'], $input);
        $this->assertSame('1.200', $first->teamTransaction->fresh()->amount);
        $this->assertSame('30.000', $first->personalTransaction->fresh()->amount);
        $this->assertSame('confirmed', $service->confirmPayment($first, $f['owner'])->status);
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $f['settlement']->fresh(), '1', 'Additional expense', (string) Str::uuid());
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            $scopedEngine ? new \App\Services\Scopes\ScopedCurrencyChangeEngine() : new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $secondPreview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.05');
        $this->assertSame([], $secondPreview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $secondPreview['preview_id'], $f['member'], 'p04c25a-personal-after-partial'
        );
        $second = $service->submitPayment($f['settlement']->fresh(), $partiallyPaid ? '2' : '3.80', $f['member'],
            [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version,
                'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $this->assertSame($partiallyPaid ? '2.500' : '4.500', $second->personalTransaction->fresh()->amount);
        if (! $keepPending) $this->assertSame('confirmed', $service->confirmPayment($second, $f['owner'])->status);
        $this->assertSame($keepPending ? 'pending_confirmation' : ($partiallyPaid ? 'partial' : 'paid'), $f['settlement']->fresh()->status);
        $this->assertSame($keepPending ? '1.200' : ($partiallyPaid ? '3.200' : '5.000'), $f['settlement']->fresh()->amount_paid);
        if (! $changeAgain) return;
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            $scopedEngine ? new \App\Services\Scopes\ScopedCurrencyChangeEngine() : new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $thirdPreview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'VND', '25000');
        $this->assertSame([], $thirdPreview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $thirdPreview['preview_id'], $f['owner'], 'p04c25a-team-after-adjustment'
        );
        $this->assertSame($keepPending ? '30000.000' : ($partiallyPaid ? '80000.000' : '125000.000'), $f['settlement']->fresh()->amount_paid);
        $this->assertSame([], DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)
            ->inspect($f['team']->fresh())));
        if ($keepPending) {
            $this->assertSame('50000.000', $second->teamTransaction->fresh()->amount);
        }
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            $scopedEngine ? new \App\Services\Scopes\ScopedCurrencyChangeEngine() : new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $fourthPreview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $this->assertSame([], $fourthPreview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $fourthPreview['preview_id'], $f['member'], 'p04c25a-personal-after-adjustment'
        );
        $this->assertSame($keepPending ? 'pending_confirmation' : ($partiallyPaid ? 'partial' : 'paid'), $f['settlement']->fresh()->status);
        $this->assertSame([], DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)
            ->inspect($f['team']->fresh())));
        if ($keepPending) $this->assertSame('62500.000', $second->personalTransaction->fresh()->amount);
        if ($rejectPending) $this->assertSame('rejected', $service->rejectPayment($second->fresh(), $f['owner'], 'Not received')->status);
        if ($partiallyPaid) {
            $last = $service->submitPayment($f['settlement']->fresh(), $rejectPending ? '95000' : '45000', $f['member'],
                [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version,
                    'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
            $this->assertSame($rejectPending ? '95000.000' : '45000.000', $last->teamTransaction->fresh()->amount);
            $this->assertSame($rejectPending ? '112500.000' : '50000.000', $last->personalTransaction->fresh()->amount);
            if ($keepPending && ! $rejectPending) $this->assertSame('confirmed', $service->confirmPayment($second->fresh(), $f['owner'])->status);
            $this->assertSame('confirmed', $service->confirmPayment($last, $f['owner'])->status);
            $this->assertSame('paid', $f['settlement']->fresh()->status);
            $this->assertSame([], DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)
                ->inspect($f['team']->fresh())));
        }
        $audit = DB::table('migration_items')->where('source_table', 'transactions')
            ->where('source_key', (string) $second->team_payment_transaction_id)->orderByDesc('id')->first();
        $this->assertNotNull($audit);
        DB::table('migration_items')->where('id', $audit->id)->update(['source_fingerprint' => str_repeat('0', 64)]);
        $issues = DB::transaction(fn () => app(\App\Services\Scopes\CurrencyObligationPreview::class)->inspect($f['team']->fresh()));
        $this->assertContains('payment_legs_unreconciled', array_column($issues, 'code'));
        DB::table('migration_items')->where('id', $audit->id)->update(['source_fingerprint' => $audit->source_fingerprint]);
    }

    public function test_new_adjustment_after_team_conversion_uses_payer_rate_only_for_adjustment(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'p04c25a-adjust-team');
        $service = app(TeamSettlementPaymentService::class);
        $input = fn () => [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version];
        $first = $service->submitPayment($f['settlement']->fresh(), '1.20', $f['member'], $input());
        $service->confirmPayment($first, $f['owner']);
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $f['settlement']->fresh(), '1', 'New fee', (string) Str::uuid());
        $last = $service->submitPayment($f['settlement']->fresh(), '3.80', $f['member'],
            [...$input(), 'exchange_rate' => '0.04']);
        $this->assertSame('95.000', $last->personalTransaction->fresh()->amount);
        $service->confirmPayment($last, $f['owner']);
        $this->assertSame('paid', $f['settlement']->fresh()->status);
    }

    public function test_reducing_a_known_basis_does_not_require_a_new_rate(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'p04c25a-reduced-team');
        $service = app(TeamSettlementPaymentService::class);
        $input = fn () => [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version];
        $first = $service->submitPayment($f['settlement']->fresh(), '1.20', $f['member'], $input());
        $service->confirmPayment($first, $f['owner']);
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $f['settlement']->fresh(), '-1', 'Refund', (string) Str::uuid());
        $last = $service->submitPayment($f['settlement']->fresh(), '1.80', $f['member'], $input());
        $this->assertSame('45.000', $last->personalTransaction->fresh()->amount);
        $service->confirmPayment($last, $f['owner']);
        $this->assertSame('paid', $f['settlement']->fresh()->status);
    }

    public function test_rejected_payment_releases_its_interval_without_overlapping_another_pending_payment(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'p04c25a-gap-team');
        $service = app(TeamSettlementPaymentService::class);
        $input = fn () => [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version];
        $first = $service->submitPayment($f['settlement']->fresh(), '1', $f['member'], $input());
        $second = $service->submitPayment($f['settlement']->fresh(), '1', $f['member'], $input());
        $service->rejectPayment($first, $f['owner'], 'Not received');
        $replacement = $service->submitPayment($f['settlement']->fresh(), '1', $f['member'], $input());
        $allocations = DB::table('team_settlement_currency_allocations')
            ->whereIn('payment_id', [$first->id, $second->id, $replacement->id])->get()->keyBy('payment_id');
        $this->assertSame($allocations[$first->id]->source_paid_before, $allocations[$replacement->id]->source_paid_before);
        $this->assertSame($allocations[$first->id]->source_paid_after, $allocations[$replacement->id]->source_paid_after);
        $this->assertSame('confirmed', $service->confirmPayment($second, $f['owner'])->status);
        $this->assertSame('confirmed', $service->confirmPayment($replacement, $f['owner'])->status);
        $last = $service->submitPayment($f['settlement']->fresh(), '2', $f['member'], $input());
        $service->confirmPayment($last, $f['owner']);
        $this->assertSame('paid', $f['settlement']->fresh()->status);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_new_unpriced_obligation_accepts_payer_supplied_personal_to_team_rate(): void
    {
        $this->assertNewUnpricedObligation(false);
    }

    public function test_currency_change_preserves_pending_unpriced_manual_payment(): void
    {
        $this->assertNewUnpricedObligation(true);
    }

    public function test_currency_change_preserves_pending_unpriced_adjustment_payment(): void
    {
        $this->assertNewUnpricedObligation(true, includeAdjustment: true);
    }

    public function test_pending_manual_payment_preserves_original_adjustment_after_both_scope_conversions(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]);
        $f = $this->paymentFixture();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher->confirm($preview['preview_id'], $f['member'], 'known-adjustment-personal-first');
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $f['settlement']->fresh(), '25', 'Extra after conversion', (string) Str::uuid());
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement']->fresh(), '125', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '25',
                'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $this->assertSame('5.000', $payment->personalTransaction->fresh()->amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'known-adjustment-team-next');
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'known-adjustment-personal-next');
        $this->assertSame('5.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('125000.000', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('confirmed', $service->confirmPayment($payment->fresh(), $f['owner'])->status);
        $this->assertSame('paid', $f['settlement']->fresh()->status);
    }

    private function assertNewUnpricedObligation(bool $convertPending, bool $includeAdjustment = false): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $f['settlement']->update(['status' => 'paid', 'amount_paid' => $f['settlement']->amount_due]);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unpriced new obligation', 'amount' => '250000', 'transaction_date' => '2026-08-10',
        ]);
        TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '250000', 'status' => 'pending']);
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $settlements = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $settlements->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $settlements->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $debt = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $this->actingAs($f['member'])->get('/personal/finance/team-payments')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('obligations.0.requires_manual_rate', true)
                ->where('obligations.0.personal_amount_available', null));
        if ($includeAdjustment) app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $debt, '50000', 'Added after closing', (string) Str::uuid());
        $service = app(TeamSettlementPaymentService::class);
        $input = [...$this->paymentInput($f), 'exchange_rate' => '25000'];
        $firstAmount = $includeAdjustment ? '300000' : '100000';
        try {
            $service->submitPayment($debt, '100000', $f['member'], [...$input, 'exchange_rate' => '0']);
            $this->fail('A zero rate must not create a payment.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('rate', $error->errors());
        }
        $first = $service->submitPayment($debt, $firstAmount, $f['member'], $input);
        $this->assertSame($first->id, $service->submitPayment($debt->fresh(), $firstAmount, $f['member'], $input)->id);
        try {
            $service->submitPayment($debt->fresh(), $firstAmount, $f['member'], [...$input, 'exchange_rate' => '30000']);
            $this->fail('A reused key must not silently change the rate.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame($includeAdjustment ? '12.000' : '4.000', $first->personalTransaction->fresh()->amount);
        $this->assertSame($includeAdjustment ? '300000.000' : '100000.000', $first->teamTransaction->fresh()->amount);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/settlements')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('settlements.0.payments.0.original_manual_rate.rate', '25000')
                ->where('settlements.0.payments.0.original_manual_rate.personal_currency', 'USD')
                ->where('settlements.0.payments.0.original_manual_rate.team_currency', 'VND')
                ->where('settlements.0.payments.0.original_manual_rate.personal_amount', $includeAdjustment ? '12.000' : '4.000')
                ->where('settlements.0.payments.0.original_manual_rate.team_amount', $includeAdjustment ? '300000.000' : '100000.000'));
        if ($convertPending) {
            $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
                new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
            $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
                ->create($f['team']->fresh(), $f['owner'], 'USD', '0.00004');
            $this->assertSame([], $preview['exceptions']);
            app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
                $preview['preview_id'], $f['owner'], 'unpriced-pending-team-conversion');
            $this->assertSame($includeAdjustment ? '12.000' : '4.000', $first->teamTransaction->fresh()->amount);
            $this->assertSame($includeAdjustment ? '12.000' : '4.000', $first->personalTransaction->fresh()->amount);
            $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
                new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
            $personalPreview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
                ->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
            $this->assertSame([], $personalPreview['exceptions']);
            app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
                $personalPreview['preview_id'], $f['member'], 'unpriced-pending-personal-conversion');
            $this->assertSame($includeAdjustment ? '300000.000' : '100000.000', $first->personalTransaction->fresh()->amount);
            $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/settlements')->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('settlements.0.payments.0.original_manual_rate.rate', '25000')
                    ->where('settlements.0.payments.0.original_manual_rate.personal_currency', 'USD')
                    ->where('settlements.0.payments.0.original_manual_rate.team_currency', 'VND')
                    ->where('settlements.0.payments.0.original_manual_rate.personal_amount', $includeAdjustment ? '12.000' : '4.000')
                    ->where('settlements.0.payments.0.original_manual_rate.team_amount', $includeAdjustment ? '300000.000' : '100000.000'));
            $this->assertSame('confirmed', $service->confirmPayment($first->fresh(), $f['owner'])->status);
            if ($includeAdjustment) {
                $this->assertSame('paid', $debt->fresh()->status);
                return;
            }
            $last = $service->submitPayment($debt->fresh(), '6', $f['member'],
                [...$this->paymentInput($f), 'scope_settings_version' => $f['team']->fresh()->settings_version,
                    'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
            $this->assertSame('150000.000', $last->personalTransaction->fresh()->amount);
            $this->assertSame('confirmed', $service->confirmPayment($last, $f['owner'])->status);
            $this->assertSame('paid', $debt->fresh()->status);
            return;
        }
        $saved = DB::table('team_settlement_manual_rates')->where('payment_id', $first->id)->first();
        DB::table('team_settlement_manual_rates')->where('id', $saved->id)->update(['rate' => '30000']);
        try {
            $service->confirmPayment($first, $f['owner']);
            $this->fail('An altered rate must not be accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('payment', $error->errors());
        }
        DB::table('team_settlement_manual_rates')->where('id', $saved->id)->update(['rate' => '25000']);
        $second = $service->submitPayment($debt->fresh(), '150000', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '30000']);
        $this->assertSame('5.000', $second->personalTransaction->fresh()->amount);
        $this->assertSame('rejected', $service->rejectPayment($first, $f['owner'], 'Retry with same rate')->status);
        $replacement = $service->submitPayment($debt->fresh(), '100000', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '25000']);
        $this->assertSame('4.000', $replacement->personalTransaction->fresh()->amount);
        $this->assertSame('confirmed', $service->confirmPayment($second, $f['owner'])->status);
        $this->assertSame('confirmed', $service->confirmPayment($replacement, $f['owner'])->status);
        $this->assertSame('paid', $debt->fresh()->status);
        $this->assertSame('250000.000', $debt->fresh()->amount_paid);
    }

    public function test_payment_explicit_midnight_uses_entry_scope_and_is_bound_to_retry(): void
    {
        $f = $this->paymentFixture();
        $f['team']->update(['business_timezone' => 'America/Havana']);
        $f['personalScope']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $input = [...$this->paymentInput($f), 'paid_at' => '2020-11-01',
            'date_resolutions' => ['paid_at' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $input);
        $this->assertSame($payment->id, $service->submitPayment($f['settlement']->fresh(), '40', $f['member'], $input)->id);
        foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
            $this->assertSame('2020-11-01 05:00:00.000000', $leg->transactionDateAnchor->getRawOriginal('instant_utc'));
            $this->assertSame(-18000, $leg->transactionDateAnchor->origin_offset_seconds);
        }
        $this->assertSame('2020-11-01 05:00:00', $payment->paid_at->format('Y-m-d H:i:s'));
        $input['date_resolutions']['paid_at']['offset_seconds'] = -14400;
        $this->expectException(ConflictHttpException::class);
        $service->submitPayment($f['settlement']->fresh(), '40', $f['member'], $input);
    }

    public function test_team_payment_date_resolution_requires_own_debt_and_current_version(): void
    {
        $f = $this->paymentFixture();
        $f['team']->update(['business_timezone' => 'America/Havana']);
        $url = '/teams/'.$f['team']->code.'/settlements/'.$f['settlement']->id.'/payments/date-resolution';
        $query = http_build_query(['date' => '2020-11-01', 'time' => '00:00:00', 'scope_settings_version' => 0]);
        $this->actingAs($f['member'])->getJson($url.'?'.$query)->assertOk()->assertJsonCount(2, 'candidates');
        $this->getJson($url.'?'.str_replace('scope_settings_version=0', 'scope_settings_version=99', $query))
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs($f['owner'])->getJson($url.'?'.$query)->assertNotFound();
    }

    public function test_personal_payment_http_automatically_uses_personal_timezone(): void
    {
        $f = $this->paymentFixture();
        $f['team']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $f['personalScope']->update(['business_timezone' => 'America/Havana']);
        TeamFinanceSetting::create(['finance_scope_id' => $f['team']->id, 'default_contribution_account_id' => $f['teamAccount']->id,
            'default_contribution_sub_category_id' => $f['teamIncomeSubCategory']->id, 'updated_by_user_id' => $f['owner']->id]);
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $f['personalAccount']->id,
            'personal_sub_category_id' => $f['personalExpenseSubCategory']->id, 'amount' => '40', 'paid_at' => '2020-11-01'];
        $url = '/personal/finance/team-payments/'.$f['settlement']->id.'/payments';
        $this->actingAs($f['member'])->postJson($url, [...$input,
            'date_resolutions' => ['paid_at' => ['time' => '00:00:00', 'offset_seconds' => -10000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('paid_at');
        $this->assertSame(0, $f['settlement']->payments()->count());
        $this->postJson($url, $input)->assertRedirect();
        $payment = $f['settlement']->payments()->sole();
        foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
            $this->assertSame('2020-11-01 04:00:00.000000', $leg->transactionDateAnchor->getRawOriginal('instant_utc'));
            $this->assertSame('America/Havana', $leg->transactionDateAnchor->origin_zone);
            $this->assertSame('auto_local', $leg->transactionDateAnchor->source_kind);
        }
    }

    public function test_payment_review_is_blocked_when_linked_personal_scope_is_changing(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'payment-personal-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $f['personalScope']->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['active_change_id' => $run]);
        foreach ([fn () => $service->confirmPayment($payment, $f['owner']),
            fn () => $service->rejectPayment($payment, $f['owner'], 'Not received')] as $review) {
            try {
                $review();
                $this->fail('Review must not change a payment linked to a scope being converted.');
            } catch (ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame(TeamSettlementPayment::STATUS_PENDING_CONFIRMATION, $payment->fresh()->status);
            $this->assertSame('pending_confirmation', $payment->teamTransaction->fresh()->status);
        }
    }

    public function test_payment_submit_replay_is_blocked_when_linked_scope_is_changing(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $input = $this->paymentInput($f);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $input);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'payment-replay-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $f['personalScope']->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['active_change_id' => $run]);
        try {
            $service->submitPayment($f['settlement'], '40', $f['member'], $input);
            $this->fail('Replay must wait while the linked scope is being converted.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(1, $f['settlement']->payments()->count());
        $this->assertSame(TeamSettlementPayment::STATUS_PENDING_CONFIRMATION, $payment->fresh()->status);
    }

    public function test_payment_replays_do_not_advance_scope_revisions(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $input = $this->paymentInput($f);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $input);
        $teamRevision = (int) $f['team']->fresh()->data_revision;
        $personalRevision = (int) $f['personalScope']->fresh()->data_revision;
        $this->assertSame($payment->id, $service->submitPayment($f['settlement'], '40', $f['member'], $input)->id);
        $this->assertSame($teamRevision, (int) $f['team']->fresh()->data_revision);
        $this->assertSame($personalRevision, (int) $f['personalScope']->fresh()->data_revision);
        $service->confirmPayment($payment, $f['owner']);
        $teamRevision = (int) $f['team']->fresh()->data_revision;
        $personalRevision = (int) $f['personalScope']->fresh()->data_revision;
        $service->confirmPayment($payment, $f['owner']);
        $this->assertSame($teamRevision, (int) $f['team']->fresh()->data_revision);
        $this->assertSame($personalRevision, (int) $f['personalScope']->fresh()->data_revision);
    }

    public function test_payment_legs_share_the_instant_of_the_entry_scope_date(): void
    {
        $f = $this->paymentFixture();
        $f['team']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $f['personalScope']->update(['business_timezone' => 'America/Los_Angeles']);
        $input = [...$this->paymentInput($f), 'paid_at' => '2026-12-17'];
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $input);
        $this->assertSame('2026-12-17', $payment->teamTransaction->transaction_date->toDateString());
        $this->assertSame('2026-12-16', $payment->personalTransaction->transaction_date->toDateString());
        foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
            $anchor = $leg->transactionDateAnchor;
            $this->assertSame('2026-12-16 17:00:00.000000', $anchor->getRawOriginal('instant_utc'));
            $this->assertSame('Asia/Ho_Chi_Minh', $anchor->origin_zone);
        }
        $this->assertSame('2026-12-16 17:00:00', $payment->operation->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-16 17:00:00', $payment->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_personal_payment_uses_personal_entry_timezone_for_both_legs(): void
    {
        $f = $this->paymentFixture();
        $f['team']->update(['business_timezone' => 'America/Los_Angeles']);
        $f['personalScope']->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        TeamFinanceSetting::create(['finance_scope_id' => $f['team']->id, 'default_contribution_account_id' => $f['teamAccount']->id,
            'default_contribution_sub_category_id' => $f['teamIncomeSubCategory']->id, 'updated_by_user_id' => $f['owner']->id]);
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $f['personalAccount']->id,
            'personal_sub_category_id' => $f['personalExpenseSubCategory']->id, 'paid_at' => '2026-12-17'];
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $input, 'personal');
        $this->assertSame('2026-12-16', $payment->teamTransaction->transaction_date->toDateString());
        $this->assertSame('2026-12-17', $payment->personalTransaction->transaction_date->toDateString());
        foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
            $this->assertSame('2026-12-16 17:00:00.000000', $leg->transactionDateAnchor->getRawOriginal('instant_utc'));
            $this->assertSame('Asia/Ho_Chi_Minh', $leg->transactionDateAnchor->origin_zone);
        }
        $this->assertSame('2026-12-16 17:00:00', $payment->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_generated_settlement_payment_names_follow_the_request_language(): void
    {
        foreach (['vi', 'en'] as $locale) {
            app()->setLocale($locale);
            $fixture = $this->paymentFixture();
            $payment = app(TeamSettlementPaymentService::class)->submitPayment($fixture['settlement'], '40', $fixture['member'], $this->paymentInput($fixture));
            $this->assertSame($locale === 'vi' ? $fixture['member']->name.' thanh toán khoản quyết toán' : $fixture['member']->name.' settlement payment', $payment->teamTransaction->name);
            $this->assertSame($locale === 'vi' ? 'Thanh toán '.$fixture['team']->name : 'Payment to '.$fixture['team']->name, $payment->personalTransaction->name);
            $this->assertSame($fixture['teamIncomeSubCategory']->id, $payment->teamTransaction->sub_category_id);
            $this->assertSame($fixture['personalExpenseSubCategory']->id, $payment->personalTransaction->sub_category_id);
            foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
                $this->assertNull($leg->global_sub_category_id);
                $this->assertNull($leg->project_sub_category_id);
            }
        }
    }

    public function test_personal_payment_without_reviewer_returns_form_error(): void
    {
        $f = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $f['team']->id, 'default_contribution_account_id' => $f['teamAccount']->id,
            'default_contribution_sub_category_id' => $f['teamIncomeSubCategory']->id, 'updated_by_user_id' => $f['owner']->id]);
        $f['owner']->update(['status' => 'inactive']);
        $this->actingAs($f['member'])->from('/personal/finance/team-payments')->post('/personal/finance/team-payments/'.$f['settlement']->id.'/payments', [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $f['personalAccount']->id,
            'personal_sub_category_id' => $f['personalExpenseSubCategory']->id, 'amount' => '40', 'paid_at' => '2026-08-02',
        ])->assertRedirect('/personal/finance/team-payments')->assertSessionHasErrors(['team']);
        $this->assertSame(0, $f['settlement']->payments()->count());
    }

    public function test_actual_refund_is_a_separate_personal_income_without_changing_the_payment(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->rejectPayment($payment, $f['owner'], 'Đã hoàn tiền');
        $category = Category::create(['created_by_user_id' => $f['member']->id, 'finance_scope_id' => $f['personalScope']->id,
            'name' => 'Hoàn tiền', 'type' => 'income']);
        $leaf = SubCategory::create(['created_by_user_id' => $f['member']->id, 'finance_scope_id' => $f['personalScope']->id,
            'category_id' => $category->id, 'name' => 'Hoàn từ Team']);
        $reference = 'TEAM-REFUND-'.$payment->id;
        $this->actingAs($f['member'])->post('/personal/finance/transactions', ['account_id' => $f['personalAccount']->id,
            'sub_category_id' => $leaf->id, 'type' => 'income', 'name' => 'Nhận tiền hoàn từ Team', 'amount' => '40',
            'transaction_date' => '2026-08-03', 'reference' => $reference])->assertRedirect()->assertSessionHasNoErrors();
        $refund = Transaction::query()->where('finance_scope_id', $f['personalScope']->id)->where('reference', $reference)->sole();
        $this->assertSame('income', $refund->type);
        $this->assertSame('settled', $refund->status);
        $this->assertFalse($refund->financeOperationLink()->exists());
        $this->assertSame('settled', $payment->fresh()->personalTransaction->status);
        $this->assertSame('rejected', $payment->fresh()->teamTransaction->status);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_payment_requires_an_independent_active_reviewer_with_category_access(): void
    {
        $f = $this->paymentFixture();
        $f['owner']->update(['status' => 'inactive']);
        $input = $this->paymentInput($f);
        $service = app(TeamSettlementPaymentService::class);
        try {
            $service->submitPayment($f['settlement'], '40', $f['member'], $input);
            $this->fail('A payment must have an independent active reviewer.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team', $error->errors());
        }
        $this->assertSame(0, $f['settlement']->payments()->count());
        $this->assertFalse(DB::table('finance_intent_claims')->where('public_key', $input['idempotency_key'])->exists());
        $reviewer = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $teams->addAcceptedMember($f['team'], $reviewer, 'team-treasurer');
        try {
            $service->submitPayment($f['settlement'], '40', $f['member'], $input);
            $this->fail('A reviewer must have access to the receiving category.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team', $error->errors());
        }
        RoleCategoryPermission::firstOrCreate(['role_id' => $teams->roleForKey($f['team'], 'team-treasurer')->id,
            'category_id' => $f['teamIncomeSubCategory']->category_id]);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $input);
        $this->assertSame('pending_confirmation', $payment->status);
    }

    public function test_reviewer_can_confirm_existing_payment_after_debtor_leaves_team(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        FinanceScopeMember::query()->where('finance_scope_id', $f['team']->id)
            ->where('user_id', $f['member']->id)->update(['status' => 'left']);
        $confirmed = $service->confirmPayment($payment, $f['owner']);
        $this->assertSame('confirmed', $confirmed->status);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('settled', $confirmed->personalTransaction->status);
    }

    public function test_review_blocks_inconsistent_payment_leg_status(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        DB::table('transactions')->where('id', $payment->team_payment_transaction_id)->update(['status' => 'settled']);
        foreach (['confirm', 'reject'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['owner']) : $service->rejectPayment($payment, $f['owner'], 'Sai trạng thái');
                $this->fail('Inconsistent payment legs must not be reviewed.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('payment', $error->errors());
            }
            $this->assertSame('pending_confirmation', $payment->fresh()->status);
        }
    }

    public function test_submitter_cannot_review_own_payment_even_with_permission(): void
    {
        $f = $this->paymentFixture();
        $role = app(TeamScopeService::class)->roleForKey($f['team'], 'team-member');
        $role->givePermissionTo('teams.settlements.confirm');
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        foreach (['confirm', 'reject'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['member']) : $service->rejectPayment($payment, $f['member'], 'Lý do');
                $this->fail('The submitter must not review their own payment.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
    }

    public function test_review_replay_rechecks_active_reviewer(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $f['owner']->update(['status' => 'inactive']);
        try {
            $service->confirmPayment($payment, $f['owner']);
            $this->fail('An inactive reviewer must not replay the decision.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_adjustment_requires_manager_and_rejects_blank_reason(): void
    {
        $f = $this->paymentFixture();
        $service = app(AdjustClosedObligation::class);
        try {
            $service->handle($f['member'], $f['settlement'], '-10', 'Không có quyền', (string) Str::uuid());
            $this->fail('Member must not adjust a closed obligation.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-10', '  ', (string) Str::uuid());
            $this->fail('Adjustment requires a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
            $this->assertSame(__('lang.team_settlement_adjustment_reason_invalid'), $error->errors()['reason'][0]);
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-10', 'Miễn một phần', 'invalid-key');
            $this->fail('Adjustment requires a valid key.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('idempotency_key', $error->errors());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-0.001', 'Sai độ chính xác VND', (string) Str::uuid());
            $this->fail('VND adjustments must use whole units.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(0, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
    }

    public function test_confirm_keeps_pending_status_when_another_payment_waits(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $first = $service->submitPayment($f['settlement'], '20', $f['member'], $this->paymentInput($f));
        $service->submitPayment($f['settlement']->fresh(), '30', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($first, $f['owner']);
        $this->assertSame('20.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PENDING_CONFIRMATION, $f['settlement']->fresh()->status);
    }

    public function test_adjustment_is_idempotent_keeps_cash_and_respects_pending_reservations(): void
    {
        $f = $this->paymentFixture();
        $f['settlement']->update(['amount_paid' => '30.000']);
        app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '20', $f['member'], $this->paymentInput($f));
        $transactionsBefore = Transaction::query()->count();
        $service = app(AdjustClosedObligation::class);
        $key = (string) Str::uuid();
        $first = $service->handle($f['owner'], $f['settlement'], '-10.000', 'Miễn một phần', $key);
        $again = $service->handle($f['owner'], $f['settlement'], '-10', 'Miễn một phần', $key);
        $this->assertSame($first->id, $again->id);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('30.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame($transactionsBefore, Transaction::query()->count());
        $this->assertSame(1, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
        try {
            $service->handle($f['owner'], $f['settlement'], '-11', 'Miễn một phần', $key);
            $this->fail('Changed content must conflict.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-41', 'Vượt số còn lại', (string) Str::uuid());
            $this->fail('Adjustment must preserve paid and reserved amounts.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(1, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
        $this->assertSame($transactionsBefore, Transaction::query()->count());
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/settlements')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('settlements.0.adjustments.0.created_at', \Carbon\CarbonImmutable::parse($first->created_at, 'UTC')->toISOString()));
        $this->actingAs($f['member'])->get('/personal/finance/team-payments')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('obligations.0.amount_due', '100.000')
            ->where('obligations.0.amount_adjustment', '-10.000')
            ->where('obligations.0.amount_paid', '30.000')
            ->where('obligations.0.amount_pending', '20.000')
            ->where('obligations.0.amount_available', '40.000'));
    }

    public function test_review_requires_reason_and_replays_rejection_only_for_same_reason(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        try {
            $service->rejectPayment($payment, $f['owner'], '  ');
            $this->fail('Rejection requires a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
        }
        $first = $service->rejectPayment($payment, $f['owner'], ' Chưa nhận được tiền ');
        $again = $service->rejectPayment($payment, $f['owner'], 'Chưa nhận được tiền');
        $this->assertSame($first->id, $again->id);
        $this->assertSame('Chưa nhận được tiền', $again->rejection_reason);
        $this->assertSame('settled', $again->personalTransaction->status);
        $this->assertSame('rejected', $again->teamTransaction->status);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
        foreach (['confirm', 'different_reason'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['owner']) : $service->rejectPayment($payment, $f['owner'], 'Lý do khác');
                $this->fail('A different review intent must conflict.');
            } catch (ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_confirm_replay_is_idempotent_and_opposite_decision_conflicts(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $this->assertSame($payment->id, $service->confirmPayment($payment, $f['owner'])->id);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        foreach (['vi' => 'Khoản thanh toán đã được xử lý.', 'en' => 'This payment has already been processed.'] as $locale => $message) {
            app()->setLocale($locale);
            try {
                $service->rejectPayment($payment, $f['owner'], 'Không đồng ý');
                $this->fail('Opposite decision must conflict.');
            } catch (ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
                $this->assertSame($message, $error->getMessage());
            }
        }
    }

    public function test_settlement_paid_amount_conversion_preserves_large_decimal_value(): void
    {
        $service = app(TeamSettlementPaymentService::class);
        $method = new \ReflectionMethod($service, 'minorUnitsAllowZero');

        $this->assertSame(123456789012345670, $method->invoke($service, '123456789012345.670'));
    }

    public function test_settlement_rejects_amount_that_overflows_minor_units(): void
    {
        $service = app(TeamSettlementPaymentService::class);
        $method = new \ReflectionMethod($service, 'minorUnits');
        $this->expectException(ValidationException::class);
        $method->invoke($service, '9223372036854775.808', 'amount');
    }

    public function test_member_submit_creates_team_and_personal_transactions_without_marking_debt_paid(): void
    {
        $fixture = $this->paymentFixture();

        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $this->assertSame(TeamSettlementPayment::STATUS_PENDING_CONFIRMATION, $payment->status);
        $this->assertSame($fixture['member']->id, $payment->initiated_by_user_id);
        $this->assertSame('40.000', $payment->amount);

        $teamTransaction = $payment->teamTransaction;
        $personalTransaction = $payment->personalTransaction;

        $this->assertSame($fixture['team']->id, $teamTransaction->finance_scope_id);
        $this->assertSame('income', $teamTransaction->type);
        $this->assertSame('pending_confirmation', $teamTransaction->status);
        $this->assertSame('VND', $teamTransaction->currency_snapshot);
        $this->assertSame($fixture['teamAccount']->id, $teamTransaction->account_id);
        $this->assertSame($fixture['teamIncomeSubCategory']->id, $teamTransaction->sub_category_id);

        $this->assertSame($fixture['personalScope']->id, $personalTransaction->finance_scope_id);
        $this->assertSame('expense', $personalTransaction->type);
        $this->assertSame('settled', $personalTransaction->status);
        $this->assertSame('VND', $personalTransaction->currency_snapshot);
        $this->assertSame($fixture['personalAccount']->id, $personalTransaction->account_id);
        $this->assertSame($fixture['personalExpenseSubCategory']->id, $personalTransaction->sub_category_id);

        $settlement = $fixture['settlement']->fresh();
        $this->assertSame('0.000', $settlement->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PENDING_CONFIRMATION, $settlement->status);
    }

    public function test_payment_replay_returns_one_operation_and_two_immutable_legs(): void
    {
        $fixture = $this->paymentFixture();
        $input = [...$this->paymentInput($fixture), 'idempotency_key' => (string) Str::uuid()];
        $service = app(TeamSettlementPaymentService::class);
        $first = $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input);
        $again = $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input);
        $this->assertSame($first->id, $again->id);
        $this->assertNotNull($first->finance_operation_id);
        $this->assertSame('team_settlement_payment', $first->operation->type->value);
        $this->assertSame(['personal_outflow', 'team_inflow'], $first->operation->transactionLinks()->orderBy('role')
            ->get()->map(fn ($link): string => $link->role->value)->all());
        $this->assertSame(1, $fixture['settlement']->payments()->count());
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
    }

    public function test_former_member_can_submit_own_debt_from_personal_using_team_defaults(): void
    {
        $fixture = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $fixture['team']->id,
            'default_contribution_account_id' => $fixture['teamAccount']->id,
            'default_contribution_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'updated_by_user_id' => $fixture['owner']->id]);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id, 'paid_at' => '2026-08-02'];
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input, 'personal');
        $again = $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input, 'personal');
        $this->assertSame($payment->id, $again->id);
        $this->assertSame($fixture['teamAccount']->id, $payment->teamTransaction->account_id);
        $this->assertSame($fixture['teamIncomeSubCategory']->id, $payment->teamTransaction->sub_category_id);
        $this->assertSame('settled', $payment->personalTransaction->status);
        $this->assertSame(1, $fixture['settlement']->payments()->count());
    }

    public function test_former_member_can_pay_through_personal_http_but_not_pay_someone_elses_debt(): void
    {
        $fixture = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $fixture['team']->id,
            'default_contribution_account_id' => $fixture['teamAccount']->id,
            'default_contribution_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'updated_by_user_id' => $fixture['owner']->id]);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        $url = '/personal/finance/team-payments/'.$fixture['settlement']->id.'/payments';
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id, 'amount' => '40', 'paid_at' => '2026-08-02'];
        $this->actingAs($fixture['owner'])->postJson($url, $input)->assertNotFound();
        $this->actingAs($fixture['member'])->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $payment = $fixture['settlement']->payments()->sole();
        $this->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($payment->id, $fixture['settlement']->payments()->sole()->id);
        $this->assertSame('pending_confirmation', $payment->status);
        $this->assertSame('settled', $payment->personalTransaction->status);
    }

    public function test_payment_rejects_a_debt_currency_that_differs_from_source(): void
    {
        $fixture = $this->paymentFixture();
        $fixture['batch']->update(['currency' => 'USD']);
        try {
            app(TeamSettlementPaymentService::class)->submitPayment($fixture['settlement'], '40', $fixture['member'], $this->paymentInput($fixture));
            $this->fail('A debt with a different currency must not accept a payment.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(0, $fixture['settlement']->payments()->count());
    }

    public function test_team_replay_rechecks_membership_before_returning_existing_payment(): void
    {
        $fixture = $this->paymentFixture();
        $input = $this->paymentInput($fixture);
        $service = app(TeamSettlementPaymentService::class);
        $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        try {
            $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input);
            $this->fail('A former member cannot replay through the Team entry point.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('member', $error->errors());
        }
        $this->assertSame(1, $fixture['settlement']->payments()->count());
    }

    public function test_due_paid_and_pending_limit_the_next_payment_without_creating_an_invalid_intent(): void
    {
        $fixture = $this->paymentFixture();
        $split = $fixture['settlement']->splits()->sole();
        $split->transaction()->update(['amount' => '100000']);
        $split->update(['amount' => '100000']);
        $fixture['settlement']->update(['amount_due' => '100000', 'amount_paid' => '30000', 'status' => 'partial']);
        $service = app(TeamSettlementPaymentService::class);
        $service->submitPayment($fixture['settlement'], '20000', $fixture['member'], $this->paymentInput($fixture));
        $invalid = $this->paymentInput($fixture);
        try {
            $service->submitPayment($fixture['settlement']->fresh(), '50001', $fixture['member'], $invalid);
            $this->fail('A payment greater than the remaining available amount must fail.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(1, $fixture['settlement']->payments()->count());
        $this->assertDatabaseMissing('finance_intent_claims', ['initiated_by_user_id' => $fixture['member']->id, 'public_key' => $invalid['idempotency_key']]);
        $service->submitPayment($fixture['settlement']->fresh(), '50000', $fixture['member'], $this->paymentInput($fixture));
        $this->assertSame('30000.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame('70000.000', (string) BigDecimal::of($fixture['settlement']->payments()->sum('amount'))->toScale(3));
        $this->assertSame(2, $fixture['settlement']->payments()->count());
    }

    public function test_team_open_debt_without_personal_scope_can_stage_a_team_only_basis(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($f['team'], $member);
        $category = Category::create(['created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'name' => 'Team only expense', 'type' => 'expense']);
        RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($f['team'], 'team-owner')->id,
            'category_id' => $category->id]);
        $leaf = SubCategory::create(['created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'category_id' => $category->id, 'name' => 'Team only category']);
        $expense = Transaction::create(['created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Team only source', 'amount' => '20', 'transaction_date' => '2026-08-10']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $f['team']->id, 'period_start' => '2026-08-01',
            'period_end' => '2026-08-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $f['owner']->id, 'closed_at' => now()]);
        $debt = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $member->id, 'amount_due' => '20', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $debt->id,
            'created_by_user_id' => $f['owner']->id, 'amount' => '20', 'status' => 'included']);
        $this->assertFalse(\App\Models\FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $member->id)->exists());
        $run = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-team-only-old', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($debt->id, $f['team'], null, $run));
        $basis = DB::table('team_settlement_currency_bases')->where('id', $first)->first();
        $this->assertNull($basis->personal_scope_id);
        $this->assertNull($basis->personal_currency);
        $this->assertNull($basis->personal_remaining);
        $this->assertSame('20.000000000000000000', $basis->source_remaining);
        DB::table('migration_runs')->where('id', $run)->update(['status' => 'published']);
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-team-only-new', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $this->assertSame($next, DB::transaction(fn () => $writer->createNext($first, $nextRun)));
        $basis = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertEquals(0.8, $basis->team_remaining);
        $this->assertNull($basis->personal_scope_id);
        $this->assertSame('open', $debt->fresh()->status);
        $this->assertFalse(\App\Models\FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $member->id)->exists());
        app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        try {
            DB::transaction(fn () => $writer->createNext($first, $nextRun));
            $this->fail('A newly created Personal scope must invalidate the staged Team-only basis.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame(2, DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->count());
    }

    public function test_legacy_basis_carries_pending_reservations_without_counting_them_as_paid(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $second = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $run = DB::table('migration_runs')->insertGetId([
            'run_key' => 'legacy-basis-pending', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id,
            'started_by_user_id' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $id = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $run));
        $this->assertSame($id, DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $run)));
        $saved = DB::table('team_settlement_currency_bases')->where('id', $id)->first();
        $this->assertSame('100.000000000000000000', $saved->source_remaining);
        $allocation = DB::table('team_settlement_currency_allocations')->where('basis_id', $id)->where('payment_id', $payment->id)->first();
        $this->assertNotNull($allocation);
        $this->assertSame('0.000000000000000000', $allocation->source_paid_before);
        $this->assertSame('40.000000000000000000', $allocation->source_paid_after);
        $this->assertEquals(40, $allocation->team_amount);
        $this->assertEquals(40, $allocation->personal_amount);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        $this->assertSame(2, DB::table('team_settlement_currency_allocations')->where('basis_id', $id)->count());
        $other = DB::table('team_settlement_currency_allocations')->where('basis_id', $id)->where('payment_id', $second->id)->first();
        $this->assertSame('40.000000000000000000', $other->source_paid_before);
        $this->assertSame('60.000000000000000000', $other->source_paid_after);
        $this->assertEquals(20, $other->team_amount);
        DB::table('team_settlement_currency_allocations')->where('id', $other->id)->update(['team_amount' => '21']);
        try {
            DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $run));
            $this->fail('Altered pending reservation must invalidate replay.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_basis_transition_carries_reconciled_pending_payments_to_new_version(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $paymentService = app(TeamSettlementPaymentService::class);
        $firstPayment = $paymentService->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $secondPayment = $paymentService->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $firstRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-pending-before', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $firstRun));
        DB::table('migration_runs')->where('id', $firstRun)->update(['status' => 'published']);
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-pending-after', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $armed = true;
        $inserts = 0;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed, &$inserts): void {
            if ($armed && preg_match('/^insert into .?team_settlement_currency_allocations/i', $event->sql)
                && ++$inserts === 2) {
                throw new \RuntimeException('Injected reservation failure');
            }
        });
        try {
            DB::transaction(fn () => $writer->createNext($first, $nextRun));
            $this->fail('Injected failure must roll back the new basis and reservations.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected reservation failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame(1, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $this->assertSame(2, DB::table('team_settlement_currency_allocations')->where('basis_id', $first)->count());

        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $this->assertSame($next, DB::transaction(fn () => $writer->createNext($first, $nextRun)));
        $basis = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertSame('100.000000000000000000', $basis->source_remaining);
        $this->assertEquals(4, $basis->team_remaining);
        $this->assertEquals(100, $basis->personal_remaining);
        $allocations = DB::table('team_settlement_currency_allocations')->where('basis_id', $next)->orderBy('payment_id')->get()->keyBy('payment_id');
        $this->assertCount(2, $allocations);
        $this->assertEquals(1.6, $allocations[$firstPayment->id]->team_amount);
        $this->assertEquals(40, $allocations[$firstPayment->id]->personal_amount);
        $this->assertEquals(0.8, $allocations[$secondPayment->id]->team_amount);
        $this->assertEquals(20, $allocations[$secondPayment->id]->personal_amount);
        $this->assertSame('40.000000000000000000', $allocations[$secondPayment->id]->source_paid_before);
        $this->assertSame('60.000000000000000000', $allocations[$secondPayment->id]->source_paid_after);
        $this->assertSame('pending_confirmation', $firstPayment->fresh()->status);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('40.000', $firstPayment->teamTransaction->fresh()->amount); // Only a staged basis so far.

        // Simulate the prior engine's atomic publish in this fixture, then stage the other scope.
        DB::table('finance_scopes')->where('id', $f['team']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['teamAccount']->id)->update(['currency' => 'USD']);
        $sourceSplit = $f['settlement']->splits()->firstOrFail();
        DB::table('transactions')->where('id', $sourceSplit->transaction_id)->update(['amount' => '4', 'currency_snapshot' => 'USD']);
        DB::table('team_transaction_splits')->where('id', $sourceSplit->id)->update(['amount' => '4']);
        DB::table('team_settlement_batches')->where('id', $f['batch']->id)->update(['currency' => 'USD']);
        DB::table('team_member_settlements')->where('id', $f['settlement']->id)->update(['amount_due' => '4']);
        foreach ([[$firstPayment, '1.60'], [$secondPayment, '0.80']] as [$payment, $amount]) {
            DB::table('transactions')->where('id', $payment->team_payment_transaction_id)->update(['amount' => $amount, 'currency_snapshot' => 'USD']);
            DB::table('team_settlement_payments')->where('id', $payment->id)->update(['amount' => $amount]);
        }
        DB::table('migration_runs')->where('id', $nextRun)->update(['status' => 'published']);
        $personalRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-pending-personal', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['personalScope']->id, 'started_by_user_id' => $f['member']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $third = DB::transaction(fn () => $writer->createNext($next, $personalRun));
        $this->assertSame($third, DB::transaction(fn () => $writer->createNext($next, $personalRun)));
        $thirdBasis = DB::table('team_settlement_currency_bases')->where('id', $third)->first();
        $this->assertSame('100.000000000000000000', $thirdBasis->source_remaining);
        $this->assertSame('USD', $thirdBasis->personal_currency);
        $this->assertEquals(4, $thirdBasis->personal_remaining);
        $thirdAllocations = DB::table('team_settlement_currency_allocations')->where('basis_id', $third)->orderBy('payment_id')->get()->keyBy('payment_id');
        $this->assertCount(2, $thirdAllocations);
        $this->assertEquals(1.6, $thirdAllocations[$firstPayment->id]->team_amount);
        $this->assertEquals(1.6, $thirdAllocations[$firstPayment->id]->personal_amount);
        $this->assertEquals(0.8, $thirdAllocations[$secondPayment->id]->team_amount);
        $this->assertEquals(0.8, $thirdAllocations[$secondPayment->id]->personal_amount);
        $this->assertSame(3, DB::table('team_settlement_currency_allocations')->where('payment_id', $firstPayment->id)->count());
    }

    public function test_basis_transition_records_zero_rounded_team_reservation_without_fake_transaction(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->whereIn('id', [$f['team']->id, $f['personalScope']->id])->update(['currency_code' => 'USD']);
        DB::table('accounts')->whereIn('id', [$f['teamAccount']->id, $f['personalAccount']->id])->update(['currency' => 'USD']);
        $sourceSplit = $f['settlement']->splits()->firstOrFail();
        DB::table('transactions')->where('id', $sourceSplit->transaction_id)->update(['currency_snapshot' => 'USD']);
        DB::table('team_settlement_batches')->where('id', $f['batch']->id)->update(['currency' => 'USD']);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement']->fresh(), '0.01', $f['member'], $this->paymentInput($f));
        $oldRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-zero-old', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team']->fresh(), $f['personalScope']->fresh(), $oldRun));
        DB::table('migration_runs')->where('id', $oldRun)->update(['status' => 'published']);
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-zero-new', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'USD', 'to' => 'VND', 'rate' => '40'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $transactionCount = DB::table('transactions')->count();
        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $new = DB::table('team_settlement_currency_allocations')->where('basis_id', $next)->where('payment_id', $payment->id)->sole();
        $this->assertEquals(0, $new->team_amount);
        $this->assertEquals(0.01, $new->personal_amount);
        $this->assertSame('0.010000000000000000', $new->source_paid_after);
        $this->assertSame($transactionCount, DB::table('transactions')->count());
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        $this->assertSame('0.010', $payment->personalTransaction->fresh()->amount);
    }

    public function test_basis_transition_handles_pending_confirmed_after_baseline_was_recorded(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $a = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $b = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $firstRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-confirmed-after-old', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $firstRun));
        DB::table('migration_runs')->where('id', $firstRun)->update(['status' => 'published']);
        $service->confirmPayment($a, $f['owner']);
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-confirmed-after-new', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $row = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertSame('60.000000000000000000', $row->source_remaining);
        $this->assertEquals(2.4, $row->team_remaining);
        $this->assertEquals(60, $row->personal_remaining);
        $new = DB::table('team_settlement_currency_allocations')->where('basis_id', $next)->sole();
        $this->assertSame($b->id, (int) $new->payment_id);
        $this->assertEquals(0.8, $new->team_amount);
        $this->assertEquals(20, $new->personal_amount);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('pending_confirmation', $b->fresh()->status);
    }

    public function test_basis_transition_releases_rejected_reservation_without_erasing_personal_expense(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $a = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $b = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $firstRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-rejected-old', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $firstRun));
        DB::table('migration_runs')->where('id', $firstRun)->update(['status' => 'published']);
        $service->rejectPayment($a, $f['owner'], 'Not received');
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-rejected-new', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $row = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertSame('100.000000000000000000', $row->source_remaining);
        $this->assertEquals(4, $row->team_remaining);
        $new = DB::table('team_settlement_currency_allocations')->where('basis_id', $next)->sole();
        $this->assertSame($b->id, (int) $new->payment_id);
        $this->assertSame('0.000000000000000000', $new->source_paid_before);
        $this->assertEquals(0.8, $new->team_amount);
        $this->assertSame('settled', $a->personalTransaction->fresh()->status);
        $this->assertSame('40.000', $a->personalTransaction->fresh()->amount);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_legacy_currency_basis_persistence_rolls_back_and_replays_without_duplicates(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $runId = DB::table('migration_runs')->insertGetId([
            'run_key' => 'test-currency-basis-run', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id,
            'started_by_user_id' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        try {
            DB::transaction(function () use ($writer, $f, $runId): void {
                $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $runId);
                throw new \RuntimeException('Simulated failure');
            });
            $this->fail('Injected failure was not observed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure', $e->getMessage());
        }
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $id = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $runId));
        $repeat = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $runId));
        $this->assertSame($id, $repeat);
        $this->assertSame(1, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $saved = DB::table('team_settlement_currency_bases')->where('id', $id)->first();
        $this->assertSame('100.000000000000000000', $saved->source_remaining);
        $this->assertSame($f['settlement']->id, (int) $saved->settlement_id);
        $this->assertSame($f['owner']->id, (int) $saved->created_by_user_id);
        $this->assertCount(1, json_decode($saved->source_evidence, true, flags: JSON_THROW_ON_ERROR)['splits']);
        DB::table('team_settlement_currency_bases')->where('id', $id)->update(['team_remaining' => '99']);
        try {
            DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $runId));
            $this->fail('An altered prior basis must not be replayed.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        DB::table('migration_runs')->where('id', $runId)->update(['started_by_user_id' => $f['member']->id]);
        try {
            DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $runId));
            $this->fail('A member without authority must not create or replay a basis.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->assertSame(1, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        }
    }

    public function test_currency_basis_new_version_reconciles_confirmed_actual_payment(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $run = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-payment-first', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $run));
        DB::table('migration_runs')->where('id', $run)->update(['status' => 'published']);
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $this->assertDatabaseHas('team_settlement_currency_allocations', [
            'payment_id' => $payment->id, 'basis_id' => $first, 'team_amount' => '40', 'personal_amount' => '40',
        ]);
        $nextRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'basis-payment-next', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id, 'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $next = DB::transaction(fn () => $writer->createNext($first, $nextRun));
        $row = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertSame('60.000000000000000000', $row->source_remaining);
        $this->assertEquals(2.4, $row->team_remaining);
        $this->assertEquals(60, $row->personal_remaining);
        $this->assertSame([$payment->id], array_column(json_decode($row->source_evidence, true, flags: JSON_THROW_ON_ERROR)['payments'], 'id'));
        $this->assertSame($payment->id, (int) DB::table('team_settlement_currency_allocations')->where('basis_id', $first)->value('payment_id'));
        DB::table('transactions')->where('id', $payment->team_payment_transaction_id)->update(['amount' => '41']);
        try {
            DB::transaction(fn () => $writer->createNext($first, $nextRun));
            $this->fail('Changed payment legs must invalidate a basis replay.');
        } catch (ConflictHttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(2, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
    }

    public function test_currency_basis_new_version_retains_its_source_and_replays_once(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $firstRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'test-currency-basis-first', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id,
            'started_by_user_id' => $f['owner']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $writer = app(\App\Services\Scopes\TeamSettlementBasisWriter::class);
        $first = DB::transaction(fn () => $writer->createLegacy($f['settlement']->id, $f['team'], $f['personalScope'], $firstRun));
        DB::table('migration_runs')->where('id', $firstRun)->update(['status' => 'published']);
        $secondRun = DB::table('migration_runs')->insertGetId([
            'run_key' => 'test-currency-basis-second', 'run_type' => 'currency_change', 'status' => 'applying',
            'rule_version' => 'currency-1', 'scope_id' => $f['team']->id,
            'started_by_user_id' => $f['owner']->id,
            'options' => json_encode(['from' => 'VND', 'to' => 'USD', 'rate' => '0.04'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $next = DB::transaction(fn () => $writer->createNext($first, $secondRun));
        $repeat = DB::transaction(fn () => $writer->createNext($first, $secondRun));
        $this->assertSame($next, $repeat);
        $this->assertNotSame($first, $next);
        $saved = DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        $this->assertSame($first, (int) $saved->previous_basis_id);
        $this->assertSame(2, (int) $saved->version);
        $this->assertSame('VND', $saved->source_currency);
        $this->assertSame('100.000000000000000000', $saved->source_remaining);
        $this->assertSame('USD', $saved->team_currency);
        $this->assertEquals(4, $saved->team_remaining);
        $this->assertSame('VND', $saved->personal_currency);
        $this->assertEquals(100, $saved->personal_remaining);
        $this->assertSame(2, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $duplicate = (array) DB::table('team_settlement_currency_bases')->where('id', $next)->first();
        unset($duplicate['id']);
        $duplicate['version'] = 3;
        try {
            DB::table('team_settlement_currency_bases')->insert($duplicate);
            $this->fail('A basis cannot fork into competing successors.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(2, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        }
    }

    public function test_legacy_currency_basis_reconstructs_an_open_obligation_from_verified_sources(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $basis = app(\App\Services\Scopes\LegacyTeamSettlementBasis::class)->reconstruct(
            $f['settlement']->id, $f['team']->fresh(), $f['personalScope']->fresh()
        );
        $this->assertSame('VND', $basis['source_currency']);
        $this->assertSame('60.000000000000000000', $basis['source_remaining']);
        $this->assertSame('60.000', $basis['team_remaining']);
        $this->assertSame('60.000', $basis['personal_remaining']);
        $this->assertSame([$payment->id], array_column($basis['source_evidence']['payments'], 'id'));
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_legacy_currency_basis_rejects_wrong_personal_scope_and_unreconciled_sources(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $other = User::factory()->create(['status' => 'active']);
        $otherPersonal = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $basis = app(\App\Services\Scopes\LegacyTeamSettlementBasis::class);
        try {
            $basis->reconstruct($f['settlement']->id, $f['team']->fresh(), $otherPersonal);
            $this->fail('Another member’s Personal scope must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('currency', $e->errors());
        }
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        $unpriced = $basis->reconstruct($f['settlement']->id, $f['team']->fresh(), $f['personalScope']->fresh());
        $this->assertNull($unpriced['personal_remaining']);
        $this->assertSame('USD', $unpriced['personal_currency']);
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'VND']);
        DB::table('team_member_settlements')->where('id', $f['settlement']->id)->update(['amount_due' => '101']);
        try {
            $basis->reconstruct($f['settlement']->id, $f['team']->fresh(), $f['personalScope']->fresh());
            $this->fail('Unreconciled source must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('currency', $e->errors());
        }
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
    }

    public function test_currency_basis_schema_preserves_source_decimal_and_payment_identity(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $source = str_repeat('1', 70).'/3';
        $basisId = DB::table('team_settlement_currency_bases')->insertGetId([
            'settlement_id' => $f['settlement']->id, 'version' => 1,
            'team_scope_id' => $f['team']->id, 'personal_scope_id' => $f['personalScope']->id,
            'source_currency' => 'USD', 'source_remaining' => $source,
            'team_currency' => 'VND', 'team_remaining' => '3',
            'personal_currency' => 'USD', 'personal_remaining' => '0.12',
            'created_by_user_id' => $f['owner']->id, 'source_evidence' => json_encode(['payment_id' => $payment->id]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $allocation = [
            'payment_id' => $payment->id, 'basis_id' => $basisId, 'source_paid_before' => '0',
            'source_paid_after' => $source, 'team_amount' => '3', 'personal_amount' => '0.12',
            'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('team_settlement_currency_allocations')->insert($allocation);
        $this->assertSame($source, DB::table('team_settlement_currency_bases')->where('id', $basisId)->value('source_remaining'));
        $this->assertSame($source, DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)->value('source_paid_after'));
        try {
            DB::table('team_settlement_currency_allocations')->insert($allocation);
            $this->fail('A payment must not have two competing allocations.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(1, DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)->count());
        }
        $this->assertSame($f['settlement']->id, (int) DB::table('team_settlement_currency_bases')->where('id', $basisId)->value('settlement_id'));
        $duplicate = (array) DB::table('team_settlement_currency_bases')->where('id', $basisId)->first();
        unset($duplicate['id']);
        try {
            DB::table('team_settlement_currency_bases')->insert($duplicate);
            $this->fail('Settlement basis versions must be unique.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(1, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        }
        try {
            DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)->update(['basis_id' => PHP_INT_MAX]);
            $this->fail('An allocation cannot point to a nonexistent basis.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame($basisId, (int) DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)->value('basis_id'));
        }
        $successor = (array) DB::table('team_settlement_currency_bases')->where('id', $basisId)->first();
        unset($successor['id']);
        $successor['version'] = 2;
        $successor['previous_basis_id'] = $basisId;
        $nextBasis = DB::table('team_settlement_currency_bases')->insertGetId($successor);
        $allocation['basis_id'] = $nextBasis;
        DB::table('team_settlement_currency_allocations')->insert($allocation);
        $this->assertSame(2, DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)->count());
        $this->assertSame($source, DB::table('team_settlement_currency_allocations')
            ->where('payment_id', $payment->id)->where('basis_id', $nextBasis)->value('source_paid_after'));
    }

    public function test_currency_conversion_fixture_reconstructs_six_usd_still_open(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->whereIn('id', [$f['team']->id, $f['personalScope']->id])->update(['currency_code' => 'USD']);
        DB::table('accounts')->whereIn('id', [$f['teamAccount']->id, $f['personalAccount']->id])->update(['currency' => 'USD']);
        $split = $f['settlement']->splits()->firstOrFail();
        DB::table('transactions')->where('id', $split->transaction_id)->update(['amount' => '10', 'currency_snapshot' => 'USD']);
        DB::table('team_transaction_splits')->where('id', $split->id)->update(['amount' => '10']);
        DB::table('team_member_settlements')->where('id', $f['settlement']->id)->update(['amount_due' => '10']);
        DB::table('team_settlement_batches')->where('id', $f['batch']->id)->update(['currency' => 'USD']);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement']->fresh(), '4', $f['member'], $this->paymentInput($f));
        app(TeamSettlementPaymentService::class)->confirmPayment($payment, $f['owner']);
        $inspection = app(\App\Services\Scopes\TeamObligationCurrencyInspector::class)->inspect($f['team']->fresh(), 'USD');
        $this->assertTrue($inspection['valid']);

        $projection = app(\App\Services\Finance\TeamSplitCurrencyProjection::class)->project([[
            'id' => $split->id, 'transaction_id' => $split->transaction_id, 'settlement_id' => $f['settlement']->id,
            'amount' => '10.000', 'status' => 'included',
        ]], '25000', 'VND');
        $allocation = app(\App\Services\Finance\SettlementCurrencyAllocation::class)->allocate('10',
            $projection['settlement_effective_due'][$f['settlement']->id],
            [['id' => $payment->id, 'amount' => $payment->fresh()->amount, 'status' => 'confirmed']], 'VND');
        $this->assertSame('250000.000', $projection['settlement_due'][$f['settlement']->id]);
        $this->assertSame('100000.000', $allocation['paid']);
        $this->assertSame('150000.000', $allocation['remaining']);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('USD', $payment->personalTransaction->currency_snapshot);
    }

    public function test_zero_leg_migration_preserves_existing_sqlite_payment_and_foreign_keys(): void
    {
        if (DB::getDriverName() !== 'sqlite') $this->markTestSkipped('SQLite table reconstruction test.');
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $basisId = DB::table('team_settlement_currency_bases')->insertGetId([
            'settlement_id' => $f['settlement']->id, 'version' => 1,
            'team_scope_id' => $f['team']->id, 'personal_scope_id' => $f['personalScope']->id,
            'source_currency' => 'VND', 'source_remaining' => '100',
            'team_currency' => 'VND', 'team_remaining' => '100',
            'personal_currency' => 'VND', 'personal_remaining' => '100',
            'created_by_user_id' => $f['owner']->id, 'source_evidence' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\Schema::table('team_settlement_payments', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->unsignedBigInteger('team_payment_transaction_id')->nullable(false)->change();
            $table->unsignedBigInteger('personal_transaction_id')->nullable(false)->change();
        });
        $migration = require database_path('migrations/2026_12_24_000004_allow_absent_settlement_zero_leg.php');
        $migration->up();
        $this->assertDatabaseHas('team_settlement_payments', ['id' => $payment->id, 'status' => 'pending_confirmation']);
        DB::table('team_settlement_currency_allocations')->insert([
            'payment_id' => $payment->id, 'basis_id' => $basisId, 'source_paid_before' => '0',
            'source_paid_after' => '40', 'team_amount' => '40', 'personal_amount' => '40',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('team_settlement_currency_allocations', ['payment_id' => $payment->id, 'basis_id' => $basisId]);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));
        DB::table('team_settlement_payments')->where('id', $payment->id)->update(['team_payment_transaction_id' => null]);
        $this->assertNull($payment->fresh()->team_payment_transaction_id);
        try {
            $migration->up();
            $this->fail('Migration must refuse to rebuild a table referenced by allocation history.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('allocations already exist', $error->getMessage());
        }
        $this->assertDatabaseHas('team_settlement_currency_allocations', ['payment_id' => $payment->id, 'basis_id' => $basisId]);
        $this->assertCount(0, DB::select('PRAGMA foreign_key_check'));
    }

    public function test_nullable_zero_leg_schema_keeps_foreign_keys_and_review_fails_closed(): void
    {
        $columns = collect(\Illuminate\Support\Facades\Schema::getColumns('team_settlement_payments'))->keyBy('name');
        $this->assertTrue($columns['team_payment_transaction_id']['nullable']);
        $this->assertTrue($columns['personal_transaction_id']['nullable']);
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        foreach (['team_payment_transaction_id', 'personal_transaction_id'] as $field) {
            try {
                DB::table('team_settlement_payments')->where('id', $payment->id)->update([$field => PHP_INT_MAX]);
                $this->fail('A non-null leg must still refer to a transaction.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertNotNull($payment->fresh()->$field);
            }
            $original = $payment->fresh()->$field;
            DB::table('team_settlement_payments')->where('id', $payment->id)->update([$field => null]);
            $this->assertNull($payment->fresh()->$field);
            try {
                app(TeamSettlementPaymentService::class)->confirmPayment($payment->fresh(), $f['owner']);
                $this->fail('The existing review flow must not approve an unverified absent leg.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('payment', $e->errors());
            }
            $this->assertSame('pending_confirmation', $payment->fresh()->status);
            DB::table('team_settlement_payments')->where('id', $payment->id)->update([$field => $original]);
        }
    }

    public function test_currency_conversion_current_payment_rejects_different_scope_currencies(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        try {
            app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
            $this->fail('The current payment flow must reject different currencies.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('personal_account_id', $e->errors());
        }
        $this->assertSame(0, $f['settlement']->payments()->count());
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_currency_conversion_inspector_identifies_insufficient_settlement_evidence(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $inspector = app(\App\Services\Scopes\TeamObligationCurrencyInspector::class);
        $before = $inspector->inspect($f['team'], 'VND');
        $this->assertTrue($before['valid']);

        $otherBatch = TeamSettlementBatch::create([
            'finance_scope_id' => $f['team']->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'currency' => 'VND', 'status' => TeamSettlementBatch::STATUS_CLOSED,
            'closed_by_user_id' => $f['owner']->id, 'closed_at' => now(),
        ]);
        $unmatched = TeamMemberSettlement::create([
            'batch_id' => $otherBatch->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'amount_due' => '5',
            'amount_paid' => '0', 'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        $after = $inspector->inspect($f['team'], 'VND');
        $this->assertFalse($after['valid']);
        $this->assertCount(2, $after['evidence']['settlements']);
        $this->assertCount(1, collect($after['evidence']['splits'])->where('team_member_settlement_id', $f['settlement']->id));
        $this->assertCount(0, collect($after['evidence']['splits'])->where('team_member_settlement_id', $unmatched->id));
        $this->assertSame([$unmatched->id], collect($after['issues'])->pluck('settlement_id')->unique()->values()->all());
        $basis = app(\App\Services\Scopes\LegacyTeamSettlementBasis::class);
        $reconciled = $basis->reconstruct($f['settlement']->id, $f['team'], $f['personalScope']);
        $this->assertSame('100.000000000000000000', $reconciled['source_remaining']);
        try {
            $basis->reconstruct($unmatched->id, $f['team'], $f['personalScope']);
            $this->fail('Only the unmatched debt should require review.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('currency', $e->errors());
        }
        $preview = app(\App\Services\Scopes\CurrencyChangePreview::class)->inspect($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([$unmatched->id], collect($preview['obligation_issues'])->pluck('settlement_id')->unique()->values()->all());
        $this->assertContains('team_obligation_unreconciled', $preview['exceptions']);
    }

    public function test_personal_currency_preview_never_exposes_another_members_obligation_issue(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $other = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($f['team'], $other);
        $otherPersonal = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $batch = TeamSettlementBatch::create([
            'finance_scope_id' => $f['team']->id, 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'currency' => 'VND', 'status' => TeamSettlementBatch::STATUS_CLOSED,
            'closed_by_user_id' => $f['owner']->id, 'closed_at' => now(),
        ]);
        $unmatched = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $other->id, 'amount_due' => '5', 'amount_paid' => '0', 'status' => 'open']);
        $service = app(\App\Services\Scopes\CurrencyChangePreview::class);
        $own = $service->inspect($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $this->assertSame([], $own['obligation_issues']);
        $this->assertNotContains('team_obligation_unreconciled', $own['exceptions']);
        $theirs = $service->inspect($otherPersonal, $other, 'USD', '0.04');
        $this->assertSame([$unmatched->id], collect($theirs['obligation_issues'])->pluck('settlement_id')->unique()->values()->all());
        $team = $service->inspect($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([$unmatched->id], collect($team['obligation_issues'])->pluck('settlement_id')->unique()->values()->all());
        config(['finmanage.currency_change_enabled' => true]);
        $this->actingAs($f['member'])->postJson('/scope-settings/'.$f['personalScope']->id.'/currency/preview', ['currency' => 'USD', 'rate' => '0.04'])
            ->assertOk()->assertJsonPath('problem_settlement_ids', [])->assertJsonMissingPath('obligation_issues');
        $this->actingAs($other)->postJson('/scope-settings/'.$otherPersonal->id.'/currency/preview', ['currency' => 'USD', 'rate' => '0.04'])
            ->assertOk()->assertJsonPath('problem_settlement_ids', [$unmatched->id])->assertJsonMissingPath('obligation_issues');
        DB::table('team_member_settlements')->where('id', $unmatched->id)->update(['status' => 'paid', 'amount_paid' => '5']);
        $this->assertSame([], $service->inspect($f['personalScope']->fresh(), $f['member'], 'USD', '0.04')['obligation_issues']);
        $teamAfter = $service->inspect($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $teamAfter['obligation_issues']);
    }

    public function test_team_currency_change_payment_failure_rolls_back_both_ledgers_and_retries_once(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($confirmed, $f['owner']);
        $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^update .?team_settlement_payments/i', $event->sql)) {
                $armed = false;
                throw new \RuntimeException('Injected Team payment failure');
            }
        });
        try {
            $publisher->confirm($preview['preview_id'], $f['owner'], 'team-payment-rollback');
            $this->fail('Injected failure must roll back the complete conversion.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected Team payment failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('40.000', $confirmed->teamTransaction->fresh()->amount);
        $this->assertSame('40.000', $confirmed->personalTransaction->fresh()->amount);
        $this->assertSame('20.000', $pending->teamTransaction->fresh()->amount);
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'team-payment-rollback']);
        $result = $publisher->confirm($preview['preview_id'], $f['owner'], 'team-payment-rollback');
        $this->assertSame('USD', $result['currency']);
        $this->assertSame($result, $publisher->confirm($preview['preview_id'], $f['owner'], 'team-payment-rollback'));
        $this->assertSame('1.600', $confirmed->teamTransaction->fresh()->amount);
        $this->assertSame('40.000', $confirmed->personalTransaction->fresh()->amount);
    }

    public function test_team_currency_change_preserves_existing_payment_when_team_leg_rounds_to_zero(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->whereIn('id', [$f['team']->id, $f['personalScope']->id])->update(['currency_code' => 'USD']);
        DB::table('accounts')->whereIn('id', [$f['teamAccount']->id, $f['personalAccount']->id])->update(['currency' => 'USD']);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        DB::table('transactions')->where('id', $source->id)->update(['currency_snapshot' => 'USD']);
        DB::table('team_settlement_batches')->where('id', $f['batch']->id)->update(['currency' => 'USD']);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment($f['settlement']->fresh(), '0.01', $f['member'], $this->paymentInput($f));
        $teamLegId = $payment->team_payment_transaction_id;
        $personalLegId = $payment->personal_transaction_id;
        $beforeCount = DB::table('transactions')->count();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'VND', '40');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'team-zero-payment');
        $this->assertSame($beforeCount, DB::table('transactions')->count());
        $this->assertSame($teamLegId, $payment->fresh()->team_payment_transaction_id);
        $this->assertSame($personalLegId, $payment->fresh()->personal_transaction_id);
        $this->assertSame('0.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('VND', $payment->teamTransaction->fresh()->currency_snapshot);
        $this->assertSame('0.010', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('USD', $payment->personalTransaction->fresh()->currency_snapshot);
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->orderByDesc('version')->first();
        $allocation = DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)->where('payment_id', $payment->id)->sole();
        $this->assertEquals(0, $allocation->team_amount);
        $this->assertEquals(0.01, $allocation->personal_amount);
    }

    public function test_preview_blocks_unpriced_legacy_obligation_with_unverified_adjustment(): void
    {
        $f = $this->paymentFixture();
        $f['personalScope']->forceFill(['currency_code' => 'USD'])->save();
        app(AdjustClosedObligation::class)->handle($f['owner'], $f['settlement']->fresh(), '10', 'Legacy adjustment', (string) Str::uuid());
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertContains('team_obligation_unreconciled', $preview['exceptions']);
        $this->assertContains($f['settlement']->id, array_column($preview['obligation_issues'], 'settlement_id'));
    }

    public function test_team_conversion_keeps_unpriced_legacy_obligation_when_personal_currency_differs(): void
    {
        $f = $this->paymentFixture();
        $f['personalScope']->forceFill(['currency_code' => 'USD'])->save();
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'unpriced-legacy-team');
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $f['team']->fresh()->currency_code);
        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $this->assertEquals(4, $basis->team_remaining);
        $this->assertEquals(4, $basis->personal_remaining);
        $this->assertSame('open', $f['settlement']->fresh()->status);
    }

    public function test_team_currency_change_blocks_only_unreconciled_open_debt_then_succeeds_after_repair(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $f['team']->id,
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'currency' => 'VND',
            'status' => 'closed', 'closed_by_user_id' => $f['owner']->id, 'closed_at' => now()]);
        $bad = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'amount_due' => '5', 'amount_paid' => '0', 'status' => 'open']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([$bad->id], collect($preview['obligation_issues'])->pluck('settlement_id')->unique()->values()->all());
        $this->assertContains('team_obligation_unreconciled', $preview['exceptions']);
        config(['finmanage.currency_change_enabled' => true]);
        $this->actingAs($f['owner'])->postJson('/scope-settings/'.$f['team']->id.'/currency/preview', ['currency' => 'USD', 'rate' => '0.04'])
            ->assertOk()->assertJsonPath('problem_settlement_ids', [$bad->id])->assertJsonMissingPath('obligation_issues');
        $ownerRole = app(TeamScopeService::class)->roleForKey($f['team'], 'team-owner');
        $limited = \App\Models\Role::create(['finance_scope_id' => $f['team']->id, 'name' => 'preview-limited',
            'slug' => 'preview-limited-'.$f['team']->id, 'guard_name' => 'web']);
        $limited->givePermissionTo(['teams.update', 'transactions.view', 'accounts.view', 'budgets.view', 'goals.view']);
        Category::where('finance_scope_id', $f['team']->id)->get()->each(fn ($category) =>
            RoleCategoryPermission::firstOrCreate(['role_id' => $limited->id, 'category_id' => $category->id]));
        $provider = app(\App\Contracts\Auth\PermissionProvider::class);
        $provider->replaceRole($f['owner'], $f['team'], $limited->id);
        $this->actingAs($f['owner'])->postJson('/scope-settings/'.$f['team']->id.'/currency/preview', ['currency' => 'USD', 'rate' => '0.04'])
            ->assertOk()->assertJsonPath('problem_settlement_ids', null)->assertJsonMissingPath('obligation_issues');
        $provider->replaceRole($f['owner'], $f['team'], $ownerRole->id);
        try {
            $publisher->confirm($preview['preview_id'], $f['owner'], 'team-fix-bad-debt');
            $this->fail('An unmatched open debt must block the whole conversion.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('40.000', $payment->teamTransaction->fresh()->amount);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'team-fix-bad-debt']);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $expense = \App\Models\Transaction::create([
            'finance_scope_id' => $f['team']->id, 'created_by_user_id' => $f['owner']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Reconciled B', 'amount' => '5', 'transaction_date' => '2026-08-10',
        ]);
        \App\Models\TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'team_member_settlement_id' => $bad->id,
            'created_by_user_id' => $f['owner']->id, 'amount' => '5', 'status' => 'included']);
        $fixed = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $fixed['obligation_issues']);
        $publisher->confirm($fixed['preview_id'], $f['owner'], 'team-fix-bad-debt');
        $this->assertSame('USD', $f['team']->fresh()->currency_code);
        $this->assertSame('0.200', $bad->fresh()->amount_due);
        $this->assertSame('open', $bad->fresh()->status);
        $this->assertSame('2.400', \Brick\Math\BigDecimal::of($f['settlement']->fresh()->amount_due)
            ->minus($f['settlement']->fresh()->amount_paid)->toScale(3)->__toString());
        $this->assertSame('40.000', $payment->personalTransaction->fresh()->amount);
    }

    public function test_currency_change_keeps_paid_history_local_when_legacy_splits_do_not_reconcile(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '100', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $this->assertSame('paid', $f['settlement']->fresh()->status);
        $split = $f['settlement']->splits()->sole();
        $split->update(['amount' => '90']);
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'paid-legacy-team');
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('3.600', $split->fresh()->amount);
        $this->assertSame('4.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('100.000', $payment->personalTransaction->fresh()->amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'paid-legacy-personal');
        $this->assertSame('5.000', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('4.000', $payment->teamTransaction->fresh()->amount);
        $this->assertDatabaseMissing('team_settlement_currency_bases', ['settlement_id' => $f['settlement']->id]);
    }

    public function test_currency_change_handles_closed_legacy_totals_without_creating_payment_or_split(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $f['team']->id,
            'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'currency' => 'VND',
            'status' => 'closed', 'closed_by_user_id' => $f['owner']->id, 'closed_at' => now()]);
        $old = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'amount_due' => '5', 'amount_paid' => '4', 'status' => 'paid']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $invalid = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertContains('team_obligation_unreconciled', $invalid['exceptions']);
        $old->update(['amount_paid' => '5']);
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'paid-totals');
        $this->assertSame('0.200', $old->fresh()->amount_due);
        $this->assertSame('0.200', $old->fresh()->amount_paid);
        $this->assertSame('paid', $old->fresh()->status);
        $this->assertDatabaseMissing('team_settlement_payments', ['settlement_id' => $old->id]);
        $this->assertDatabaseMissing('team_transaction_splits', ['team_member_settlement_id' => $old->id]);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_due);
    }

    public function test_team_currency_change_preserves_confirmed_pending_and_rejected_payment_states(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($confirmed, $f['owner']);
        $rejected = $service->submitPayment($f['settlement']->fresh(), '10', $f['member'], $this->paymentInput($f));
        $service->rejectPayment($rejected, $f['owner'], 'Not received');
        $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $result = app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['owner'], 'team-payment-states-convert');
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('1.600', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('pending_confirmation', $f['settlement']->fresh()->status);
        foreach ([[$confirmed, 'confirmed', '1.600', '40.000', 'settled'],
            [$pending, 'pending_confirmation', '0.800', '20.000', 'pending_confirmation'],
            [$rejected, 'rejected', '0.400', '10.000', 'rejected']] as [$payment, $status, $teamAmount, $personalAmount, $teamStatus]) {
            $this->assertSame($status, $payment->fresh()->status);
            $this->assertSame($teamAmount, $payment->fresh()->amount);
            $this->assertSame($teamAmount, $payment->teamTransaction->fresh()->amount);
            $this->assertSame('USD', $payment->teamTransaction->fresh()->currency_snapshot);
            $this->assertSame($teamStatus, $payment->teamTransaction->fresh()->status);
            $this->assertSame($personalAmount, $payment->personalTransaction->fresh()->amount);
            $this->assertSame('VND', $payment->personalTransaction->fresh()->currency_snapshot);
            $this->assertSame('settled', $payment->personalTransaction->fresh()->status);
        }
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->orderByDesc('version')->first();
        $this->assertSame('60.000000000000000000', $basis->source_remaining);
        $this->assertEquals(2.4, $basis->team_remaining);
        $this->assertEquals(60, $basis->personal_remaining);
        $reserved = DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)->sole();
        $this->assertSame($pending->id, (int) $reserved->payment_id);
        $this->assertEquals(0.8, $reserved->team_amount);
        $this->assertEquals(20, $reserved->personal_amount);
    }

    public function test_personal_change_keeps_known_and_unpriced_components_distinct(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $addSplit = function (string $amount) use ($f, $source): void {
            $expense = \Tests\Support\LegacyCurrencyFixture::transaction([
                'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
                'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
                'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
                'name' => 'Mixed Personal split', 'amount' => $amount, 'transaction_date' => '2026-08-10',
            ]);
            TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $f['team']->id,
                'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
                'amount' => $amount, 'status' => 'pending']);
        };
        $addSplit('30');
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher->confirm($preview['preview_id'], $f['member'], 'mixed-personal-known');
        $addSplit('70');
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $service = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $service->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $settlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $this->assertNull(DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->first()->personal_remaining);
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '20000');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'mixed-personal-second');
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->orderByDesc('version')->first();
        $this->assertEquals(100, $basis->team_remaining);
        $this->assertEquals(24070, $basis->personal_remaining);
    }

    public function test_closing_mixed_known_and_unpriced_splits_preserves_known_personal_amount(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $addSplit = function (string $amount) use ($f, $source): void {
            $expense = \Tests\Support\LegacyCurrencyFixture::transaction([
                'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
                'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
                'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
                'name' => 'Mixed split', 'amount' => $amount, 'transaction_date' => '2026-08-10',
            ]);
            TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $f['team']->id,
                'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
                'amount' => $amount, 'status' => 'pending']);
        };
        $addSplit('30');
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher->confirm($preview['preview_id'], $f['member'], 'mixed-personal-first');
        $addSplit('70');
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $service = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $service->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $settlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $this->assertNull(DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->first()->personal_remaining);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'mixed-team-second');
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->orderByDesc('version')->first();
        $this->assertEquals(5, $basis->team_remaining);
        $this->assertEquals(4.7, $basis->personal_remaining);
    }

    public function test_mixed_obligation_preserves_known_personal_basis_and_uses_rate_for_new_split(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $add = function (string $amount) use ($f, $source): void {
            $expense = \Tests\Support\LegacyCurrencyFixture::transaction([
                'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
                'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
                'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
                'name' => 'Mixed obligation', 'amount' => $amount, 'transaction_date' => '2026-08-10',
            ]);
            TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $f['team']->id,
                'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
                'amount' => $amount, 'status' => 'pending']);
        };
        $add('30');
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $f['member'], 'p04c25a-mixed-personal');
        $add('70');
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $settlements = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $settlements->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $settlements->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $debt = $batch->memberSettlements()->sole();
        $input = [...$this->paymentInput($f), 'exchange_rate' => '10',
            'linked_settings_version' => $f['personalScope']->fresh()->settings_version];
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($debt, '50', $f['member'], $input);
        $this->assertSame('3.200', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('50.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('confirmed', $service->confirmPayment($payment, $f['owner'])->status);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports/settlements?date_from=2026-08-01')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('unavailable', false)->has('rows', 1)
                ->where('rows.0.currency', 'VND')->where('rows.0.due', '100.000')
                ->where('rows.0.paid', '50.000')->where('rows.0.remaining', '50.000'));
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $debt->fresh(), '20', 'Additional cost', (string) Str::uuid());
        app(\App\Modules\TeamFunds\Application\AdjustClosedObligation::class)
            ->handle($f['owner'], $debt->fresh(), '-10', 'Partial refund', (string) Str::uuid());
        $second = $service->submitPayment($debt->fresh(), '50', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '25',
                'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $this->assertSame('2.000', $second->personalTransaction->fresh()->amount);
        $service->confirmPayment($second, $f['owner']);
        $third = $service->submitPayment($debt->fresh(), '10', $f['member'],
            [...$this->paymentInput($f), 'exchange_rate' => '25',
                'linked_settings_version' => $f['personalScope']->fresh()->settings_version]);
        $this->assertSame('0.400', $third->personalTransaction->fresh()->amount);
        $service->confirmPayment($third, $f['owner']);
        $this->assertSame('paid', $debt->fresh()->status);
    }

    public function test_team_currency_change_aligns_a_closed_unpriced_obligation(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $f['settlement']->update(['status' => 'paid', 'amount_paid' => $f['settlement']->amount_due]);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unpriced closing split', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $service = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $service->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $settlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $original = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->first();
        $this->assertNull($original->personal_remaining);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['owner'], 'unpriced-closed-team-change'
        );
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $basis->team_currency);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(1.2, $basis->team_remaining);
        $this->assertEquals(1.2, $basis->personal_remaining);
    }

    public function test_new_unpriced_split_can_close_and_later_align_scope_currency(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $f['settlement']->update(['status' => 'paid', 'amount_paid' => $f['settlement']->amount_due]);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unpriced closing split', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $service = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $service->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $settlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->first();
        $this->assertEquals(30, $basis->team_remaining);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertNull($basis->personal_remaining);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['member'], 'unpriced-closed-personal-change'
        );
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->orderByDesc('version')->first();
        $this->assertSame('VND', $basis->personal_currency);
        $this->assertEquals(30, $basis->personal_remaining);
        $this->assertEquals(30, $basis->team_remaining);
    }

    public function test_team_currency_change_aligns_unpriced_split_with_personal_currency(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $f['settlement']->update(['status' => 'paid', 'amount_paid' => $f['settlement']->amount_due]);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unpriced Team split', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        $split = TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['owner'], 'new-split-unpriced-team-change'
        );
        $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $basis->team_currency);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(1.2, $basis->team_amount);
        $this->assertEquals(1.2, $basis->personal_amount);
        $this->assertNull(json_decode($basis->source_evidence, true)['personal_before']);
    }

    public function test_scope_change_does_not_block_new_team_split_without_a_payment_rate(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->where('id', $f['personalScope']->id)->update(['currency_code' => 'USD']);
        DB::table('accounts')->where('id', $f['personalAccount']->id)->update(['currency' => 'USD']);
        $f['settlement']->update(['status' => 'paid', 'amount_paid' => $f['settlement']->amount_due]);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unpriced new split', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        $split = TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['member'], 'new-split-unpriced-change'
        );
        $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
        $this->assertSame('VND', $basis->team_currency);
        $this->assertSame('VND', $basis->personal_currency);
        $this->assertEquals(30, $basis->team_amount);
        $this->assertEquals(30, $basis->personal_amount);
    }

    public function test_personal_currency_change_rejects_team_owner_access_and_confirmation(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        try {
            $registry->create($f['personalScope']->fresh(), $f['owner'], 'USD', '0.04');
            $this->fail('Team ownership must not grant access to another Personal scope.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        }
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        try {
            app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
                $preview['preview_id'], $f['owner'], 'team-owner-personal-denied'
            );
            $this->fail('A preview belongs only to the Personal owner.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'team-owner-personal-denied']);
        }
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
    }

    public function test_pending_split_conversion_never_publishes_inexact_basis_amounts(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Large split', 'amount' => '100000000000000', 'transaction_date' => '2026-08-10',
        ]);
        $split = TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '100000000000000', 'status' => 'pending']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.9999999999999999');
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        if (DB::getDriverName() === 'sqlite') {
            try {
                $publisher->confirm($preview['preview_id'], $f['member'], 'large-split-sqlite');
                $this->fail('An inexact obligation basis must never be published.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('amount', $error->errors());
                $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
                $this->assertSame(0, DB::table('team_split_currency_bases')->where('split_id', $split->id)->count());
            }
        } else {
            $publisher->confirm($preview['preview_id'], $f['member'], 'large-split-mysql');
            $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
            $this->assertSame('99999999999999.990', $basis->personal_amount);
        }
    }

    public function test_mysql_closing_converted_split_fences_personal_writer(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            throw new \RuntimeException('Wrong test database.');
        }
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Concurrent source', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['member'], 'close-fence-personal-'.Str::uuid()
        );
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        DB::commit();
        DB::beginTransaction();
        $service = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $service->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        config(['database.connections.close_split_writer' => $config]);
        $other = DB::connection('close_split_writer');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $f['personalScope']->id)->lockForUpdate()->first();
        try {
            $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
            $this->fail('Closing must wait for the Personal writer.');
        } catch (\Illuminate\Database\DeadlockException $error) {
            $cause = $error->getPrevious();
            $this->assertInstanceOf(\Illuminate\Database\QueryException::class, $cause);
            $this->assertSame(1205, (int) $cause->errorInfo[1]);
        } finally {
            $other->rollBack();
        }
        $this->assertSame(0, $f['team']->teamSettlementBatches()->whereDate('period_start', '2026-08-01')->count());
        $blocked = false;
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed, &$blocked, $other, $f): void {
            if (! $armed || ! preg_match('/^insert into .?team_settlement_batches/i', $event->sql)) return;
            $armed = false;
            try {
                $other->table('finance_scopes')->where('id', $f['personalScope']->id)->increment('data_revision');
            } catch (\Illuminate\Database\QueryException $error) {
                if ((int) $error->errorInfo[1] !== 1205) throw $error;
                $blocked = true;
            }
        });
        $batch = $service->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $settlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->first();
        $this->assertTrue($blocked);
        $this->assertEquals(30, $basis->team_remaining);
        $this->assertEquals(1.2, $basis->personal_remaining);
    }

    public function test_team_then_personal_converts_reconciled_unsettled_split(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unsettled source', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        $split = TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'team-pending-split-first');
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'personal-pending-split-second');
        $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $basis->team_currency);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(1.2, $basis->team_amount);
        $this->assertEquals(1.5, $basis->personal_amount);
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $f['settlement']->splits()->firstOrFail()->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $settlements = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $settlements->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $settlements->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $newSettlement = $batch->memberSettlements()->where('member_user_id', $f['member']->id)->sole();
        $closedBasis = DB::table('team_settlement_currency_bases')->where('settlement_id', $newSettlement->id)
            ->orderByDesc('version')->first();
        $this->assertNotNull($closedBasis);
        $this->assertEquals(1.2, $closedBasis->team_remaining);
        $this->assertEquals(1.5, $closedBasis->personal_remaining);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '20000');
        $this->assertSame([], $preview['exceptions']);
        DB::table('team_split_currency_bases')->where('id', $basis->id)->update(['personal_amount' => '1.6']);
        try {
            $publisher->confirm($preview['preview_id'], $f['member'], 'personal-after-split-close');
            $this->fail('The closed settlement must reject tampered split basis evidence.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'personal-after-split-close']);
        DB::table('team_split_currency_bases')->where('id', $basis->id)->update(['personal_amount' => '1.5']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'personal-after-split-close');
        $next = DB::table('team_settlement_currency_bases')->where('settlement_id', $newSettlement->id)
            ->orderByDesc('version')->first();
        $this->assertSame('VND', $next->personal_currency);
        $this->assertEquals(30000, $next->personal_remaining);
        $this->assertEquals(1.2, $next->team_remaining);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'VND', '20000');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['owner'], 'team-after-split-close');
        $next = DB::table('team_settlement_currency_bases')->where('settlement_id', $newSettlement->id)
            ->orderByDesc('version')->first();
        $this->assertEquals(24000, $next->team_remaining);
        $this->assertEquals(30000, $next->personal_remaining);
    }

    public function test_personal_currency_change_allows_a_reconciled_unsettled_team_split(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Unsettled source', 'amount' => '30', 'transaction_date' => '2026-08-10',
        ]);
        $split = TeamTransactionSplit::create(['transaction_id' => $extra->id, 'finance_scope_id' => $f['team']->id,
            'member_user_id' => $f['member']->id, 'created_by_user_id' => $f['owner']->id,
            'amount' => '30', 'status' => 'pending']);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $basisInserts = 0;
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$basisInserts, &$armed): void {
            if ($armed && preg_match('/^insert into .?team_split_currency_bases/i', $event->sql) && ++$basisInserts === 2) {
                $armed = false;
                throw new \RuntimeException('Injected pending split failure');
            }
        });
        try {
            $publisher->confirm($preview['preview_id'], $f['member'], 'personal-pending-split');
            $this->fail('Partial split-basis writes must roll back.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected pending split failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame(0, DB::table('team_split_currency_bases')->where('split_id', $split->id)->count());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'personal-pending-split']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'personal-pending-split');
        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('30.000', $split->fresh()->amount);
        $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
        $this->assertSame('VND', $basis->team_currency);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(30, $basis->team_amount);
        $this->assertEquals(1.2, $basis->personal_amount);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSplitCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['owner'], 'team-pending-split-after-personal'
        );
        $basis = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $basis->team_currency);
        $this->assertEquals(1.5, $basis->team_amount);
        $this->assertEquals(1.2, $basis->personal_amount);
        $service = app(\App\Services\Teams\TeamTransactionSplitService::class);
        $input = ['enabled' => true, 'mode' => 'equal', 'participant_ids' => [$f['member']->id]];
        $same = $service->replaceSplits($extra->fresh(), $input, $f['owner'])->sole();
        $this->assertTrue($split->is($same));
        $this->assertSame('1.500', $same->amount);
        $this->assertSame(1, (int) $same->currency_generation);
        $history = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderBy('version');
        $original = $history->get()->toArray();
        $both = $input;
        $both['participant_ids'][] = $f['owner']->id;
        $service->replaceSplits($extra->fresh(), $both, $f['owner']);
        $this->assertSame('0.750', $split->fresh()->amount);
        $this->assertSame(2, (int) $split->fresh()->currency_generation);
        $service->replaceSplits($extra->fresh(), [...$input, 'participant_ids' => [$f['owner']->id]], $f['owner']);
        $this->assertSame([$f['owner']->id], $extra->teamSplits()->pluck('member_user_id')->all());
        $service->replaceSplits($extra->fresh(), $input, $f['owner']);
        $this->assertSame(3, (int) $split->fresh()->currency_generation);
        $service->replaceSplits($extra->fresh(), ['enabled' => false], $f['owner']);
        $this->assertCount(0, $extra->teamSplits()->get());
        $again = $service->replaceSplits($extra->fresh(), $input, $f['owner'])->sole();
        $this->assertSame(4, (int) $again->currency_generation);
        $this->assertTrue($split->is($again));
        $this->assertEquals($original, $history->get()->toArray());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'VND', '20000');
        $publisher->confirm($preview['preview_id'], $f['owner'], 'team-new-split-generation');
        $latest = $history->get()->last();
        $this->assertSame(4, (int) $latest->currency_generation);
        $this->assertEquals(1.5, $latest->personal_amount);
        $this->assertEquals(30000, $latest->team_amount);
        $this->assertNull($history->get()->get(count($original))->previous_basis_id);
    }

    public function test_unsettled_revision_rollback_and_reactivation_after_cutoff_cannot_reuse_old_personal_value(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        $extra = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $f['owner']->id, 'finance_scope_id' => $f['team']->id,
            'account_id' => $f['teamAccount']->id, 'sub_category_id' => $source->sub_category_id,
            'global_sub_category_id' => $source->sub_category_id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Reinstated expense', 'amount' => '30', 'transaction_date' => '2026-07-10',
        ]);
        $service = app(\App\Services\Teams\TeamTransactionSplitService::class);
        $input = ['enabled' => true, 'mode' => 'equal', 'participant_ids' => [$f['member']->id]];
        $split = $service->replaceSplits($extra, $input, $f['owner'])->sole();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher->confirm($preview['preview_id'], $f['member'], 'personal-before-disable');
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '25000');
        $history = DB::table('team_split_currency_bases')->where('split_id', $split->id)->orderBy('version');
        $original = $history->get()->toArray();
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^insert into .?team_transaction_split_revisions/i', $event->sql)) {
                $armed = false;
                throw new \RuntimeException('Split history interrupted');
            }
        });
        try {
            $service->replaceSplits($extra, ['enabled' => false], $f['owner']);
            $this->fail('Interrupted replacement must roll back.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Split history interrupted', $e->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('pending', $split->fresh()->status);
        $this->assertSame(1, $extra->teamSplitRevisions()->count());
        $service->waive($split->fresh(), $f['owner'], 'Waiver');
        $service->replaceSplits($extra, $input, $f['owner']);
        $service->voidPendingSplits($extra, $f['owner']);
        $this->assertSame('voided', $split->fresh()->status);
        $service->replaceSplits($extra, ['enabled' => false], $f['owner']);
        $metadata = $f['team']->fresh()->metadata ?? [];
        $metadata['settlement_batches'][(string) $f['batch']->id] = [
            'cutoff_split_id' => $split->id, 'preview_digest' => 'fixture',
        ];
        $f['team']->fresh()->update(['metadata' => $metadata]);
        $service->replaceSplits($extra, $input, $f['owner']);
        try {
            $publisher->confirm($preview['preview_id'], $f['member'], 'stale-generation');
            $this->fail('Replacement must invalidate the earlier Personal preview.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $settlements = app(\App\Services\Teams\TeamSettlementService::class);
        $period = $settlements->preview($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner']);
        $batch = $settlements->closeBatch($f['team']->fresh(), '2026-08-01', '2026-08-31', $f['owner'], $period['token']);
        $closed = DB::table('team_settlement_currency_bases')->where('settlement_id', $batch->memberSettlements()->sole()->id)->sole();
        $entry = json_decode($closed->source_evidence, true, flags: JSON_THROW_ON_ERROR)['splits'][0];
        $this->assertNull($closed->personal_remaining);
        $this->assertNull($entry['basis_id']);
        $this->assertSame(3, $entry['currency_generation']);
        $this->assertEquals($original, $history->get()->toArray());
        $this->assertTrue(app(\App\Services\Scopes\TeamSplitSettlementBasis::class)->validOrigin($closed));
        $this->expectException(ValidationException::class);
        $service->replaceSplits($extra, ['enabled' => false], $f['owner']);
    }

    public function test_mysql_linked_payment_conversion_fences_both_scopes_from_concurrent_writers(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            throw new \RuntimeException('Wrong test database.');
        }
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $f['settlement'], '40', $f['member'], $this->paymentInput($f)
        );
        // Commit only this new test fixture so the independent connection can see it.
        DB::commit();
        DB::beginTransaction();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        config(['database.connections.payment_conversion_writer' => $config]);
        $other = DB::connection('payment_conversion_writer');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = [];
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed, &$blocked, $other, $f): void {
            if (! $armed || ! preg_match('/^update .?transactions/i', $event->sql)) return;
            $armed = false;
            foreach (['team' => $f['team']->id, 'personal' => $f['personalScope']->id] as $side => $id) {
                try {
                    $other->table('finance_scopes')->where('id', $id)->increment('data_revision');
                    $blocked[$side] = false;
                } catch (\Illuminate\Database\QueryException $error) {
                    if ((int) $error->errorInfo[1] !== 1205) throw $error;
                    $blocked[$side] = true;
                }
            }
        });
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['owner'], 'payment-fence-'.Str::uuid()
        );
        $this->assertSame(['team' => true, 'personal' => true], $blocked);
        $this->assertSame('USD', $f['team']->fresh()->currency_code);
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('1.600', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('40.000', $payment->personalTransaction->fresh()->amount);
    }

    public function test_both_sides_preserve_existing_payment_when_its_legs_round_to_zero(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        DB::table('finance_scopes')->whereIn('id', [$f['team']->id, $f['personalScope']->id])->update(['currency_code' => 'USD']);
        DB::table('accounts')->whereIn('id', [$f['teamAccount']->id, $f['personalAccount']->id])->update(['currency' => 'USD']);
        $source = $f['settlement']->splits()->firstOrFail()->transaction;
        DB::table('transactions')->where('id', $source->id)->update(['currency_snapshot' => 'USD']);
        DB::table('team_settlement_batches')->where('id', $f['batch']->id)->update(['currency' => 'USD']);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $f['settlement']->fresh(), '0.01', $f['member'], $this->paymentInput($f)
        );
        $count = DB::table('transactions')->count();
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'VND', '40');
        $publisher->confirm($preview['preview_id'], $f['owner'], 'zero-team-before-personal');
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($f['personalScope']->fresh(), $f['member'], 'VND', '40');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $f['member'], 'zero-personal-after-team');
        $this->assertSame($count, DB::table('transactions')->count());
        $this->assertSame('0.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('0.000', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        app(TeamSettlementPaymentService::class)->confirmPayment($payment->fresh(), $f['owner']);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debt_summary_unavailable', false)
                ->where('debt_summary.currency', 'VND')->where('debt_summary.paid', '0.000'));
    }

    public function test_personal_currency_change_with_payments_rolls_back_on_failure_and_retries_once(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $f['settlement'], '40', $f['member'], $this->paymentInput($f)
        );
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^update .?transactions/i', $event->sql)) {
                $armed = false;
                throw new \RuntimeException('Injected Personal ledger failure');
            }
        });
        try {
            $publisher->confirm($preview['preview_id'], $f['member'], 'personal-payment-rollback');
            $this->fail('The injected failure must roll back all changes.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected Personal ledger failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('40.000', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('40.000', $payment->teamTransaction->fresh()->amount);
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->count());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'personal-payment-rollback']);
        $result = $publisher->confirm($preview['preview_id'], $f['member'], 'personal-payment-rollback');
        $this->assertSame('USD', $result['currency']);
        $this->assertSame($result, $publisher->confirm($preview['preview_id'], $f['member'], 'personal-payment-rollback'));
        $this->assertSame('1.600', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('40.000', $payment->teamTransaction->fresh()->amount);
    }

    public function test_converted_payment_proof_rejects_tampered_personal_leg_and_pending_allocation(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($confirmed, $f['owner']);
        $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $personalPreview = $registry->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.05');
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $personalPreview['preview_id'], $f['member'], 'personal-tamper-proof'
        );
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        DB::table('transactions')->where('id', $confirmed->personal_transaction_id)->update(['amount' => '2.10']);
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertContains('team_obligation_unreconciled', $preview['exceptions']);
        DB::table('transactions')->where('id', $confirmed->personal_transaction_id)->update(['amount' => '2']);
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)
            ->orderByDesc('version')->first();
        DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)
            ->where('payment_id', $pending->id)->update(['personal_amount' => '1.10']);
        $preview = $registry->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertContains('team_obligation_unreconciled', $preview['exceptions']);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
    }

    public function test_payment_obligation_can_convert_personal_and_team_in_either_order(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        foreach ([['personal', 'team'], ['team', 'personal']] as $order) {
            $f = $this->paymentFixture();
            $service = app(TeamSettlementPaymentService::class);
            $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
            $service->confirmPayment($confirmed, $f['owner']);
            $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
            foreach ($order as $side) {
                $scope = $side === 'team' ? $f['team'] : $f['personalScope'];
                $actor = $side === 'team' ? $f['owner'] : $f['member'];
                $engine = $side === 'team' ? new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine()
                    : new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine();
                $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class, $engine);
                $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
                    ->create($scope->fresh(), $actor, 'USD', $side === 'team' ? '0.04' : '0.05');
                $this->assertSame([], $preview['exceptions'], implode(' then ', $order).' / '.$side);
                app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
                    $preview['preview_id'], $actor, 'two-paid-sides-'.$f['settlement']->id.'-'.$side
                );
            }
            $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)
                ->orderByDesc('version')->first();
            $this->assertEquals(2.4, $basis->team_remaining);
            $this->assertEquals(3, $basis->personal_remaining);
            $this->assertSame('1.600', $confirmed->teamTransaction->fresh()->amount);
            $this->assertSame('2.000', $confirmed->personalTransaction->fresh()->amount);
            $this->assertSame('0.800', $pending->teamTransaction->fresh()->amount);
            $this->assertSame('1.000', $pending->personalTransaction->fresh()->amount);
        }
    }

    public function test_personal_currency_change_preserves_team_payment_legs_and_debt(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($confirmed, $f['owner']);
        $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
            $preview['preview_id'], $f['member'], 'personal-payment-convert'
        );
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('40.000', $confirmed->teamTransaction->fresh()->amount);
        $this->assertSame('1.600', $confirmed->personalTransaction->fresh()->amount);
        $this->assertSame('20.000', $pending->teamTransaction->fresh()->amount);
        $this->assertSame('0.800', $pending->personalTransaction->fresh()->amount);
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)
            ->orderByDesc('version')->first();
        $this->assertEquals(60, $basis->team_remaining);
        $this->assertEquals(2.4, $basis->personal_remaining);
        $allocation = DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)
            ->where('payment_id', $pending->id)->first();
        $this->assertEquals(20, $allocation->team_amount);
        $this->assertEquals(0.8, $allocation->personal_amount);
        $this->actingAs($f['owner'])->get('/teams/'.$f['team']->code.'/reports/settlements')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('unavailable', false)->has('rows', 1)
                ->where('rows.0.currency', 'VND')->where('rows.0.due', '100.000')
                ->where('rows.0.paid', '40.000')->where('rows.0.remaining', '60.000'));
    }

    public function test_open_obligation_can_convert_personal_and_team_in_either_order(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        foreach ([['personal', 'team'], ['team', 'personal']] as $order) {
            $f = $this->paymentFixture();
            foreach ($order as $side) {
                $scope = $side === 'team' ? $f['team'] : $f['personalScope'];
                $actor = $side === 'team' ? $f['owner'] : $f['member'];
                $engine = $side === 'team' ? new \App\Services\Scopes\TeamSplitCurrencyChangeEngine()
                    : new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine();
                $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class, $engine);
                $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
                    ->create($scope->fresh(), $actor, 'USD', $side === 'team' ? '0.04' : '0.05');
                $this->assertSame([], $preview['exceptions']);
                app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm(
                    $preview['preview_id'], $actor, 'two-sides-'.$f['settlement']->id.'-'.$side
                );
            }
            $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)
                ->orderByDesc('version')->first();
            $this->assertSame('USD', $basis->team_currency);
            $this->assertSame('USD', $basis->personal_currency);
            $this->assertEquals(4, $basis->team_remaining);
            $this->assertEquals(5, $basis->personal_remaining);
            $this->assertSame('4.000', $f['settlement']->fresh()->amount_due);
        }
    }

    public function test_personal_currency_change_converts_reconciled_open_debt_without_changing_team(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $teamRevision = (int) $f['team']->fresh()->data_revision;
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['personalScope']->fresh(), $f['member'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $result = $publisher->confirm($preview['preview_id'], $f['member'], 'personal-open-debt-convert');

        $this->assertSame('USD', $f['personalScope']->fresh()->currency_code);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame($teamRevision, (int) $f['team']->fresh()->data_revision);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)
            ->orderByDesc('version')->first();
        $this->assertSame('VND', $basis->team_currency);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(100, $basis->team_remaining);
        $this->assertEquals(4, $basis->personal_remaining);
        $this->assertSame($result, $publisher->confirm($preview['preview_id'], $f['member'], 'personal-open-debt-convert'));
    }

    public function test_team_currency_preview_rejects_unrecognized_operation_link(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $f['settlement'], '40', $f['member'], $this->paymentInput($f)
        );
        $expenseId = $f['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('finance_operation_transactions')->where('transaction_id', $payment->team_payment_transaction_id)
            ->update(['transaction_id' => $expenseId]);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());

        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)
            ->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');

        $this->assertContains('linked_financial_operations', $preview['exceptions']);
        $this->assertSame('VND', $f['team']->fresh()->currency_code);
        $this->assertSame('40.000', $payment->fresh()->amount);
    }

    public function test_team_currency_change_preserves_personal_leg_of_a_confirmed_payment(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $personalRevision = (int) $f['personalScope']->fresh()->data_revision;
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($f['team']->fresh(), $f['owner'], 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $result = $publisher->confirm($preview['preview_id'], $f['owner'], 'team-confirmed-payment-convert');
        $this->assertSame('USD', $f['team']->fresh()->currency_code);
        $this->assertSame('VND', $f['personalScope']->fresh()->currency_code);
        $this->assertSame($personalRevision, (int) $f['personalScope']->fresh()->data_revision);
        $this->assertSame('4.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('1.600', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('partial', $f['settlement']->fresh()->status);
        $this->assertSame('1.600', $payment->teamTransaction->fresh()->amount);
        $this->assertSame('USD', $payment->teamTransaction->fresh()->currency_snapshot);
        $this->assertSame('40.000', $payment->personalTransaction->fresh()->amount);
        $this->assertSame('VND', $payment->personalTransaction->fresh()->currency_snapshot);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $f['settlement']->id)->orderByDesc('version')->first();
        $this->assertSame('60.000000000000000000', $basis->source_remaining);
        $this->assertEquals(2.4, $basis->team_remaining);
        $this->assertEquals(60, $basis->personal_remaining);
        $this->assertSame($result, $publisher->confirm($preview['preview_id'], $f['owner'], 'team-confirmed-payment-convert'));
    }

    public function test_currency_projection_reconciles_actual_closed_period_and_payment_statuses(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $confirmed = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($confirmed, $f['owner']);
        $rejected = $service->submitPayment($f['settlement']->fresh(), '10', $f['member'], $this->paymentInput($f));
        $service->rejectPayment($rejected, $f['owner'], 'Not received');
        $pending = $service->submitPayment($f['settlement']->fresh(), '20', $f['member'], $this->paymentInput($f));

        $splits = $f['settlement']->splits()->get()->map(fn ($split): array => [
            'id' => $split->id, 'transaction_id' => $split->transaction_id,
            'settlement_id' => $split->team_member_settlement_id, 'amount' => $split->amount, 'status' => $split->status,
        ])->all();
        $projection = app(\App\Services\Finance\TeamSplitCurrencyProjection::class)->project($splits, '0.04', 'USD');
        $paymentRows = $f['settlement']->payments()->get()->map(fn ($payment): array => [
            'id' => $payment->id, 'amount' => $payment->amount, 'status' => $payment->status,
        ])->all();
        $allocation = app(\App\Services\Finance\SettlementCurrencyAllocation::class)->allocate(
            $f['settlement']->amount_due, $projection['settlement_effective_due'][$f['settlement']->id], $paymentRows, 'USD'
        );

        $this->assertSame('4.000', $projection['settlement_due'][$f['settlement']->id]);
        $this->assertSame([$confirmed->id => '1.600'], $allocation['payments']);
        $this->assertSame('1.600', $allocation['paid']);
        $this->assertSame('2.400', $allocation['remaining']);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertSame('pending_confirmation', $pending->fresh()->status);
    }

    public function test_team_owner_confirms_partial_then_remaining_payment_and_batch_becomes_settled(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);

        $partial = $service->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
        $service->confirmPayment($partial, $fixture['owner']);

        $this->assertSame(TeamSettlementPayment::STATUS_CONFIRMED, $partial->fresh()->status);
        $this->assertSame('confirmed', $partial->operation->fresh()->status->value);
        $this->assertSame('settled', $partial->teamTransaction->fresh()->status);
        $this->assertSame('40.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PARTIAL, $fixture['settlement']->fresh()->status);
        $this->assertSame(TeamSettlementBatch::STATUS_SETTLING, $fixture['batch']->fresh()->status);

        $remaining = $service->submitPayment(
            $fixture['settlement']->fresh(),
            '60.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
        $service->confirmPayment($remaining, $fixture['owner']);

        $this->assertSame('100.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PAID, $fixture['settlement']->fresh()->status);
        $this->assertSame(TeamSettlementBatch::STATUS_SETTLED, $fixture['batch']->fresh()->status);
    }

    public function test_only_the_settlement_member_can_submit_and_overpayment_including_pending_is_rejected(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);

        try {
            $service->submitPayment(
                $fixture['settlement'],
                '10.000',
                $fixture['owner'],
                $this->paymentInput($fixture),
            );
            $this->fail('Team owner must not submit a payment on behalf of the member.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('team_settlement_payments', 0);
        }

        $service->submitPayment(
            $fixture['settlement'],
            '70.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $this->expectException(ValidationException::class);

        $service->submitPayment(
            $fixture['settlement']->fresh(),
            '31.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
    }

    public function test_invalid_personal_dimension_rolls_back_both_transaction_sides(): void
    {
        $fixture = $this->paymentFixture();
        $otherUser = User::factory()->create();
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($otherUser);
        $foreignAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $otherUser->id,
            'finance_scope_id' => $otherScope->id,
            'name' => 'Foreign Wallet',
            'opening_balance' => '0.000',
        ]);
        $transactionCount = Transaction::query()->count();

        $this->expectException(ValidationException::class);

        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'],
                '40.000',
                $fixture['member'],
                [
                    ...$this->paymentInput($fixture),
                    'personal_account_id' => $foreignAccount->id,
                ],
            );
        } finally {
            $this->assertSame($transactionCount, Transaction::query()->count());
            $this->assertDatabaseCount('team_settlement_payments', 0);
            $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
        }
    }

    public function test_rejected_payment_keeps_personal_expense_and_rejects_team_leg_and_operation(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $service->rejectPayment($payment, $fixture['owner'], 'Chưa nhận được tiền.');

        $this->assertSame(TeamSettlementPayment::STATUS_REJECTED, $payment->fresh()->status);
        $this->assertSame('rejected', $payment->teamTransaction->fresh()->status);
        $this->assertSame('settled', $payment->personalTransaction->fresh()->status);
        $this->assertSame('rejected', $payment->operation->fresh()->status->value);
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_OPEN, $fixture['settlement']->fresh()->status);
    }

    public function test_confirm_uses_approved_adjustments_when_marking_debt_paid(): void
    {
        $fixture = $this->paymentFixture();
        DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $fixture['settlement']->id,
            'approved_by_user_id' => $fixture['owner']->id, 'amount' => '-10', 'reason' => 'Approved',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($fixture['settlement'], '90', $fixture['member'], $this->paymentInput($fixture));
        $service->confirmPayment($payment, $fixture['owner']);
        $this->assertSame('100.000', $fixture['settlement']->fresh()->amount_due);
        $this->assertSame('90.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PAID, $fixture['settlement']->fresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    public function test_payment_rejects_mixed_team_currency_before_creating_transactions(): void
    {
        $fixture = $this->paymentFixture();
        $fixture['team']->update(['currency_code' => null]); // Legacy mixed-currency data.
        \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $fixture['team']->id,
            'name' => 'Wrong USD', 'currency' => 'USD', 'opening_balance' => '0']);
        $before = Transaction::query()->whereIn('finance_scope_id', [$fixture['team']->id, $fixture['personalScope']->id])->count();
        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'], '10', $fixture['member'], $this->paymentInput($fixture),
            );
            $this->fail('Mixed Team currency must block settlement payment.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team_account_id', $error->errors());
        }
        $this->assertSame($before, Transaction::query()->whereIn('finance_scope_id', [$fixture['team']->id, $fixture['personalScope']->id])->count());
        $this->assertSame(0, $fixture['settlement']->payments()->count());
    }

    private function paymentFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Payment Team']);
        $teamService->addAcceptedMember($team, $member);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);

        $teamAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Bank',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $teamIncomeCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Đóng góp',
            'type' => 'income',
        ]);
        $teamIncomeSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamIncomeCategory->id,
            'name' => 'Thanh toán settlement',
        ]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamIncomeCategory->id]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamIncomeCategory->id]);
        $personalAccount = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Ví cá nhân',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $personalExpenseCategory = Category::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Hoạt động nhóm',
            'type' => 'expense',
        ]);
        $personalExpenseSubCategory = SubCategory::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'category_id' => $personalExpenseCategory->id,
            'name' => 'Thanh toán team',
        ]);
        $batch = TeamSettlementBatch::create([
            'finance_scope_id' => $team->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'currency' => 'VND',
            'status' => TeamSettlementBatch::STATUS_CLOSED,
            'closed_by_user_id' => $owner->id,
            'closed_at' => now(),
        ]);
        $settlement = TeamMemberSettlement::create([
            'batch_id' => $batch->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount_due' => '100.000',
            'amount_paid' => '0.000',
            'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        $expenseCategory = Category::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Settlement expense', 'type' => 'expense',
        ]);
        $expenseSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'category_id' => $expenseCategory->id, 'name' => 'Settlement source',
        ]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $expenseCategory->id]);
        $expense = \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $teamAccount->id,
            'sub_category_id' => $expenseSubCategory->id,
            'global_sub_category_id' => $expenseSubCategory->id,
            'type' => 'expense', 'status' => 'settled',
            'name' => 'Settlement source expense', 'amount' => '100',
            'transaction_date' => '2026-07-10',
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $expense->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'team_member_settlement_id' => $settlement->id,
            'created_by_user_id' => $owner->id,
            'amount' => '100', 'status' => 'included',
        ]);

        return compact(
            'owner',
            'member',
            'team',
            'personalScope',
            'teamAccount',
            'teamIncomeSubCategory',
            'personalAccount',
            'personalExpenseSubCategory',
            'batch',
            'settlement',
        );
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private function paymentInput(array $fixture): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'team_account_id' => $fixture['teamAccount']->id,
            'team_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id,
            'paid_at' => '2026-08-02',
            'note' => 'Thanh toán settlement tháng 7.',
        ];
    }
}
