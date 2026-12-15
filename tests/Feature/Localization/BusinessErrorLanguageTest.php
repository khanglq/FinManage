<?php

namespace Tests\Feature\Localization;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\FinanceScope;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Teams\TeamInvitationService;
use App\Services\Teams\TeamSettlementPaymentService;
use App\Services\Teams\TeamTransactionSplitService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class BusinessErrorLanguageTest extends TestCase
{
    public function test_common_validation_errors_are_localized(): void
    {
        app()->setLocale('vi');
        $validator = Validator::make(
            ['email' => 'invalid', 'amount' => '0', 'name' => str_repeat('x', 6)],
            ['email' => 'email', 'amount' => 'numeric|gt:0', 'name' => 'string|max:5'],
        );
        self::assertSame('Trường email phải là địa chỉ email hợp lệ.', $validator->errors()->first('email'));
        self::assertSame('Trường số tiền phải lớn hơn 0.', $validator->errors()->first('amount'));
        self::assertSame('Trường tên không được dài quá 5 ký tự.', $validator->errors()->first('name'));

        app()->setLocale('en');
        self::assertStringContainsString('valid email address', Validator::make(['email' => 'invalid'], ['email' => 'email'])->errors()->first('email'));
    }

    public function test_personal_workspace_name_follows_selected_language(): void
    {
        $middleware = app(HandleInertiaRequests::class);
        $scope = new FinanceScope;
        $scope->id = 25;
        $resolve = new ReflectionMethod($middleware, 'activeScopeContext');
        $available = new ReflectionMethod($middleware, 'availableScopesPayload');
        foreach (['vi' => 'Tài chính cá nhân', 'en' => 'Personal finance'] as $locale => $expected) {
            app()->setLocale($locale);
            $active = $resolve->invoke($middleware, Request::create('/personal/finance'), $scope, null, null, null, ['roles' => [], 'permissions' => []]);
            $payload = $available->invoke($middleware, $scope, $active, collect(), collect(), collect(), ['roles' => [], 'permissions' => []], null);
            self::assertSame($expected, $active['name']);
            self::assertSame($expected, $payload['groups']['personal'][0]['name']);
        }
    }

    public function test_invalid_project_and_team_invitations_follow_selected_language(): void
    {
        foreach (['vi' => 'Lời mời không còn hợp lệ.', 'en' => 'This invitation is no longer valid.'] as $locale => $expected) {
            app()->setLocale($locale);
            foreach ([ProjectInvitationService::class, TeamInvitationService::class] as $service) {
                try {
                    app($service)->resolve('');
                    self::fail('An empty invitation token must be rejected.');
                } catch (AuthorizationException $exception) {
                    self::assertSame($expected, $exception->getMessage());
                }
            }
        }
    }

    public function test_invalid_split_and_payment_amounts_follow_selected_language(): void
    {
        foreach (['vi' => 'Số tiền phải lớn hơn 0.', 'en' => 'The amount must be greater than zero.'] as $locale => $expected) {
            app()->setLocale($locale);
            foreach ([TeamTransactionSplitService::class, TeamSettlementPaymentService::class] as $service) {
                try {
                    (new ReflectionMethod($service, 'minorUnits'))->invoke(app($service), '0', 'amount');
                    self::fail('A zero amount must be rejected.');
                } catch (ValidationException $exception) {
                    self::assertSame([$expected], $exception->errors()['amount']);
                }
            }
        }
    }
}
