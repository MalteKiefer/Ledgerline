<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PublicShare;
use App\Models\PublicShareBlobBinding;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PublicShareBlob
{
    public static function response(PublicShare $share, string $ref): StreamedResponse
    {
        abort_unless(Str::isUuid($ref) && in_array($ref, $share->blob_refs, true), 404);
        $module = self::module($share);
        $bound = PublicShareBlobBinding::query()->where('public_share_id', $share->getKey())
            ->where('module', $module)->where('ref', $ref)->first(['blob']);
        $id = $bound?->blob ?? $ref;
        $ledger = BlobRegistry::model($module);
        abort_unless($ledger::query()->where('blob', $id)->where('user_id', $share->user_id)->exists(), 404);

        $disk = BlobStore::disk();
        $path = BlobRegistry::prefix($module).'/'.$id;
        abort_unless($disk->exists($path), 404);

        return BlobStore::immutableResponse(
            $disk->response($path, 'file', ['Content-Type' => 'application/octet-stream'], 'attachment'),
            $ref,
        );
    }

    public static function module(PublicShare $share): string
    {
        return $share->kind === 'gallery_album' ? 'gallery' : 'files';
    }
}
