<?php

namespace Tests\Feature\Localization;

use App\Http\Controllers\SettingController;
use Illuminate\Http\Request;
use Tests\TestCase;

class LanguageSwitchFeedbackTest extends TestCase
{
    public function test_language_change_feedback_uses_the_new_language(): void
    {
        app()->setLocale('vi');
        $request = Request::create('/settings/language', 'PATCH', ['language' => 'en']);
        $request->setLaravelSession(session()->driver());
        $request->session()->start();

        app(SettingController::class)->updateLanguage($request);

        self::assertSame('en', $request->session()->get('language'));
        self::assertSame('Language updated.', $request->session()->get('success'));

        app()->setLocale('en');
        $request = Request::create('/settings/language', 'PATCH', ['language' => 'vi']);
        $request->setLaravelSession(session()->driver());
        app(SettingController::class)->updateLanguage($request);

        self::assertSame('vi', $request->session()->get('language'));
        self::assertSame('Đã cập nhật ngôn ngữ.', $request->session()->get('success'));
    }
}
