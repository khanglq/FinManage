<?php

namespace Tests\Feature\Mail;

use App\Mail\EmailVerificationMail;
use App\Mail\ProjectInvitationMail;
use App\Mail\TeamInvitationMail;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\Role;
use App\Models\User;
use App\Services\Identity\EmailVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_delivery_records_selected_language_for_retry(): void
    {
        Mail::fake();
        $request = Request::create('/');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put('language', 'en');
        app()->instance('request', $request);
        $user = User::factory()->unverified()->create();
        app(EmailVerificationService::class)->issue($user);
        $delivery = DB::table('email_verification_deliveries')->where('user_id', $user->id)->latest('id')->first();
        $this->assertSame('en', $delivery->locale);
        $this->assertSame('sent', $delivery->status);
        Mail::assertSent(EmailVerificationMail::class, fn (EmailVerificationMail $mail) => $mail->locale === 'en');
    }

    public function test_project_and_team_invitations_include_owner_context_in_both_languages(): void
    {
        config(['finmanage.mail.owner_name' => 'FinManage Operations', 'finmanage.mail.owner_email' => 'support@example.test']);
        $invitation = new FinanceScopeInvitation(['email' => 'recipient@example.test', 'expires_at' => now()->addDay()]);
        $scope = new FinanceScope(['name' => 'North & South']);
        $scope->setRelation('owner', new User(['name' => 'Scope Owner']));
        $invitation->setRelation('financeScope', $scope);
        $invitation->setRelation('invitedBy', new User(['name' => 'Owner <script>']));
        $invitation->setRelation('role', new Role(['name' => 'member', 'display_name' => 'Member']));
        foreach (['vi', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([ProjectInvitationMail::class, TeamInvitationMail::class] as $class) {
                $mail = new $class($invitation, 'test-token');
                $html = $mail->render();
                $this->assertStringContainsString($locale === 'vi' ? 'Lời mời' : 'invitation', $mail->envelope()->subject);
                $this->assertStringContainsString('North &amp; South', $html);
                $this->assertStringContainsString('Owner &lt;script&gt;', $html);
                $this->assertStringContainsString('Scope Owner', $html);
                $this->assertStringContainsString('Member', $html);
                $this->assertStringContainsString('FinManage Operations', $html);
                $this->assertStringContainsString('support@example.test', $html);
                $this->assertStringContainsString('recipient@example.test', $html);
                $invitationPath = $class === ProjectInvitationMail::class ? 'project-invitations' : 'team-invitations';
                $this->assertStringContainsString(url("/{$invitationPath}/test-token"), $html);
            }
        }
    }

    public function test_verification_mail_has_localized_subject_and_owner(): void
    {
        config(['finmanage.mail.owner_name' => 'FinManage Operations', 'finmanage.mail.owner_email' => 'support@example.test']);
        foreach (['vi', 'en'] as $locale) {
            app()->setLocale($locale);
            $mail = new EmailVerificationMail('https://finmanage.dev/email/verify/example');
            $this->assertStringContainsString($locale === 'vi' ? 'Xác minh' : 'Verify', $mail->envelope()->subject);
            $this->assertStringContainsString('FinManage Operations', $mail->render());
            $this->assertStringContainsString('support@example.test', $mail->render());
        }
    }
}
