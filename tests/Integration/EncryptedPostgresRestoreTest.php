<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Http\Controllers\ModuleStoreController;
use App\Models\BackupDestination;
use App\Models\BackupJob;
use App\Models\ContactsStore;
use App\Models\FilesStore;
use App\Models\GalleryStore;
use App\Models\InvoicesStore;
use App\Models\MailMessage;
use App\Models\ModuleStore;
use App\Models\NotesStore;
use App\Models\PasswordsStore;
use App\Models\SharedVault;
use App\Models\SharedVaultMember;
use App\Models\SharedVaultStore;
use App\Models\User;
use App\Services\Backup\ArchiveCipher;
use App\Services\Backup\BackupDestinationFactory;
use App\Services\Backup\BackupManager;
use App\Services\Ops\SystemStatus;
use App\Support\BlobRegistry;
use App\Support\BlobWriteLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PharData;
use Symfony\Component\Process\Process;
use Tests\TestCase;

// Run only through scripts/test-postgres-restore.sh. pg_dump must see committed writes.
final class EncryptedPostgresRestoreTest extends TestCase
{
    private const STORES = [
        'gallery' => GalleryStore::class, 'files' => FilesStore::class,
        'notes' => NotesStore::class, 'passwords' => PasswordsStore::class,
        'invoices' => InvoicesStore::class, 'contacts' => ContactsStore::class,
        'explore' => ModuleStore::class,
    ];

