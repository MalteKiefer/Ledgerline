{{-- Type icon that resolves at runtime: renders every type server-side, x-show
     toggles the one matching the Alpine expression `$expr` (e.g. 'x.type'). --}}
@php $map = ['login' => 'user', 'password' => 'key', 'card' => 'credit-card', 'wifi' => 'wifi', 'license' => 'document', 'server' => 'server', 'passkey' => 'finger-print', 'identity' => 'identification', 'secure_note' => 'document-text']; @endphp
@foreach ($map as $t => $ic)
    <span x-show="$binding[0] === $binding[1]" data-alpine-values="{{ json_encode([$expr, $t], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"><x-icon :name="$ic" :class="$cls ?? 'h-4 w-4'" /></span>
@endforeach
