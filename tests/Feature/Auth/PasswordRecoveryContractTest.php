<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Identity\PasswordRecoveryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordRecoveryContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_requires_possession_and_cannot_be_replayed(): void
    {
        Mail::fake();
        $user=User::factory()->unverified()->create(['status'=>'active','password'=>Hash::make('old-password')]);
        $service=app(PasswordRecoveryService::class);
        $service->issue($user->email);
        $row=DB::table('password_recovery_deliveries')->where('user_id',$user->id)->latest('id')->first();
        $this->assertSame('pending',$row->status);
        $service->deliver($row->id);
        $this->assertSame('sent',DB::table('password_recovery_deliveries')->where('id',$row->id)->value('status'));
        $token=Crypt::decryptString($row->encrypted_token);
        $this->assertTrue($service->valid($token));
        $service->reset($token,'new-password-2026');
        $this->assertTrue(Hash::check('new-password-2026',$user->fresh()->password));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse($service->valid($token));
        $this->expectException(AuthorizationException::class);
        $service->reset($token,'another-password-2026');
    }

    public function test_expired_and_stale_tokens_cannot_change_password(): void
    {
        Mail::fake();
        $user=User::factory()->create(['status'=>'active']);
        $service=app(PasswordRecoveryService::class);
        $service->issue($user->email);
        $row=DB::table('password_recovery_deliveries')->where('user_id',$user->id)->latest('id')->first();
        $token=Crypt::decryptString($row->encrypted_token);
        DB::table('password_recovery_deliveries')->where('id',$row->id)->update(['expires_at'=>now()->subSecond()]);
        $this->assertFalse($service->valid($token));
        $before=$user->fresh()->password;
        try { $service->reset($token,'new-password-2026'); $this->fail('Expired token accepted'); }
        catch (AuthorizationException) { $this->assertSame($before,$user->fresh()->password); }
    }

    public function test_reissue_invalidates_old_link_and_password_change_invalidates_new_link(): void
    {
        Mail::fake();
        config(['finmanage.identity.password_recovery_resend_seconds' => 0]);
        $user=User::factory()->create(['status'=>'active']);
        $service=app(PasswordRecoveryService::class);
        $service->issue($user->email);
        $first=DB::table('password_recovery_deliveries')->where('user_id',$user->id)->latest('id')->first();
        $old=Crypt::decryptString($first->encrypted_token);
        $service->issue($user->email);
        $second=DB::table('password_recovery_deliveries')->where('user_id',$user->id)->latest('id')->first();
        $new=Crypt::decryptString($second->encrypted_token);
        $this->assertFalse($service->valid($old));
        $this->assertTrue($service->valid($new));
        $user->update(['password'=>Hash::make('changed-password-2026')]);
        $this->assertFalse($service->valid($new));
    }

    public function test_unknown_and_inactive_accounts_do_not_create_recovery_delivery(): void
    {
        Mail::fake();
        $user=User::factory()->create(['status'=>'inactive']);
        $service=app(PasswordRecoveryService::class);
        $service->issue($user->email);
        $service->issue('missing-'.\Illuminate\Support\Str::uuid().'@example.test');
        $this->assertSame(0,DB::table('password_recovery_deliveries')->where('user_id',$user->id)->count());
    }
}
