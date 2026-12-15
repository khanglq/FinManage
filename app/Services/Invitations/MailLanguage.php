<?php

namespace App\Services\Invitations;

use App\Services\ApplicationSettings;

final class MailLanguage
{
    public function current(): string
    {
        $request = app()->bound('request') ? request() : null;
        $language = $request?->hasSession() ? $request->session()->get('language') : null;
        $language ??= $request?->cookie('language');
        $language ??= app(ApplicationSettings::class)->get()['language'] ?? 'vi';

        return $this->normalize($language);
    }

    public function normalize(mixed $language): string
    {
        return in_array($language, ['vi', 'en'], true) ? $language : 'vi';
    }
}
