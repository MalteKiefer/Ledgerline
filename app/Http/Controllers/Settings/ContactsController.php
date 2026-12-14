<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Concerns\RedirectsToSettings;
use App\Http\Controllers\Controller;
use App\Models\UserSetting;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Contact reminders are displayed locally by the unlocked client. */
class ContactsController extends Controller
{
    use RedirectsToSettings;

    public function edit(Request $request): View
    {
        $user = $this->requireUser($request);
        $s = UserSetting::for($user->id);

        return view('settings.contacts.edit', [
            'birthday' => (array) ($s->contact_birthday_channels ?? []),
            'anniversary' => (array) ($s->contact_anniversary_channels ?? []),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'birthday' => ['nullable', 'array'],
            'birthday.*' => ['string', 'in:desktop'],
            'anniversary' => ['nullable', 'array'],
            'anniversary.*' => ['string', 'in:desktop'],
        ]);

        $channels = static fn (string $key): array => $request->collect($key)
            ->map(fn (mixed $c) => is_scalar($c) ? (string) $c : '')
            ->unique()
            ->values()
            ->all();

        $user = $this->requireUser($request);
        UserSetting::for($user->id)->update([
            'contact_birthday_channels' => $channels('birthday'),
            'contact_anniversary_channels' => $channels('anniversary'),
        ]);

        return $this->savedRedirect('settings.contacts.edit', 'settings.contacts_saved');
    }
}
