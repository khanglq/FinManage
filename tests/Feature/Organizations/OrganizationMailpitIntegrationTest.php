<?php

namespace Tests\Feature\Organizations;

use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrganizationMailpitIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_invitation_is_delivered_to_local_mailpit(): void
    {
        if (getenv('FINMANAGE_TEST_MAILPIT') !== '1') {
            $this->markTestSkipped('Set FINMANAGE_TEST_MAILPIT=1 to exercise the local Mailpit service.');
        }
        $this->seed(PermissionSeeder::class);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1025,
            'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null, 'mail.mailers.smtp.scheme' => 'smtp']);
        Mail::purge('smtp');
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($owner, ['name' => 'Mailpit Organization', 'code' => 'mailpit-org']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'mailpit-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        $email = 'org-mailpit-'.bin2hex(random_bytes(6)).'@example.test';
        $invitation = app(OrganizationInvitationService::class)->invite($scope, $email, $role->id, $owner);
        $this->assertDatabaseHas('invitation_mail_deliveries', ['invitation_id' => $invitation->id, 'status' => 'sent']);
        $messages = Http::timeout(5)->get('http://127.0.0.1:8025/api/v1/messages', ['limit' => 50])->throw()->json('messages');
        $matches = collect($messages)->filter(fn ($message) => collect($message['To'] ?? [])->contains(fn ($to) => ($to['Address'] ?? null) === $email));
        $this->assertCount(1, $matches);
        $this->assertStringContainsString('Mailpit Organization', $matches->first()['Subject']);
    }
}
