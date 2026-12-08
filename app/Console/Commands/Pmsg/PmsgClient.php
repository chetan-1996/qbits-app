<?php

namespace App\Console\Commands\Pmsg;

use App\Models\Pmsg\OemApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Manage National Portal API credentials (Spec Section 3.5).
 * Secrets are shown ONCE in the console — share via the password-protected
 * file process; never e-mail/chat them in plain text.
 */
class PmsgClient extends Command
{
    protected $signature = 'pmsgmby:client
                            {action : create | rotate | disable | enable}
                            {clientId? : Existing client_id (for rotate/disable/enable)}
                            {--name= : Display name, e.g. "National Portal — UAT"}
                            {--environment=production : uat | production}
                            {--rotation-days=7 : Overlap days for secret rotation}';

    protected $description = 'Create/rotate/disable National Portal OEM API credentials';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'create'  => $this->create(),
            'rotate'  => $this->rotate(),
            'disable' => $this->setStatus('disabled'),
            'enable'  => $this->setStatus('active'),
            default   => $this->fail('Unknown action. Use: create | rotate | disable | enable'),
        };
    }

    private function create(): int
    {
        $clientId = $this->argument('clientId')
            ?: 'natportal_' . ($this->option('environment') === 'uat' ? 'uat' : 'prod') . '_' . Str::lower(Str::random(6));

        if (OemApiClient::where('client_id', $clientId)->exists()) {
            return $this->fail("client_id '{$clientId}' already exists.");
        }

        $secret = Str::random(48);

        OemApiClient::create([
            'name'          => $this->option('name') ?: 'National Portal',
            'client_id'     => $clientId,
            'secret_hash'   => Hash::make($secret),
            'environment'   => $this->option('environment'),
            'status'        => 'active',
        ]);

        $this->printCredentials($clientId, $secret);

        return Command::SUCCESS;
    }

    private function rotate(): int
    {
        $client = $this->findClient();
        if (!$client) {
            return $this->fail('Client not found.');
        }

        $secret = Str::random(48);

        $client->update([
            'secret_hash_previous' => $client->secret_hash,
            'secret_hash'          => Hash::make($secret),
            'rotation_ends_at'     => now()->addDays((int) $this->option('rotation-days')),
        ]);

        $this->info("Old secret remains valid until {$client->rotation_ends_at}.");
        $this->printCredentials($client->client_id, $secret);

        return Command::SUCCESS;
    }

    private function setStatus(string $status): int
    {
        $client = $this->findClient();
        if (!$client) {
            return $this->fail('Client not found.');
        }

        $client->update(['status' => $status]);
        $this->info("{$client->client_id} is now {$status}.");

        return Command::SUCCESS;
    }

    private function findClient(): ?OemApiClient
    {
        $clientId = $this->argument('clientId');
        if (!$clientId) {
            $this->fail('clientId argument is required.');
            return null;
        }

        return OemApiClient::where('client_id', $clientId)->first();
    }

    private function printCredentials(string $clientId, string $secret): void
    {
        $this->newLine();
        $this->warn('=== SAVE THESE NOW — the secret is shown only once ===');
        $this->line("clientId:     {$clientId}");
        $this->line("clientSecret: {$secret}");
        $this->warn('Share via password-protected file per Spec Section 3.5.');
        $this->newLine();
    }
}
