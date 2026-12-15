<?php

namespace Tests\Feature\Auth;

use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationPersonalTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_exactly_one_personal_and_signs_in(): void
    {
        Mail::fake();
        $this->post('/register', [
            'name' => 'W02 Registration', 'email' => 'W02-Registration@example.test',
            'password' => 'test-password', 'password_confirmation' => 'test-password',
        ])->assertRedirect('/email/verify');

        $user = User::where('email', 'w02-registration@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, FinanceScope::where('owner_user_id', $user->id)->where('type', 'personal')->count());
        $this->get('/personal/finance')->assertOk();
        $this->assertSame(1, FinanceScope::where('owner_user_id', $user->id)->where('type', 'personal')->count());
    }

    public function test_registration_rejects_existing_email_ignoring_case(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);
        $this->post('/register', [
            'name' => 'Duplicate', 'email' => 'EXISTING@example.test',
            'password' => 'test-password', 'password_confirmation' => 'test-password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'existing@example.test')->count());
    }
}
