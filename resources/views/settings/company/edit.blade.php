<x-layouts.app :title="__('settings.company_section')">
    <x-page-heading :title="__('settings.company_section')" :subtitle="__('settings.company_desc')" />

    @include('vault._panel', ['serverConfigured' => \App\Models\Vault::current() !== null])
    <div x-data="companySettings">
        <x-button x-show="state === 'locked'" x-cloak @click="$dispatch('vault-panel')">
            <span x-text="$store.vault.configured ? @js(__('vault.unlock')) : @js(__('vault.setup'))"></span>
        </x-button>
        <p x-cloak x-show="state === 'error'" role="alert">{{ __('invoices.save_failed') }}</p>
        <template x-if="state === 'ready'">
        <form @submit.prevent="save()" autocomplete="off" class="mt-6 space-y-6">
        <fieldset :disabled="busy" class="space-y-6">

        {{-- Tabs --}}
        <div class="flex gap-1 rounded-xl bg-black/[0.04] dark:bg-white/[0.06] p-0.5 text-sm">
            @foreach (['info' => 'company_tab_info', 'design' => 'company_tab_design', 'mail' => 'company_tab_mail'] as $key => $lk)
                <button type="button" @click="tab = '{{ $key }}'"
                        class="flex-1 rounded-lg px-3 py-1.5 font-medium transition"
                        :class="tab === '{{ $key }}' ? 'bg-white dark:bg-[#2c2c2e] text-accent shadow-sm' : 'text-gray-600 dark:text-gray-400 hover:text-accent'">
                    {{ __('settings.' . $lk) }}
                </button>
            @endforeach
        </div>

        {{-- ============================ INFO ============================ --}}
        <div x-show="tab === 'info'" x-cloak class="space-y-6">
        {{-- Identity --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.company_identity_heading') }}</h2>
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.company_name') }}
                    <input type="text" x-model="profile.name" maxlength="200" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.company_address') }}
                    <textarea x-model="profile.address" maxlength="1000" rows="3" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_email') }}
                    <input type="email" x-model="profile.email" maxlength="200" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_phone') }}
                    <input type="text" x-model="profile.phone" maxlength="100" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_tax_id') }}
                    <input type="text" x-model="profile.tax_id" maxlength="100" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_vat_id') }}
                    <input type="text" x-model="profile.vat_id" maxlength="100" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.company_website') }}
                    <input type="url" x-model="profile.website" maxlength="255" placeholder="https://…" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
            </div>
        </div>

        {{-- Contact persons --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.company_contacts_heading') }}</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('settings.company_contacts_hint') }}</p>
            <div class="mt-4 space-y-3">
                <template x-for="(row, i) in profile.contacts" :key="i">
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-12 items-start">
                        <input type="text" maxlength="200" x-model="row.name" placeholder="{{ __('settings.company_contact_name') }}" class="sm:col-span-3 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="text" maxlength="200" x-model="row.role" placeholder="{{ __('settings.company_contact_role') }}" class="sm:col-span-3 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="text" maxlength="200" x-model="row.email" placeholder="{{ __('settings.company_contact_email') }}" class="sm:col-span-3 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <input type="text" maxlength="100" x-model="row.phone" placeholder="{{ __('settings.company_contact_phone') }}" class="sm:col-span-2 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <button type="button" @click="profile.contacts.splice(i, 1)" class="sm:col-span-1 flex h-9 items-center justify-center rounded-md text-gray-400 hover:bg-red-500/10 hover:text-red-500" aria-label="{{ __('common.delete') }}"><x-icon name="trash" class="h-4 w-4" /></button>
                    </div>
                </template>
            </div>
            <button type="button" :disabled="profile.contacts.length >= 20" @click="profile.contacts.push({ name: '', role: '', email: '', phone: '' })" class="mt-3 inline-flex items-center gap-1 text-sm font-medium text-accent hover:underline"><x-icon name="plus" class="h-4 w-4" /> {{ __('settings.company_contact_add') }}</button>
        </div>

        {{-- Bank --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.company_bank_heading') }}</h2>
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_bank_name') }}
                    <input type="text" x-model="profile.bank_name" maxlength="200" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_iban') }}
                    <input type="text" x-model="profile.iban" maxlength="60" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.company_bic') }}
                    <input type="text" x-model="profile.bic" maxlength="20" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
            </div>
        </div>

        {{-- Invoice defaults --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.company_invoice_heading') }}</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('settings.company_invoice_hint') }}</p>
            {{-- Numbering format + start are LOCKED once the current year has invoices
                 (GoBD: the running sequence must not change mid-year). The check reads the
                 zero-knowledge invoice store client-side after the vault unlocks. --}}
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_number_format') }}
                    <input type="text" x-model="profile.number_format" maxlength="40" required pattern=".*N.*" placeholder="YYYY-NNNN" :readonly="locked" :class="locked && 'opacity-60 cursor-not-allowed'" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                    <span class="mt-1 block text-xs text-gray-400 dark:text-gray-500">{{ __('settings.invoice_number_format_hint') }}</span>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_next_number') }}
                    <input type="number" x-model.number="profile.next_number" required max="100000000" min="1" placeholder="1" :readonly="locked" :class="locked && 'opacity-60 cursor-not-allowed'" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                    <span class="mt-1 block text-xs text-gray-400 dark:text-gray-500">{{ __('settings.invoice_next_number_hint') }}</span>
                </label>
                <template x-if="locked">
                  <x-alert variant="info" class="sm:col-span-2">{{ __('settings.invoice_numbering_locked') }}</x-alert>
                </template>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_default_vat_rate') }}
                    <input type="number" step="0.01" x-model.number="profile.default_vat_rate" required min="0" max="100" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.invoice_vat_scheme') }}
                    <span class="mt-1 flex items-center gap-2">
                        <input type="checkbox" x-model="profile.vat_ist" class="rounded border-gray-300 dark:border-gray-700 text-gray-900 focus:ring-accent">
                        <span class="text-sm">{{ __('settings.invoice_vat_ist') }}</span>
                    </span>
                    <span class="mt-1 block text-xs text-gray-400 dark:text-gray-500">{{ __('settings.invoice_vat_ist_hint') }}</span>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_payment_terms_days') }}
                    <input type="number" x-model.number="profile.payment_terms_days" required min="0" max="365" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_payment_terms_text') }}
                    <textarea x-model="profile.payment_terms_text" maxlength="1000" rows="2" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_payment_methods') }}
                    <textarea x-model="profile.payment_methods" maxlength="500" rows="2" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.invoice_footer_text') }}
                    <textarea x-model="profile.footer_text" maxlength="2000" rows="2" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent"></textarea>
                </label>
            </div>
        </div>

        </div>{{-- /info --}}

        {{-- ============================ DESIGN ============================ --}}
        <div x-show="tab === 'design'" x-cloak class="space-y-6">
        {{-- Design --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.invoice_design_heading') }}</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('settings.invoice_design_hint') }}</p>
            <div class="mt-4">
                <span class="block text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_template') }}</span>
                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    @foreach (['editorial', 'modern', 'elegant', 'klassisch'] as $opt)
                        <label class="relative flex cursor-pointer flex-col rounded-lg border p-3 text-sm"
                               :class="profile.template === @js($opt) ? 'border-gray-900 dark:border-gray-100 ring-1 ring-gray-900 dark:ring-gray-100' : 'border-gray-200 dark:border-gray-700'">
                            <input type="radio" value="{{ $opt }}" x-model="profile.template" class="sr-only">
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ __('settings.invoice_template_' . $opt) }}</span>
                            <span class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('settings.invoice_template_' . $opt . '_hint') }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="mt-4">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_font') }}
                    <select x-model="profile.font" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                        <option value="">{{ __('settings.invoice_font_default') }}</option>
                        @foreach (config('fonts.families') as $css => $label)
                            <option value="{{ $css }}" style="font-family:{{ $css }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <span class="mt-1 block text-xs text-gray-400">{{ __('settings.invoice_font_hint') }}</span>
                </label>
            </div>
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_accent_color') }}
                    <span class="mt-1 flex items-center gap-2">
                        <input type="color" x-model="profile.accent" class="h-9 w-14 rounded border border-gray-300 dark:border-gray-700 bg-white p-0.5">
                        <input type="text" x-model="profile.accent" pattern="#[a-fA-F0-9]{6}" required class="block w-28 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                    </span>
                </label>
                <label class="text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_heading_color') }}
                    <span class="mt-1 flex items-center gap-2">
                        <input type="color" x-model="profile.heading" class="h-9 w-14 rounded border border-gray-300 dark:border-gray-700 bg-white p-0.5">
                        <input type="text" x-model="profile.heading" pattern="#[a-fA-F0-9]{6}" required class="block w-28 rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                    </span>
                </label>
            </div>
        </div>

        {{-- Logo --}}
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.company_logo_heading') }}</h2>
            <div x-show="profile.logo" class="mt-4 flex items-center gap-4">
                    <img :src="profile.logo || null" alt="logo" class="h-16 w-auto rounded border border-gray-200 dark:border-gray-700 bg-white p-1">
                    <button type="button" class="text-sm text-accent" @click="profile.logo = ''">{{ __('settings.company_logo_remove') }}</button>
            </div>
            <input type="file" @change="chooseLogo($event.target)" accept="image/png,image/jpeg,image/gif,image/webp" class="mt-3 block w-full text-sm text-gray-600 dark:text-gray-400 file:mr-3 file:rounded-md file:border-0 file:bg-gray-900 file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:bg-gray-700">
            <p class="mt-2 text-xs" :class="status === 'logo' && 'text-red-600'" role="status">PNG, JPEG, GIF, WebP · ≤ 2 MiB</p>
        </div>

        </div>{{-- /design --}}

        {{-- ============================ MAIL ============================ --}}
        <div x-show="tab === 'mail'" x-cloak class="space-y-6">
        <div class="ll-card">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('settings.invoice_mail_heading') }}</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('settings.invoice_mail_desc') }}</p>
            <div class="mt-4 grid grid-cols-1 gap-4">
                <label class="text-sm text-gray-700 dark:text-gray-300 sm:col-span-2">{{ __('settings.invoice_mail_subject') }}
                    <input type="text" x-model="profile.mail_subject" maxlength="255" placeholder="{{ __('settings.invoice_mail_subject_ph') }}" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm shadow-sm focus:border-accent focus:ring-accent">
                </label>
                <div class="sm:col-span-2">
                    <span class="block text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_mail_body') }}</span>
                    <textarea x-model="profile.mail_body" rows="4" maxlength="20000" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm"></textarea>
                </div>
                <div class="sm:col-span-2">
                    <span class="block text-sm text-gray-700 dark:text-gray-300">{{ __('settings.invoice_mail_signature') }}</span>
                    <textarea x-model="profile.mail_signature" rows="4" maxlength="20000" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-800 text-sm"></textarea>
                </div>
            </div>

            {{-- Placeholders --}}
            <div class="mt-4 rounded-lg bg-black/[0.03] dark:bg-white/[0.04] px-3 py-2 text-xs text-gray-500 dark:text-gray-400">
                <span class="font-medium text-gray-600 dark:text-gray-300">{{ __('settings.invoice_mail_placeholders') }}:</span>
                @foreach (['number', 'customer', 'company', 'date', 'due', 'total', 'currency'] as $ph)
                    <code class="mx-0.5 rounded bg-black/5 dark:bg-white/10 px-1 py-0.5">:{{ $ph }}</code>
                @endforeach
            </div>

        </div>
        </div>{{-- /mail --}}

        <div class="flex items-center justify-end gap-4" role="status">
            <span x-show="status === 'saved'" class="text-sm text-green-600">{{ __('settings.company_saved') }}</span>
            <span x-show="status === 'error'" class="text-sm text-red-600">{{ __('invoices.save_failed') }}</span>
            <x-button variant="primary" type="submit">{{ __('common.save') }}</x-button>
        </div>
        </fieldset>
        </form>
        </template>
    </div>
</x-layouts.app>
