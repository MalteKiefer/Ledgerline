<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FileBlob;
use App\Models\PublicShare;
use App\Models\PublicShareBlobBinding;
use App\Models\PublicShareStagedBlob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PublicShareHandoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_accounts_authorize_an_existing_link_and_its_original_refs_survive(): void
    {
        $disk = Storage::fake(config('files.disk'));
        $source = User::factory()->create();
        $recipient = User::factory()->create(['email' => 'recipient@example.test']);
        $stranger = User::factory()->create();
        $refs = $this->blobs($source, 6);
        $share = $this->share($source, $refs);
        $offer = $this->actingAs($source)->postJson(route('account.public-handoffs.offer', $share->token), [
            'recipient' => $recipient->email, 'current_password' => 'password',
        ])->assertCreated()->json('id');
        $this->actingAs($stranger)->postJson(route('account.public-handoffs.accept', $offer), [
            'current_password' => 'password',
        ])->assertNotFound();
        $this->actingAs($recipient)->postJson(route('account.public-handoffs.accept', $offer), [
            'current_password' => 'wrong',
        ])->assertUnprocessable();
        $this->postJson(route('account.public-handoffs.advance', $offer))->assertConflict();
        $this->postJson(route('account.public-handoffs.accept', $offer), ['current_password' => 'password'])->assertOk();
        $this->postJson(route('account.public-handoffs.advance', $offer))->assertOk()->assertJson(['state' => 'copying', 'remaining' => 1]);
        $this->assertSame($source->id, $share->refresh()->user_id);
        $this->assertDatabaseCount('public_share_blob_bindings', 0);
        $staged = PublicShareStagedBlob::query()->where('copied', true)->firstOrFail();
        config(['files.blob_orphan_grace_hours' => 0]);
        $this->travel(2)->minutes();
        $this->artisan('files:sweep-orphans')->assertSuccessful();
        $disk->assertExists('files/'.$staged->blob);

        $this->postJson(route('account.public-handoffs.advance', $offer))->assertOk()->assertJson(['state' => 'completed']);
        $this->postJson(route('account.public-handoffs.advance', $offer))->assertOk()->assertJson(['state' => 'completed']);
        $this->deleteJson(route('account.public-handoffs.cancel', $offer))->assertConflict();
        $this->assertSame($recipient->id, $share->refresh()->user_id);
        $this->assertSame($refs, $share->blob_refs);
        $this->assertDatabaseCount('public_share_blob_bindings', 6);
        $this->assertDatabaseCount('public_share_staged_blobs', 0);
        $this->get(route('files.raw', $refs[0]))->assertNotFound();
        $this->actingAs($source)->deleteJson(route('files.shares.destroy', $share->token))->assertNotFound();

        foreach ($refs as $ref) {
            $disk->delete('files/'.$ref);
            FileBlob::query()->whereKey($ref)->delete();
        }
        $this->actingAs($recipient)->postJson(route('files.blobs.reconcile'), ['blobs' => [], 'allow_empty' => true])->assertOk();
        $this->get(route('public.share.blob', [$share->token, $refs[0]]))->assertOk()->assertStreamedContent('sealed-0');
        $this->get(route('api.s.blob', [$share->token, $refs[0]]))->assertOk()->assertStreamedContent('sealed-0');
        $this->getJson(route('public.share.manifest', $share->token))->assertOk()->assertJsonPath('sealed', self::sealed('shared', true));
        $foreign = PublicShareBlobBinding::query()->firstOrFail()->blob;
        $this->get(route('public.share.blob', [$share->token, $foreign]))->assertNotFound();
        $this->deleteJson(route('files.shares.destroy', $share->token))->assertOk();
        $this->get(route('public.share.blob', [$share->token, $refs[0]]))->assertNotFound();
    }

    public function test_changing_the_link_after_offer_does_not_transfer_an_older_revision(): void
    {
        Storage::fake(config('files.disk'));
        $source = User::factory()->create();
        $recipient = User::factory()->create(['email' => 'recipient@example.test']);
        $refs = $this->blobs($source, 1);
        $share = $this->share($source, $refs);
        $offer = $this->actingAs($source)->postJson(route('account.public-handoffs.offer', $share->token), [
            'recipient' => $recipient->email, 'current_password' => 'password',
        ])->assertCreated()->json('id');
        $this->putJson(route('files.shares.update', $share->token), [
            'sealed_manifest' => self::sealed('new revision', true), 'blob_refs' => $refs,
            'allow_download' => true, 'expected_version' => $share->version,
        ])->assertOk();
        $this->actingAs($recipient)->postJson(route('account.public-handoffs.accept', $offer), [
            'current_password' => 'password',
        ])->assertConflict();
        $this->assertDatabaseCount('public_share_staged_blobs', 0);
        $this->assertSame($source->id, $share->refresh()->user_id);
    }

    public function test_removing_an_original_during_copy_blocks_publication(): void
    {
        Storage::fake(config('files.disk'));
        $source = User::factory()->create();
        $recipient = User::factory()->create(['email' => 'recipient@example.test']);
        $refs = $this->blobs($source, 6);
        $share = $this->share($source, $refs);
        $offer = $this->actingAs($source)->postJson(route('account.public-handoffs.offer', $share->token), [
            'recipient' => $recipient->email, 'current_password' => 'password',
        ])->assertCreated()->json('id');
        $this->actingAs($recipient)->postJson(route('account.public-handoffs.accept', $offer), [
            'current_password' => 'password',
        ])->assertOk();
        $this->postJson(route('account.public-handoffs.advance', $offer))->assertOk()->assertJsonPath('remaining', 1);
        $this->actingAs($source)->deleteJson(route('files.blob.destroy', $refs[0]))->assertOk();
        $this->actingAs($recipient)->postJson(route('account.public-handoffs.advance', $offer))->assertConflict();
        $this->assertSame($source->id, $share->refresh()->user_id);
        $this->assertDatabaseCount('public_share_blob_bindings', 0);
    }

    /** @return list<string> */
    private function blobs(User $user, int $count): array
    {
        $refs = [];
        for ($i = 0; $i < $count; $i++) {
            $ref = (string) Str::uuid();
            $body = 'sealed-'.$i;
            Storage::disk(config('files.disk'))->put('files/'.$ref, $body);
            FileBlob::create(['blob' => $ref, 'user_id' => $user->id, 'size' => strlen($body), 'created_at' => now()]);
            $refs[] = $ref;
        }

        return $refs;
    }

    /** @param list<string> $refs */
    private function share(User $user, array $refs): PublicShare
    {
        return PublicShare::create([
            'token' => Str::random(22), 'user_id' => $user->id, 'kind' => 'file', 'blob_refs' => $refs,
            'sealed_manifest' => self::sealed('shared', true), 'allow_download' => true,
        ])->refresh();
    }
}