    public function test_restore_all_encrypted_sources_on_fresh_clients(): void
    {
        $this->assertSame('pgsql', DB::getDefaultConnection());
        $db = config('database.connections.pgsql');
        $this->assertMatchesRegularExpression('/^ll_restore_[a-f0-9]{16}$/D', $db['database']);
        $this->assertSame('127.0.0.1', $db['host']);
        $this->assertSame('restore', $db['username']);
        $this->assertSame($db['database'], DB::scalar('SELECT current_database()'));
        $this->assertSame(18, intdiv((int) DB::scalar('SHOW server_version_num'), 10000));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $passphrase = bin2hex(random_bytes(32));
        config(['files.disk' => 'files', 'backup.passphrase' => $passphrase]);
        $files = Storage::fake('files');
        $remote = Storage::fake('backup-remote');
        $this->partialMock(BackupDestinationFactory::class)
            ->shouldReceive('make')->andReturn($remote->getDriver());

        $user = User::factory()->admin()->create();
        $folder = SharedVault::forceCreate(['owner_id' => $user->id, 'kind' => 'folder']);
        $refs = [];
        foreach (BlobRegistry::modules() as $name) {
            $refs[$name] = (string) Str::uuid();
        }
        $this->assertCount(9, $refs);
        $password = bin2hex(random_bytes(20));
        $canary = bin2hex(random_bytes(24));
        $modules = array_values(array_diff(ModuleStoreController::MODULES, ['explore']));
        $seed = $this->client('seed', compact('refs', 'password', 'canary', 'modules'));
        $this->actingAs($user)->postJson('/vault', $seed['vault'])->assertCreated();
        $this->putJson('/vaults/keys', $seed['identity'])->assertOk();
        SharedVaultMember::create([
            'vault_id' => $folder->id, 'user_id' => $user->id, 'role' => 'manager',
            'wrapped_vault_key' => $seed['wrapped'], 'recipient_fingerprint' => $seed['identity']['fingerprint'],
            'status' => 'active',
        ]);
        $expected = [];
        foreach ($refs as $name => $blob) {
            $record = $seed['records'][$name];
            $bytes = base64_decode($record['blob'], true);
            $this->assertStringNotContainsString($canary, $bytes);
            $this->assertTrue($files->put(BlobRegistry::prefix($name).'/'.$blob, $bytes));
            $owner = $name === 'shared-folders'
                ? ['owner_id' => $user->id, 'vault_id' => $folder->id] : ['user_id' => $user->id];
            BlobRegistry::model($name)::create($owner + ['blob' => $blob, 'size' => strlen($bytes), 'created_at' => now()]);
            if ($name === 'mail') {
                MailMessage::forceCreate($owner + [
                    'id' => $blob, 'folder' => '', 'content_hash' => hash('sha256', $bytes),
                    'size' => strlen($bytes), 'sealed_key' => $record['root'], 'created_at' => now(),
                ]);
            } elseif ($name === 'shared-folders') {
                SharedVaultStore::create(['vault_id' => $folder->id, 'sealed_manifest' => $record['root'], 'version' => 1]);
            } else {
                self::STORES[$name]::create($owner + ['ciphertext' => $record['root'], 'version' => 1]
                    + ($name === 'explore' ? ['module' => 'explore'] : []));
            }
            $expected[$name] = $record['digest'];
        }
        $sizes = app(SystemStatus::class)->snapshot()['storage'];
        foreach ($refs as $name => $blob) {
            $this->assertSame($files->size(BlobRegistry::prefix($name).'/'.$blob), $sizes[$name]);
        }
        $this->assertSame($sizes['total'], array_sum(array_diff_key($sizes, ['total' => true])));

        // A second worker must still be excluded once the cache lease is gone.
        config(['database.connections.competitor' => config('database.connections.pgsql')]);
        $peer = DB::connection('competitor');
        $key = 'gallery-write:'.$user->id;
        $probe = static fn () => $peer->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        BlobWriteLock::run('gallery', $user->id, function () use ($key, $probe): void {
            Cache::lock($key)->forceRelease();
            $this->assertFalse($probe());
        });
        $this->assertTrue($probe());
        DB::disconnect('competitor');
        foreach ($modules as $module) {
            $this->putJson(route('module-store.save', $module), [
                'version' => 0, 'ciphertext' => $seed['modules'][$module]['root'],
            ])->assertOk();
            $expected['module/'.$module] = $seed['modules'][$module]['digest'];
        }
        // Optional high-volume drill. Random data simulates incompressible ciphertext.
        $large = [];
        if (getenv('LEDGERLINE_SCALE') === '1') {
            $ledger = BlobRegistry::model('files');
            foreach (range(0, 1000) as $i) {
                $blob = (string) Str::uuid();
                $key = BlobRegistry::prefix('files').'/'.$blob;
                $bytes = random_bytes($i < 32 ? 8 * 1024 * 1024 : 256);
                $this->assertTrue($files->put($key, $bytes));
                $ledger::create(['user_id' => $user->id, 'blob' => $blob, 'size' => strlen($bytes), 'created_at' => now()]);
                $large[$key] = hash('sha256', $bytes);
            }
        }
        $pendingOwner = User::factory()->admin()->create();
        $this->actingAs($pendingOwner)->postJson('/vault', $seed['vault'])->assertCreated();
        $run = $this->postJson(route('account.transfer.begin'), ['current_password' => 'password'])
            ->assertCreated()->json('id');
        $staged = $this->post(route('account.transfer.stage', [$run, 'files']), [
            'file' => UploadedFile::fake()->createWithContent('blob.enc', base64_decode($seed['records']['files']['blob'], true)),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $pendingRoot = $seed['modules']['todos']['root'];
        $this->actingAs($user);
        $recovery = $seed['recovery'];
        unset($seed, $record, $bytes);

        $destination = BackupDestination::create(['name' => 'Local', 'driver' => 's3', 'config' => []]);
        $job = BackupJob::create([
            'name' => 'Complete', 'source' => 'all', 'mode' => 'archive',
            'backup_destination_id' => $destination->id, 'cron' => '0 3 * * *',
            'retention' => 2, 'encrypt' => true, 'notify_channels' => [],
        ]);
        app(BackupManager::class)->run($job);
        $runs = $job->runs()->get();
        foreach ($runs as $run) {
            $this->assertSame('success', $run->status, (string) $run->log);
        }
        $this->assertEqualsCanonicalizing(['database', ...array_keys($refs)], $runs->pluck('source')->all());
        $this->assertCount(1, $runs->pluck('batch_id')->filter()->unique());
        $this->artisan('backups:verify', ['--require-full' => true])->assertSuccessful();
        // Advance the live dataset and restore the oldest promised generation,
        // including an object no longer present in the new generation.
        $oldKey = 'files/'.$refs['files'];
        FilesStore::where('user_id', $user->id)->delete();
        $files->delete($oldKey);
        BlobRegistry::model('files')::where('blob', $refs['files'])->delete();
        $newest = app(BackupManager::class)->run($job->refresh());
        $this->assertSame('success', $newest->status, (string) $newest->log);
        $this->assertCount(2, $job->completeBatchIds(2));
        $this->assertFalse($files->exists($oldKey));
        DB::disconnect();
        $restored = Storage::fake('restored');
        $archives = Storage::fake('archives');
        foreach ($runs as $run) {
            $path = $remote->path($run->filename);
            $this->assertStringEndsWith('.enc', $path);
            $this->assertSame("LLBK2\0", file_get_contents($path, false, null, 0, 6));
            $this->assertSame($run->archive_sha256, hash_file('sha256', $path));
            $out = $archives->path($run->source.($run->source === 'database' ? '.sql.gz' : '.tar.gz'));
            app(ArchiveCipher::class)->decryptFile($path, $out, $passphrase);
            if ($run->source === 'database') {
                $sql = gzdecode(file_get_contents($out));
                foreach ([$password, $recovery, $canary, $passphrase] as $secret) {
                    $this->assertFalse(str_contains($sql, $secret), 'Plaintext in database dump');
                }
                $db['database'] .= '_restored';
                $psql = new Process(['psql', '-X', '--set=ON_ERROR_STOP=1', '--single-transaction',
                    '-h', $db['host'], '-p', (string) $db['port'], '-U', $db['username'], '-d', $db['database'],
                ], base_path(), ['PGPASSWORD' => $db['password']]);
                $psql->setInput($sql)->mustRun();
            } else {
                (new PharData($out))->extractTo($restored->path(''));
            }
        }

        config(['database.connections.pgsql' => $db]);
        DB::purge('pgsql');
        $this->assertSame($db['database'], DB::scalar('SELECT current_database()'));
        $this->assertDatabaseCount('account_transfer_runs', 0);
        $this->assertDatabaseCount('account_transfer_objects', 0);
        $restored->assertMissing('files/'.$staged);
        $this->actingAs(User::findOrFail($pendingOwner->id));
        $this->postJson(route('account.transfer.receive', $run), [
            'roots' => [[
                'store' => 'store:todos', 'version' => 1, 'ciphertext' => $pendingRoot, 'history' => [],
                'refs' => [['module' => 'files', 'ids' => [$staged]]],
            ]],
            'refs' => [['module' => 'files', 'ids' => [$staged]]], 'mail' => [],
        ])->assertNotFound();
        $this->assertDatabaseMissing('module_stores', ['user_id' => $pendingOwner->id]);
        $this->actingAs(User::findOrFail($user->id));
        $client = [
            'vault' => $this->getJson('/vault')->assertOk()->json(),
            'identity' => $this->getJson('/vaults/keys')->assertOk()->json(),
            'wrapped' => SharedVaultMember::where('user_id', $user->id)->where('vault_id', $folder->id)->sole()->wrapped_vault_key,
        ];
        $this->assertSame(count($large) + 1, BlobRegistry::model('files')::query()->count());
        foreach ($large as $key => $hash) {
            $this->assertSame($hash, hash_file('sha256', $restored->path($key)));
        }
        foreach ($refs as $name => $ref) {
            $ledger = BlobRegistry::model($name)::query()->where('blob', $ref)->sole();
            $this->assertSame($ref, $ledger->blob);
            $this->assertSame($user->id, $name === 'shared-folders' ? $ledger->owner_id : $ledger->user_id);
            $bytes = $restored->get(BlobRegistry::prefix($name).'/'.$ledger->blob);
            $this->assertSame($ledger->size, strlen($bytes));
            $root = match ($name) {
                'mail' => MailMessage::findOrFail($ledger->blob)->sealed_key,
                'shared-folders' => SharedVaultStore::findOrFail($ledger->vault_id)->sealed_manifest,
                'explore' => ModuleStore::where('user_id', $user->id)->where('module', 'explore')->sole()->ciphertext,
                default => self::STORES[$name]::where('user_id', $user->id)->sole()->ciphertext,
            };
            $client['records'][$name] = ['ref' => $ledger->blob, 'root' => $root, 'blob' => base64_encode($bytes)];
        }
        foreach ($modules as $module) {
            $client['modules'][$module] = $this->getJson(route('module-store.show', $module))->assertOk()
                ->assertJsonPath('version', 1)->json('ciphertext');
        }
        $this->verifySodiumInterop($client, $password, $recovery, $expected);
        $this->assertSame($expected, $this->client('unlock', $client + compact('password')));
        $this->assertSame($expected, $this->client('recover', $client + compact('recovery')));
    }

    // Only synthetic drill data enters native PHP sodium. Production never receives vault keys.
    private function verifySodiumInterop(array $client, string $password, string $recovery, array $expected): void
    {
        $vault = $client['vault'];
        $kek = sodium_crypto_pwhash(32, $password, base64_decode($vault['salt'], true),
            $vault['kdf_ops'], $vault['kdf_mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $key = sodium_crypto_secretbox_open(base64_decode($vault['wrapped_vault_key'], true),
            base64_decode($vault['wrap_nonce'], true), $kek);
        $backupKey = sodium_crypto_generichash(sodium_hex2bin($recovery, ' '));
        $recovered = sodium_crypto_secretbox_open(base64_decode($vault['wrapped_vault_key_recovery'], true),
            base64_decode($vault['recovery_nonce'], true), $backupKey);
        $this->assertTrue(is_string($key) && is_string($recovered) && hash_equals($key, $recovered));
        foreach ($client['modules'] as $name => $root) {
            $box = json_decode($root, true, 4, JSON_THROW_ON_ERROR);
            $cipher = base64_decode($box['c'], true);
            $nonce = base64_decode($box['n'], true);
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            $this->assertTrue(is_string($plain));
            $payload = json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
            $this->assertSame('module/'.$name, $payload['scope']);
            $this->assertSame($expected['module/'.$name], hash('sha256', json_encode($payload['data'], JSON_THROW_ON_ERROR)));
            $cipher[0] = chr(ord($cipher[0]) ^ 1);
            $this->assertTrue(sodium_crypto_secretbox_open($cipher, $nonce, $key) === false);
        }
    }

    private function client(string $action, array $input): array
    {
        $process = new Process(['node', base_path('tests/js/postgres-restore.mjs'), $action]);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR))->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
