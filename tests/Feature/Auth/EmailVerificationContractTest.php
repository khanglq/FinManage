<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Identity\EmailVerificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailVerificationContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_requires_confirmation_and_cannot_be_replayed(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $service = app(EmailVerificationService::class);
        $service->issue($user);
        $row = DB::table('email_verification_deliveries')->where('user_id', $user->id)->first();
        $token = Crypt::decryptString($row->encrypted_token);

        $this->assertNull($user->fresh()->email_verified_at);
        $service->confirm($user, $token);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->expectException(AuthorizationException::class);
        $service->confirm($user, $token);
    }

    public function test_email_change_preserves_original_until_new_address_is_confirmed(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old-address@example.test']);
        $service = app(EmailVerificationService::class);
        $service->issue($user, 'new-address@example.test');
        $row = DB::table('email_verification_deliveries')->where('user_id', $user->id)->first();
        $token = Crypt::decryptString($row->encrypted_token);

        $this->assertSame('old-address@example.test', $user->fresh()->email);
        $service->confirm($user, $token);
        $this->assertSame('new-address@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
