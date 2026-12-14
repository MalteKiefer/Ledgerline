<x-layouts.app :title="__('account.public_link_title')">
    @include('profile._header', ['title' => __('account.public_link_title'), 'subtitle' => __('account.public_link_hint')])

    <div x-data="publicLinkHandoff" data-ll-feature="publicLinkHandoff" class="space-y-5 mt-5"
        data-copying="{{ __('account.public_link_copying') }}" data-failed="{{ __('account.public_link_failed') }}">
        <p role="status" aria-live="polite" class="text-sm"></p>
        <section class="ll-card space-y-3">
            <h2 class="font-semibold">{{ __('account.public_link_incoming') }}</h2>
            @forelse ($offers as $offer)
                <div class="flex flex-wrap gap-3">
                    <span class="text-sm">{{ $senders[$offer->owner_id] ?? '' }}</span>
                    <form method="dialog" class="flex flex-wrap gap-2"
                        data-action="{{ route('account.public-handoffs.accept', $offer->id) }}"
                        data-advance="{{ route('account.public-handoffs.advance', $offer->id) }}">
                        <label class="sr-only" for="accept-link-{{ $offer->id }}">{{ __('account.archive_account_password') }}</label>
                        <input id="accept-link-{{ $offer->id }}" type="password" data-field="current_password"
                            autocomplete="current-password" maxlength="4096" required
                            placeholder="{{ __('account.archive_account_password') }}">
                        <x-button type="submit">{{ __('account.public_link_accept', ['id' => $offer->public_share_id]) }}</x-button>
                    </form>
                    <form method="dialog" data-action="{{ route('account.public-handoffs.cancel', $offer->id) }}" data-method="DELETE">
                        <x-button type="submit" variant="secondary">{{ __('common.cancel') }}</x-button>
                    </form>
                </div>
            @empty
                <p class="text-sm">{{ __('account.public_link_empty') }}</p>
            @endforelse
            {{ $offers->links() }}
        </section>
        <section class="ll-card space-y-3">
            <h2 class="font-semibold">{{ __('account.public_link_outgoing') }}</h2>
            @forelse ($sent as $offer)
                <form method="dialog" class="flex items-center gap-3"
                    data-action="{{ route('account.public-handoffs.cancel', $offer->id) }}" data-method="DELETE">
                    <span>{{ __('account.public_link_offer_number', ['id' => $offer->public_share_id]) }}</span>
                    <x-button type="submit" variant="secondary">{{ __('common.cancel') }}</x-button>
                </form>
            @empty
                <p class="text-sm">{{ __('account.public_link_empty') }}</p>
            @endforelse
            {{ $sent->links() }}
        </section>
        <section class="ll-card space-y-3">
            <h2 class="font-semibold">{{ __('account.public_link_owned') }}</h2>
            @forelse ($links as $link)
                <div class="space-y-2 border-b pb-3 last:border-0">
                    <span>{{ __('account.public_link_offer_number', ['id' => $link->getKey()]) }}</span>
                    <code class="text-sm break-all">{{ $link->token }}</code>
                    <form method="dialog" class="flex flex-wrap gap-2"
                        data-action="{{ route('account.public-handoffs.offer', $link->token) }}">
                        <label for="link-email-{{ $link->getKey() }}" class="sr-only">{{ __('account.public_link_recipient') }}</label>
                        <input id="link-email-{{ $link->getKey() }}" type="email" data-field="recipient" maxlength="255" required
                            placeholder="{{ __('account.public_link_recipient') }}">
                        <label for="link-password-{{ $link->getKey() }}" class="sr-only">{{ __('account.archive_account_password') }}</label>
                        <input id="link-password-{{ $link->getKey() }}" type="password" data-field="current_password"
                            autocomplete="current-password" maxlength="4096" required
                            placeholder="{{ __('account.archive_account_password') }}">
                        <x-button type="submit">{{ __('account.public_link_offer') }}</x-button>
                    </form>
                    <form method="dialog" data-method="DELETE"
                        data-action="{{ route($link->kind === 'gallery_album' ? 'gallery.shares.destroy' : 'files.shares.destroy', $link->token) }}">
                        <x-button type="submit" variant="secondary">{{ __('account.public_link_revoke') }}</x-button>
                    </form>
                </div>
            @empty
                <p class="text-sm">{{ __('account.public_link_empty') }}</p>
            @endforelse
            {{ $links->links() }}
        </section>
    </div>
</x-layouts.app>
